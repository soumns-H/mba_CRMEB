import { describe, expect, it, vi } from 'vitest'
import { tokenStore } from '../../src/shared/auth/tokenStore'

describe('tokenStore', () => {
  it('set/get/clear 并通知订阅者', () => {
    const seen: Array<string | null> = []
    const unsubscribe = tokenStore.subscribe((token) => seen.push(token))

    tokenStore.set('abc')
    expect(tokenStore.get()).toBe('abc')

    tokenStore.clear()
    expect(tokenStore.get()).toBeNull()

    unsubscribe()
    tokenStore.set('after')
    expect(seen).toEqual(['abc', null])
  })

  it('订阅者抛错不影响其他订阅者', () => {
    const spy = vi.fn()
    const off1 = tokenStore.subscribe(() => {
      throw new Error('boom')
    })
    const off2 = tokenStore.subscribe(spy)

    expect(() => tokenStore.set('x')).not.toThrow()
    expect(spy).toHaveBeenCalledWith('x')

    off1()
    off2()
    tokenStore.clear()
  })
})
