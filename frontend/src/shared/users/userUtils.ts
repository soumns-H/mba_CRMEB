import type { UserRoleOption } from '../api/users'

export function isSystemAdmin(username: string): boolean {
  return username.toLowerCase() === 'admin'
}

export interface CreateUserInput {
  username: string
  nickname: string
  password: string
  confirmPassword: string
}

const USERNAME_PATTERN = /^[a-z0-9._-]{3,64}$/

/** 与后端 PHP strlen 对齐：UTF-8 字节长度。 */
export function utf8Length(value: string): number {
  return new TextEncoder().encode(value).length
}

/** 创建用户前端预校验；服务端仍是最终校验方。 */
export function validateCreateUser(input: CreateUserInput): string | null {
  const username = input.username.trim().toLowerCase()
  if (!USERNAME_PATTERN.test(username)) {
    return '用户名必须为 3–64 位小写字母、数字或 . _ -'
  }
  if (input.nickname.trim().length > 64) {
    return '昵称不得超过 64 字符'
  }
  const bytes = utf8Length(input.password)
  if (bytes < 6 || bytes > 12) {
    return '密码长度需为 6–12 位'
  }
  if (input.password !== input.confirmPassword) {
    return '两次输入的密码不一致'
  }
  return null
}

/** 重置密码前端预校验。 */
export function validateResetPassword(password: string, confirm: string): string | null {
  const bytes = utf8Length(password)
  if (bytes < 6 || bytes > 12) {
    return '密码长度需为 6–12 位'
  }
  if (password !== confirm) {
    return '两次输入的密码不一致'
  }
  return null
}

/**
 * 角色选项是否可切换：
 * 已绑定的停用角色允许取消；未绑定的停用角色禁止新选。
 */
export function canToggleRole(option: UserRoleOption, selected: string[]): boolean {
  return option.status === 1 || selected.includes(option.id)
}

export function toggleRole(selected: string[], id: string): string[] {
  return selected.includes(id) ? selected.filter((item) => item !== id) : [...selected, id]
}
