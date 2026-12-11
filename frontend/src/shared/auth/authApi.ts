import type { ApiClient } from '../api'
import { NormalizedError } from '../api'
import { tokenStore } from './tokenStore'
import type { RefreshCoordinator } from './refreshCoordinator'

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
}

function bearer(token: string): Record<string, string> {
  return { Authorization: `Bearer ${token}` }
}

export function createAuthApi(
  client: ApiClient,
  coordinator: RefreshCoordinator,
): AuthApi {
  async function authed<T>(call: (token: string) => Promise<T>): Promise<T> {
    let token = tokenStore.get()
    if (token === null) {
      token = await coordinator.run()
    }
    if (token === null) {
      throw new NormalizedError({
        kind: 'http',
        code: 'AUTH_TOKEN_INVALID',
        message: '未登录或登录已过期',
        httpStatus: 401,
      })
    }

    try {
      return await call(token)
    } catch (error) {
      if (error instanceof NormalizedError && error.httpStatus === 401) {
        const next = await coordinator.run()
        if (next === null) {
          throw error
        }
        return call(next)
      }
      throw error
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

    async logout(): Promise<void> {
      try {
        await authed((token) => client.post<null>('/auth/logout', { headers: bearer(token) }))
      } finally {
        tokenStore.clear()
      }
    },
  }
}
