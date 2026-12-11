/**
 * Refresh 协调器：并发 401 只触发一次刷新（single-flight）。
 * 刷新函数返回新 Access Token；失败返回 null。
 */
export interface RefreshCoordinator {
  run(): Promise<string | null>
}

export function createRefreshCoordinator(refresh: () => Promise<string | null>): RefreshCoordinator {
  let inflight: Promise<string | null> | null = null

  return {
    run(): Promise<string | null> {
      if (inflight === null) {
        inflight = refresh().finally(() => {
          inflight = null
        })
      }
      return inflight
    },
  }
}
