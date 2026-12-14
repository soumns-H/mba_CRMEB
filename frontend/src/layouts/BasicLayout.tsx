import { useMemo, useState } from 'react'
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router'
import {
  ChevronLeft,
  ChevronRight,
  ChevronDown,
  CircleUserRound,
  Folder,
  KeyRound,
  LayoutDashboard,
  LogOut,
  Menu as MenuIcon,
  MonitorSmartphone,
  ScrollText,
  ShieldCheck,
  Users,
  X,
  type LucideIcon,
} from 'lucide-react'
import { useAuth } from '../shared/auth/authContext'
import { buildMenuNavDetailed, isNavGroup, resolveMenuView, type NavNode } from '../app/routeRegistry'

const ICONS: Record<string, LucideIcon> = {
  '/system/users': Users,
  '/system/roles': ShieldCheck,
  '/system/menus': MenuIcon,
  '/system/permissions': KeyRound,
  '/system/audit': ScrollText,
  '/system/sessions': MonitorSmartphone,
  '/system': LayoutDashboard,
}

function iconFor(path: string): LucideIcon {
  return ICONS[path] ?? Folder
}

function collectTrail(nodes: NavNode[], pathname: string, trail: string[] = []): string[] | null {
  for (const node of nodes) {
    if (isNavGroup(node)) {
      const found = collectTrail(node.children, pathname, [...trail, node.title])
      if (found !== null) return found
    } else if (node.path === pathname) {
      return [...trail, node.title]
    }
  }
  return null
}

/** 基础布局：可折叠侧栏（动态菜单）+ 顶栏（面包屑/账户）+ 独立滚动主内容。 */
export default function BasicLayout() {
  const { user, menus, logout } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const nav = useMemo(() => buildMenuNavDetailed(menus), [menus])
  const groups = nav.items
  const view = resolveMenuView(menus, nav)

  const [collapsed, setCollapsed] = useState(() => localStorage.getItem('ms.sidebar.collapsed') === '1')
  const [mobileOpen, setMobileOpen] = useState(false)
  const [collapsedGroups, setCollapsedGroups] = useState<Set<string>>(() => new Set())

  const currentGroupIds = useMemo(() => {
    const ids = new Set<string>()
    for (const group of groups) {
      if (collectTrail([group], location.pathname) !== null) ids.add(group.id)
    }
    return ids
  }, [groups, location.pathname])

  function toggleCollapsed(): void {
    setCollapsed((current) => {
      const next = !current
      localStorage.setItem('ms.sidebar.collapsed', next ? '1' : '0')
      return next
    })
  }

  function toggleGroup(id: string): void {
    setCollapsedGroups((current) => {
      const next = new Set(current)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
  }

  function isGroupOpen(id: string): boolean {
    return currentGroupIds.has(id) || !collapsedGroups.has(id)
  }

  async function onLogout(): Promise<void> {
    await logout()
    navigate('/login', { replace: true })
  }

  const trail = collectTrail(groups, location.pathname) ?? []
  const displayName = user?.nickname || user?.username || '未登录'
  const initials = displayName.slice(0, 2).toUpperCase()

  function renderNodes(nodes: NavNode[], depth: number) {
    return (
      <ul className={depth > 0 ? 'app-menu-sub' : 'app-menu-list'}>
        {nodes.map((node) =>
          isNavGroup(node) ? (
            <li className={`app-menu-subgroup depth-${depth}`} key={node.id}>
              <p className="app-menu-subtitle">{node.title}</p>
              {renderNodes(node.children, depth + 1)}
            </li>
          ) : (
            <li key={node.id}>
              <NavLink
                to={node.path}
                className={({ isActive }) => (isActive ? 'app-menu-link active' : 'app-menu-link')}
                title={node.title}
                aria-label={node.title}
                onClick={() => setMobileOpen(false)}
              >
                {(() => {
                  const Icon = iconFor(node.path)
                  return <Icon aria-hidden="true" size={18} strokeWidth={1.9} />
                })()}
                <span>{node.title}</span>
              </NavLink>
            </li>
          ),
        )}
      </ul>
    )
  }

  return (
    <div className={`app-shell${collapsed ? ' sidebar-collapsed' : ''}${mobileOpen ? ' sidebar-mobile-open' : ''}`}>
      <header className="app-header">
        <div className="app-header-left">
          <button
            type="button"
            className="icon-button app-mobile-toggle"
            aria-label="打开导航"
            onClick={() => setMobileOpen(true)}
          >
            <MenuIcon size={20} />
          </button>
          <button
            type="button"
            className="icon-button app-collapse-toggle"
            aria-label={collapsed ? '展开侧边栏' : '折叠侧边栏'}
            onClick={toggleCollapsed}
          >
            {collapsed ? <ChevronRight size={18} /> : <ChevronLeft size={18} />}
          </button>
        </div>

        <div className="app-breadcrumb" aria-label="面包屑">
          <Link to="/">工作台</Link>
          {trail.map((item, index) => (
            <span key={`${item}-${index}`}>
              <ChevronRight size={13} aria-hidden="true" />
              <span>{item}</span>
            </span>
          ))}
        </div>

        <div className="app-account">
          <span className="app-avatar" aria-hidden="true">{initials || <CircleUserRound size={18} />}</span>
          <span className="app-account-text">
            <strong>{displayName}</strong>
            <small>系统管理账号</small>
          </span>
          <button className="app-logout" type="button" onClick={() => void onLogout()}>
            <LogOut size={15} aria-hidden="true" />
            <span>退出</span>
          </button>
        </div>
      </header>

      <div className="app-body">
        {mobileOpen && <button className="app-sidebar-scrim" type="button" aria-label="关闭导航" onClick={() => setMobileOpen(false)} />}
        <aside className="app-sidebar">
          <Link to="/" className="app-sidebar-brand" aria-label="返回工作台">
            <span className="app-logo" aria-hidden="true">
              <LayoutDashboard size={19} />
            </span>
            <span className="app-brand-copy">
              <span className="app-brand">管理系统基座</span>
              <small>通用管理控制台</small>
            </span>
          </Link>
          <div className="app-sidebar-head">
            <span className="app-sidebar-title">工作导航</span>
            <button
              type="button"
              className="icon-button app-mobile-close"
              aria-label="关闭导航"
              onClick={() => setMobileOpen(false)}
            >
              <X size={18} />
            </button>
          </div>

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
              <Link to="/" className={location.pathname === '/' ? 'app-menu-link app-home-link active' : 'app-menu-link app-home-link'} title="工作台" aria-label="工作台" onClick={() => setMobileOpen(false)}>
                <LayoutDashboard size={18} strokeWidth={1.9} aria-hidden="true" />
                <span>工作台</span>
              </Link>
              {groups.map((group) => (
                <div className="app-menu-group" key={group.id}>
                  <button
                    type="button"
                    className="app-menu-title"
                    onClick={() => toggleGroup(group.id)}
                    aria-expanded={isGroupOpen(group.id)}
                  >
                    <span>{group.title}</span>
                    <ChevronDown
                      size={14}
                      className={isGroupOpen(group.id) ? 'group-chevron open' : 'group-chevron'}
                      aria-hidden="true"
                    />
                  </button>
                  {isGroupOpen(group.id) && renderNodes(group.children, 0)}
                </div>
              ))}
            </nav>
          )}

          <div className="app-sidebar-foot">
            <span className="app-sidebar-version">V1.0.0</span>
            <span className="app-sidebar-caption">内部交付</span>
          </div>
        </aside>

        <main className="app-main">
          <div className="app-content">
            <Outlet />
          </div>
        </main>
      </div>
    </div>
  )
}
