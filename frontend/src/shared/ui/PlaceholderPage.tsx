import type { ReactNode } from 'react'

export interface PlaceholderPageProps {
  title: string
  module: string
  children?: ReactNode
}

/** 明确的占位页：只说明模块与后续计划，不提供任何虚假操作入口。 */
export default function PlaceholderPage({ title, module, children }: PlaceholderPageProps) {
  return (
    <section className="page-placeholder">
      <h1>{title}</h1>
      <p>所属模块：{module}</p>
      <p>该页面的完整业务管理功能将在 T06 实施。</p>
      {children}
    </section>
  )
}
