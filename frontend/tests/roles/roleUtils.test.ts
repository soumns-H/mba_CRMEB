import { describe, expect, it } from 'vitest'
import type { MenuOption, PermissionItem } from '../../src/shared/api/roles'
import { buildMenuTree, canTogglePermission, collectMenuIds, groupPermissions, toggleSelection, validateRoleForm } from '../../src/shared/roles/roleUtils'

const base = { code: 'ops', name: '运维', remark: '' }

describe('validateRoleForm', () => {
  it('创建时校验 code 格式', () => {
    expect(validateRoleForm({ ...base, code: 'Bad' }, false)).toContain('code')
    expect(validateRoleForm({ ...base, code: 'ok_code' }, false)).toBeNull()
  })

  it('编辑时忽略 code', () => {
    expect(validateRoleForm({ ...base, code: 'Bad' }, true)).toBeNull()
  })

  it('name/remark 边界', () => {
    expect(validateRoleForm({ ...base, name: '  ' }, false)).toContain('name')
    expect(validateRoleForm({ ...base, remark: 'a'.repeat(256) }, false)).toContain('remark')
  })
})

function option(overrides: Partial<MenuOption>): MenuOption {
  return {
    id: '1', parent_id: '0', type: 'menu', name: '菜单', path: '/x', component: 'x',
    permission_code: null, sort: 1, status: 1, visible: true, ...overrides,
  }
}

describe('buildMenuTree', () => {
  it('按父子关系建树并排序', () => {
    const tree = buildMenuTree([
      option({ id: '2', parent_id: '1', sort: 2 }),
      option({ id: '1', type: 'directory', sort: 1 }),
      option({ id: '3', parent_id: '1', sort: 1 }),
    ])
    expect(tree).toHaveLength(1)
    expect(tree[0]?.children.map((n) => n.id)).toEqual(['3', '2'])
    expect(collectMenuIds(tree)).toEqual(['1', '3', '2'])
  })

  it('父节点缺失时提升为根', () => {
    const tree = buildMenuTree([option({ id: '9', parent_id: '404' })])
    expect(tree.map((n) => n.id)).toEqual(['9'])
  })
})

describe('groupPermissions', () => {
  it('按模块分组并排序', () => {
    const items: PermissionItem[] = [
      { code: 'sys.role.read', name: 'b', module: 'sys', is_deprecated: false },
      { code: 'auth.me', name: 'a', module: 'auth', is_deprecated: false },
      { code: 'sys.user.read', name: 'c', module: 'sys', is_deprecated: true },
    ]
    const groups = groupPermissions(items)
    expect(groups.map((g) => g.module)).toEqual(['auth', 'sys'])
    expect(groups[1]?.items.map((i) => i.code)).toEqual(['sys.role.read', 'sys.user.read'])
  })
})

describe('toggleSelection', () => {
  it('添加与移除且不修改原数组', () => {
    const original = ['a']
    expect(toggleSelection(original, 'b')).toEqual(['a', 'b'])
    expect(toggleSelection(original, 'a')).toEqual([])
    expect(original).toEqual(['a'])
  })
})

describe('canTogglePermission', () => {
  const active = { code: 'sys.role.read', name: 'r', module: 'sys', is_deprecated: false }
  const deprecated = { code: 'sys.old.read', name: 'o', module: 'sys', is_deprecated: true }

  it('普通权限可勾选', () => {
    expect(canTogglePermission(active, [])).toBe(true)
  })

  it('未绑定的废弃权限不可勾选', () => {
    expect(canTogglePermission(deprecated, [])).toBe(false)
  })

  it('已绑定的废弃权限允许取消', () => {
    expect(canTogglePermission(deprecated, ['sys.old.read'])).toBe(true)
    expect(toggleSelection(['sys.old.read'], 'sys.old.read')).toEqual([])
  })
})
