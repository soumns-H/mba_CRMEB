import { useCallback, useEffect, useRef, useState } from 'react'
import { NormalizedError } from '../../shared/api'
import type { AdminSessionItem, AdminSessionListResult } from '../../shared/api/sessions'
import { sessionsApi } from '../../shared/api/sessions'
import Can from '../../shared/auth/Can'
import Loading from '../../shared/ui/Loading'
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

const EMPTY_RESULT: AdminSessionListResult = { list: [], total: 0, page: 1, page_size: 20 }

export default function SystemSessionsPage() {
  const [keyword, setKeyword] = useState('')
  const [status, setStatus] = useState<'active' | 'revoked' | 'expired' | 'all'>('active')
  const [pageSize, setPageSize] = useState(20)
  const [result, setResult] = useState<AdminSessionListResult>(EMPTY_RESULT)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const seq = useRef(0)
  const [revokeTarget, setRevokeTarget] = useState<AdminSessionItem | null>(null)
  const [revokeError, setRevokeError] = useState('')
  const [revoking, setRevoking] = useState(false)

  const execute = useCallback(async (
    nextKeyword: string,
    nextStatus: 'active' | 'revoked' | 'expired' | 'all',
    page: number,
    size: number,
  ) => {
    const current = ++seq.current
    setLoading(true)
    setError('')
    setNotice('')
    setResult(EMPTY_RESULT)
    try {
      const data = await sessionsApi.listAdmin(buildAdminSessionQuery(nextKeyword, nextStatus, page, size))
      if (current !== seq.current) {
        return
      }
      setResult(data)
      setNotice(`共 ${data.total} 条 Session`)
    } catch (cause) {
      if (current === seq.current) {
        setError(messageOf(cause))
      }
    } finally {
      if (current === seq.current) {
        setLoading(false)
      }
    }
  }, [])

  useEffect(() => {
    const timer = setTimeout(() => { void execute('', 'active', 1, 20) }, 0)
    return () => clearTimeout(timer)
  }, [execute])

  function query() {
    void execute(keyword, status, 1, pageSize)
  }

  function reset() {
    setKeyword('')
    setStatus('active')
    setPageSize(20)
    void execute('', 'active', 1, 20)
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
      // 不乐观更新：重新查询当前页
      await execute(keyword, status, result.page, result.page_size)
      setNotice('Session 已强制下线')
    } catch (cause) {
      setRevokeError(messageOf(cause))
    } finally {
      setRevoking(false)
    }
  }

  const totalPages = Math.max(1, Math.ceil(result.total / result.page_size))
  const canPrev = result.page > 1
  const canNext = result.page < totalPages

  return (
    <section className="page">
      <div className="page-head">
        <h1 className="page-title">Session 管理</h1>
      </div>

      <div className="toolbar">
        <input
          placeholder="用户名 / 昵称 / Session ID"
          value={keyword}
          onChange={(e) => setKeyword(e.target.value)}
        />
        <select value={status} onChange={(e) => setStatus(e.target.value as typeof status)}>
          <option value="active">有效</option>
          <option value="revoked">已撤销</option>
          <option value="expired">已过期</option>
          <option value="all">全部</option>
        </select>
        <button type="button" className="btn-primary" disabled={loading} onClick={query}>查询</button>
        <button type="button" disabled={loading} onClick={reset}>重置</button>
        <button type="button" disabled={loading} onClick={() => void execute(keyword, status, result.page, result.page_size)}>刷新</button>
      </div>

      {error !== '' && <p className="form-error" role="alert">{error}</p>}
      {notice !== '' && error === '' && <p className="form-success" role="status">{notice}</p>}
      {loading ? <Loading text="正在加载 Session…" /> : null}

      {!loading && error === '' && result.list.length === 0 ? (
        <p className="empty-state">没有符合条件的 Session</p>
      ) : !loading && error === '' && result.list.length > 0 ? (
        <div className="table-scroll">
          <table className="data-table session-table">
            <thead>
              <tr>
                <th>用户</th><th>Session ID</th><th>设备</th><th>登录 IP</th><th>User-Agent</th>
                <th>创建时间</th><th>最近刷新</th><th>绝对过期</th><th>状态</th><th>终止原因</th><th>操作</th>
              </tr>
            </thead>
            <tbody>
              {result.list.map((item) => (
                <tr key={item.id}>
                  <td>{sessionUserLabel(item)}</td>
                  <td><code>{item.id}</code></td>
                  <td>{item.device_label || '—'}</td>
                  <td>{item.login_ip}</td>
                  <td>
                    <details>
                      <summary>查看</summary>
                      <pre className="meta-json">{item.user_agent}</pre>
                    </details>
                  </td>
                  <td>{formatSessionTime(item.created_at)}</td>
                  <td>{formatSessionTime(item.last_seen_at)}</td>
                  <td>{formatSessionTime(item.absolute_expires_at)}</td>
                  <td>{statusLabel(item.status)}</td>
                  <td>{endReasonLabel(item.end_reason)}</td>
                  <td>
                    {canRevokeSession(item) ? (
                      <Can permission="sys.session.revoke">
                        <button type="button" className="btn-danger" onClick={() => { setRevokeError(''); setRevokeTarget(item) }}>
                          强制下线
                        </button>
                      </Can>
                    ) : '—'}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : null}

      {!loading && error === '' && (
        <div className="pager">
          <button type="button" disabled={!canPrev} onClick={() => void execute(keyword, status, result.page - 1, result.page_size)}>上一页</button>
          <span>第 {result.page} / {totalPages} 页，共 {result.total} 条</span>
          <button type="button" disabled={!canNext} onClick={() => void execute(keyword, status, result.page + 1, result.page_size)}>下一页</button>
          <select
            value={String(pageSize)}
            onChange={(e) => {
              const size = Number(e.target.value)
              setPageSize(size)
              void execute(keyword, status, 1, size)
            }}
          >
            <option value="20">每页 20</option>
            <option value="50">每页 50</option>
            <option value="100">每页 100</option>
          </select>
        </div>
      )}

      {revokeTarget !== null && (
        <div className="dialog-mask">
          <div className="dialog">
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
    </section>
  )
}
