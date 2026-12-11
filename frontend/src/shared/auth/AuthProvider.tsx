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
import { createRefreshCoordinator } from './refreshCoordinator'
import { tokenStore } from './tokenStore'

type AuthStatus = 'loading' | 'authenticated' | 'anonymous'

interface AuthState {
  status: AuthStatus
  user: AuthUser | null
  permissions: string[]
  menus: MenuNode[]
}

interface AuthContextValue extends AuthState {
  login(username: string, password: string): Promise<void>
  logout(): Promise<void>
  reload(): Promise<void>
  hasPermission(code: string): boolean
}

const AuthContext = createContext<AuthContextValue | null>(null)

const coordinator = createRefreshCoordinator(async () => {
  try {
    const data = await api.post<{ access_token: string }>('/auth/refresh', { body: {} })
    tokenStore.set(data.access_token)
    return data.access_token
  } catch {
    tokenStore.clear()
    return null
  }
})

const authApi = createAuthApi(api, coordinator)

export function AuthProvider({ children }: { children: ReactNode }) {
  const [state, setState] = useState<AuthState>({
    status: 'loading',
    user: null,
    permissions: [],
    menus: [],
  })

  const reload = useCallback(async () => {
    try {
      const me = await authApi.me()
      setState({
        status: 'authenticated',
        user: me.user,
        permissions: me.permissions,
        menus: me.menus,
      })
    } catch {
      tokenStore.clear()
      setState({ status: 'anonymous', user: null, permissions: [], menus: [] })
    }
  }, [])

  useEffect(() => {
    void reload()
  }, [reload])

  const login = useCallback(async (username: string, password: string) => {
    await authApi.login(username, password)
    await reload()
  }, [reload])

  const logout = useCallback(async () => {
    try {
      await authApi.logout()
    } finally {
      setState({ status: 'anonymous', user: null, permissions: [], menus: [] })
    }
  }, [])

  const value = useMemo<AuthContextValue>(
    () => ({
      ...state,
      login,
      logout,
      reload,
      hasPermission: (code: string) => state.permissions.includes(code),
    }),
    [state, login, logout, reload],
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
