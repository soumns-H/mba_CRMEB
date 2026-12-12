import { env } from '../config/env'
import { tokenStore } from '../auth/tokenStore'
import { createGlobalErrorHook } from '../errors/apiErrorHandler'
import { createClient } from './client'

/** 全局单例：所有业务请求都应走它，不允许各自写 fetch */
export const api = createClient({
  baseUrl: env.apiBaseUrl,
  timeout: env.timeoutMs,
  hooks: {
    request: [
      // 业务请求统一注入内存 Access Token；已显式设置的 Authorization 不覆盖
      (ctx) => {
        if (!ctx.headers.Authorization) {
          const token = tokenStore.get()
          if (token !== null) {
            ctx.headers.Authorization = `Bearer ${token}`
          }
        }
      },
    ],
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
