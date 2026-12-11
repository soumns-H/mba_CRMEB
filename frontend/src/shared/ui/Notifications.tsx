import { useEffect, useState } from 'react'
import { dismissNotice, getNotices, subscribeNotices, type Notice } from '../errors/notifications'

const AUTO_DISMISS_MS = 6000

/** 全局通知容器：展示统一错误，保留 code / request_id。 */
export default function Notifications() {
  const [items, setItems] = useState<Notice[]>(getNotices)

  useEffect(() => subscribeNotices(setItems), [])

  useEffect(() => {
    if (items.length === 0) {
      return
    }
    const timers = items.map((item) => setTimeout(() => dismissNotice(item.id), AUTO_DISMISS_MS))
    return () => timers.forEach(clearTimeout)
  }, [items])

  if (items.length === 0) {
    return null
  }

  return (
    <div className="notice-stack" role="status" aria-live="polite">
      {items.map((item) => (
        <div className="notice-item" key={item.id}>
          <p className="notice-message">{item.message}</p>
          <p className="notice-meta">
            {item.code && <span>code: {item.code}</span>}
            {item.requestId && <span>request_id: {item.requestId}</span>}
            <button type="button" onClick={() => dismissNotice(item.id)}>
              关闭
            </button>
          </p>
        </div>
      ))}
    </div>
  )
}
