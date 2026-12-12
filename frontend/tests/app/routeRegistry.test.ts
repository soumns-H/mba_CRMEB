import { describe, expect, it, vi } from 'vitest'
import type { MenuNode } from '../../src/shared/auth/authApi'
import {
  ROUTE_REGISTRY,
  buildMenuNav,
  findRouteByComponent,
  findRouteByPath,
} from '../../src/app/routeRegistry'

function menu(overrides: Partial<MenuNode>): MenuNode {
  return {
    id: '1',
    parent_id: '0',
    type: 'menu',
    name: '菜单',
    path: '/system/users',
    component: 'system/users',
    icon: '',
    sort: 1,
    visible: true,
    children: [],
    ...overrides,
  }
}

describe('routeRegistry', () => {
  it('四个合法 component 映射到固定 path / 页面权限', () => {
    const expected = [
      ['system/users', '/system/users', 'sys.user.read'],
      ['system/roles', '/system/roles', 'sys.role.read'],
      ['system/menus', '/system/menus', 'sys.menu.read'],
      ['system/permissions', '/system/permissions', 'sys.permission.read'],
    ]
    for (const [component, path, permission] of expected) {
      const entry = findRouteByComponent(component)
      expect(entry).not.toBeNull()
      expect(entry?.path).toBe(path)
      expect(entry?.permission).toBe(permission)
      expect(findRouteByPath(path)?.component).toBe(component)
    }
    expect(ROUTE_REGISTRY).toHaveLength(4)
  })

  it('未知 component 不映射', () => {
    expect(findRouteByComponent('system/unknown')).toBeNull()
    expect(findRouteByPath('/system/unknown')).toBeNull()
  })

  it('component 与 path 不一致时拒绝映射并告警', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const nav = buildMenuNav([menu({ path: '/hacked', component: 'system/users' })])

    expect(nav).toEqual([])
    expect(warn).toHaveBeenCalled()
    warn.mockRestore()
  })

  it('未知 component 跳过，不影响其他已授权菜单', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const nav = buildMenuNav([
      menu({ id: 'ok', path: '/system/roles', component: 'system/roles', name: '角色管理' }),
      menu({ id: 'bad', path: '/x', component: 'system/unknown' }),
    ])

    expect(nav).toHaveLength(1)
    expect(nav[0]?.children[0]).toMatchObject({ path: '/system/roles', title: '角色管理' })
    warn.mockRestore()
  })

  it('directory 生成不可点击分组，子菜单按树展示', () => {
    const nav = buildMenuNav([
      menu({
        id: 'root',
        type: 'directory',
        name: '系统管理',
        path: '/system',
        component: '',
        children: [
          menu({ id: 'u', name: '用户管理', path: '/system/users', component: 'system/users' }),
          menu({ id: 'r', name: '角色管理', path: '/system/roles', component: 'system/roles' }),
        ],
      }),
    ])

    expect(nav).toHaveLength(1)
    expect(nav[0]).toMatchObject({ title: '系统管理' })
    expect('path' in (nav[0] as object)).toBe(false)
    expect(nav[0]?.children.map((c) => c.title)).toEqual(['用户管理', '角色管理'])
  })

  it('目录下没有合法子菜单时不渲染空分组', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const nav = buildMenuNav([
      menu({ type: 'directory', name: '空目录', path: '/empty', component: '', children: [] }),
    ])
    expect(nav).toEqual([])
    warn.mockRestore()
  })

  it('空菜单返回空导航', () => {
    expect(buildMenuNav([])).toEqual([])
  })
})
