import { useEffect, useMemo, useRef, useState } from 'react'
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router'
import {
  PanelLeftClose,
  PanelLeftOpen,
  Search,
  ChevronRight,
  ChevronDown,
  CircleUserRound,
  KeyRound,
  LayoutDashboard,
  LogOut,
  Menu as MenuIcon,
  X,
} from 'lucide-react'
import PageSearch from './PageSearch'
import '../styles/shell.css'
import { useAuth } from '../shared/auth/authContext'
import { buildMenuNavDetailed, findRouteByPath, isNavGroup, resolveMenuView, type NavNode } from '../app/routeRegistry'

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
  const { user, menus, hasPermission, logout } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const nav = useMemo(() => buildMenuNavDetailed(menus, hasPermission), [menus, hasPermission])
  const groups = nav.items
  const view = resolveMenuView(menus, nav)

  const [collapsed, setCollapsed] = useState(() => localStorage.getItem('ms.sidebar.collapsed') === '1')
  const [mobileOpen, setMobileOpen] = useState(false)
  const [collapsedGroups, setCollapsedGroups] = useState<Set<string>>(() => new Set())

  const account = useRef<HTMLDivElement>(null)
  const [accountOpen, setAccountOpen] = useState(false)
  useEffect(() => {
    if (!accountOpen) return
    function dismiss(event: PointerEvent) {
      if (!account.current?.contains(event.target as Node)) setAccountOpen(false)
    }
    document.addEventListener('pointerdown', dismiss)
    return () => document.removeEventListener('pointerdown', dismiss)
  }, [accountOpen])

  const [searchOpen, setSearchOpen] = useState(false)

  useEffect(() => {
    function onKeyDown(event: KeyboardEvent) {
      if (event.key === 'Escape') {
        setMobileOpen(false)
        setAccountOpen(false)
        if (account.current?.contains(document.activeElement)) account.current.querySelector('button')?.focus()
      }
      if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k' && !event.isComposing) {
        if (document.querySelector('.dialog-mask')) return
        event.preventDefault()
        setMobileOpen(false)
        setAccountOpen(false)
        setSearchOpen(true)
      }
    }
    window.addEventListener('keydown', onKeyDown)
    return () => window.removeEventListener('keydown', onKeyDown)
  }, [])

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
    return (collapsed && !mobileOpen) || !collapsedGroups.has(id)
  }

  async function onLogout(): Promise<void> {
    await logout()
    navigate('/login', { replace: true })
  }

  const currentPage = findRouteByPath(location.pathname)
  const trail = collectTrail(groups, location.pathname) ?? (currentPage ? [currentPage.title] : [])
  const displayName = user?.nickname || user?.username || '未登录'
  const initials = displayName.slice(0, 2).toUpperCase()

  function renderNodes(nodes: NavNode[], depth: number) {
    return (
      <ul className={depth > 0 ? 'app-menu-sub' : 'app-menu-list'}>
        {nodes.map((node) =>
          isNavGroup(node) ? (
            <li className={`app-menu-subgroup depth-${depth}`} key={node.id}>
              <p className="app-menu-subtitle">
                <node.icon size={15} aria-hidden="true" /><span>{node.title}</span>
              </p>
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
                <node.icon aria-hidden="true" size={18} strokeWidth={1.9} />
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
      {mobileOpen && <button className="app-sidebar-scrim" type="button" aria-hidden="true" tabIndex={-1} onClick={() => setMobileOpen(false)} />}
      <aside className="app-sidebar" aria-label="侧边导航">
        <Link to="/" className="app-sidebar-brand" aria-label="返回工作台" onClick={() => setMobileOpen(false)}>
          <span className="app-logo" aria-hidden="true">
            <LayoutDashboard size={19} />
          </span>
          <span className="app-brand-copy">
            <span className="app-brand">管理系统基座</span>
            <small>管理控制台</small>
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
                  <group.icon size={16} aria-hidden="true" />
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

      </aside>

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
            {collapsed ? <PanelLeftOpen size={18} /> : <PanelLeftClose size={18} />}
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

        <button type="button" className="app-search-trigger" aria-label="搜索页面" aria-keyshortcuts="Control+k Meta+k" onClick={() => setSearchOpen(true)}>
          <Search size={16} />
          <span>搜索功能</span>
          <kbd>Ctrl K</kbd>
        </button>
        <div className="app-account" ref={account}
          onPointerEnter={(event) => { if (event.pointerType === 'mouse') setAccountOpen(true) }}
          onPointerLeave={(event) => { if (event.pointerType === 'mouse') setAccountOpen(false) }}
          onBlur={(event) => { if (!event.currentTarget.contains(event.relatedTarget)) setAccountOpen(false) }}>
          <button className="account-trigger" type="button" aria-label={'账户菜单 ' + displayName}
            aria-expanded={accountOpen} aria-controls="account-panel"
            onClick={(event) => setAccountOpen(event.detail > 0 && window.matchMedia('(hover: hover)').matches ? true : !accountOpen)}>
            <span className="app-avatar" aria-hidden="true">{initials || <CircleUserRound size={18} />}</span>
            <span className="app-account-text">
              <strong>{displayName}</strong>
              {user?.nickname && user.nickname !== user.username && <small>{user.username}</small>}
            </span>
            <ChevronDown size={14} />
          </button>
          {accountOpen && (
            <div className="account-popover" id="account-panel">
              <div className="account-panel">
                {user?.must_change_password && <p>建议尽快修改初始密码</p>}
                <Link to="/change-password" onClick={() => setAccountOpen(false)}><KeyRound size={16} />修改密码</Link>
                <button type="button" onClick={() => { setAccountOpen(false); void onLogout() }}>
                  <LogOut size={16} />退出登录
                </button>
              </div>
            </div>
          )}
        </div>
      </header>
      <main className="app-main" key={location.pathname}>
        <div className="app-content">
          <Outlet context={groups} />
        </div>
      </main>
      {searchOpen && <PageSearch groups={groups} close={() => setSearchOpen(false)} />}
    </div>
  )
}
