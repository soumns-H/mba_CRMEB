import type { ReactNode } from 'react'

interface PageHeaderProps {
  title: string
  description?: string
  eyebrow?: string
  actions?: ReactNode
}

/** 统一页面标题区：标题、说明和右侧操作。 */
export default function PageHeader({ title, description, eyebrow, actions }: PageHeaderProps) {
  return (
    <div className="page-head">
      <div className="page-head-copy">
        {eyebrow ? <p className="page-eyebrow">{eyebrow}</p> : null}
        <h1 className="page-title">{title}</h1>
        {description ? <p className="page-desc">{description}</p> : null}
      </div>
      {actions ? <div className="page-head-actions">{actions}</div> : null}
    </div>
  )
}
