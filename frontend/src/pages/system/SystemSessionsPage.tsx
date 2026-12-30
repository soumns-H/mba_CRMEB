import { useState } from 'react'
import { NormalizedError } from '../../shared/api'
import type { AdminSessionItem, AdminSessionStatus } from '../../shared/api/sessions'
import { sessionsApi } from '../../shared/api/sessions'
import Can from '../../shared/auth/Can'
import { pushNotice } from '../../shared/errors/notifications'
import { usePagedQuery } from '../../shared/hooks/usePagedQuery'
import Loading from '../../shared/ui/Loading'
import PageHeader from '../../shared/ui/PageHeader'
import StatusBadge from '../../shared/ui/StatusBadge'
import EmptyState from '../../shared/ui/EmptyState'
import {
  buildAdminSessionQuery,
  canRevokeSession,
  endReasonLabel,
  formatSessionTime,
  sessionUserLabel,
  statusLabel,
} from '../../shared/sessions/sessionUtils'

function messageOf(cause: unknown): string {
  if (cause instanceof NormalizedError) {
    return `${cause.message}${cause.code ? `（${cause.code}）` : ''}`
  }
  return '操作失败，请稍后重试'
}

const DEFAULT_FILTERS: { keyword: string; status: AdminSessionStatus | 'all' } = {
  keyword: '',
  status: 'active',
}

