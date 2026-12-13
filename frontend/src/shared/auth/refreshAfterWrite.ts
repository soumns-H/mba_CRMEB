/** 写操作成功后的认证状态刷新：失败不得反向判定原写操作失败。 */
export async function refreshAuthAfterWrite(reload: () => Promise<void>): Promise<boolean> {
  try {
    await reload()
    return true
  } catch (cause) {
    console.warn('[auth] reload after write failed', cause)
    return false
  }
}
