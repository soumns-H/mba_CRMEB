import { createContext, useContext } from 'react'
import type { AuthUser, MenuNode } from './authApi'

export type AuthStatus = 'loading' | 'authenticated' | 'anonymous' | 'error'

export interface AuthState {
  status: AuthStatus
  user: AuthUser | null
  permissions: string[]
  menus: MenuNode[]
  error: string | null
}

export interface AuthContextValue extends AuthState {
  login(username: string, password: string): Promise<void>
  logout(): Promise<void>
  reload(): Promise<boolean>
  resetAuth(): void
  changePassword(oldPassword: string, newPassword: string): Promise<void>
  hasPermission(code: string): boolean
}

export const AuthContext = createContext<AuthContextValue | null>(null)

export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext)
  if (ctx === null) {
    throw new Error('useAuth 必须在 AuthProvider 内使用')
  }
  return ctx
}
