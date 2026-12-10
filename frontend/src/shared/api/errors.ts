/**
 * 统一的错误模型。
 *
 * 所有失败路径（网络、超时、取消、HTTP、业务、解析、未知）最终都归一到
 * NormalizedError，调用方只面对一种错误类型与一个 kind 判别标签。
 */
export type ErrorKind =
  | 'network'
  | 'timeout'
  | 'abort'
  | 'http'
  | 'business'
  | 'parse'
  | 'unknown'

/** 前端自造错误码（后端返回的 code 一律原样透传，不在此列） */
export const ErrorCode = {
  TIMEOUT: 'TIMEOUT',
  ABORTED: 'ABORTED',
  NETWORK: 'NETWORK_ERROR',
  PARSE: 'PARSE_ERROR',
  UNKNOWN: 'UNKNOWN_ERROR',
} as const

export interface NormalizedErrorInit {
  kind: ErrorKind
  code: string
  message: string
  httpStatus?: number
  requestId?: string
  /** HTTP 错误时保留后端 envelope.data，便于页面展示真实故障明细 */
  details?: unknown
  cause?: unknown
}

export class NormalizedError extends Error {
  readonly kind: ErrorKind
  readonly code: string
  readonly httpStatus?: number
  readonly requestId?: string
  readonly details?: unknown

  constructor(init: NormalizedErrorInit) {
    super(init.message, { cause: init.cause })
    this.name = 'NormalizedError'
    this.kind = init.kind
    this.code = init.code
    this.httpStatus = init.httpStatus
    this.requestId = init.requestId
    this.details = init.details
  }
}

export function isNormalizedError(value: unknown): value is NormalizedError {
  return value instanceof NormalizedError
}
