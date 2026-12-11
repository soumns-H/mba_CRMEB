import type { ReactNode } from 'react'
import { useAuth } from './AuthProvider'

export interface CanProps {
  permission: string
  children: ReactNode
  fallback?: ReactNode
}

/**
 * 按钮级权限展示控制。
 * 仅影响渲染，不替代后端 RBAC；不做角色判断，也不在前端实现超管绕过。
 */
export default function Can({ permission, children, fallback = null }: CanProps) {
  const { hasPermission } = useAuth()
  return <>{hasPermission(permission) ? children : fallback}</>
}
