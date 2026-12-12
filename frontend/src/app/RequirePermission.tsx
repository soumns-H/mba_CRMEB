import type { ReactNode } from 'react'
import { useAuth } from '../shared/auth/AuthProvider'

export interface RequirePermissionProps {
  permission: string
  children: ReactNode
}

/**
 * 页面级权限准入（UX 层）。菜单隐藏不等于 API 未授权，后端仍是最终判定方。
 */
export default function RequirePermission({ permission, children }: RequirePermissionProps) {
  const { hasPermission } = useAuth()

  if (!hasPermission(permission)) {
    return (
      <section className="state-error" role="alert">
        <h1>无访问权限</h1>
        <p>当前账号缺少 {permission} 权限。如需访问请联系管理员。</p>
      </section>
    )
  }

  return <>{children}</>
}
