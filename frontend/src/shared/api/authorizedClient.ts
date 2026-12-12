import { api, NormalizedError, type ApiClient, type RequestOptions } from './index'
import { emitAuthFailure } from '../auth/authEvents'
import { AuthRefreshError } from '../auth/refresh'
import { refreshCoordinator } from '../auth/sessionRuntime'
import { tokenStore } from '../auth/tokenStore'
import type { RefreshCoordinator } from '../auth/refreshCoordinator'

function is401(error: unknown): boolean {
  return error instanceof NormalizedError && error.httpStatus === 401
}

/** 刷新失败：认证失效才清状态；服务故障只向上抛出，不误登出。 */
async function refreshOrFail(coordinator: RefreshCoordinator<string>): Promise<string> {
  try {
    return await coordinator.run()
  } catch (error) {
    if (error instanceof AuthRefreshError && error.kind === 'unauthenticated') {
      emitAuthFailure()
      throw new NormalizedError({
        kind: 'http',
        code: 'AUTH_TOKEN_INVALID',
        message: '未登录或登录已过期',
        httpStatus: 401,
      })
    }
    throw error
  }
}

type Method = 'request' | 'get' | 'post' | 'put' | 'del'

export interface AuthorizedClient {
  request<T>(path: string, options?: RequestOptions): Promise<T>
  get<T>(path: string, options?: RequestOptions): Promise<T>
  post<T>(path: string, options?: RequestOptions): Promise<T>
  put<T>(path: string, options?: RequestOptions): Promise<T>
  del<T>(path: string, options?: RequestOptions): Promise<T>
}

/**
 * 受保护业务请求封装：
 *  - 无 Token 先刷新（页面刷新恢复）
 *  - 首次 401：Token 已被其他请求刷新则直接重试；否则 single-flight 刷新后重试一次
 *  - 重试仍 401 → 认证最终失效
 *  - 刷新故障（403/503/网络）原样抛出，不触发登出
 */
export function createAuthorizedClient(
  client: ApiClient = api,
  coordinator: RefreshCoordinator<string> = refreshCoordinator,
): AuthorizedClient {
  async function invoke<T>(method: Method, path: string, options: RequestOptions): Promise<T> {
    let token = tokenStore.get()
    if (token === null) {
      token = await refreshOrFail(coordinator)
    }

    const call = (): Promise<T> => client[method]<T>(path, options) as Promise<T>

    try {
      return await call()
    } catch (error) {
      if (!is401(error)) {
        throw error
      }

      const latest = tokenStore.get()
      const retryToken = latest !== null && latest !== token ? latest : await refreshOrFail(coordinator)
      if (retryToken === null) {
        throw error
      }

      try {
        return await call()
      } catch (retryError) {
        if (is401(retryError)) {
          emitAuthFailure()
        }
        throw retryError
      }
    }
  }

  return {
    request: <T>(path: string, options: RequestOptions = {}) => invoke<T>('request', path, options),
    get: <T>(path: string, options: RequestOptions = {}) => invoke<T>('get', path, options),
    post: <T>(path: string, options: RequestOptions = {}) => invoke<T>('post', path, options),
    put: <T>(path: string, options: RequestOptions = {}) => invoke<T>('put', path, options),
    del: <T>(path: string, options: RequestOptions = {}) => invoke<T>('del', path, options),
  }
}

export const authorized = createAuthorizedClient()
