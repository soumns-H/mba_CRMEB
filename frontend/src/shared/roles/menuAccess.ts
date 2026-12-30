import { findRouteByComponent } from '../../app/routeRegistry'
import type { RoleDetail } from '../api/roles'
import type { MenuTreeNode } from './roleUtils'

export function sameSelection(left: string[], right: string[]) {
  const selected = new Set(left)
  return left.length === right.length && right.every((id) => selected.has(id))
}

/**
 * 仅联动可见、已启用且与页面注册表一致的入口。父目录由后端补齐。
 * 自定义门槛、旧版入口或隐藏分支保留人工配置。不会从菜单反向授予权限。
 */
export function linkedMenus(tree: MenuTreeNode[]): Map<string, string> {
  const result = new Map<string, string>()
  function visit(nodes: MenuTreeNode[], parentId: string) {
    for (const node of nodes) {
      if (!node.visible || node.status !== 1 || node.parent_id !== parentId) continue
      if (node.type === 'directory') {
        if (!node.permission_code) visit(node.children, node.id)
        continue
      }
      const route = findRouteByComponent(node.component)
      if (node.type !== 'menu' || !route || route.path !== node.path) continue
      if (node.permission_code && node.permission_code !== route.permission) continue
      result.set(node.id, route.permission)
    }
  }
  visit(tree, '0')
  return result
}

/** 以打开角色时的绑定为基准，撤销查看权限改动时也恢复该入口原有的例外设置。 */
export function syncMenuChanges(
  links: Map<string, string>,
  original: RoleDetail,
  menus: string[],
  before: string[],
  after: string[],
): string[] {
  const next = new Set(menus)
  for (const [id, permission] of links) {
    const enabled = after.includes(permission)
    if (enabled === before.includes(permission)) continue
    const restore = enabled === original.permission_codes.includes(permission)
    if (restore ? original.menu_ids.includes(id) : enabled) next.add(id)
    else next.delete(id)
  }
  return [...next]
}