export default function SystemSessionsPage() {
  const [keyword, setKeyword] = useState('')
  const { result, loading, error, filters, page, totalPages, search, refresh, goTo, resize } = usePagedQuery(
    DEFAULT_FILTERS,
    ({ keyword, status }, page, size, signal) =>
      sessionsApi.listAdmin(buildAdminSessionQuery(keyword, status, page, size), signal),
  )
  const [revokeTarget, setRevokeTarget] = useState<AdminSessionItem | null>(null)
  const [detailTarget, setDetailTarget] = useState<AdminSessionItem | null>(null)
  const [revokeError, setRevokeError] = useState('')
  const [revoking, setRevoking] = useState(false)
  const pending = filters.keyword !== keyword.trim()

  function query(status = filters.status) {
    void search({ keyword: keyword.trim(), status })
  }

  function reset() {
    setKeyword('')
    void search(DEFAULT_FILTERS, 20)
  }

  async function confirmRevoke() {
    if (revokeTarget === null) {
      return
    }
    setRevoking(true)
    setRevokeError('')
    try {
      await sessionsApi.adminRevoke(revokeTarget.user_id, revokeTarget.id)
      setRevokeTarget(null)
      // 写入成功与重查失败可能同时发生，分别反馈，避免重复下线。
      pushNotice({ message: 'Session 已强制下线' })
      await refresh()
    } catch (cause) {
      setRevokeError(messageOf(cause))
    } finally {
      setRevoking(false)
    }
  }

  return (
    <section className="page">
      <PageHeader
        title="Session 管理"
        description="查看账号登录会话、设备信息与安全状态。"
      />

      <form className="toolbar" onSubmit={(event) => { event.preventDefault(); query() }}>
        <label className="filter-field filter-field--grow">
          <span>关键词</span>
          <input
            placeholder="用户名 / 昵称 / Session ID"
            value={keyword}
            onChange={(e) => setKeyword(e.target.value)}
          />
        </label>
        <label className="filter-field">
          <span>会话状态</span>
          <select value={filters.status} onChange={(e) => query(e.target.value as typeof filters.status)}>
            <option value="active">有效</option>
            <option value="revoked">已撤销</option>
            <option value="expired">已过期</option>
            <option value="all">全部</option>
          </select>
        </label>
        <button type="submit" className="btn-primary" disabled={loading}>查询</button>
        <button type="button" className="btn btn-secondary" disabled={loading} onClick={reset}>重置</button>
        {(page > 1 || pending) && (
          <button type="button" className="btn btn-secondary" disabled={loading} onClick={() => void refresh()}>刷新本页</button>
        )}
      </form>

      {error !== '' && <p className="form-error" role="alert">{error}</p>}
      {result && (
        <p className="form-success" role="status">
          共 {result.total} 条 Session{pending && '，按回车查询新关键词'}
        </p>
      )}
      {loading && (
        <>
          <div className="form-success loading-reserve" aria-hidden="true">&nbsp;</div>
          <div className="table-card"><Loading /></div>
          <div className="pager loading-reserve" aria-hidden="true" />
        </>
      )}

      {result && result.list.length === 0 ? (
        <EmptyState title="没有符合条件的 Session" description="调整关键词或状态后重试。" />
      ) : result ? (
        <div className="table-card">
          <div className="table-scroll">
            <table className="data-table session-table table-sticky">
              <thead>
                <tr>
                  <th>用户</th><th>Session ID</th><th>设备</th><th>登录 IP</th>
                  <th>最近刷新</th><th>状态</th><th>终止原因</th><th>操作</th>
                </tr>
              </thead>
              <tbody>
                {result.list.map((item) => (
                  <tr key={item.id}>
                    <td>{sessionUserLabel(item)}</td>
                    <td data-label="Session ID"><code className="session-id" title={item.id}>{item.id}</code></td>
                    <td data-label="设备">{item.device_label || '—'}</td>
                    <td data-label="登录 IP">{item.login_ip}</td>
                    <td data-label="最近刷新">{formatSessionTime(item.last_seen_at)}</td>
                    <td data-label="状态">
                      <StatusBadge tone={item.status === 'active' ? 'success' : item.status === 'revoked' ? 'danger' : 'neutral'}>
                        {statusLabel(item.status)}
                      </StatusBadge>
                    </td>
                    <td data-label="终止原因">{endReasonLabel(item.end_reason)}</td>
                    <td className="row-actions">
                      <button type="button" onClick={() => setDetailTarget(item)}>详情</button>
                      {canRevokeSession(item) ? (
                        <Can permission="sys.session.revoke">
                          <button type="button" onClick={() => { setRevokeError(''); setRevokeTarget(item) }}>
                            强制下线
                          </button>
                        </Can>
                      ) : null}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      ) : null}

      {result && (
        <div className="pager">
          <button type="button" disabled={result.page <= 1} onClick={() => void goTo(result.page - 1)}>上一页</button>
          <span>第 {result.page} / {totalPages} 页，共 {result.total} 条</span>
          <button type="button" disabled={result.page >= totalPages} onClick={() => void goTo(result.page + 1)}>下一页</button>
          <select
            aria-label="每页条数"
            value={result.page_size}
            onChange={(e) => void resize(Number(e.target.value))}
          >
            <option value="20">每页 20</option>
            <option value="50">每页 50</option>
            <option value="100">每页 100</option>
          </select>
        </div>
      )}

      {revokeTarget !== null && (
        <div className="dialog-mask">
          <div className="dialog dialog--sm">
            <h2>强制下线</h2>
            <p>确认强制下线以下 Session？</p>
            <dl className="detail-list">
              <dt>用户</dt><dd>{sessionUserLabel(revokeTarget)}</dd>
              <dt>设备</dt><dd>{revokeTarget.device_label || '—'}</dd>
              <dt>登录 IP</dt><dd>{revokeTarget.login_ip}</dd>
              <dt>Session ID</dt><dd><code>{revokeTarget.id}</code></dd>
            </dl>
            {revokeError !== '' && <p className="form-error" role="alert">{revokeError}</p>}
            <div className="row-actions">
              <button type="button" className="btn-danger" disabled={revoking} onClick={() => void confirmRevoke()}>
                {revoking ? '提交中…' : '确认下线'}
              </button>
              <button type="button" disabled={revoking} onClick={() => setRevokeTarget(null)}>取消</button>
            </div>
          </div>
        </div>
      )}
      {detailTarget !== null && (
        <div className="dialog-mask">
          <div className="dialog dialog--wide">
            <h2>Session 详情</h2>
            <dl className="detail-list">
              <dt>用户</dt><dd>{sessionUserLabel(detailTarget)}</dd>
              <dt>状态</dt><dd><StatusBadge tone={detailTarget.status === 'active' ? 'success' : detailTarget.status === 'revoked' ? 'danger' : 'neutral'}>{statusLabel(detailTarget.status)}</StatusBadge></dd>
              <dt>Session ID</dt><dd><code>{detailTarget.id}</code></dd>
              <dt>设备</dt><dd>{detailTarget.device_label || '—'}</dd>
              <dt>登录 IP</dt><dd>{detailTarget.login_ip}</dd>
              <dt>创建时间</dt><dd>{formatSessionTime(detailTarget.created_at)}</dd>
              <dt>最近刷新</dt><dd>{formatSessionTime(detailTarget.last_seen_at)}</dd>
              <dt>绝对过期</dt><dd>{formatSessionTime(detailTarget.absolute_expires_at)}</dd>
              <dt>终止原因</dt><dd>{endReasonLabel(detailTarget.end_reason)}</dd>
              <dt>User-Agent</dt><dd><pre className="meta-json">{detailTarget.user_agent}</pre></dd>
            </dl>
            <button type="button" className="btn" onClick={() => setDetailTarget(null)}>关闭</button>
          </div>
        </div>
      )}
    </section>
  )
}
