// @vitest-environment jsdom
import { StrictMode, act } from 'react'
import { createRoot } from 'react-dom/client'
import { describe, expect, it } from 'vitest'
import { NormalizedError } from '../../src/shared/api/errors'
import { useRequest } from '../../src/shared/hooks/useRequest'
import type { UseRequestResult } from '../../src/shared/hooks/useRequest'

// React 19 的 act 需要这个全局标记，否则每次更新都会告警
;(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true

interface Deferred<T> {
  promise: Promise<T>
  resolve: (value: T) => void
  reject: (reason: unknown) => void
}

function defer<T>(): Deferred<T> {
  let resolve!: (value: T) => void
  let reject!: (reason: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })

  return { promise, resolve, reject }
}

/**
 * 假的 service：每次调用产生一个可手动 resolve 的 Promise，
 * 被 abort 时按真实 client 的语义 reject 一个 kind=abort 的 NormalizedError。
 */
function createService<T>() {
  const calls: Array<{ signal: AbortSignal; deferred: Deferred<T> }> = []

  const service = (signal: AbortSignal): Promise<T> => {
    const deferred = defer<T>()
    calls.push({ signal, deferred })

    signal.addEventListener('abort', () => {
      deferred.reject(
        new NormalizedError({ kind: 'abort', code: 'ABORTED', message: '请求已取消' }),
      )
    })

    return deferred.promise
  }

  return { service, calls }
}

function renderUseRequest<T>(
  service: (signal: AbortSignal) => Promise<T>,
  options: { immediate?: boolean; strict?: boolean } = {},
) {
  const container = document.createElement('div')
  const root = createRoot(container)
  const ref: { current: UseRequestResult<T> | null } = { current: null }

  function Probe() {
    ref.current = useRequest(service, { immediate: options.immediate ?? false })

    return null
  }

  act(() => {
    root.render(
      options.strict ? (
        <StrictMode>
          <Probe />
        </StrictMode>
      ) : (
        <Probe />
      ),
    )
  })

  return {
    get result(): UseRequestResult<T> {
      if (ref.current === null) {
        throw new Error('hook 未挂载')
      }

      return ref.current
    },
    unmount: () => {
      act(() => root.unmount())
    },
  }
}

async function flush(): Promise<void> {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0))
  })
}

// ---------------------------------------------------------------------------
// F8 useRequest
// ---------------------------------------------------------------------------
describe('F8 useRequest', () => {
  it('只有最后一次请求能写状态：旧请求迟到不覆盖新结果', async () => {
    const { service, calls } = createService<string>()
    const hook = renderUseRequest(service)

    let first: Promise<string | null> | null = null
    let second: Promise<string | null> | null = null

    await act(async () => {
      first = hook.result.run()
      second = hook.result.run()
    })

    expect(calls).toHaveLength(2)

    // 先让第二次（最新）返回
    calls[1].deferred.resolve('new')
    await flush()

    expect(hook.result.data).toBe('new')
    expect(hook.result.loading).toBe(false)

    // 再让第一次迟到返回 —— 不得覆盖
    calls[0].deferred.resolve('stale')
    await flush()

    expect(hook.result.data).toBe('new')
    expect(await first).toBeNull()
    expect(await second).toBe('new')
  })

  it('旧请求的 finally 不会关闭新请求的 loading', async () => {
    const { service, calls } = createService<string>()
    const hook = renderUseRequest(service)

    await act(async () => {
      void hook.result.run()
      void hook.result.run()
    })

    expect(hook.result.loading).toBe(true)

    // 关键顺序：让「旧请求」先完成，此时新请求仍在途。
    // 如果 finally 不校验序号，loading 会被提前关掉。
    calls[0].deferred.resolve('old')
    await flush()

    expect(hook.result.loading).toBe(true)
    expect(hook.result.data).toBeNull()

    // 新请求完成后才允许关闭
    calls[1].deferred.resolve('new')
    await flush()

    expect(hook.result.loading).toBe(false)
    expect(hook.result.data).toBe('new')
  })

  it('abort 后不产生 error，loading 归 false', async () => {
    const { service } = createService<string>()
    const hook = renderUseRequest(service)

    await act(async () => {
      void hook.result.run()
    })

    expect(hook.result.loading).toBe(true)

    await act(async () => {
      hook.result.abort()
    })

    await flush()

    expect(hook.result.error).toBeNull()
    expect(hook.result.loading).toBe(false)
  })

  it('卸载后不再更新状态（不出现 setState on unmounted 告警）', async () => {
    const { service, calls } = createService<string>()
    const hook = renderUseRequest(service)

    let pending: Promise<string | null> | null = null

    await act(async () => {
      pending = hook.result.run()
    })

    hook.unmount()

    calls[0].deferred.resolve('late')
    await flush()

    // 组件已卸载，run 返回 null 且不写状态
    expect(await pending).toBeNull()
  })

  it('StrictMode 双执行下最终状态正确（加载完成、无错误）', async () => {
    const { service, calls } = createService<string>()
    const hook = renderUseRequest(service, { immediate: true, strict: true })

    // StrictMode 会重复执行 effect，service 至少被调用一次
    expect(calls.length).toBeGreaterThanOrEqual(1)

    calls[calls.length - 1].deferred.resolve('strict-ok')
    await flush()

    expect(hook.result.data).toBe('strict-ok')
    expect(hook.result.error).toBeNull()
    expect(hook.result.loading).toBe(false)
  })
})
