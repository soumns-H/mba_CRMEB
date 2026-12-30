export type AuthStatus = 'loading' | 'authenticated' | 'anonymous' | 'error'

export interface AuthRedirectInput {
  status: AuthStatus
  pathname: string
}

/**
 * 认证统一跳转决策（纯函数，便于测试）。
 * 返回目标路径；null 表示无需跳转。
 */
export function resolveAuthRedirect(input: AuthRedirectInput): string | null {
  const { status, pathname } = input

  if (status !== 'authenticated') {
    return null
  }

  if (pathname === '/login') {
    return '/'
  }

  return null
}
