import { Settings } from 'lucide-react'
import { describe, expect, it } from 'vitest'
import { buildMenuNav } from '../../src/app/routeRegistry'
import type { MenuOption } from '../../src/shared/api/roles'
import { buildMenuTree } from '../../src/shared/roles/roleUtils'
import { buildPermissionMatrix } from '../../src/shared/roles/permissionMatrix'

function folder(id: string, name: string, sort: number): MenuOption {
  return { id, name, parent_id: '0', type: 'directory', path: '/' + id, component: '',
    permission_code: null, sort, status: 1, visible: true }
}

function page(id: string, parent_id: string, name: string, component: string, sort = 1): MenuOption {
  return { ...folder(id, name, sort), type: 'menu', parent_id, path: '/' + component, component }
}

const members = page('9', '10', '微信会员', 'system/members')
const users = page('2', '1', '员工账号', 'system/users')
const roles = page('3', '1', '角色管理', 'system/roles', 2)
const sessions = page('7', '1', '在线会话', 'system/sessions', 3)
const system = { ...folder('1', '系统管理', 2), icon: 'settings' }
const membership = folder('10', '会员中心', 1)
const permissions = [
  'sys.session.read', 'sys.permission.read', 'auth.session.read', 'auth.session.revoke',
  'sys.user.create', 'sys.role.read', 'sys.user.read', 'sys.member.update', 'sys.member.read',
  'sys.legacy.read',
].map((code) => ({ code, module: code.split('.')[0], name: code, is_deprecated: code === 'sys.legacy.read' }))

function matrix(options: MenuOption[], keyword = '', showDeprecated = false) {
  return buildPermissionMatrix(buildMenuNav(buildMenuTree(options)), permissions, keyword, showDeprecated)
}
const options = [roles, members, sessions, users, system, membership]

describe('按侧栏导航展示角色权限', () => {
  it('同一 sys 模块根据目录和菜单排序，附加权限各显示一次', () => {
    const { groups, visible } = matrix(options)
    expect(groups.map((g) => [g.label, g.resources.map((row) => row.label)])).toEqual([
      ['会员中心', ['微信会员']], ['系统管理', ['员工账号', '权限与角色', '在线会话']],
    ])
    expect(groups[1].icon).toBe(Settings)
    expect(groups[1].resources[1].cells.other.map((i) => i.code)).toEqual(['sys.permission.read'])
    expect(groups[1].resources[2].cells.other.map((i) => i.code)).toEqual(['auth.session.read', 'auth.session.revoke'])
    expect(groups[1].resources[2].cells.read.map((i) => i.code)).toEqual(['sys.session.read'])
    expect(visible).toEqual(permissions.filter((p) => !p.is_deprecated))
  })

  it('移动、改名后按新目录搜索，按操作筛选也保留父级', () => {
    const moved = [system, membership, members, { ...users, parent_id: '10', name: '人员档案' }]
    const view = matrix(moved, '会员中心')
    expect(view.groups).toHaveLength(1)
    expect(view.visible.map((p) => p.code).sort()).toEqual([
      'sys.member.read', 'sys.member.update', 'sys.user.create', 'sys.user.read',
    ])
    expect(matrix(moved, '人员档案').visible).toHaveLength(2)
    const filtered = matrix(moved, 'SYS.USER.CREATE')
    expect(filtered.groups[0].label).toBe('会员中心')
    expect(filtered.groups[0].resources[0].label).toBe('人员档案')
    expect(filtered.visible).toHaveLength(1)
    expect(matrix(moved, '无结果').groups).toHaveLength(0)
  })

  it('隐藏或停用的分支不进入导航，未挂菜单的权限仍能检索和撤销', () => {
    const hidden = [{ ...system, status: 0 }, roles, { ...membership, visible: false }, members]
    const { groups, visible } = matrix(hidden, '', true)
    expect(groups.map((g) => g.label)).toEqual(['其他权限'])
    expect(visible).toEqual(permissions)
    expect(matrix(hidden, 'sys.legacy.read').visible).toHaveLength(0)
    expect(matrix(hidden, 'sys.legacy.read', true).visible).toHaveLength(1)
  })

  it('三级导航在二级行展示完整路径，重复入口不产生重复授权', () => {
    const directory = { ...folder('11', '客户', 1), parent_id: '10' }
    const result = matrix([membership, directory, { ...members, parent_id: '11' }, { ...members, id: '12', sort: 2 }], '客户')
    expect(result.groups[0].resources.map((row) => row.label)).toEqual(['客户 / 微信会员'])
    expect(result.visible).toHaveLength(2)
  })
})
