import { api } from '../api'
import { createAuthApi } from './authApi'
import { onAuthFailure, onPasswordChangeRequired } from './authEvents'
import type { AuthState } from './authContext'
import { AuthRefreshError, refreshAccessToken } from './refresh'
import { createRefreshCoordinator } from './refreshCoordinator'
import { tokenStore } from './tokenStore'

const coordinator = createRefreshCoordinator<string>(() => refreshAccessToken(api))
const authApi = createAuthApi(api, coordinator)

const ANONYMOUS: AuthState = {
  status: 'anonymous',
  user: null,
  permissions: [],
  menus: [],
  error: null,
}

let state: AuthState = { status: 'loading', user: null, permissions: [], menus: [], error: null }
const listeners = new Set<() => void>()
let bootstrapped = false

function setState(next: AuthState): void {
  state = next
  for (const listener of listeners) {
    try {
      listener()
    } catch {
      // 订阅者异常不影响认证状态机
    }
  }
}

export const authStore = {
  subscribe(listener: () => void): () => void {
    listeners.add(listener)
    return () => {
      listeners.delete(listener)
    }
  },

  getSnapshot(): AuthState {
    return state
  },

  async reload(): Promise<void> {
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
      // 只有明确的认证失效才清 Token；CSRF/熔断/网络故障保留状态并提示
      if (cause instanceof AuthRefreshError && cause.kind !== 'unauthenticated') {
        setState({ ...ANONYMOUS, status: 'error', error: cause.message })
        return
      }
      tokenStore.clear()
      setState(ANONYMOUS)
    }
  },

  async login(username: string, password: string): Promise<void> {
    await authApi.login(username, password)
    await authStore.reload()
  },

  async logout(): Promise<void> {
    try {
      await authApi.logout()
    } finally {
      setState(ANONYMOUS)
    }
  },

  reset(): void {
    tokenStore.clear()
    setState(ANONYMOUS)
  },

  async changePassword(oldPassword: string, newPassword: string): Promise<void> {
    await authApi.changePassword(oldPassword, newPassword)
    // 后端已清除 Refresh/CSRF Cookie；同步清空，避免旧 Token 自动续期
    authStore.reset()
  },
}

// 认证最终失效 / 强制改密：模块级订阅，不依赖 React 生命周期
onAuthFailure(() => authStore.reset())
onPasswordChangeRequired(() => {
  void authStore.reload()
})

/** 启动恢复：整个页面生命周期只执行一次。 */
export function bootstrapAuth(): void {
  if (bootstrapped) {
    return
  }
  bootstrapped = true
  void authStore.reload()
}
