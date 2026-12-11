/** Access Token 仅保存在内存（T05 契约），不写 localStorage/sessionStorage。 */

type Listener = (token: string | null) => void

let current: string | null = null
const listeners = new Set<Listener>()

export const tokenStore = {
  get(): string | null {
    return current
  },

  set(token: string | null): void {
    current = token
    for (const listener of listeners) {
      try {
        listener(current)
      } catch {
        // 订阅者异常不影响认证流程
      }
    }
  },

  clear(): void {
    this.set(null)
  },

  subscribe(listener: Listener): () => void {
    listeners.add(listener)
    return () => {
      listeners.delete(listener)
    }
  },
}
