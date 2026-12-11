import { beforeEach, describe, expect, it } from 'vitest'
import type { ApiClient } from '../../src/shared/api'
import { createAuthApi } from '../../src/shared/auth/authApi'
import { createRefreshCoordinator } from '../../src/shared/auth/refreshCoordinator'
import { tokenStore } from '../../src/shared/auth/tokenStore'

describe('authApi.changePassword', () => {
  beforeEach(() => {
    tokenStore.clear()
    tokenStore.set('access-token')
  })

  it('使用后端契约字段 old_password / new_password 并带 Bearer', async () => {
    const calls: Array<{ path: string; opts?: { headers?: Record<string, string>; body?: unknown } }> = []
    const client = {
      post: async (path: string, opts?: { headers?: Record<string, string>; body?: unknown }) => {
        calls.push({ path, opts })
        return null
      },
    } as unknown as ApiClient

    const api = createAuthApi(client, createRefreshCoordinator(async () => 'x'))
    await api.changePassword('old-secret-123', 'New-Secret-2026!')

    expect(calls).toHaveLength(1)
    expect(calls[0]?.path).toBe('/auth/change-password')
    expect(calls[0]?.opts?.headers?.Authorization).toBe('Bearer access-token')
    expect(calls[0]?.opts?.body).toEqual({
      old_password: 'old-secret-123',
      new_password: 'New-Secret-2026!',
    })
  })
})
