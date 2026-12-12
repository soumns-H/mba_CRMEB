import type { ReactNode } from 'react'
import type { MenuNode } from '../shared/auth/authApi'
import SystemHomePage from '../pages/system/SystemHomePage'
import SystemMenusPage from '../pages/system/SystemMenusPage'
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
  children: NavLeaf[]
}

function resolveLeaf(node: MenuNode): NavLeaf | null {
  const entry = findRouteByComponent(node.component)
  if (entry === null || entry.path !== node.path) {
    console.warn('[menu] unmapped menu skipped', { component: node.component, path: node.path })
    return null
  }
  return { id: node.id, title: node.name, path: entry.path }
}

/**
 * 菜单树 → 导航分组（directory 不可点击；未知/不一致的 component 安全跳过）。
 * 空目录不渲染。
 */
export function buildMenuNav(menus: MenuNode[]): NavGroup[] {
  const groups: NavGroup[] = []

  for (const node of menus) {
    if (node.type === 'menu') {
      const leaf = resolveLeaf(node)
      if (leaf !== null) {
        groups.push({ id: node.id, title: node.name, children: [leaf] })
      }
      continue
    }

    if (node.type !== 'directory') {
      console.warn('[menu] unknown node type skipped', { type: node.type, path: node.path })
      continue
    }

    const children = node.children
      .map(resolveLeaf)
      .filter((leaf): leaf is NavLeaf => leaf !== null)

    if (children.length > 0) {
      groups.push({ id: node.id, title: node.name, children })
    }
  }

  return groups
}
