import type {
  MenuComponentOption,
  MenuItem,
  MenuOptions,
  MenuWritePayload,
} from '../api/menus'

export interface MenuFilters {
  keyword: string
  type: '' | 'directory' | 'menu'
  status: '' | 0 | 1
}

export interface MenuRow {
  menu: MenuItem
  depth: number
  hasChildren: boolean
}

export interface MenuFormValues {
  type: 'directory' | 'menu'
  parentId: string
  name: string
  path: string
  component: string
  icon: string
  sort: string
  permissionCode: string
  visible: boolean
  status: number
}

function passesTypeStatus(menu: MenuItem, filters: MenuFilters): boolean {
  if (filters.type !== '' && menu.type !== filters.type) {
    return false
  }
  if (filters.status !== '' && menu.status !== filters.status) {
    return false
  }
  return true
}

function matchesKeyword(menu: MenuItem, keyword: string): boolean {
  const value = keyword.trim().toLowerCase()
  return value === ''
    || menu.name.toLowerCase().includes(value)
    || menu.path.toLowerCase().includes(value)
}

/**
 * 过滤树：
 * - 类型/状态对每个节点独立生效；
 * - 关键词命中父节点时，保留其完整子树（子树仍受类型/状态约束）；
 * - 子节点命中时保留父链作为上下文；
 * - 父链不作为筛选命中，不继承关键词匹配。
 */
export function filterMenuTree(nodes: MenuItem[], filters: MenuFilters): MenuItem[] {
  return filterNodes(nodes, filters, false)
}

function filterNodes(nodes: MenuItem[], filters: MenuFilters, keywordInherited: boolean): MenuItem[] {
  const keyword = filters.keyword.trim().toLowerCase()
  const result: MenuItem[] = []
  for (const node of nodes) {
    const keywordOk = keywordInherited || keyword === '' || matchesKeyword(node, keyword)
    const typeStatusOk = passesTypeStatus(node, filters)
    const children = filterNodes(node.children, filters, keywordOk)
    if (keywordOk && typeStatusOk) {
      result.push({ ...node, children })
    } else if (children.length > 0) {
      // 仅作为子节点命中的父链上下文
      result.push({ ...node, children })
    }
  }
  return result
}

/** 展平可见行；filtering=true 时忽略折叠状态，展示全部命中节点。 */
export function flattenVisible(
  nodes: MenuItem[],
  expanded: Set<string>,
  filtering: boolean,
  depth = 1,
): MenuRow[] {
  const rows: MenuRow[] = []
  for (const menu of nodes) {
    const hasChildren = menu.children.length > 0
    rows.push({ menu, depth, hasChildren })
    if (hasChildren && (filtering || expanded.has(menu.id))) {
      rows.push(...flattenVisible(menu.children, expanded, filtering, depth + 1))
    }
  }
  return rows
}

export interface DirectoryOption {
  id: string
  name: string
  depth: number
}

export function directoryOptions(nodes: MenuItem[], depth = 1): DirectoryOption[] {
  const options: DirectoryOption[] = []
  for (const node of nodes) {
    if (node.type === 'directory') {
      options.push({ id: node.id, name: node.name, depth })
      options.push(...directoryOptions(node.children, depth + 1))
    }
  }
  return options
}

/** 自身及后代 ID（用于编辑时排除父节点候选）。 */
export function subtreeIds(menu: MenuItem): Set<string> {
  const ids = new Set<string>([menu.id])
  for (const child of menu.children) {
    for (const id of subtreeIds(child)) {
      ids.add(id)
    }
  }
  return ids
}

export function findMenu(nodes: MenuItem[], id: string): MenuItem | null {
  for (const node of nodes) {
    if (node.id === id) {
      return node
    }
    const found = findMenu(node.children, id)
    if (found !== null) {
      return found
    }
  }
  return null
}

/** 父节点候选：仅目录，深度 ≤2；编辑时排除自身及后代。 */
export function parentCandidates(nodes: MenuItem[], excludeId?: string): DirectoryOption[] {
  const excluded = excludeId === undefined ? new Set<string>() : subtreeIds(findMenu(nodes, excludeId) ?? {
    id: excludeId,
    parent_id: '0',
    type: 'directory',
    name: '',
    path: '',
    component: '',
    icon: '',
    sort: 0,
    permission_code: null,
    status: 1,
    visible: true,
    children: [],
  })
  return directoryOptions(nodes)
    .filter((option) => option.depth <= 2 && !excluded.has(option.id))
}

const PATH_PATTERN = /^\/[a-z0-9_-]+(\/[a-z0-9_-]+)*$/

export function validateMenuForm(
  values: MenuFormValues,
  options: MenuOptions,
  tree: MenuItem[] = [],
  editingId?: string,
): string | null {
  if (values.name.trim() === '') {
    return '请输入菜单名称'
  }
  if (values.name.trim().length > 64) {
    return '名称不得超过 64 字符'
  }
  if (values.parentId === '') {
    return '请选择上级目录'
  }
  if (values.type === 'menu' && values.parentId === '0') {
    return '菜单必须挂在目录下'
  }
  if (tree.length > 0) {
    if (values.parentId === '0') {
      if (values.type !== 'directory') {
        return '根节点只允许目录'
      }
    } else {
      const candidates = parentCandidates(tree, editingId)
      if (!candidates.some((option) => option.id === values.parentId)) {
        return '上级目录无效或层级超过三层'
      }
    }
  }
  if (values.type === 'menu' && values.component === '') {
    return '请选择组件'
  }
  if (values.type === 'directory' && values.component !== '') {
    return '目录不能设置组件'
  }
  if (values.type === 'directory' && values.permissionCode !== '') {
    return '目录不能关联权限码'
  }

  const path = values.path.trim()
  if (path.length > 128 || !PATH_PATTERN.test(path)) {
    return '路径必须为 / 开头的小写路径'
  }
  if (values.type === 'menu') {
    const component = options.components.find((item) => item.component === values.component)
    if (component === undefined || component.path !== path) {
      return '组件与路径不匹配'
    }
  }
  if (values.icon.trim().length > 64) {
    return '图标不得超过 64 字符'
  }
  if (!/^[0-9]{1,4}$/.test(values.sort.trim())) {
    return '排序必须为 0–9999 的整数'
  }
  if (values.permissionCode !== ''
    && !options.permission_codes.some((item) => item.code === values.permissionCode)) {
    return '权限码不在可用列表中'
  }
  return null
}

export function toWritePayload(values: MenuFormValues, editing = false): MenuWritePayload {
  return {
    type: values.type,
    name: values.name.trim(),
    path: values.path.trim(),
    component: values.type === 'directory' ? '' : values.component,
    icon: values.icon.trim(),
    sort: Number(values.sort),
    parent_id: values.parentId,
    permission_code: values.permissionCode === '' ? null : values.permissionCode,
    visible: values.visible,
    status: values.status,
    ...(editing ? {} : {}),
  }
}

export function validateComponentPath(
  component: string,
  components: MenuComponentOption[],
): string | null {
  const found = components.find((item) => item.component === component)
  return found === undefined ? null : found.path
}
