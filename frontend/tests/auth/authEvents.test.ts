import { describe, expect, it, vi } from 'vitest'
import { emitAuthFailure, emitPasswordChangeRequired, onAuthFailure, onPasswordChangeRequired } from '../../src/shared/auth/authEvents'

describe('authEvents', () => {
  it('认证失效事件可订阅/取消', () => {
    const listener = vi.fn()
    const off = onAuthFailure(listener)

    emitAuthFailure()
    expect(listener).toHaveBeenCalledTimes(1)

    off()
    emitAuthFailure()
    expect(listener).toHaveBeenCalledTimes(1)
  })

  it('强制改密事件独立', () => {
    const failure = vi.fn()
    const password = vi.fn()
    const off1 = onAuthFailure(failure)
    const off2 = onPasswordChangeRequired(password)

    emitPasswordChangeRequired()
    expect(password).toHaveBeenCalledTimes(1)
    expect(failure).not.toHaveBeenCalled()

    off1()
    off2()
  })

  it('监听者抛错不影响其他监听者', () => {
    const ok = vi.fn()
    const off1 = onAuthFailure(() => {
      throw new Error('boom')
    })
    const off2 = onAuthFailure(ok)

    expect(() => emitAuthFailure()).not.toThrow()
    expect(ok).toHaveBeenCalled()

    off1()
    off2()
  })
})
