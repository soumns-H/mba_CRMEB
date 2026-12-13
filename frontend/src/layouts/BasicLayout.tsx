import { Link, Outlet, useNavigate } from 'react-router'
import { useAuth } from '../shared/auth/authContext'
import { buildMenuNavDetailed, isNavGroup, resolveMenuView, type NavNode } from '../app/routeRegistry'

/** 基础布局：顶栏（用户/退出）+ 递归菜单 + 主内容区。 */
export default function BasicLayout() {
  const { user, menus, logout } = useAuth()
  const navigate = useNavigate()
  const nav = buildMenuNavDetailed(menus)
  const groups = nav.items
  const view = resolveMenuView(menus, nav)

  function renderNodes(nodes: NavNode[], depth: number) {
    return (
      <ul className={depth > 0 ? 'app-menu-sub' : undefined}>
        {nodes.map((node) => (
          isNavGroup(node) ? (
            <li className="app-menu-subgroup" key={node.id}>
              <p className="app-menu-subtitle">{node.title}</p>
              {renderNodes(node.children, depth + 1)}
            </li>
          ) : (
            <li key={node.id}>
              <Link to={node.path}>{node.title}</Link>
            </li>
          )
        ))}
      </ul>
    )
  }

  async function onLogout() {
    await logout()
    navigate('/login', { replace: true })
  }

  return (
    <div className="app-shell">
      <header className="app-header">
        <span className="app-brand">管理系统基座</span>
        <span className="app-meta">
          {user?.nickname ?? user?.username ?? ''}
          <button className="app-logout" type="button" onClick={onLogout}>
            退出
          </button>
        </span>
      </header>

      <div className="app-body">
        <aside className="app-sidebar">
          <p className="app-sidebar-title">导航</p>
          {groups.length === 0 ? (
            <div className="app-sidebar-hint" role="status">
              {view === 'empty' ? (
                <p>暂无已授权菜单，请联系管理员为账号绑定菜单</p>
              ) : (
                <p>菜单数据无法映射到已注册页面，请联系管理员检查菜单配置</p>
              )}
              {nav.skipped.length > 0 && (
                <p className="app-sidebar-diag">已忽略 {nav.skipped.length} 个无效菜单项</p>
              )}
            </div>
          ) : (
            <nav className="app-menu" aria-label="主菜单">
              {groups.map((group) => (
                <div className="app-menu-group" key={group.id}>
                  <p className="app-menu-title">{group.title}</p>
                  {renderNodes(group.children, 0)}
                </div>
              ))}
            </nav>
          )}
        </aside>

        <main className="app-main">
          <Outlet />
        </main>
      </div>
    </div>
  )
}
