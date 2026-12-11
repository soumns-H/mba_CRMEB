import { env } from '../config/env'
import { createGlobalErrorHook } from '../errors/apiErrorHandler'
import { createClient } from './client'

/** 全局单例：所有业务请求都应走它，不允许各自写 fetch */
export const api = createClient({
  baseUrl: env.apiBaseUrl,
  timeout: env.timeoutMs,
  hooks: {
    error: [createGlobalErrorHook()],
  },
})

export type {
  ApiClient,
  ClientHooks,
  ClientOptions,
  ErrorHook,
  HttpMethod,
  QueryParams,
  QueryValue,
  RequestContext,
  RequestHook,
  RequestOptions,
  ResponseHook,
} from './client'

export type { ApiEnvelope, HealthCheckItem, HealthPayload, PingPayload } from './contracts'

export { ErrorCode, NormalizedError, isNormalizedError } from './errors'
export type { ErrorKind } from './errors'

export default api
export type { RequestOptions as ApiRequestOptions } from './client'
