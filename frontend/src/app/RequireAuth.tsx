import { Navigate, useLocation } from 'react-router'
import type { ReactNode } from 'react'
import { useAuth } from '../shared/auth/AuthProvider'
import { resolveAuthRedirect } from '../shared/auth/guards'
import Loading from '../shared/ui/Loading'

/** 路由守卫：加载中显示 Loading；故障可重试；未登录跳登录；强制改密统一收敛到改密页。 */
export default function RequireAuth({ children }: { children: ReactNode }) {
  const { status, user, error, reload } = useAuth()
  const location = useLocation()

  if (status === 'loading') {
    return <Loading text="正在恢复登录状态…" />
  }

  if (status === 'error') {
    return (
      <div className="state-error" role="alert">
        <p>{error ?? '认证服务暂不可用'}</p>
        <button type="button" onClick={() => void reload()}>
          重试
        </button>
      </div>
    )
  }

  if (status === 'anonymous') {
    return (
      <Navigate
        to="/login"
        replace
        state={{ from: location.pathname + location.search }}
      />
    )
  }

  const target = resolveAuthRedirect({
    status,
    mustChangePassword: user?.must_change_password === true,
    pathname: location.pathname,
  })
  if (target !== null && target !== location.pathname) {
    return <Navigate to={target} replace />
  }

  return <>{children}</>
}
