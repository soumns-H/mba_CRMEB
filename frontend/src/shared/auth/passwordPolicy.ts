/** T04 密码策略的前端预校验（服务端仍为最终校验方）。 */
export function validatePasswordChange(
  oldPassword: string,
  newPassword: string,
  confirmPassword: string,
): string | null {
  if (oldPassword === '') {
    return '请输入当前密码'
  }
  // 与后端 PHP strlen 一致：UTF-8 字节长度
  const bytes = new TextEncoder().encode(newPassword).length
  if (bytes < 6 || bytes > 12) {
    return '新密码长度需为 6–12 位'
  }
  if (newPassword === oldPassword) {
    return '新密码不能与当前密码相同'
  }
  if (newPassword !== confirmPassword) {
    return '两次输入的新密码不一致'
  }
  return null
}
