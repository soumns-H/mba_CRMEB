/**
 * 认证领域事件：让 API 层通知 AuthProvider，而不直接依赖 Router / React。
 */
type Listener = () => void

const failureListeners = new Set<Listener>()
const passwordChangeListeners = new Set<Listener>()

function subscribe(set: Set<Listener>, listener: Listener): () => void {
  set.add(listener)
  return () => {
    set.delete(listener)
  }
}

function emit(set: Set<Listener>): void {
  for (const listener of set) {
    try {
      listener()
    } catch {
      // 单个监听者异常不得影响其他监听者
    }
  }
}

/** 认证最终失效（刷新失败或新 Token 重试后仍 401）。 */
export function onAuthFailure(listener: Listener): () => void {
  return subscribe(failureListeners, listener)
}

export function emitAuthFailure(): void {
  emit(failureListeners)
}

/** 后端要求强制改密（AUTH_PASSWORD_CHANGE_REQUIRED）。 */
export function onPasswordChangeRequired(listener: Listener): () => void {
  return subscribe(passwordChangeListeners, listener)
}

export function emitPasswordChangeRequired(): void {
  emit(passwordChangeListeners)
}
