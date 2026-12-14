import { useCallback, useEffect, useRef, useState } from 'react'
import { NormalizedError } from '../../shared/api'
import type { AuditListResult, AuditRecord } from '../../shared/api/audit'
import { auditApi } from '../../shared/api/audit'
import {
  auditPagerVisible,
  auditTableVisible,
  buildAuditQuery,
  defaultLocalRange,
  isoToLocalDisplay,
  metaText,
  validateAuditQuery,
  type AuditQueryInput,
} from '../../shared/audit/auditUtils'
import Loading from '../../shared/ui/Loading'
import PageHeader from '../../shared/ui/PageHeader'
import StatusBadge from '../../shared/ui/StatusBadge'
import EmptyState from '../../shared/ui/EmptyState'

function messageOf(cause: unknown): string {
  if (cause instanceof NormalizedError) {
    return `${cause.message}${cause.code ? `（${cause.code}）` : ''}`
  }
  return '查询失败，请稍后重试'
}

const EMPTY_RESULT: AuditListResult = { list: [], total: 0, page: 1, page_size: 20 }

export default function SystemAuditPage() {
  const initial = defaultLocalRange()
  const [input, setInput] = useState<AuditQueryInput>({
    fromLocal: initial.from,
    toLocal: initial.to,
    eventType: '',
    actorUserId: '',
    requestId: '',
  })
  const [pageSize, setPageSize] = useState(20)
  const [result, setResult] = useState<AuditListResult>(EMPTY_RESULT)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [filtersExpanded, setFiltersExpanded] = useState(false)
  const seq = useRef(0)

  const execute = useCallback(async (queryInput: AuditQueryInput, page: number, size: number) => {
    const current = ++seq.current
    // 新查询开始即丢弃旧结果；失败时不得继续展示上一次查询内容
    setResult(EMPTY_RESULT)
    setNotice('')
    const validation = validateAuditQuery(queryInput)
    if (validation !== null) {
      setError(validation)
      setLoading(false)
      return
    }
    setLoading(true)
    setError('')
    try {
      const data = await auditApi.list(buildAuditQuery(queryInput, page, size))
      if (current !== seq.current) {
        return
      }
      setResult(data)
      setNotice(`共 ${data.total} 条记录`)
    } catch (cause) {
      if (current === seq.current) {
        setResult(EMPTY_RESULT)
        setError(messageOf(cause))
      }
    } finally {
      if (current === seq.current) {
        setLoading(false)
      }
    }
  }, [])

  useEffect(() => {
    const timer = setTimeout(() => {
      void execute(input, 1, 20)
    }, 0)
    return () => clearTimeout(timer)
    // 仅首次加载使用默认查询
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  function update(patch: Partial<AuditQueryInput>) {
    setInput((current) => ({ ...current, ...patch }))
  }

  function reset() {
    const range = defaultLocalRange()
    const next: AuditQueryInput = {
      fromLocal: range.from,
      toLocal: range.to,
      eventType: '',
      actorUserId: '',
      requestId: '',
    }
    setInput(next)
    setPageSize(20)
    void execute(next, 1, 20)
  }

  const totalPages = Math.max(1, Math.ceil(result.total / result.page_size))
  const canPrev = result.page > 1
  const canNext = result.page < totalPages

  return (
    <section className="page">
      <PageHeader
        title="审计日志"
        description="查询认证、授权与管理操作的安全审计记录。"
      />

      <div className="toolbar audit-filters">
        <label className="audit-field">
          <span>开始时间</span>
          <input type="datetime-local" value={input.fromLocal} onChange={(e) => update({ fromLocal: e.target.value })} />
        </label>
        <label className="audit-field">
          <span>结束时间</span>
          <input type="datetime-local" value={input.toLocal} onChange={(e) => update({ toLocal: e.target.value })} />
        </label>
        <label className="audit-field">
          <span>事件类型</span>
          <input value={input.eventType} onChange={(e) => update({ eventType: e.target.value })} placeholder="login_success" />
        </label>
        {filtersExpanded ? (
          <>
            <label className="audit-field">
              <span>操作者用户 ID</span>
              <input value={input.actorUserId} onChange={(e) => update({ actorUserId: e.target.value })} />
            </label>
            <label className="audit-field">
              <span>Request ID</span>
              <input value={input.requestId} onChange={(e) => update({ requestId: e.target.value })} />
            </label>
          </>
        ) : null}
        <button
          type="button"
          className="filter-toggle"
          aria-expanded={filtersExpanded}
          onClick={() => setFiltersExpanded((value) => !value)}
        >
          {filtersExpanded ? '收起筛选' : '展开筛选'}
        </button>
        <div className="filter-actions">
          <button type="button" className="btn-primary" disabled={loading} onClick={() => void execute(input, 1, pageSize)}>查询</button>
          <button type="button" className="btn btn-secondary" disabled={loading} onClick={reset}>重置</button>
        </div>
      </div>

      {error !== '' && <p className="form-error" role="alert">{error}</p>}
      {notice !== '' && error === '' && <p className="form-success" role="status">{notice}</p>}
      {loading ? <Loading text="正在查询审计日志…" /> : null}

      {!loading && error === '' && result.list.length === 0 ? (
        <EmptyState title="没有符合条件的审计记录" description="调整时间范围或筛选条件后重试。" />
      ) : auditTableVisible(error, result.list.length, loading) ? (
        <div className="table-card">
          <div className="table-scroll">
            <table className="data-table audit-table">
              <thead>
                <tr>
                  <th>时间</th><th>事件类型</th><th>操作者</th><th>目标类型</th><th>目标 ID</th>
                  <th>结果</th><th>Request ID</th><th>IP</th><th>附加信息</th>
                </tr>
              </thead>
              <tbody>
                {result.list.map((record: AuditRecord) => (
                  <tr key={record.id}>
                    <td>{isoToLocalDisplay(record.created_at)}</td>
                    <td><code>{record.event_type}</code></td>
                    <td>{record.actor_user_id ?? '未登录'}</td>
                    <td>{record.target_type}</td>
                    <td><code>{record.target_id}</code></td>
                    <td>
                      <StatusBadge tone={record.result === 'success' ? 'success' : record.result === 'failure' ? 'danger' : 'neutral'}>
                        {record.result === 'success' ? '成功' : record.result === 'failure' ? '失败' : record.result}
                      </StatusBadge>
                    </td>
                    <td><code>{record.request_id}</code></td>
                    <td>{record.ip || '—'}</td>
                    <td>
                      {record.meta === null ? '—' : (
                        <details>
                          <summary>查看</summary>
                          <pre className="meta-json">{metaText(record.meta)}</pre>
                        </details>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      ) : null}

      {auditPagerVisible(error, loading) && (
        <div className="pager">
          <button type="button" disabled={!canPrev} onClick={() => void execute(input, result.page - 1, result.page_size)}>上一页</button>
          <span>第 {result.page} / {totalPages} 页，共 {result.total} 条</span>
          <button type="button" disabled={!canNext} onClick={() => void execute(input, result.page + 1, result.page_size)}>下一页</button>
          <select
            value={String(pageSize)}
            onChange={(e) => {
              const size = Number(e.target.value)
              setPageSize(size)
              void execute(input, 1, size)
            }}
          >
            <option value="20">每页 20</option>
            <option value="50">每页 50</option>
            <option value="100">每页 100</option>
          </select>
        </div>
      )}
    </section>
  )
}
