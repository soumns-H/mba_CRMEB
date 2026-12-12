import type { MenuOption, PermissionItem } from '../api/roles'

export interface RoleFormInput {
  code: string
  name: string
  remark: string
}

/** 前端预校验；服务端仍是最终校验方。 */
export function validateRoleForm(input: RoleFormInput, isEdit: boolean): string | null {
  if (!isEdit && !/^[a-z][a-z0-9_]{2,31}$/.test(input.code)) {
    return 'code 必须为 3–32 位小写字母/数字/下划线，且以字母开头'
  }
  const name = input.name.trim()
  if (name === '' || name.length > 64) {
    return 'name 长度必须为 1–64'
  }
  if (input.remark.length > 255) {
    return 'remark 不得超过 255 字符'
  }
  return null
}

export interface MenuTreeNode extends MenuOption {
  children: MenuTreeNode[]
}

/** 完整菜单目录 → 树；父节点缺失的节点提升为根，避免数据异常导致整棵树消失。 */
export function buildMenuTree(options: MenuOption[]): MenuTreeNode[] {
  const nodes = new Map<string, MenuTreeNode>()
  for (const option of options) {
    nodes.set(option.id, { ...option, children: [] })
  }

  const roots: MenuTreeNode[] = []
  for (const node of nodes.values()) {
    const parent = node.parent_id !== '0' ? nodes.get(node.parent_id) : undefined
    if (parent) {
      parent.children.push(node)
    } else {
      roots.push(node)
    }
  }

  const sort = (list: MenuTreeNode[]): void => {
    list.sort((a, b) => (a.sort === b.sort ? Number(a.id) - Number(b.id) : a.sort - b.sort))
    list.forEach((node) => sort(node.children))
  }
  sort(roots)

  return roots
}

export interface PermissionGroup {
  module: string
  items: PermissionItem[]
}

export function groupPermissions(items: PermissionItem[]): PermissionGroup[] {
  const map = new Map<string, PermissionItem[]>()
  for (const item of items) {
    const list = map.get(item.module) ?? []
    list.push(item)
    map.set(item.module, list)
  }

  return [...map.entries()]
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([module, list]) => ({
      module,
      items: [...list].sort((a, b) => a.code.localeCompare(b.code)),
    }))
}

/** 切换集合成员（返回新数组，保持稳定顺序）。 */
export function toggleSelection(list: string[], id: string): string[] {
  return list.includes(id) ? list.filter((item) => item !== id) : [...list, id]
}

/** 废弃权限：已选中的允许取消，未选中的禁止勾选。 */
export function canTogglePermission(item: PermissionItem, selected: string[]): boolean {
  return !item.is_deprecated || selected.includes(item.code)
}

/** 菜单树全选/取消的扁平 id 收集。 */
export function collectMenuIds(nodes: MenuTreeNode[]): string[] {
  const ids: string[] = []
  const walk = (list: MenuTreeNode[]): void => {
    for (const node of list) {
      ids.push(node.id)
      walk(node.children)
    }
  }
  walk(nodes)
  return ids
}
