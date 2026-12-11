import { beforeEach, describe, expect, it } from 'vitest'
import type { ApiClient } from '../../src/shared/api'
import { NormalizedError } from '../../src/shared/api'
import { createAuthApi } from '../../src/shared/auth/authApi'
import { createRefreshCoordinator } from '../../src/shared/auth/refreshCoordinator'
import { tokenStore } from '../../src/shared/auth/tokenStore'

function unauthorized(): NormalizedError {
  return new NormalizedError({
    kind: 'http',
    code: 'AUTH_TOKEN_INVALID',
    message: 'token invalid',
    httpStatus: 401,
  })
}

describe('authApi', () => {
  beforeEach(() => tokenStore.clear())

  it('login 保存 Access Token', async () => {
    const client = {
      post: async () => ({
        access_token: 'token-login',
        expires_in: 900,
        user: { id: '1', username: 'admin', nickname: '管理员', must_change_password: false },
      }),
    } as unknown as ApiClient

    const api = createAuthApi(client, createRefreshCoordinator(async () => null))
    const user = await api.login('admin', 'secret')

    expect(user.username).toBe('admin')
    expect(tokenStore.get()).toBe('token-login')
  })

  it('401 时刷新一次并重试原请求', async () => {
    tokenStore.set('old-token')
    const authHeaders: Array<string | undefined> = []
    let first = true

    const client = {
      get: async (_path: string, opts?: { headers?: Record<string, string> }) => {
        authHeaders.push(opts?.headers?.Authorization)
        if (first) {
          first = false
          throw unauthorized()
        }
        return { user: { id: '1', username: 'admin', nickname: 'A', must_change_password: false }, permissions: [], menus: [] }
      },
    } as unknown as ApiClient

    const api = createAuthApi(client, createRefreshCoordinator(async () => 'new-token'))
    const me = await api.me()

    expect(me.permissions).toEqual([])
    expect(authHeaders).toEqual(['Bearer old-token', 'Bearer new-token'])
  })

  it('刷新失败时抛出原始 401', async () => {
    tokenStore.set('old-token')
    const client = {
      get: async () => {
        throw unauthorized()
      },
    } as unknown as ApiClient

    const api = createAuthApi(client, createRefreshCoordinator(async () => null))

    await expect(api.me()).rejects.toMatchObject({ httpStatus: 401 })
  })

  it('无 token 且刷新失败时直接 401，不发起业务请求', async () => {
    let called = false
    const client = {
      get: async () => {
        called = true
        return {}
      },
    } as unknown as ApiClient

    const api = createAuthApi(client, createRefreshCoordinator(async () => null))

    await expect(api.me()).rejects.toMatchObject({ httpStatus: 401 })
    expect(called).toBe(false)
  })
})
