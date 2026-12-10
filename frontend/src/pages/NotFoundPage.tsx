import { Link, useLocation } from 'react-router'

/**
 * 404：只处理「未知路径」。
 * 路由加载异常属于另一类错误，等真正引入 loader 时再加专用错误边界。
 */
export default function NotFoundPage() {
  const location = useLocation()

  return (
    <section className="page">
      <h1 className="page-title">404</h1>
      <p className="page-desc">
        页面不存在：<code className="page-path">{location.pathname}</code>
      </p>
      <Link className="link" to="/">
        返回首页
      </Link>
    </section>
  )
}
