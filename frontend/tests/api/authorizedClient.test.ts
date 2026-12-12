import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createAuthorizedClient } from '../../src/shared/api/authorizedClient'
import type { ApiClient } from '../../src/shared/api'
import { NormalizedError } from '../../src/shared/api'
import { onAuthFailure } from '../../src/shared/auth/authEvents'
import { AuthRefreshError } from '../../src/shared/auth/refresh'
import { createRefreshCoordinator } from '../../src/shared/auth/refreshCoordinator'
import { tokenStore } from '../../src/shared/auth/tokenStore'

function unauthorized(): NormalizedError {
  return new NormalizedError({ kind: 'http', code: 'AUTH_TOKEN_INVALID', message: '401', httpStatus: 401 })
}

function serverError(): NormalizedError {
  return new NormalizedError({ kind: 'http', code: 'COMMON_DEPENDENCY_UNAVAILABLE', message: '503', httpStatus: 503 })
}

function clientWith(handler: () => Promise<unknown>): ApiClient {
  const fn = () => handler()
  return { request: fn, get: fn, post: fn, put: fn, del: fn } as unknown as ApiClient
}

describe('authorizedClient', () => {
  beforeEach(() => tokenStore.clear())

  it('首次 401 → 单次刷新 → 重试成功', async () => {
    tokenStore.set('old')
    let calls = 0
    const client = clientWith(async () => {
      calls += 1
      if (calls === 1) throw unauthorized()
      return { ok: true }
    })
    const refresh = vi.fn(async () => 'new')
    const authorized = createAuthorizedClient(client, createRefreshCoordinator(refresh))

    const data = await authorized.get('/system/roles')

    expect(data).toEqual({ ok: true })
    expect(refresh).toHaveBeenCalledTimes(1)
    expect(calls).toBe(2)
  })

  it('迟到 401：Token 已被其他请求刷新，直接重试不刷新', async () => {
    tokenStore.set('old')
    let calls = 0
    const client = clientWith(async () => {
      calls += 1
      if (calls === 1) {
        tokenStore.set('new')
        throw unauthorized()
      }
      return { ok: true }
    })
    const refresh = vi.fn(async () => 'x')
    const authorized = createAuthorizedClient(client, createRefreshCoordinator(refresh))

    await authorized.get('/system/roles')
    expect(refresh).not.toHaveBeenCalled()
  })

  it('刷新后仍 401 → 触发认证失效', async () => {
    tokenStore.set('old')
    const listener = vi.fn()
    const off = onAuthFailure(listener)
    const client = clientWith(async () => { throw unauthorized() })
    const authorized = createAuthorizedClient(client, createRefreshCoordinator(async () => 'new'))

    await expect(authorized.get('/system/roles')).rejects.toMatchObject({ httpStatus: 401 })
    expect(listener).toHaveBeenCalledTimes(1)
    off()
  })

  it('Refresh 503 不误判为认证失效', async () => {
    tokenStore.set('old')
    const listener = vi.fn()
    const off = onAuthFailure(listener)
    const client = clientWith(async () => { throw unauthorized() })
    const refresh = createRefreshCoordinator<string>(async () => {
      throw new AuthRefreshError('unavailable', '503', serverError())
    })
    const authorized = createAuthorizedClient(client, refresh)

    await expect(authorized.get('/system/roles')).rejects.toMatchObject({ kind: 'unavailable' })
    expect(listener).not.toHaveBeenCalled()
    off()
  })

  it('多个业务请求并发 401 只刷新一次，全部用新 Token 重试成功', async () => {
    tokenStore.set('old')
    let firstWave = true
    const client = clientWith(async () => {
      if (firstWave) {
        throw unauthorized()
      }
      return { ok: true }
    })
    let refreshCalls = 0
    const refresh = vi.fn(async () => {
      refreshCalls += 1
      await new Promise((resolve) => setTimeout(resolve, 20))
      firstWave = false
      tokenStore.set('new')
      return 'new'
    })
    const authorized = createAuthorizedClient(client, createRefreshCoordinator(refresh))

    const results = await Promise.all([
      authorized.get('/system/roles'),
      authorized.get('/system/roles'),
      authorized.get('/system/roles'),
    ])

    expect(results).toHaveLength(3)
    expect(refreshCalls).toBe(1)
  })

  it('无 Token 时先刷新再请求', async () => {
    const client = clientWith(async () => ({ ok: true }))
    const authorized = createAuthorizedClient(client, createRefreshCoordinator(async () => {
      tokenStore.set('fresh') // 真实 refreshAccessToken 会写入 store
      return 'fresh'
    }))

    await authorized.get('/system/roles')
    expect(tokenStore.get()).toBe('fresh')
  })
})
