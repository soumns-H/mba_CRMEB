/** 写操作成功后的认证状态刷新：失败不得反向判定原写操作失败。 */
export async function refreshAuthAfterWrite(reload: () => Promise<boolean>): Promise<boolean> {
  try {
    const ok = await reload()
    if (!ok) {
      console.warn('[auth] reload after write did not restore authenticated state')
    }
    return ok
  } catch (cause) {
    console.warn('[auth] reload after write failed', cause)
    return false
  }
}
