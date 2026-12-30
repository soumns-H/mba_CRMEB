import { Navigate, useLocation } from 'react-router'
import type { ReactNode } from 'react'
import { useAuth } from '../shared/auth/authContext'
import Loading from '../shared/ui/Loading'

/** 路由守卫：加载中显示 Loading；故障可重试；未登录跳登录。 */
export default function RequireAuth({ children }: { children: ReactNode }) {
  const { status, error, reload } = useAuth()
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
        state={{ from: location.pathname + location.search + location.hash }}
      />
    )
  }

  return <>{children}</>
}
