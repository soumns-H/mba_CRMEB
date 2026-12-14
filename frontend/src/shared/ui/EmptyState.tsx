import type { ReactNode } from 'react'

interface EmptyStateProps {
  title: string
  description: string
  action?: ReactNode
}

/** 空状态：轻量插画 + 说明 + 可选引导操作。 */
export default function EmptyState({ title, description, action }: EmptyStateProps) {
  return (
    <div className="surface empty-panel empty-state-card">
      <span className="empty-illustration" aria-hidden="true">
        <svg width="112" height="76" viewBox="0 0 112 76" fill="none">
          <rect x="16" y="10" width="80" height="54" rx="8" stroke="#C9D8F5" strokeWidth="2" fill="#F6F9FF" />
          <path d="M16 27h80" stroke="#D8E3F4" strokeWidth="2" />
          <circle cx="24" cy="18.5" r="2" fill="#B7CAE9" />
          <circle cx="31" cy="18.5" r="2" fill="#B7CAE9" />
          <rect x="28" y="36" width="24" height="5" rx="2.5" fill="#DCE7F8" />
          <rect x="28" y="47" width="38" height="5" rx="2.5" fill="#E7EEF9" />
          <rect x="72" y="36" width="16" height="16" rx="4" stroke="#B7CAE9" strokeWidth="2" />
          <path d="M78 44h4M80 42v4" stroke="#8FB1E8" strokeWidth="2" strokeLinecap="round" />
        </svg>
      </span>
      <p>{title}</p>
      <span>{description}</span>
      {action ? <div className="empty-action">{action}</div> : null}
    </div>
  )
}
