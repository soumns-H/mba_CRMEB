import { describe, expect, it } from 'vitest'
import type { AuthorizedClient } from '../../src/shared/api/authorizedClient'
import type { MenuItem, MenuOptions } from '../../src/shared/api/menus'
import { createMenusApi } from '../../src/shared/api/menus'
import {
  directoryOptions,
  filterMenuTree,
  flattenVisible,
  parentCandidates,
  subtreeIds,
  toWritePayload,
  validateMenuForm,
} from '../../src/shared/menus/menuUtils'

function node(overrides: Partial<MenuItem>): MenuItem {
  return {
    id: '1', parent_id: '0', type: 'menu', name: '菜单', path: '/system/users',
    component: 'system/users', icon: '', sort: 1, permission_code: null,
    status: 1, visible: true, children: [], ...overrides,
  }
}

const root = node({
  id: 'r', type: 'directory', name: '系统管理', path: '/system', component: '',
  children: [
    node({ id: 'u', name: '用户管理', parent_id: 'r', path: '/system/users', component: 'system/users' }),
    node({
      id: 'sub', type: 'directory', name: '二级目录', parent_id: 'r', path: '/system/sub', component: '',
      children: [node({ id: 'p', name: '权限清单', parent_id: 'sub', path: '/system/permissions', component: 'system/permissions' })],
    }),
  ],
})

const options: MenuOptions = {
  components: [
    { component: 'system/users', path: '/system/users', label: '用户管理' },
    { component: 'system/permissions', path: '/system/permissions', label: '权限清单' },
  ],
  permission_codes: [{ code: 'sys.user.read', name: '查看用户', module: 'sys' }],
}

const form = (overrides: Partial<Parameters<typeof validateMenuForm>[0]> = {}) => ({
  type: 'menu' as const, parentId: 'r', name: '用户管理', path: '/system/users',
  component: 'system/users', icon: '', sort: '1', permissionCode: '', visible: true, status: 1,
  ...overrides,
})

describe('menus api', () => {
  it('使用约定路径与请求体', async () => {
    const calls: Array<{ method: string; path: string; options?: unknown }> = []
    const client = {
      get: async (path: string, opts?: unknown) => { calls.push({ method: 'GET', path, options: opts }); return { list: [] } },
      post: async (path: string, opts?: unknown) => { calls.push({ method: 'POST', path, options: opts }); return {} },
      put: async (path: string, opts?: unknown) => { calls.push({ method: 'PUT', path, options: opts }); return {} },
      del: async (path: string, opts?: unknown) => { calls.push({ method: 'DELETE', path, options: opts }); return null },
    } as unknown as AuthorizedClient
    const api = createMenusApi(client)
    await api.list()
    await api.get('7')
    await api.options()
    await api.create({ ...toWritePayload(form()) })
    await api.update('7', { name: '新名称' })
    await api.updateStatus('7', 0)
    await api.remove('7')
    expect(calls.map((c) => `${c.method} ${c.path}`)).toEqual([
      'GET /system/menus',
      'GET /system/menus/7',
      'GET /system/menu-options',
      'POST /system/menus',
      'PUT /system/menus/7',
      'PUT /system/menus/7/status',
      'DELETE /system/menus/7',
    ])
  })
})

