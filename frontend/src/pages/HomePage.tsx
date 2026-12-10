import { useCallback, useState } from 'react'
import { api } from '../shared/api'
import type { HealthPayload } from '../shared/api'
import type { NormalizedError } from '../shared/api'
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

function StatusGrid({ payload }: { payload: HealthPayload }) {
  const items = [
    { key: 'mysql', label: 'MySQL', check: payload.checks.mysql },
    { key: 'redis', label: 'Redis', check: payload.checks.redis },
  ]

  return (
    <div className="status-grid">
      {items.map((item) => (
        <div key={item.key} className={`status-card status-${item.check.status}`}>
          <span className="status-name">{item.label}</span>
          <span className="status-value">
            {item.check.status === 'up' ? 'up' : 'down'}
            <span className="status-latency">{item.check.latency_ms}ms</span>
          </span>
          {item.check.error_code ? <span className="status-error">{item.check.error_code}</span> : null}
        </div>
      ))}
    </div>
  )
}

export default function HomePage() {
  // 探针不带版本前缀，显式用 baseUrl 覆盖默认的 /api/v1
  const healthService = useCallback(
    (signal: AbortSignal): Promise<HealthPayload> =>
      api.get<HealthPayload>('/health', { baseUrl: '/api', signal }),
    [],
  )

  const timeoutService = useCallback(
    (signal: AbortSignal): Promise<HealthPayload> =>
      api.get<HealthPayload>('/health', { baseUrl: '/api', signal, timeout: 1 }),
    [],
  )

  const health = useRequest(healthService)
  const timeoutProbe = useRequest(timeoutService, { immediate: false })

  const [cancelNote, setCancelNote] = useState('')

  const payload = health.data ?? healthFromError(health.error)

  const handleTimeoutTest = (): void => {
    setCancelNote('')
    void timeoutProbe.run()
  }

  const handleCancelTest = (): void => {
    // 先发起再立即取消：保证取消的是一个真实在途请求
    void timeoutProbe.run()
    timeoutProbe.abort()
    setCancelNote('已主动取消：不产生错误提示（error 保持 null）')
  }

  return (
    <section className="page">
      <h1 className="page-title">管理系统基座</h1>
      <p className="page-desc">
        服务状态来自 <code>GET /api/health</code>，经 Vite 代理转发到 ThinkPHP。
      </p>

      <div className="toolbar">
        <button type="button" className="btn" onClick={() => void health.run()} disabled={health.loading}>
          {health.loading ? '检测中…' : '重新检测'}
        </button>
        <button type="button" className="btn" onClick={handleTimeoutTest}>
          超时测试
        </button>
        <button type="button" className="btn" onClick={handleCancelTest}>
          取消测试
        </button>
      </div>

      {health.loading && payload === null ? <Loading text="正在检测依赖…" /> : null}

      {health.error ? <ErrorBlock error={health.error} onRetry={() => void health.run()} /> : null}

      {payload ? <StatusGrid payload={payload} /> : null}

      {timeoutProbe.error ? (
        <div className="probe-block">
          <p className="probe-title">超时测试结果</p>
          <ErrorBlock error={timeoutProbe.error} />
        </div>
      ) : null}

      {cancelNote ? <p className="probe-note">{cancelNote}</p> : null}
    </section>
  )
}
