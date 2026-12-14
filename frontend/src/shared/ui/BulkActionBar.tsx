import type { ReactNode } from 'react'

interface BulkActionBarProps {
  count: number
  onClear: () => void
  children: ReactNode
}

/** 批量操作条：无选中时不渲染，避免误触。 */
export default function BulkActionBar({ count, onClear, children }: BulkActionBarProps) {
  if (count === 0) {
    return null
  }

  return (
    <div className="bulk-bar" role="status">
      <span className="bulk-count">已选 <strong>{count}</strong> 项</span>
      <div className="bulk-actions">{children}</div>
      <button type="button" className="bulk-clear" onClick={onClear}>取消选择</button>
    </div>
  )
}
