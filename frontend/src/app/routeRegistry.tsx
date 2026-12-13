import type { ReactNode } from 'react'
import type { MenuNode } from '../shared/auth/authApi'
import SystemHomePage from '../pages/system/SystemHomePage'
import SystemAuditPage from '../pages/system/SystemAuditPage'
import SystemMenusPage from '../pages/system/SystemMenusPage'
import SystemSessionsPage from '../pages/system/SystemSessionsPage'
import SystemPermissionsPage from '../pages/system/SystemPermissionsPage'
import SystemRolesPage from '../pages/system/SystemRolesPage'
import SystemUsersPage from '../pages/system/SystemUsersPage'

/**
 * 静态路由注册表：component → 页面 / path / 页面权限。
 * 数据库返回的 component 只作为白名单键，绝不作为动态 import 路径执行。
 * 页面权限仅用于前端准入体验，后端 RBAC 才是最终授权。
 */
export interface RouteEntry {
  component: string
  path: string
  permission: string
  title: string
  element: ReactNode
}

export const ROUTE_REGISTRY: RouteEntry[] = [
  {
    component: 'system/users',
    path: '/system/users',
    permission: 'sys.user.read',
    title: '用户管理',
    element: <SystemUsersPage />,
  },
  {
    component: 'system/roles',
    path: '/system/roles',
    permission: 'sys.role.read',
    title: '角色管理',
    element: <SystemRolesPage />,
  },
  {
    component: 'system/menus',
    path: '/system/menus',
    permission: 'sys.menu.read',
    title: '菜单管理',
    element: <SystemMenusPage />,
  },
  {
    component: 'system/permissions',
    path: '/system/permissions',
    permission: 'sys.permission.read',
    title: '权限清单',
    element: <SystemPermissionsPage />,
  },
  {
    component: 'system/audit',
    path: '/system/audit',
    permission: 'sys.audit.read',
    title: '审计日志',
    element: <SystemAuditPage />,
  },
  {
    component: 'system/sessions',
    path: '/system/sessions',
    permission: 'sys.session.read',
    title: 'Session 管理',
    element: <SystemSessionsPage />,
  },
]

export const SYSTEM_HOME_PATH = '/system'
export const SYSTEM_HOME_ELEMENT = <SystemHomePage />

export function findRouteByComponent(component: string): RouteEntry | null {
  return ROUTE_REGISTRY.find((entry) => entry.component === component) ?? null
}

export function findRouteByPath(path: string): RouteEntry | null {
  return ROUTE_REGISTRY.find((entry) => entry.path === path) ?? null
}

export interface NavLeaf {
  id: string
  title: string
  path: string
}

export interface NavGroup {
  id: string
  title: string
  children: NavNode[]
}

export type NavNode = NavLeaf | NavGroup

export interface NavSkipped {
  id: string
  path: string
  reason: 'unmapped' | 'unknown_type' | 'duplicate' | 'malformed'
}

export interface NavBuildResult {
  items: NavGroup[]
  skipped: NavSkipped[]
}

export function isNavGroup(node: NavNode): node is NavGroup {
  return 'children' in node
}

function resolveLeaf(node: MenuNode, seen: Set<string>, skipped: NavSkipped[]): NavLeaf | null {
  const entry = findRouteByComponent(node.component)
  if (entry === null || entry.path !== node.path) {
    console.warn('[menu] unmapped menu skipped', { component: node.component, path: node.path })
    skipped.push({ id: node.id, path: node.path, reason: 'unmapped' })
    return null
  }
  if (seen.has(entry.path)) {
    skipped.push({ id: node.id, path: node.path, reason: 'duplicate' })
    return null
  }
  seen.add(entry.path)
  return { id: node.id, title: node.name, path: entry.path }
}

function resolveNode(node: MenuNode, seen: Set<string>, skipped: NavSkipped[]): NavNode | null {
  if (node.type === 'menu') {
    return resolveLeaf(node, seen, skipped)
  }
  if (node.type !== 'directory') {
    console.warn('[menu] unknown node type skipped', { type: node.type, path: node.path })
    skipped.push({ id: node.id, path: node.path, reason: 'unknown_type' })
    return null
  }
  if (!Array.isArray(node.children)) {
    skipped.push({ id: node.id, path: node.path, reason: 'malformed' })
    return null
  }

  const children = node.children
    .map((child) => resolveNode(child, seen, skipped))
    .filter((child): child is NavNode => child !== null)

  if (children.length === 0) {
    return null
  }
  return { id: node.id, title: node.name, children }
}

/** 递归解析菜单树；目录不可点击，父级无合法子节点时整棵子树不渲染。 */
export function buildMenuNavDetailed(menus: MenuNode[]): NavBuildResult {
  if (!Array.isArray(menus)) {
    return { items: [], skipped: [] }
  }
  const seen = new Set<string>()
  const skipped: NavSkipped[] = []
  const items: NavGroup[] = []

  for (const node of menus) {
    const resolved = resolveNode(node, seen, skipped)
    if (resolved === null) {
      continue
    }
    // 顶层可能是单个页面（后端允许），包装为单页分组；目录直接成组
    items.push(isNavGroup(resolved)
      ? resolved
      : { id: resolved.id, title: resolved.title, children: [resolved] })
  }

  return { items, skipped }
}

export function buildMenuNav(menus: MenuNode[]): NavGroup[] {
  return buildMenuNavDetailed(menus).items
}

export type MenuViewState = 'ok' | 'empty' | 'unmapped'

/**
 * 导航展示状态：
 * - ok：有可渲染菜单；
 * - empty：接口正常返回空菜单（当前 API 无法进一步区分“无绑定/正常空”）；
 * - unmapped：有菜单但没有任何可映射节点（组件/路径配置异常）。
 */
export function resolveMenuView(menus: MenuNode[], result: NavBuildResult): MenuViewState {
  if (menus.length === 0) {
    return 'empty'
  }
  return result.items.length === 0 ? 'unmapped' : 'ok'
}
