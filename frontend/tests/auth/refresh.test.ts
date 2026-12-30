// @vitest-environment jsdom
import { beforeEach, describe, expect, it } from 'vitest'
import type { ApiClient } from '../../src/shared/api'
import { NormalizedError } from '../../src/shared/api'
import { AuthRefreshError, refreshAccessToken } from '../../src/shared/auth/refresh'
import { tokenStore } from '../../src/shared/auth/tokenStore'

function fakeClient(post: (path: string, opts?: unknown) => Promise<unknown>): ApiClient {
  return { post } as unknown as ApiClient
}

describe('refreshAccessToken', () => {
  beforeEach(() => {
    tokenStore.clear()
    document.cookie = 'ms_csrf=csrf-value; path=/'
  })

  it('携带 X-CSRF-Token 并保存新 Token', async () => {
    const calls: Array<{ headers?: Record<string, string>; body?: unknown }> = []
    const client = fakeClient(async (_path, opts) => {
      calls.push(opts as { headers?: Record<string, string>; body?: unknown })
      return { access_token: 'new-token', expires_in: 900 }
    })

    const token = await refreshAccessToken(client)

    expect(token).toBe('new-token')
    expect(tokenStore.get()).toBe('new-token')
    expect(calls[0]?.headers?.['X-CSRF-Token']).toBe('csrf-value')
    expect(calls[0]?.body).toEqual({})
  })

  it('401 → unauthenticated', async () => {
    const client = fakeClient(async () => {
      throw new NormalizedError({ kind: 'http', code: 'AUTH_TOKEN_INVALID', message: 'x', httpStatus: 401 })
    })
    await expect(refreshAccessToken(client)).rejects.toMatchObject({ kind: 'unauthenticated' })
  })

  it('来源未获信任时明确提示后端配置，不误报 CSRF', async () => {
    const client = fakeClient(async () => {
      throw new NormalizedError({ kind: 'http', code: 'AUTH_ORIGIN_REJECTED', message: '来源不被允许', httpStatus: 403 })
    })
    await expect(refreshAccessToken(client)).rejects.toMatchObject({
      kind: 'forbidden', message: expect.stringContaining('AUTH_TRUSTED_ORIGINS'),
    })
  })

  it('403 → forbidden（CSRF 失败不得当作登录失效）', async () => {
    const client = fakeClient(async () => {
      throw new NormalizedError({ kind: 'http', code: 'AUTH_CSRF_INVALID', message: 'csrf', httpStatus: 403 })
    })
    const error = await refreshAccessToken(client).catch((e: unknown) => e)
    expect(error).toBeInstanceOf(AuthRefreshError)
    expect((error as AuthRefreshError).kind).toBe('forbidden')
  })

  it('503 与网络异常 → unavailable', async () => {
    const unavailable = fakeClient(async () => {
      throw new NormalizedError({ kind: 'http', code: 'COMMON_DEPENDENCY_UNAVAILABLE', message: 'x', httpStatus: 503 })
    })
    await expect(refreshAccessToken(unavailable)).rejects.toMatchObject({ kind: 'unavailable' })

    const network = fakeClient(async () => {
      throw new NormalizedError({ kind: 'network', code: 'NETWORK_ERROR', message: 'net' })
    })
    await expect(refreshAccessToken(network)).rejects.toMatchObject({ kind: 'unavailable' })
  })

  it.each([
    [502, '网关'],
    [503, '/api/health'],
    [404, '反向代理'],
    [200, '反向代理'],
  ])('网关或代理故障 %i 提示明确原因', async (httpStatus, hint) => {
    const client = fakeClient(async () => {
      throw new NormalizedError({ kind: httpStatus === 503 ? 'http' : 'parse', code: 'X', message: 'x', httpStatus })
    })
    await expect(refreshAccessToken(client)).rejects.toMatchObject({
      kind: 'unavailable', message: expect.stringContaining(hint),
    })
  })

  it('失败时不得清空已有 Token（保留现状而非登出）', async () => {
    tokenStore.set('existing')
    const client = fakeClient(async () => {
      throw new NormalizedError({ kind: 'http', code: 'X', message: 'x', httpStatus: 503 })
    })
    await refreshAccessToken(client).catch(() => undefined)
    expect(tokenStore.get()).toBe('existing')
  })
})
