import { describe, expect, it, vi } from 'vitest'
import { refreshAuthAfterWrite } from '../../src/shared/auth/refreshAfterWrite'

describe('refreshAuthAfterWrite', () => {
  it('成功写操作后调用 reload 恰好一次', async () => {
    const reload = vi.fn().mockResolvedValue(undefined)
    await expect(refreshAuthAfterWrite(reload)).resolves.toBe(true)
    expect(reload).toHaveBeenCalledTimes(1)
  })

  it('reload 失败不抛错，也不反向判定写操作失败', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const reload = vi.fn().mockRejectedValue(new Error('503'))
    await expect(refreshAuthAfterWrite(reload)).resolves.toBe(false)
    expect(reload).toHaveBeenCalledTimes(1)
    expect(warn).toHaveBeenCalled()
    warn.mockRestore()
  })
})
