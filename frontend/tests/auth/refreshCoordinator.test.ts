import { describe, expect, it } from 'vitest'
import { createRefreshCoordinator } from '../../src/shared/auth/refreshCoordinator'

describe('refreshCoordinator', () => {
  it('并发调用只执行一次刷新', async () => {
    let calls = 0
    const coordinator = createRefreshCoordinator(async () => {
      calls += 1
      await new Promise((resolve) => setTimeout(resolve, 20))
      return 'token-1'
    })

    const results = await Promise.all([
      coordinator.run(),
      coordinator.run(),
      coordinator.run(),
    ])

    expect(calls).toBe(1)
    expect(results).toEqual(['token-1', 'token-1', 'token-1'])
  })

  it('刷新失败后允许再次尝试', async () => {
    let calls = 0
    const coordinator = createRefreshCoordinator(async () => {
      calls += 1
      return calls === 1 ? null : 'token-2'
    })

    expect(await coordinator.run()).toBeNull()
    expect(await coordinator.run()).toBe('token-2')
    expect(calls).toBe(2)
  })
})
