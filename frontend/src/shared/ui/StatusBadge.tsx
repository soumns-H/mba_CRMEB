import type { ReactNode } from 'react'

type BadgeTone = 'success' | 'danger' | 'warning' | 'neutral' | 'info'

interface StatusBadgeProps {
  tone?: BadgeTone
  children: ReactNode
}

/** 状态标签：颜色只是辅助，文字始终保留。 */
export default function StatusBadge({ tone = 'neutral', children }: StatusBadgeProps) {
  return <span className={`status-badge status-badge--${tone}`}>{children}</span>
}
