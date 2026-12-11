export type AuthStatus = 'loading' | 'authenticated' | 'anonymous' | 'error'

export interface AuthRedirectInput {
  status: AuthStatus
  mustChangePassword: boolean
  pathname: string
}

/**
 * 认证/强制改密统一跳转决策（纯函数，便于测试）。
 * 返回目标路径；null 表示无需跳转。
 */
export function resolveAuthRedirect(input: AuthRedirectInput): string | null {
  const { status, mustChangePassword, pathname } = input

  if (status !== 'authenticated') {
    return null
  }

  if (mustChangePassword) {
    return pathname === '/change-password' ? null : '/change-password'
  }

  if (pathname === '/change-password' || pathname === '/login') {
    return '/'
  }

  return null
}
