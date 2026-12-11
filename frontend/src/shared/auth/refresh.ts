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

function classify(error: unknown): AuthRefreshError {
  if (error instanceof AuthRefreshError) {
    return error
  }

  if (error instanceof NormalizedError) {
    if (error.httpStatus === 401) {
      return new AuthRefreshError('unauthenticated', '登录已过期', error)
    }
    if (error.httpStatus === 403) {
      return new AuthRefreshError('forbidden', 'CSRF 校验失败，请刷新页面后重试', error)
    }
    return new AuthRefreshError('unavailable', '认证服务暂不可用，请稍后重试', error)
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
