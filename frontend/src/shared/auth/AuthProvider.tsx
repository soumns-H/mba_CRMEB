import { useMemo, useSyncExternalStore, type ReactNode } from 'react'
import { AuthContext, type AuthContextValue } from './authContext'
import { reloadAuthWithResult } from './authReload'
import { authStore, bootstrapAuth } from './authStore'

// 模块加载即触发一次启动恢复；后续由事件驱动，不在 React effect 内 setState
bootstrapAuth()

export function AuthProvider({ children }: { children: ReactNode }) {
  const state = useSyncExternalStore(authStore.subscribe, authStore.getSnapshot)

  const value = useMemo<AuthContextValue>(
    () => ({
      ...state,
      login: (username, password) => authStore.login(username, password),
      logout: () => authStore.logout(),
      reload: () => reloadAuthWithResult(authStore),
      resetAuth: () => authStore.reset(),
      changePassword: (oldPassword, newPassword) =>
        authStore.changePassword(oldPassword, newPassword),
      hasPermission: (code: string) => state.permissions.includes(code),
    }),
    [state],
  )

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}
