import { describe, expect, it, vi } from 'vitest'
import { refreshAuthAfterWrite } from '../../src/shared/auth/refreshAfterWrite'

describe('refreshAuthAfterWrite', () => {
  it('reload 返回 true：返回 true，调用一次', async () => {
    const reload = vi.fn().mockResolvedValue(true)
    await expect(refreshAuthAfterWrite(reload)).resolves.toBe(true)
    expect(reload).toHaveBeenCalledTimes(1)
  })

  it('reload 正常结束但返回 false：返回 false、告警、调用一次', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const reload = vi.fn().mockResolvedValue(false)
    await expect(refreshAuthAfterWrite(reload)).resolves.toBe(false)
    expect(reload).toHaveBeenCalledTimes(1)
    expect(warn).toHaveBeenCalledTimes(1)
    warn.mockRestore()
  })

  it('reload Promise reject：返回 false、告警、调用一次', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const reload = vi.fn().mockRejectedValue(new Error('503'))
    await expect(refreshAuthAfterWrite(reload)).resolves.toBe(false)
    expect(reload).toHaveBeenCalledTimes(1)
    expect(warn).toHaveBeenCalledTimes(1)
    warn.mockRestore()
  })
})
