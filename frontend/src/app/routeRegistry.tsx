import { lazy, type ComponentType } from 'react'
import { ContactRound, Folder, FileText, Menu, MonitorSmartphone, ScrollText, ShieldCheck, ShoppingBag, Receipt, Ticket, Users, type LucideIcon } from 'lucide-react'
import type { MenuNode } from '../shared/auth/authApi'
import { findMenuIcon } from '../shared/menus/menuIcons'

/** 页面、侧栏和工作台共用白名单。只允许代码中指定的加载器，禁止从服务端拼接 import。 */
export interface RouteEntry {
  component: string
  path: string
  permission: string
  /** 在此页展示的附加操作，不参与页面准入或菜单联动。 */
  relatedPermissions?: readonly string[]
  title: string
  description: string
  icon: LucideIcon
  Page: ComponentType
}

export const ROUTE_REGISTRY: readonly RouteEntry[] = [
  {
    component: 'marketing/coupons', path: '/marketing/coupons', permission: 'marketing.coupon.read',
    title: '优惠券', description: '创建、发放和核销会员优惠券', icon: Ticket,
    Page: lazy(() => import('../pages/marketing/CouponsPage')),
  },
  {
    component: 'marketing/points-products', path: '/marketing/points-products', permission: 'marketing.product.read',
    title: '积分商城', description: '管理积分商品、兑换积分与库存', icon: ShoppingBag,
    Page: lazy(() => import('../pages/marketing/PointsProductsPage')),
  },
  {
    component: 'marketing/points-orders', path: '/marketing/points-orders', permission: 'marketing.exchange.read',
    title: '兑换订单', description: '查询积分兑换记录、核销到店提货订单', icon: Receipt,
    Page: lazy(() => import('../pages/marketing/PointsOrdersPage')),
  },
  {
    component: 'system/users', path: '/system/users', permission: 'sys.user.read',
    title: '用户管理', description: '账号、角色与访问状态', icon: Users,
    Page: lazy(() => import('../pages/system/SystemUsersPage')),
  },
  {
    component: 'system/roles', path: '/system/roles', permission: 'sys.role.read',
    relatedPermissions: ['sys.permission.read'],
    title: '权限与角色', description: '角色授权与菜单分配', icon: ShieldCheck,
    Page: lazy(() => import('../pages/system/SystemRolesPage')),
  },
  {
    component: 'system/menus', path: '/system/menus', permission: 'sys.menu.read',
    title: '菜单管理', description: '导航结构与可见性', icon: Menu,
    Page: lazy(() => import('../pages/system/SystemMenusPage')),
  },
  {
    component: 'system/audit', path: '/system/audit', permission: 'sys.audit.read',
    title: '审计日志', description: '关键操作追踪', icon: ScrollText,
    Page: lazy(() => import('../pages/system/SystemAuditPage')),
  },
  {
    component: 'system/sessions', path: '/system/sessions', permission: 'sys.session.read',
    relatedPermissions: ['auth.session.read', 'auth.session.revoke'],
    title: 'Session 管理', description: '登录会话与强制下线', icon: MonitorSmartphone,
    Page: lazy(() => import('../pages/system/SystemSessionsPage')),
  },
  {
    component: 'system/members', path: '/system/members', permission: 'sys.member.read',
    title: '会员管理', description: '微信会员资料与状态', icon: ContactRound,
    Page: lazy(() => import('../pages/system/SystemMembersPage')),
  },
]

export const LEGACY_PERMISSIONS_PATH = '/system/permissions'

export function findRouteByComponent(component: string): RouteEntry | null {
  return ROUTE_REGISTRY.find((entry) => entry.component === component) ?? null
}

export function findRouteByPath(path: string): RouteEntry | null {
  return ROUTE_REGISTRY.find((entry) => entry.path === path) ?? null
}

export interface NavLeaf extends Pick<RouteEntry, 'icon' | 'description'> {
  id: string
  title: string
  path: string
}

