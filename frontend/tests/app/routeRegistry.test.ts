import { Folder, Settings, ShoppingCart, Users } from 'lucide-react'
import { findMenuIcon, MENU_ICONS } from '../../src/shared/menus/menuIcons'
import { describe, expect, it, vi } from 'vitest'
import type { MenuNode } from '../../src/shared/auth/authApi'
import {
  ROUTE_REGISTRY,
  buildMenuNav,
  buildMenuNavDetailed,
  findRouteByComponent,
  findRouteByPath,
  isNavGroup,
  navigationLinks,
  resolveMenuView,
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
  it('五个合法 component 映射到固定 path / 页面权限', () => {
    const expected = [
      ['system/users', '/system/users', 'sys.user.read'],
      ['system/roles', '/system/roles', 'sys.role.read'],
      ['system/menus', '/system/menus', 'sys.menu.read'],
      ['system/audit', '/system/audit', 'sys.audit.read'],
      ['system/sessions', '/system/sessions', 'sys.session.read'],
      ['system/members', '/system/members', 'sys.member.read'],
    ]
    for (const [component, path, permission] of expected) {
      const entry = findRouteByComponent(component)
      expect(entry).not.toBeNull()
      expect(entry?.path).toBe(path)
      expect(entry?.permission).toBe(permission)
      expect(findRouteByPath(path)?.component).toBe(component)
    }
    const paths = ROUTE_REGISTRY.map((route) => route.path)
    expect(new Set(paths).size).toBe(paths.length)
    expect(new Set(ROUTE_REGISTRY.map((route) => route.component)).size).toBe(paths.length)
    for (const reserved of ['/', '/login', '/change-password', '/system', '/system/permissions']) {
      expect(paths).not.toContain(reserved)
    }
  })

  it('旧的权限清单菜单入口合并后不再生成导航', () => {
    const nav = buildMenuNav([
      menu({ id: 'p', path: '/system/permissions', component: 'system/permissions', name: '权限清单' }),
    ])
    expect(nav).toEqual([])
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
    expect(nav[0]?.children[0]).toMatchObject({ path: '/system/roles', title: '权限与角色' })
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
    expect(nav[0]?.children.map((c) => c.title)).toEqual(['用户管理', '权限与角色'])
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

  it('递归解析三级目录（目录 → 目录 → 页面）', () => {
    const nav = buildMenuNav([
      menu({
        id: 'root',
        type: 'directory',
        name: '系统管理',
        path: '/system',
        component: '',
        children: [
          menu({
            id: 'sub',
            type: 'directory',
            name: '二级目录',
            path: '/system/sub',
            component: '',
            children: [
              menu({ id: 'page', name: '用户页面', path: '/system/users', component: 'system/users' }),
            ],
          }),
        ],
      }),
    ])

    expect(nav).toHaveLength(1)
    const sub = nav[0]?.children[0]
    expect(sub && isNavGroup(sub)).toBe(true)
    if (sub && isNavGroup(sub)) {
      expect(sub.title).toBe('二级目录')
      expect(sub.children[0]).toMatchObject({ path: '/system/users', title: '用户页面' })
    }
  })

  it('父目录无合法子节点时整棵子树隐藏', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const nav = buildMenuNav([
      menu({
        id: 'root',
        type: 'directory',
        name: '系统管理',
        path: '/system',
        component: '',
        children: [
          menu({ id: 'bad', type: 'directory', name: '空目录', path: '/system/empty', component: '', children: [] }),
        ],
      }),
    ])
    expect(nav).toEqual([])
    warn.mockRestore()
  })

  it('重复 path 去重并记录诊断', () => {
    const result = buildMenuNavDetailed([
      menu({ id: 'a', path: '/system/users', component: 'system/users' }),
      menu({ id: 'b', path: '/system/users', component: 'system/users', name: '重复' }),
    ])
    expect(result.items).toHaveLength(1)
    expect(result.skipped).toEqual([{ id: 'b', path: '/system/users', reason: 'duplicate' }])
  })

  it('未知组件与未知类型记录诊断', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const result = buildMenuNavDetailed([
      menu({ id: 'bad', path: '/x', component: 'system/unknown' }),
      menu({ id: 'odd', type: 'button', path: '/y', component: '' }),
    ])
    expect(result.items).toEqual([])
    expect(result.skipped.map((s) => s.reason)).toEqual(['unmapped', 'unknown_type'])
    warn.mockRestore()
  })

  it('children 非法时标记 malformed 并跳过', () => {
    const malformed = menu({ id: 'm', type: 'directory', path: '/m', component: '' })
    ;(malformed as unknown as { children: unknown }).children = null
    const result = buildMenuNavDetailed([malformed])
    expect(result.items).toEqual([])
    expect(result.skipped[0]?.reason).toBe('malformed')
  })

  it('菜单保留管理员自定义的名称和顺序', () => {
    const nav = buildMenuNav([
      menu({ id: 'first', name: '第一', path: '/system/users', component: 'system/users' }),
      menu({ id: 'second', name: '第二', path: '/system/roles', component: 'system/roles' }),
    ])
    expect(nav.map((g) => g.title)).toEqual(['第一', '第二'])
    expect(navigationLinks(nav).map((item) => item.title)).toEqual(['第一', '第二'])
  })

  it('工作台和侧栏共同排除隐藏目录、无页面权限和未绑定页面', () => {
    const menus = [
      menu({ id: 'hidden', type: 'directory', visible: false, children: [menu({ id: 'hidden-child' })] }),
      menu({ id: 'no-role', path: '/system/roles', component: 'system/roles' }),
      menu({ id: 'shown', type: 'directory', children: [
        menu({ id: 'session', path: '/system/sessions', component: 'system/sessions' }),
      ] }),
    ]
    const nav = buildMenuNavDetailed(menus, (code) => ['sys.user.read', 'sys.audit.read', 'sys.session.read'].includes(code))
    expect(nav.items.map(({ id }) => id)).toEqual(['shown'])
    expect(navigationLinks(nav.items).map(({ id }) => id)).toEqual(['session'])
    expect(resolveMenuView(menus, buildMenuNavDetailed(menus, () => false))).toBe('empty')
  })

  it('区分空菜单与数据无法映射', () => {
    const empty = buildMenuNavDetailed([])
    expect(resolveMenuView([], empty)).toBe('empty')

    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)
    const menus = [menu({ id: 'bad', path: '/x', component: 'system/unknown' })]
    const unmapped = buildMenuNavDetailed(menus)
    expect(resolveMenuView(menus, unmapped)).toBe('unmapped')
    warn.mockRestore()

    const ok = buildMenuNavDetailed([menu({ component: 'system/users' })])
    expect(resolveMenuView([menu({ component: 'system/users' })], ok)).toBe('ok')
  })
})

describe('导航图标', () => {
  it('当前目录、子目录和菜单使用对应的图标，工作台与搜索共用导航图标', () => {
    const nav = buildMenuNav([menu({
      id: 'root', type: 'directory', icon: 'settings',
      children: [menu({
        id: 'sub', type: 'directory', icon: 'users',
        children: [menu({ icon: 'shopping-cart' })],
      })],
    })])
    expect(nav[0].icon).toBe(Settings)
    expect(nav[0].children[0].icon).toBe(Users)
    expect(navigationLinks(nav)[0].icon).toBe(ShoppingCart)
  })

  it('旧标识可解析，未登记的图标保持原页面和目录的默认图标', () => {
    expect(new Set(MENU_ICONS.map((icon) => icon.key)).size).toBe(MENU_ICONS.length)
    for (const key of ['roles', 'menus', 'members', 'users', 'audit', 'sessions']) {
      expect(findMenuIcon(key)).toBeDefined()
    }
    const nav = buildMenuNav([menu({
      id: 'root', type: 'directory', icon: '', children: [menu({ icon: 'unknown' })],
    })])
    expect(nav[0].icon).toBe(Folder)
    expect(navigationLinks(nav)[0].icon).toBe(Users)
  })
})
