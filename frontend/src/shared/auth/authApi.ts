import type { ApiClient } from '../api'
import { NormalizedError } from '../api'
import { emitAuthFailure } from './authEvents'
import { AuthRefreshError } from './refresh'
import type { RefreshCoordinator } from './refreshCoordinator'
import { tokenStore } from './tokenStore'

export interface AuthUser {
  id: string
  username: string
  nickname: string
  must_change_password: boolean
}

export interface MenuNode {
  id: string
  parent_id: string
  type: string
  name: string
  path: string
  component: string
  icon: string
  sort: number
  visible: boolean
  children: MenuNode[]
}

export interface MePayload {
  user: AuthUser
  permissions: string[]
  menus: MenuNode[]
}

export interface LoginResult {
  access_token: string
  expires_in: number
  user: AuthUser
}

export interface AuthApi {
  login(username: string, password: string): Promise<AuthUser>
  logout(): Promise<void>
  me(): Promise<MePayload>
  changePassword(oldPassword: string, newPassword: string): Promise<void>
}

function bearer(token: string): Record<string, string> {
  return { Authorization: `Bearer ${token}` }
}

function is401(error: unknown): boolean {
  return error instanceof NormalizedError && error.httpStatus === 401
}

export function createAuthApi(
  client: ApiClient,
  coordinator: RefreshCoordinator<string>,
): AuthApi {
  async function obtainToken(): Promise<string> {
    try {
      return await coordinator.run()
    } catch (error) {
      if (error instanceof AuthRefreshError && error.kind === 'unauthenticated') {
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

  async function authed<T>(call: (token: string) => Promise<T>): Promise<T> {
    let token = tokenStore.get()
    if (token === null) {
      try {
        token = await obtainToken()
      } catch (error) {
        if (is401(error)) {
          emitAuthFailure()
        }
        throw error
      }
    }

    try {
      return await call(token)
    } catch (error) {
      if (!is401(error)) {
        throw error
      }

      // 迟到的 401：若 Token 已被其他请求刷新，直接用当前 Token 重试，不再刷新
      const latest = tokenStore.get()
      let retryToken: string
      if (latest !== null && latest !== token) {
        retryToken = latest
      } else {
        try {
          retryToken = await obtainToken()
        } catch (refreshError) {
          if (is401(refreshError)) {
            emitAuthFailure()
          }
          throw refreshError
        }
      }

      try {
        return await call(retryToken)
      } catch (retryError) {
        // 刷新后仍 401 → 认证最终失效（只有这里触发全局登出）
        if (is401(retryError)) {
          emitAuthFailure()
        }
        throw retryError
      }
    }
  }

  return {
    async login(username: string, password: string): Promise<AuthUser> {
      const data = await client.post<LoginResult>('/auth/login', { body: { username, password } })
      tokenStore.set(data.access_token)
      return data.user
    },

    async me(): Promise<MePayload> {
      return authed((token) => client.get<MePayload>('/auth/me', { headers: bearer(token) }))
    },

    async changePassword(oldPassword: string, newPassword: string): Promise<void> {
      await authed((token) =>
        client.post<null>('/auth/change-password', {
          headers: bearer(token),
          body: { old_password: oldPassword, new_password: newPassword },
        }),
      )
    },

    async logout(): Promise<void> {
      try {
        await authed((token) => client.post<null>('/auth/logout', { headers: bearer(token) }))
      } finally {
        tokenStore.clear()
      }
    },
  }
}
