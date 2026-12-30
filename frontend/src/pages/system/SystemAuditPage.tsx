import { useState } from 'react'
import { auditApi } from '../../shared/api/audit'
import { usePagedQuery } from '../../shared/hooks/usePagedQuery'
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

function defaultFilters(): AuditQueryInput {
  const initial = defaultLocalRange()
  return {
    fromLocal: initial.from,
    toLocal: initial.to,
    eventType: '',
    actorUserId: '',
    requestId: '',
  }
}

export default function SystemAuditPage() {
  const [input, setInput] = useState(defaultFilters)
  const [filtersExpanded, setFiltersExpanded] = useState(false)
  const [validationError, setValidationError] = useState('')
  const { result, filters, loading, error: requestError, totalPages, search, goTo, resize } = usePagedQuery(
    input,
    (filters, page, size, signal) => auditApi.list(buildAuditQuery(filters, page, size), signal),
  )
  const error = validationError || requestError
  const extraCount = [input.actorUserId, input.requestId].filter(Boolean).length
  const pending = (Object.keys(input) as (keyof AuditQueryInput)[]).some((key) => input[key] !== filters[key])

  function update(patch: Partial<AuditQueryInput>) {
    setInput((current) => ({ ...current, ...patch }))
  }

  function submit() {
    const next = {
      ...input,
      eventType: input.eventType.trim(),
      actorUserId: input.actorUserId.trim(),
      requestId: input.requestId.trim(),
    }
    const validation = validateAuditQuery(next)
    setInput(next)
    setValidationError(validation ?? '')
    if (validation) {
      if (extraCount > 0) setFiltersExpanded(true)
      return
    }
    void search(next)
  }

  function reset() {
    const next = defaultFilters()
    setInput(next)
    setValidationError('')
    void search(next, 20)
  }

  return (
    <section className="page">
      <PageHeader
        title="审计日志"
        description="查询认证、授权与管理操作的安全审计记录。"
      />

      <form className="toolbar audit-filters" onSubmit={(event) => { event.preventDefault(); submit() }}>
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
          {filtersExpanded ? '收起筛选' : '展开筛选'}{extraCount > 0 && `（${extraCount}）`}
        </button>
        <div className="filter-actions">
          <button type="submit" className="btn-primary" disabled={loading}>查询</button>
          <button type="button" className="btn btn-secondary" disabled={loading} onClick={reset}>重置</button>
        </div>
      </form>

      {error !== '' && <p className="form-error" role="alert">{error}</p>}
      {result && !error && (
        <p className="form-success" role="status">
          共 {result.total} 条记录{pending && '，筛选条件已修改，点击查询后生效'}
        </p>
      )}
      {loading && (
        <>
          <div className="form-success loading-reserve" aria-hidden="true">&nbsp;</div>
          <div className="table-card"><Loading /></div>
          <div className="pager loading-reserve" aria-hidden="true" />
        </>
      )}

      {result && !error && result.list.length === 0 ? (
        <EmptyState title="没有符合条件的审计记录" description="调整时间范围或筛选条件后重试。" />
      ) : result && auditTableVisible(error, result.list.length, loading) ? (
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
                {result.list.map((record) => (
                  <tr key={record.id}>
                    <td data-label="时间">{isoToLocalDisplay(record.created_at)}</td>
                    <td data-label="事件类型"><code>{record.event_type}</code></td>
                    <td data-label="操作者">{record.actor_user_id ?? '未登录'}</td>
                    <td data-label="目标类型">{record.target_type}</td>
                    <td data-label="目标 ID"><code>{record.target_id}</code></td>
                    <td data-label="结果">
                      <StatusBadge tone={record.result === 'success' ? 'success' : record.result === 'failure' ? 'danger' : 'neutral'}>
                        {record.result === 'success' ? '成功' : record.result === 'failure' ? '失败' : record.result}
                      </StatusBadge>
                    </td>
                    <td data-label="Request ID"><code>{record.request_id}</code></td>
                    <td data-label="IP">{record.ip || '—'}</td>
                    <td data-label="附加信息">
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

      {result && auditPagerVisible(error, loading) && (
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
    </section>
  )
}