export interface NavGroup {
  icon: LucideIcon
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

// 登录返回的菜单已过滤停用项，角色配置使用的完整目录还带有 status。
type NavigationMenu = Pick<MenuNode, 'id' | 'name' | 'type' | 'component' | 'path' | 'visible'> & {
  icon?: string
  status?: number
  children: NavigationMenu[]
}

interface NavContext {
  seen: Set<string>
  skipped: NavSkipped[]
  hasPermission?: (code: string) => boolean
}

export function defaultMenuIcon(type: string, component: string): LucideIcon {
  return type === 'directory' ? Folder : findRouteByComponent(component)?.icon ?? FileText
}

function resolveLeaf(node: NavigationMenu, { seen, skipped, hasPermission }: NavContext): NavLeaf | null {
  // 权限清单已合并到“权限与角色”，不再作为独立导航入口
  if (node.path === LEGACY_PERMISSIONS_PATH) {
    return null
  }
  const entry = findRouteByComponent(node.component)
  if (entry === null || entry.path !== node.path) {
    console.warn('[menu] unmapped menu skipped', { component: node.component, path: node.path })
    skipped.push({ id: node.id, path: node.path, reason: 'unmapped' })
    return null
  }
  // 菜单可能未绑定权限码，或额外绑定另一项权限；页面准入仍然必须满足。
  if (hasPermission && !hasPermission(entry.permission)) return null
  if (seen.has(entry.path)) {
    skipped.push({ id: node.id, path: node.path, reason: 'duplicate' })
    return null
  }
  seen.add(entry.path)
  const title = entry.component === 'system/roles' && node.name === '角色管理'
    ? entry.title
    : node.name || entry.title
  return { id: node.id, title, path: entry.path, icon: findMenuIcon(node.icon)?.Icon ?? entry.icon, description: entry.description }
}

function resolveNode(node: NavigationMenu, context: NavContext): NavNode | null {
  const { skipped } = context
  if (!node.visible || node.status === 0) return null
  if (node.type === 'menu') {
    return resolveLeaf(node, context)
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
    .map((child) => resolveNode(child, context))
    .filter((child): child is NavNode => child !== null)

  if (children.length === 0) {
    return null
  }
  return { id: node.id, title: node.name, icon: findMenuIcon(node.icon)?.Icon ?? Folder, children }
}

/** 递归解析菜单树；目录不可点击，父级无合法子节点时整棵子树不渲染。 */
export function buildMenuNavDetailed(menus: NavigationMenu[], hasPermission?: (code: string) => boolean): NavBuildResult {
  if (!Array.isArray(menus)) {
    return { items: [], skipped: [] }
  }
  const context: NavContext = { seen: new Set(), skipped: [], hasPermission }
  const items: NavGroup[] = []

  for (const node of menus) {
    const resolved = resolveNode(node, context)
    if (resolved === null) {
      continue
    }
    // 顶层可能是单个页面（后端允许），包装为单页分组；目录直接成组
    items.push(isNavGroup(resolved)
      ? resolved
      : { id: resolved.id, title: resolved.title, icon: resolved.icon, children: [resolved] })
  }

  return { items, skipped: context.skipped }
}

export function buildMenuNav(menus: NavigationMenu[]): NavGroup[] {
  return buildMenuNavDetailed(menus).items
}

export function navigationLinks(nodes: NavNode[]): NavLeaf[] {
  return nodes.flatMap((node) => isNavGroup(node) ? navigationLinks(node.children) : [node])
}

export type MenuViewState = 'ok' | 'empty' | 'unmapped'

/**
 * 导航展示状态：
 * - ok：有可渲染菜单；
 * - empty：接口正常返回空菜单（当前 API 无法进一步区分“无绑定/正常空”）；
 * - unmapped：有菜单但没有任何可映射节点（组件/路径配置异常）。
 */
export function resolveMenuView(menus: MenuNode[], result: NavBuildResult): MenuViewState {
  if (menus.length === 0 || (result.items.length === 0 && result.skipped.length === 0)) {
    return 'empty'
  }
  return result.items.length === 0 ? 'unmapped' : 'ok'
}