describe('menu tree utils', () => {
  it('三层树展平与展开收起', () => {
    const all = flattenVisible([root], new Set(['r', 'sub']), false)
    expect(all.map((row) => row.menu.id)).toEqual(['r', 'u', 'sub', 'p'])
    const collapsed = flattenVisible([root], new Set(['r']), false)
    expect(collapsed.map((row) => row.menu.id)).toEqual(['r', 'u', 'sub'])
  })

  it('搜索保留命中节点与父链，过滤时自动展开', () => {
    const filtered = filterMenuTree([root], { keyword: '权限', type: '', status: '' })
    expect(filtered[0]?.id).toBe('r')
    expect(filtered[0]?.children[0]?.id).toBe('sub')
    const rows = flattenVisible(filtered, new Set(), true)
    expect(rows.map((row) => row.menu.id)).toEqual(['r', 'sub', 'p'])
  })

  it('类型和状态筛选', () => {
    expect(filterMenuTree([root], { keyword: '', type: 'menu', status: '' })[0]?.children.map((c) => c.id)).toEqual(['u', 'sub'])
    expect(filterMenuTree([root], { keyword: '', type: '', status: 0 })).toEqual([])
  })

  it('目录筛选不显示菜单节点，状态筛选不显示相反状态', () => {
    const dirs = filterMenuTree([root], { keyword: '', type: 'directory', status: '' })
    const rows = flattenVisible(dirs, new Set(['r', 'sub']), true)
    expect(rows.every((row) => row.menu.type === 'directory')).toBe(true)
    expect(rows.map((row) => row.menu.id)).toEqual(['r', 'sub'])

    const disabled = node({
      id: 'off', name: '停用菜单', status: 0, parent_id: 'r', path: '/system/off', component: 'system/users',
    })
    const withOff = { ...root, children: [root.children[0], disabled] }
    const enabled = filterMenuTree([withOff], { keyword: '', type: '', status: 1 })
    expect(enabled[0]?.children.map((c) => c.id)).toEqual(['u'])
  })

  it('关键词命中父节点保留完整子树', () => {
    const result = filterMenuTree([root], { keyword: '系统管理', type: '', status: '' })
    const rows = flattenVisible(result, new Set(), true)
    expect(rows.map((row) => row.menu.id)).toEqual(['r', 'u', 'sub', 'p'])
  })

  it('多条件组合：关键词父命中 + 类型筛选仍逐节点约束', () => {
    const result = filterMenuTree([root], { keyword: '系统管理', type: 'menu', status: '' })
    const rows = flattenVisible(result, new Set(), true)
    expect(rows.filter((row) => row.menu.type === 'menu').map((row) => row.menu.id)).toEqual(['u', 'p'])
    expect(rows.every((row) => row.menu.type === 'menu' || row.menu.id === 'r' || row.menu.id === 'sub')).toBe(true)
  })

  it('父节点候选排除自身与后代，深度不超过三层', () => {
    const ids = subtreeIds(root)
    expect(ids.has('r')).toBe(true)
    const candidates = parentCandidates([root], 'r')
    expect(candidates.map((c) => c.id)).not.toContain('r')
    expect(candidates.map((c) => c.id)).not.toContain('sub')
    expect(directoryOptions([root]).map((c) => c.id)).toEqual(['r', 'sub'])
  })
})

describe('menu form validation', () => {
  it('合法菜单通过', () => {
    expect(validateMenuForm(form(), options)).toBeNull()
  })
  it('根节点菜单、组件与目录规则', () => {
    expect(validateMenuForm(form({ parentId: '0' }), options)).toContain('目录下')
    expect(validateMenuForm(form({ type: 'directory', parentId: '0', component: 'system/users', path: '/x' }), options)).toContain('目录不能设置组件')
    expect(validateMenuForm(form({ type: 'directory', parentId: '0', component: '', permissionCode: 'sys.user.read', path: '/x' }), options)).toContain('目录不能关联权限码')
  })
  it('组件路径必须匹配', () => {
    expect(validateMenuForm(form({ component: 'system/permissions' }), options)).toContain('组件与路径不匹配')
  })
  it('路径、排序、权限码', () => {
    expect(validateMenuForm(form({ path: '/Bad' }), options)).toContain('路径')
    expect(validateMenuForm(form({ sort: 'x' }), options)).toContain('排序')
    expect(validateMenuForm(form({ permissionCode: 'bad.code' }), options)).toContain('权限码')
  })

  it('父目录有效性、自身与后代排除', () => {
    expect(validateMenuForm(form({ parentId: '' }), options, [root])).toContain('请选择上级目录')
    expect(validateMenuForm(form({ parentId: '999' }), options, [root])).toContain('上级目录无效')
    expect(validateMenuForm(form({ parentId: 'u' }), options, [root])).toContain('上级目录无效')
    expect(validateMenuForm(form({ type: 'directory', parentId: '0', path: '/new', component: '' }), options, [root])).toBeNull()
    expect(validateMenuForm(form({ parentId: 'sub' }), options, [root], 'r')).toContain('上级目录无效')
    const deep = node({
      id: 'd1', type: 'directory', path: '/d1', component: '',
      children: [node({
        id: 'd2', type: 'directory', path: '/d1/d2', component: '',
        children: [node({
          id: 'd3', type: 'directory', path: '/d1/d2/d3', component: '',
          children: [node({ id: 'd4', type: 'directory', path: '/d1/d2/d3/d4', component: '' })],
        })],
      })],
    })
    expect(validateMenuForm(form({ parentId: 'd4', path: '/x', permissionCode: '' }), options, [deep])).toContain('上级目录无效')
  })
})
