import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react'
import { api } from '../api'
import { createAuthApi, type AuthUser, type MenuNode } from './authApi'
import { onAuthFailure, onPasswordChangeRequired } from './authEvents'
import { AuthRefreshError, refreshAccessToken } from './refresh'
import { createRefreshCoordinator } from './refreshCoordinator'
import { tokenStore } from './tokenStore'

type AuthStatus = 'loading' | 'authenticated' | 'anonymous' | 'error'

interface AuthState {
  status: AuthStatus
  user: AuthUser | null
  permissions: string[]
  menus: MenuNode[]
  error: string | null
}

interface AuthContextValue extends AuthState {
  login(username: string, password: string): Promise<void>
  logout(): Promise<void>
  reload(): Promise<void>
  resetAuth(): void
  changePassword(oldPassword: string, newPassword: string): Promise<void>
  hasPermission(code: string): boolean
}

export const AuthContext = createContext<AuthContextValue | null>(null)

const coordinator = createRefreshCoordinator<string>(() => refreshAccessToken(api))
const authApi = createAuthApi(api, coordinator)

export function AuthProvider({ children }: { children: ReactNode }) {
  const [state, setState] = useState<AuthState>({
    status: 'loading',
    user: null,
    permissions: [],
    menus: [],
    error: null,
  })

  const reload = useCallback(async () => {
    try {
      const me = await authApi.me()
      setState({
        status: 'authenticated',
        user: me.user,
        permissions: me.permissions,
        menus: me.menus,
        error: null,
      })
    } catch (cause) {
      // 只有明确的“认证失效”才清 Token；CSRF/熔断/网络问题保留现状并提示
      if (cause instanceof AuthRefreshError && cause.kind !== 'unauthenticated') {
        setState({
          status: 'error',
          user: null,
          permissions: [],
          menus: [],
          error: cause.message,
        })
        return
      }
      tokenStore.clear()
      setState({
        status: 'anonymous',
        user: null,
        permissions: [],
        menus: [],
        error: null,
      })
    }
  }, [])

  useEffect(() => {
    void reload()
  }, [reload])

  const login = useCallback(
    async (username: string, password: string) => {
      await authApi.login(username, password)
      await reload()
    },
    [reload],
  )

  const logout = useCallback(async () => {
    try {
      await authApi.logout()
    } finally {
      setState({
        status: 'anonymous',
        user: null,
        permissions: [],
        menus: [],
        error: null,
      })
    }
  }, [])

  const resetAuth = useCallback(() => {
    tokenStore.clear()
    setState({
      status: 'anonymous',
      user: null,
      permissions: [],
      menus: [],
      error: null,
    })
  }, [])

  const changePassword = useCallback(
    async (oldPassword: string, newPassword: string) => {
      await authApi.changePassword(oldPassword, newPassword)
      // 后端已清除 Refresh/CSRF Cookie；前端同步清空，避免用旧 Token 自动续期
      resetAuth()
    },
    [resetAuth],
  )

  // 认证最终失效（刷新失败 / 重试仍 401）→ 统一清空状态，由 RequireAuth 跳登录
  useEffect(() => onAuthFailure(() => resetAuth()), [resetAuth])

  // 后端要求强制改密（如权限门禁返回 AUTH_PASSWORD_CHANGE_REQUIRED）→ 重新拉取 /auth/me
  useEffect(
    () =>
      onPasswordChangeRequired(() => {
        void reload()
      }),
    [reload],
  )

  const value = useMemo<AuthContextValue>(
    () => ({
      ...state,
      login,
      logout,
      reload,
      resetAuth,
      changePassword,
      hasPermission: (code: string) => state.permissions.includes(code),
    }),
    [state, login, logout, reload, resetAuth, changePassword],
  )

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}

export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext)
  if (ctx === null) {
    throw new Error('useAuth 必须在 AuthProvider 内使用')
  }
  return ctx
}
