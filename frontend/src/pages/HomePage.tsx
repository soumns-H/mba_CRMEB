import { useCallback } from 'react'
import { Link, useOutletContext } from 'react-router'
import { ArrowUpRight, CheckCircle2, Database, RefreshCw, Server, XCircle } from 'lucide-react'
import { navigationLinks, type NavGroup } from '../app/routeRegistry'
import { api, type HealthPayload, type NormalizedError } from '../shared/api'
import { useRequest } from '../shared/hooks/useRequest'
import ErrorBlock from '../shared/ui/ErrorBlock'

function isHealthPayload(value: unknown): value is HealthPayload {
  if (typeof value !== 'object' || value === null) {
    return false
  }

  const { checks } = value as Partial<HealthPayload>
  return [checks?.mysql, checks?.redis].every((item) =>
    item && (item.status === 'up' || item.status === 'down') && typeof item.latency_ms === 'number',
  )
}

/**
 * HTTP 503 时后端仍然返回完整 envelope，data.checks 里带着各依赖的真实状态。
 * 这里把它取出来展示——但 HTTP 错误语义不变，错误仍然通过 ErrorBlock 呈现。
 */
function healthFromError(error: NormalizedError | null): HealthPayload | null {
  if (error === null || error.kind !== 'http') {
    return null
  }

  return isHealthPayload(error.details) ? error.details : null
}

function ServiceCard({
  label,
  icon: Icon,
  check,
}: {
  label: string
  icon: typeof Database
  check: HealthPayload['checks']['mysql']
}) {
  const up = check.status === 'up'

  return (
    <div className={`health-card${up ? ' is-up' : ' is-down'}`}>
      <div className="health-card-icon"><Icon size={20} /></div>
      <div className="health-card-main">
        <div className="health-card-head">
          <span className="health-card-name">{label}</span>
          <span className={`status-badge ${up ? 'status-badge--success' : 'status-badge--danger'}`}>
            {up ? <CheckCircle2 size={13} /> : <XCircle size={13} />}
            {up ? '运行正常' : '服务异常'}
          </span>
        </div>
        <div className="health-card-meta">
          <span>响应延迟</span>
          <strong>{check.latency_ms} ms</strong>
        </div>
        {check.error_code ? <p className="health-card-error">{check.error_code}</p> : null}
      </div>
    </div>
  )
}

export default function HomePage() {
  const links = navigationLinks(useOutletContext<NavGroup[]>())
  // 探针不带版本前缀，显式用 baseUrl 覆盖默认的 /api/v1
  const healthService = useCallback(
    (signal: AbortSignal): Promise<HealthPayload> =>
      api.get<HealthPayload>('/health', { baseUrl: '/api', signal }),
    [],
  )

  const health = useRequest(healthService)
  // 刷新失败时不能继续展示上次的正常结果。
  const payload = health.error ? healthFromError(health.error) : isHealthPayload(health.data) ? health.data : null

  return (
    <div className="dashboard dashboard-grid">
      <section className="dashboard-main">
        <div className="section-heading">
          <h1 className="page-title">工作台</h1>
        </div>
        <div className="quick-grid">
          {links.map(({ path, title, description, icon: Icon }) => (
            <Link className="quick-card" to={path} key={path}>
              <span className="quick-icon"><Icon size={20} /></span>
              <span className="quick-copy">
                <strong>{title}</strong>
                <small>{description}</small>
              </span>
              <ArrowUpRight size={16} className="quick-arrow" />
            </Link>
          ))}
        </div>
        {links.length === 0 && <p className="empty-state">当前账号没有可用的管理入口。</p>}
      </section>

      <aside aria-label="服务状态">
        <div className="section-heading">
          <h2>服务状态</h2>
          <button type="button" className="btn btn-secondary" onClick={() => void health.run()} disabled={health.loading}>
            <RefreshCw size={15} className={health.loading ? 'spin' : undefined} />
            {health.loading ? '检测中…' : '重新检测'}
          </button>
        </div>
        {health.error && <ErrorBlock error={health.error} />}
        {!payload && !health.error && !health.loading && <p role="alert">未收到完整的服务状态，请重新检测。</p>}
        <div className="health-grid" aria-busy={health.loading}>
          {payload ? (
            <>
              <ServiceCard label="MySQL 数据库" icon={Database} check={payload.checks.mysql} />
              <ServiceCard label="Redis 缓存" icon={Server} check={payload.checks.redis} />
            </>
          ) : health.loading && (
            <><div className="skeleton-card" /><div className="skeleton-card" /></>
          )}
        </div>
      </aside>
    </div>
  )
}
