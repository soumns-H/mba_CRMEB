/** 轻量全局通知（不引入 UI 框架），保留 code / request_id 便于排查。 */

export interface Notice {
  id: number
  message: string
  code?: string
  requestId?: string
}

type Listener = (notices: Notice[]) => void

let nextId = 1
let notices: Notice[] = []
const listeners = new Set<Listener>()

function snapshot(): Notice[] {
  return notices
}

function notify(): void {
  const current = snapshot()
  for (const listener of listeners) {
    try {
      listener(current)
    } catch {
      // 忽略观察者异常
    }
  }
}

export function pushNotice(input: Omit<Notice, 'id'>): number {
  const notice: Notice = { ...input, id: nextId++ }
  notices = [...notices, notice]
  notify()
  return notice.id
}

export function dismissNotice(id: number): void {
  notices = notices.filter((notice) => notice.id !== id)
  notify()
}

export function subscribeNotices(listener: Listener): () => void {
  listeners.add(listener)
  return () => {
    listeners.delete(listener)
  }
}

export function getNotices(): Notice[] {
  return snapshot()
}
