import { NormalizedError } from '../api'
import { onAuthFailure, onPasswordChangeRequired } from './authEvents'
import type { AuthState } from './authContext'
import { AuthRefreshError } from './refresh'
import { authApi } from './sessionRuntime'
import { tokenStore } from './tokenStore'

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
      // 明确的认证失效才清 Token；503/网络/CSRF 等依赖故障保留状态并显示可重试错误
      const unauthorized = (cause instanceof AuthRefreshError && cause.kind === 'unauthenticated')
        || (cause instanceof NormalizedError && cause.httpStatus === 401)
      if (unauthorized) {
        tokenStore.clear()
        setState(ANONYMOUS)
        return
      }
      const message = cause instanceof Error && cause.message !== '' ? cause.message : '认证服务暂不可用'
      setState({ ...ANONYMOUS, status: 'error', error: message })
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
