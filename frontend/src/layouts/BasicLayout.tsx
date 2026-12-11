import { Link, Outlet, useNavigate } from 'react-router'
import { useAuth } from '../shared/auth/AuthProvider'
import type { MenuNode } from '../shared/auth/authApi'

function MenuTree({ nodes }: { nodes: MenuNode[] }) {
  if (nodes.length === 0) {
    return <p className="app-sidebar-hint">暂无可用菜单</p>
  }

  return (
    <ul className="app-menu">
      {nodes.map((node) => (
        <li key={node.id}>
          {node.type === 'menu' ? <Link to={node.path}>{node.name}</Link> : <span>{node.name}</span>}
          {node.children.length > 0 && <MenuTree nodes={node.children} />}
        </li>
      ))}
    </ul>
  )
}

/** 基础布局：顶栏（用户/退出）+ 菜单（来自 /auth/me）+ 主内容区。 */
export default function BasicLayout() {
  const { user, menus, logout } = useAuth()
  const navigate = useNavigate()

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
          <MenuTree nodes={menus} />
        </aside>

        <main className="app-main">
          <Outlet />
        </main>
      </div>
    </div>
  )
}
