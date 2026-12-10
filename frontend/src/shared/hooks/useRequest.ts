import { useCallback, useEffect, useRef, useState } from 'react'
import { ErrorCode, NormalizedError } from '../api/errors'

export interface UseRequestOptions {
  /** 挂载后是否自动发起一次（默认 true） */
  immediate?: boolean
}

export interface UseRequestResult<T> {
  data: T | null
  loading: boolean
  error: NormalizedError | null
  run: () => Promise<T | null>
  abort: () => void
}

/**
 * 请求状态容器。
 *
 * 并发策略：新的 run() 会先中止上一次，并用自增序号保证「只有最新一次请求可以写状态」。
 * 只靠 abort 不够——旧请求可能在中止信号生效前就已经拿到结果。
 */
export function useRequest<T>(
  service: (signal: AbortSignal) => Promise<T>,
  options: UseRequestOptions = {},
): UseRequestResult<T> {
  const { immediate = true } = options

  const [data, setData] = useState<T | null>(null)
  const [loading, setLoading] = useState(immediate)
  const [error, setError] = useState<NormalizedError | null>(null)

  // service 每次渲染都可能是新函数。用 effect 同步到 ref：
  // 在 render 期间写 ref 是违规的（并发渲染下会读到中间值），必须放到 effect 里。
  const serviceRef = useRef(service)

  const seqRef = useRef(0)
  const mountedRef = useRef(false)
  const controllerRef = useRef<AbortController | null>(null)

  useEffect(() => {
    serviceRef.current = service
  }, [service])

  const run = useCallback(async (): Promise<T | null> => {
    controllerRef.current?.abort()

    const controller = new AbortController()
    controllerRef.current = controller

    const seq = ++seqRef.current

    setLoading(true)
    setError(null)

    try {
      const result = await serviceRef.current(controller.signal)

      // 序号校验 + 中止校验 + 挂载校验，三者缺一不可
      if (!mountedRef.current || seq !== seqRef.current || controller.signal.aborted) {
        return null
      }

      setData(result)

      return result
    } catch (cause) {
      if (!mountedRef.current || seq !== seqRef.current) {
        return null
      }

      const normalized =
        cause instanceof NormalizedError
          ? cause
          : new NormalizedError({
              kind: 'unknown',
              code: ErrorCode.UNKNOWN,
              message: '未知错误',
              cause,
            })

      // 主动取消不进入 error：不弹提示、不上报
      if (normalized.kind === 'abort') {
        return null
      }

      setError(normalized)

      return null
    } finally {
      // finally 也要判序号：旧请求不能提前关掉新请求的 loading
      if (mountedRef.current && seq === seqRef.current) {
        setLoading(false)
      }
    }
  }, [])

  const abort = useCallback((): void => {
    controllerRef.current?.abort()
  }, [])

  useEffect(() => {
    mountedRef.current = true

    if (immediate) {
      // 首次拉取必须在挂载后触发。这里的 setState 是请求的 loading 状态，
      // 不属于「可由 props/state 派生」的那类状态，属于该规则的合理例外。
      // oxlint-disable-next-line react/set-state-in-effect
      void run()
    }

    return () => {
      mountedRef.current = false
      controllerRef.current?.abort()
    }
    // 只在挂载/卸载时执行一次；run 的身份是稳定的
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  return { data, loading, error, run, abort }
}
