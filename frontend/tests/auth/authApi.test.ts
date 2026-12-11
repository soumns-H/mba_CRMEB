import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { ApiClient } from '../../src/shared/api'
import { NormalizedError } from '../../src/shared/api'
import { createAuthApi } from '../../src/shared/auth/authApi'
import { AuthRefreshError } from '../../src/shared/auth/refresh'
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

function unauthenticatedRefresh() {
  return createRefreshCoordinator<string>(async () => {
    throw new AuthRefreshError('unauthenticated', 'expired')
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

    const api = createAuthApi(client, unauthenticatedRefresh())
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

  it('迟到的 401：Token 已被其他请求刷新时直接重试，不再刷新', async () => {
    tokenStore.set('old-token')
    const refresh = vi.fn(async () => 'should-not-be-used')
    const headers: Array<string | undefined> = []
    let first = true

    const client = {
      get: async (_path: string, opts?: { headers?: Record<string, string> }) => {
        headers.push(opts?.headers?.Authorization)
        if (first) {
          first = false
          tokenStore.set('new-token') // 其他并发请求已完成刷新
          throw unauthorized()
        }
        return { user: { id: '1', username: 'u', nickname: 'n', must_change_password: false }, permissions: [], menus: [] }
      },
    } as unknown as ApiClient

    const api = createAuthApi(client, createRefreshCoordinator(refresh))
    await api.me()

    expect(refresh).not.toHaveBeenCalled()
    expect(headers).toEqual(['Bearer old-token', 'Bearer new-token'])
  })

  it('刷新失败（认证失效）时抛出原始 401', async () => {
    tokenStore.set('old-token')
    const client = {
      get: async () => {
        throw unauthorized()
      },
    } as unknown as ApiClient

    const api = createAuthApi(client, unauthenticatedRefresh())

    await expect(api.me()).rejects.toMatchObject({ httpStatus: 401 })
  })

  it('系统故障（403/503）不被伪装成登录失效', async () => {
    tokenStore.set('old-token')
    const client = {
      get: async () => {
        throw unauthorized()
      },
    } as unknown as ApiClient

    const refresh = createRefreshCoordinator<string>(async () => {
      throw new AuthRefreshError('forbidden', 'csrf failed')
    })
    const api = createAuthApi(client, refresh)

    await expect(api.me()).rejects.toMatchObject({ kind: 'forbidden' })
  })

  it('无 token 且刷新失败时直接 401，不发起业务请求', async () => {
    let called = false
    const client = {
      get: async () => {
        called = true
        return {}
      },
    } as unknown as ApiClient

    const api = createAuthApi(client, unauthenticatedRefresh())

    await expect(api.me()).rejects.toMatchObject({ httpStatus: 401 })
    expect(called).toBe(false)
  })
})
