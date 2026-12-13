import { describe, expect, it, vi } from 'vitest'
import { reloadAuthWithResult } from '../../src/shared/auth/authReload'
import type { AuthState } from '../../src/shared/auth/authContext'

function state(status: AuthState['status']): AuthState {
  return {
    status,
    user: status === 'authenticated' ? { id: '1', username: 'u', nickname: 'n', must_change_password: false } : null,
    permissions: [],
    menus: [],
    error: status === 'error' ? '认证服务暂时不可用' : null,
  }
}

describe('reloadAuthWithResult', () => {
  it('Store 最终 authenticated → true', async () => {
    const store = { reload: vi.fn().mockResolvedValue(undefined), getSnapshot: () => state('authenticated') }
    await expect(reloadAuthWithResult(store)).resolves.toBe(true)
    expect(store.reload).toHaveBeenCalledTimes(1)
  })

  it('Promise 正常结束但 Store 为 error → false', async () => {
    const store = { reload: vi.fn().mockResolvedValue(undefined), getSnapshot: () => state('error') }
    await expect(reloadAuthWithResult(store)).resolves.toBe(false)
    expect(store.reload).toHaveBeenCalledTimes(1)
  })

  it('Promise 正常结束但 Store 为 anonymous → false', async () => {
    const store = { reload: vi.fn().mockResolvedValue(undefined), getSnapshot: () => state('anonymous') }
    await expect(reloadAuthWithResult(store)).resolves.toBe(false)
    expect(store.reload).toHaveBeenCalledTimes(1)
  })
})
