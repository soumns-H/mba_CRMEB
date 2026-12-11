import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { ApiClient } from '../../src/shared/api'
import { NormalizedError } from '../../src/shared/api'
import { createAuthApi } from '../../src/shared/auth/authApi'
import { onAuthFailure } from '../../src/shared/auth/authEvents'
import { AuthRefreshError } from '../../src/shared/auth/refresh'
import { createRefreshCoordinator } from '../../src/shared/auth/refreshCoordinator'
import { tokenStore } from '../../src/shared/auth/tokenStore'

function unauthorized(): NormalizedError {
  return new NormalizedError({ kind: 'http', code: 'AUTH_TOKEN_INVALID', message: 'x', httpStatus: 401 })
}

describe('认证最终失效事件', () => {
  let off: () => void = () => undefined
  const listener = vi.fn()

  beforeEach(() => {
    tokenStore.clear()
    off = onAuthFailure(listener)
  })

  afterEach(() => {
    off()
    listener.mockClear()
  })

  it('刷新失败（401）→ 触发一次认证失效', async () => {
    tokenStore.set('t1')
    const client = { get: async () => { throw unauthorized() } } as unknown as ApiClient
    const api = createAuthApi(
      client,
      createRefreshCoordinator<string>(async () => {
        throw new AuthRefreshError('unauthenticated', 'expired')
      }),
    )

    await expect(api.me()).rejects.toMatchObject({ httpStatus: 401 })
    expect(listener).toHaveBeenCalledTimes(1)
  })

  it('刷新成功但重试仍 401 → 触发认证失效', async () => {
    tokenStore.set('t1')
    const client = { get: async () => { throw unauthorized() } } as unknown as ApiClient
    const api = createAuthApi(client, createRefreshCoordinator(async () => 't2'))

    await expect(api.me()).rejects.toMatchObject({ httpStatus: 401 })
    expect(listener).toHaveBeenCalledTimes(1)
  })

  it('Refresh 403/网络故障不触发认证失效', async () => {
    tokenStore.set('t1')
    const client = { get: async () => { throw unauthorized() } } as unknown as ApiClient

    const forbidden = createAuthApi(
      client,
      createRefreshCoordinator<string>(async () => {
        throw new AuthRefreshError('forbidden', 'csrf')
      }),
    )
    await expect(forbidden.me()).rejects.toMatchObject({ kind: 'forbidden' })
    expect(listener).not.toHaveBeenCalled()

    const unavailable = createAuthApi(
      client,
      createRefreshCoordinator<string>(async () => {
        throw new AuthRefreshError('unavailable', '503')
      }),
    )
    await expect(unavailable.me()).rejects.toMatchObject({ kind: 'unavailable' })
    expect(listener).not.toHaveBeenCalled()
  })

  it('登录密码错误 401 不触发认证失效', async () => {
    const client = { post: async () => { throw unauthorized() } } as unknown as ApiClient
    const api = createAuthApi(client, createRefreshCoordinator(async () => 'x'))

    await expect(api.login('admin', 'wrong')).rejects.toMatchObject({ httpStatus: 401 })
    expect(listener).not.toHaveBeenCalled()
  })
})
