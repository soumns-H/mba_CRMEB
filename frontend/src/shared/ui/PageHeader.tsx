import type { ReactNode } from 'react'

interface PageHeaderProps {
  title: string
  description?: string
  actions?: ReactNode
}

/** 通用页头，窄屏时操作区移到标题下方。 */
export default function PageHeader({ title, description, actions }: PageHeaderProps) {
  return (
    <div className="page-head">
      <div className="page-head-copy">
        <h1 className="page-title">{title}</h1>
        {description ? <p className="page-desc">{description}</p> : null}
      </div>
      {actions ? <div className="page-head-actions">{actions}</div> : null}
    </div>
  )
}
