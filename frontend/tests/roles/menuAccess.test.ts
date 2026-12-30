import { describe, expect, it } from 'vitest'
import { linkedMenus, sameSelection, syncMenuChanges } from '../../src/shared/roles/menuAccess'
import type { MenuTreeNode } from '../../src/shared/roles/roleUtils'

const users: MenuTreeNode = {
  id: '3', parent_id: '1', path: '/system/users', name: '用户管理', type: 'menu',
  component: 'system/users', permission_code: 'sys.user.read', sort: 1, status: 1, visible: true, children: [],
}
const directory: MenuTreeNode = {
  ...users, id: '1', parent_id: '0', path: '/system', name: '系统', type: 'directory',
  component: '', permission_code: null, children: [users],
}
const role = {
  id: '7', code: 'ops', name: '运营', remark: '', status: 1, is_super: false,
  menu_ids: ['8'], permission_codes: ['sys.user.read'],
}

describe('权限与菜单联动', () => {
  it('只匹配白名单中的有效页面，忽略自定义权限和不可用的父链', () => {
    expect([...linkedMenus([directory])]).toEqual([['3', 'sys.user.read']])
    for (const change of [{ status: 0 }, { visible: false }, { permission_code: 'sys.role.read' }]) {
      expect(linkedMenus([{ ...directory, ...change }]).size).toBe(0)
      expect(linkedMenus([{ ...directory, children: [{ ...users, ...change }] }]).size).toBe(0)
    }
    for (const change of [{ path: '/system/permissions' }, { component: 'unknown' }, { parent_id: '100' }]) {
      expect(linkedMenus([{ ...directory, children: [{ ...users, ...change }] }]).size).toBe(0)
    }
  })

  it('撤回修改恢复原有例外，不改变其他入口和排序无关的选中状态', () => {
    const links = linkedMenus([directory])
    const without = syncMenuChanges(links, role, ['8', '3'], role.permission_codes, [])
    expect(without).toEqual(['8'])
    expect(syncMenuChanges(links, role, without, [], role.permission_codes)).toEqual(['8'])
    const added = syncMenuChanges(links, { ...role, permission_codes: [] }, ['8'], [], role.permission_codes)
    expect(sameSelection(added, ['3', '8'])).toBe(true)
    expect(sameSelection(added, ['8'])).toBe(false)
  })
})
