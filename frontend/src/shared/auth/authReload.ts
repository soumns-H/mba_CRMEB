import type { AuthState } from './authContext'

/** 包装 Store.reload：Promise 正常结束也可能进入 error/anonymous，必须读真实快照。 */
export async function reloadAuthWithResult(store: {
  reload(): Promise<void>
  getSnapshot(): AuthState
}): Promise<boolean> {
  await store.reload()
  return store.getSnapshot().status === 'authenticated'
}
