import type { ApiClient } from '../api'
import { env } from '../config/env'
import { NormalizedError } from '../api'
import { csrfHeaders } from './csrf'
import { tokenStore } from './tokenStore'

export type RefreshFailureKind = 'unauthenticated' | 'forbidden' | 'unavailable'

export class AuthRefreshError extends Error {
  readonly kind: RefreshFailureKind
  readonly cause?: unknown

  constructor(kind: RefreshFailureKind, message: string, cause?: unknown) {
    super(message)
    this.name = 'AuthRefreshError'
    this.kind = kind
    this.cause = cause
  }
}

export function authErrorMessage(error: NormalizedError): string {
  if (error.code === 'AUTH_ORIGIN_REJECTED') {
    const origin = typeof window === 'undefined' ? '当前站点' : window.location.origin
    return '请管理员将 ' + origin + ' 加入后端 AUTH_TRUSTED_ORIGINS。'
  }
  if (error.kind === 'timeout') return '认证请求超时，请稍后重试。'
  if (error.kind === 'network') return '无法连接认证接口，请检查网络和站点服务。'
  if (error.httpStatus === 502 || error.httpStatus === 504) return '网关无法连接认证服务，请检查后端及代理配置。'
  if (error.kind === 'parse' || error.httpStatus === 404) return '认证接口返回异常，请检查 /api/ 反向代理。'
  if (error.httpStatus === 503) return '认证服务暂不可用，请管理员检查 /api/health。'
  if ((error.httpStatus ?? 0) >= 500) return '认证服务发生错误，请联系管理员检查后端日志。'
  return error.message
}

function classify(error: unknown): AuthRefreshError {
  if (error instanceof AuthRefreshError) {
    return error
  }

  if (error instanceof NormalizedError) {
    if (error.httpStatus === 401) {
      return new AuthRefreshError('unauthenticated', '登录已过期', error)
    }
    if (error.httpStatus === 403 && error.code === 'AUTH_ORIGIN_REJECTED') {
      return new AuthRefreshError('forbidden', authErrorMessage(error), error)
    }
    if (error.httpStatus === 403) {
      return new AuthRefreshError('forbidden', 'CSRF 校验失败，请刷新页面后重试', error)
    }
    return new AuthRefreshError('unavailable', authErrorMessage(error), error)
  }

  return new AuthRefreshError('unavailable', '网络异常，请检查连接', error)
}

/**
 * 使用 HttpOnly Refresh Cookie 换新 Access Token。
 * 携带可读 CSRF Cookie 对应的 X-CSRF-Token；失败按类型抛出，不做“一律登出”。
 */
export async function refreshAccessToken(client: ApiClient): Promise<string> {
  try {
    const data = await client.post<{ access_token: string; expires_in: number }>(
      '/auth/refresh',
      {
        body: {},
        headers: csrfHeaders(),
        timeout: env.timeoutMs,
      },
    )
    tokenStore.set(data.access_token)
    return data.access_token
  } catch (error) {
    throw classify(error)
  }
}
