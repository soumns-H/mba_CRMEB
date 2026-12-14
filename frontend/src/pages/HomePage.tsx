import { useCallback } from 'react'
import { Link } from 'react-router'
import {
  Activity,
  ArrowUpRight,
  CheckCircle2,
  Database,
  Menu as MenuIcon,
  MonitorSmartphone,
  RefreshCw,
  ScrollText,
  Server,
  ShieldCheck,
  Users,
  XCircle,
} from 'lucide-react'
import { api } from '../shared/api'
import type { HealthPayload } from '../shared/api'
import type { NormalizedError } from '../shared/api'
import { useAuth } from '../shared/auth/authContext'
import { useRequest } from '../shared/hooks/useRequest'
import ErrorBlock from '../shared/ui/ErrorBlock'
import Loading from '../shared/ui/Loading'

function isHealthPayload(value: unknown): value is HealthPayload {
  if (typeof value !== 'object' || value === null) {
    return false
  }

  const record = value as Record<string, unknown>

  return typeof record.status === 'string' && typeof record.checks === 'object' && record.checks !== null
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

const QUICK_LINKS = [
  { path: '/system/users', label: '用户管理', description: '账号、角色与访问状态', permission: 'sys.user.read', ariaLabel: '进入账号管理', icon: Users },
  { path: '/system/roles', label: '角色管理', description: '角色与权限边界', permission: 'sys.role.read', ariaLabel: '进入角色权限', icon: ShieldCheck },
  { path: '/system/menus', label: '菜单管理', description: '导航结构与可见性', permission: 'sys.menu.read', ariaLabel: '进入导航配置', icon: MenuIcon },
  { path: '/system/audit', label: '审计日志', description: '关键操作追踪', permission: 'sys.audit.read', ariaLabel: '进入操作审计', icon: ScrollText },
  { path: '/system/sessions', label: 'Session 管理', description: '登录会话与强制下线', permission: 'sys.session.read', ariaLabel: '进入登录会话', icon: MonitorSmartphone },
]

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
  const { user, hasPermission } = useAuth()
  // 探针不带版本前缀，显式用 baseUrl 覆盖默认的 /api/v1
  const healthService = useCallback(
    (signal: AbortSignal): Promise<HealthPayload> =>
      api.get<HealthPayload>('/health', { baseUrl: '/api', signal }),
    [],
  )

  const health = useRequest(healthService)
  const payload = health.data ?? healthFromError(health.error)
  const allUp = payload !== null && payload.checks.mysql.status === 'up' && payload.checks.redis.status === 'up'
  const links = QUICK_LINKS.filter((item) => hasPermission(item.permission))

  return (
    <div className="dashboard">
      <section className="dashboard-hero">
        <div>
          <p className="page-eyebrow"><Activity size={14} /> 工作台</p>
          <h1 className="page-title">欢迎回来，开始今天的工作</h1>
          <p className="page-desc">这是今天的系统概览。所有数据均来自当前运行环境，不包含模拟指标。</p>
        </div>
        <div className="dashboard-hero-actions">
          <span className="dashboard-date">今日概览</span>
          <button type="button" className="btn btn-secondary" onClick={() => void health.run()} disabled={health.loading}>
            <RefreshCw size={15} className={health.loading ? 'spin' : undefined} />
            {health.loading ? '检测中…' : '重新检测'}
          </button>
        </div>
      </section>

      {health.error ? <ErrorBlock error={health.error} onRetry={() => void health.run()} /> : null}

      <div className="dashboard-grid">
        <section className="dashboard-main">
          <div className="section-heading">
            <div>
              <h2>服务状态</h2>
              <p>后端依赖的实时健康检查</p>
            </div>
            {payload ? (
              <span className={`status-badge ${allUp ? 'status-badge--success' : 'status-badge--danger'}`}>
                {allUp ? <CheckCircle2 size={13} /> : <XCircle size={13} />}
                {allUp ? '全部正常' : '存在异常'}
              </span>
            ) : null}
          </div>

          {health.loading && payload === null ? (
            <div className="health-grid">
              <div className="skeleton-card" /><div className="skeleton-card" />
            </div>
          ) : payload ? (
            <div className="health-grid">
              <ServiceCard label="MySQL 数据库" icon={Database} check={payload.checks.mysql} />
              <ServiceCard label="Redis 缓存" icon={Server} check={payload.checks.redis} />
            </div>
          ) : (
            <div className="surface empty-panel">
              <p>暂时无法读取服务状态。</p>
            </div>
          )}

          <div className="section-heading section-heading--spaced">
            <div>
              <h2>常用功能</h2>
              <p>快速进入日常管理任务</p>
            </div>
          </div>
          <div className="quick-grid">
            {links.map(({ path, label, description, ariaLabel, icon: Icon }) => (
              <Link className="quick-card" to={path} key={path} aria-label={ariaLabel}>
                <span className="quick-icon"><Icon size={20} /></span>
                <span className="quick-copy">
                  <strong>{label}</strong>
                  <small>{description}</small>
                </span>
                <ArrowUpRight size={16} className="quick-arrow" />
              </Link>
            ))}
            {links.length === 0 ? <p className="empty-state">当前账号没有可用的管理入口。</p> : null}
          </div>
        </section>

        <aside className="dashboard-aside">
          <section className="surface info-card">
            <div className="section-heading">
              <div>
                <h2>系统信息</h2>
                <p>当前部署环境</p>
              </div>
            </div>
            <dl className="info-list">
              <div><dt>产品版本</dt><dd>V1.0.0</dd></div>
              <div><dt>交付形态</dt><dd>内部交付</dd></div>
              <div><dt>账号</dt><dd>{user?.username}</dd></div>
              <div><dt>权限模型</dt><dd>RBAC0</dd></div>
            </dl>
          </section>

          <section className="surface info-card security-note">
            <span className="security-note-icon"><ShieldCheck size={20} /></span>
            <div>
              <h2>安全提示</h2>
              <p>定期检查角色权限与登录会话；发现异常时请及时强制下线并审计关键操作。</p>
              {hasPermission('sys.sessions.read') ? <Link to="/system/sessions">查看登录会话 <ArrowUpRight size={14} /></Link> : null}
            </div>
          </section>
        </aside>
      </div>

      {health.loading && payload !== null ? <Loading text="正在刷新服务状态…" /> : null}
    </div>
  )
}
