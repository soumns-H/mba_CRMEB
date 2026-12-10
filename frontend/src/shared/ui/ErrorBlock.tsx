import { useState } from 'react'
import type { NormalizedError } from '../api/errors'

export interface ErrorBlockProps {
  error: NormalizedError
  onRetry?: () => void
}

/**
 * 统一错误展示：message + code + request_id（可复制）+ 重试。
 *
 * request_id 的用处是让前端错误能和后端 runtime/log 里的同一条记录对上。
 */
export default function ErrorBlock({ error, onRetry }: ErrorBlockProps) {
  const [copied, setCopied] = useState(false)

  // 主动取消不是错误，兜底不渲染（正常路径 error 本来就是 null）
  if (error.kind === 'abort') {
    return null
  }

  const copyRequestId = async (): Promise<void> => {
    if (!error.requestId) {
      return
    }

    try {
      await navigator.clipboard.writeText(error.requestId)
      setCopied(true)
      window.setTimeout(() => setCopied(false), 1500)
    } catch {
      // 剪贴板不可用（非安全上下文等）时静默失败，不影响页面
    }
  }

  return (
    <div className="error-block" role="alert">
      <p className="error-message">{error.message}</p>

      <dl className="error-meta">
        <dt>错误码</dt>
        <dd>
          <code>{error.code}</code>
        </dd>

        {error.requestId ? (
          <>
            <dt>请求 ID</dt>
            <dd>
              <code className="error-request-id">{error.requestId}</code>
              <button type="button" className="btn btn-link" onClick={() => void copyRequestId()}>
                {copied ? '已复制' : '复制'}
              </button>
            </dd>
          </>
        ) : null}
      </dl>

      {onRetry ? (
        <button type="button" className="btn" onClick={onRetry}>
          重试
        </button>
      ) : null}
    </div>
  )
}
