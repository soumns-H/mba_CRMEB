import { findRouteByPath, isNavGroup, ROUTE_REGISTRY, type NavGroup, type NavNode } from '../../app/routeRegistry'
import type { PermissionItem } from '../api/roles'

export const GRANT_LABELS: Record<string, string> = {
  'sys.role.bind_menu': '配置角色菜单',
  'sys.role.bind_permission': '分配角色权限',
}

interface MatrixRow {
  key: string
  label: string
  cells: Record<string, PermissionItem[]>
}

export interface MatrixGroup {
  icon?: NavGroup['icon']
  key: string
  label: string
  resources: MatrixRow[]
}

function resourceOf(code: string) {
  return code.slice(0, code.lastIndexOf('.'))
}

// 目录与页面沿用侧栏顺序。先匹配页面，再筛选，保证只搜到编辑等单项时也能定位原菜单。
export function buildPermissionMatrix(
  navigation: NavGroup[],
  permissions: PermissionItem[],
  keyword = '',
  showDeprecated = false,
) {
  const query = keyword.trim().toLowerCase()
  const groups: MatrixGroup[] = []
  const visible: PermissionItem[] = []
  const pages = new Map<string, MatrixRow>()
  const related = new Map<string, MatrixRow>()
  const other: MatrixGroup = { key: 'unassigned', label: '其他权限', resources: [] }

  const matches = (value: string) => value.toLowerCase().includes(query)
  const matchingRows = new Set<MatrixRow>()
  function addRow(group: MatrixGroup, key: string, label: string) {
    const row: MatrixRow = { key, label, cells: {} }
    group.resources.push(row)
    pages.set(key, row)
    if (matches(group.label) || matches(label)) matchingRows.add(row)
    return row
  }

  function visit(group: MatrixGroup, nodes: NavNode[], prefix = '') {
    for (const node of nodes) {
      if (isNavGroup(node)) {
        visit(group, node.children, prefix + node.title + ' / ')
        continue
      }
      const route = findRouteByPath(node.path)
      if (!route) continue
      const key = resourceOf(route.permission)
      if (pages.has(key)) continue
      const row = addRow(group, key, prefix + node.title)
      for (const code of route.relatedPermissions ?? []) related.set(code, row)
    }
  }

  for (const root of navigation) {
    const group: MatrixGroup = { key: root.id, label: root.title, icon: root.icon, resources: [] }
    visit(group, root.children)
    groups.push(group)
  }
  groups.push(other)

  for (const item of permissions) {
    if (item.is_deprecated && !showDeprecated) continue
    const key = resourceOf(item.code)
    const extra = related.get(item.code)
    let row = extra ?? pages.get(key)
    if (!row) {
      // 被隐藏、停用或尚未配置入口的权限仍应可见、可撤销。
      const route = ROUTE_REGISTRY.find((entry) => resourceOf(entry.permission) === key)
      row = addRow(other, key, route?.title ?? key)
    }
    if (!matchingRows.has(row) && ![item.code, item.name, GRANT_LABELS[item.code] ?? ''].some(matches)) continue

    const suffix = item.code.split('.').at(-1) ?? ''
    const action = !extra && ['read', 'create', 'update', 'delete'].includes(suffix) ? suffix : 'other'
    const cell = row.cells[action] ??= []
    cell.push(item)
    visible.push(item)
  }

  for (const group of groups) {
    group.resources = group.resources.filter((row) => Object.keys(row.cells).length > 0)
  }
  return { groups: groups.filter((group) => group.resources.length > 0), visible }
}
