/**
 * 与后端统一响应契约（docs/api-contract.md）一一对应的类型。
 *
 * 硬约束（与后端 ApiResponse 对称）：
 *   - data 只能是「对象或 null」，**不允许数组、不允许标量**
 *   - 全线 snake_case，前端不做驼峰转换
 */
export interface ApiEnvelope<T = unknown> {
  code: string
  message: string
  data: T | null
  request_id: string
}

/** 单个依赖的健康检查项 */
export interface HealthCheckItem {
  status: 'up' | 'down'
  latency_ms: number
  /** 仅在 down 时出现：DB_CONNECT_FAILED / REDIS_CONNECT_FAILED */
  error_code?: string
}

/** GET /api/health 的 data */
export interface HealthPayload {
  status: 'up' | 'down'
  checks: {
    mysql: HealthCheckItem
    redis: HealthCheckItem
  }
}

/** GET /api/ping 的 data */
export interface PingPayload {
  app: string
  version: string
  time: string
}
