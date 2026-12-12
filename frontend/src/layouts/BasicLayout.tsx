import { Link, Outlet, useNavigate } from 'react-router'
import { useAuth } from '../shared/auth/AuthProvider'
import { buildMenuNav } from '../app/routeRegistry'

/** 基础布局：顶栏（用户/退出）+ 注册表映射后的菜单 + 主内容区。 */
export default function BasicLayout() {
  const { user, menus, logout } = useAuth()
  const navigate = useNavigate()
  const groups = buildMenuNav(menus)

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
            <p className="app-sidebar-hint">暂无可用菜单</p>
          ) : (
            <nav className="app-menu">
              {groups.map((group) => (
                <div className="app-menu-group" key={group.id}>
                  <p className="app-menu-title">{group.title}</p>
                  <ul>
                    {group.children.map((leaf) => (
                      <li key={leaf.id}>
                        <Link to={leaf.path}>{leaf.title}</Link>
                      </li>
                    ))}
                  </ul>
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
