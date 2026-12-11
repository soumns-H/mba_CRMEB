/**
 * Refresh 协调器：并发 401 只触发一次刷新（single-flight）。
 * 泛型结果允许调用方返回 token 或抛出具名错误（认证失效 / 系统故障）。
 */
export interface RefreshCoordinator<T = string> {
  run(): Promise<T>
}

export function createRefreshCoordinator<T>(refresh: () => Promise<T>): RefreshCoordinator<T> {
  let inflight: Promise<T> | null = null

  return {
    run(): Promise<T> {
      if (inflight === null) {
        inflight = refresh().finally(() => {
          inflight = null
        })
      }
      return inflight
    },
  }
}
