// @vitest-environment jsdom
import { act, type ReactNode } from 'react'
import { createRoot, type Root } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SystemMembersPage from '../src/pages/system/SystemMembersPage'
import { membersApi } from '../src/shared/api/members'
import { assetsApi } from '../src/shared/api/memberAssets'
import PointsOrdersPage from '../src/pages/marketing/PointsOrdersPage'
import { ordersApi, type Order } from '../src/shared/api/pointsOrders'
import CouponsPage from '../src/pages/marketing/CouponsPage'
import { couponsApi } from '../src/shared/api/coupons'
import SystemMenusPage from '../src/pages/system/SystemMenusPage'
import { menusApi } from '../src/shared/api/menus'
import SystemRolesPage from '../src/pages/system/SystemRolesPage'
import SystemUsersPage from '../src/pages/system/SystemUsersPage'
import { rolesApi } from '../src/shared/api/roles'
import { usersApi } from '../src/shared/api/users'
import { AuthContext } from '../src/shared/auth/authContext'

let root: Root
let host: HTMLDivElement

beforeEach(() => {
  vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true)
  vi.useFakeTimers()
  host = document.body.appendChild(document.createElement('div'))
  root = createRoot(host)
})

afterEach(() => {
  act(() => root.unmount())
  host.remove()
  vi.restoreAllMocks()
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

async function mount(page: ReactNode, permissions: string[]) {
  const auth = {
    user: { id: '1', username: 'me', nickname: '', must_change_password: false },
    status: 'authenticated' as const, permissions, menus: [], error: null,
    hasPermission: (code: string) => permissions.includes(code),
    reload: vi.fn().mockResolvedValue(true),
    login: vi.fn(), logout: vi.fn(), resetAuth: vi.fn(), changePassword: vi.fn(),
  }
  act(() => root.render(<AuthContext.Provider value={auth}>{page}</AuthContext.Provider>))
  await act(async () => { await vi.advanceTimersByTimeAsync(0) })
  return auth
}

function button(name: string) {
  const node = Array.from(host.querySelectorAll('button')).find((item) => item.textContent === name)
  if (!node) throw new Error(`未找到按钮 ${name}`)
  return node
}

async function click(target: string | HTMLElement) {
  await act(async () => { (typeof target === 'string' ? button(target) : target).click() })
}

function fill(selector: string, value: string) {
  const input = host.querySelector<HTMLInputElement>(selector)!
  act(() => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, value)
    input.dispatchEvent(new Event('input', { bubbles: true }))
  })
}

describe('用户管理', () => {
  const users = ['me', 'alice', 'bob', 'carol'].map((username, i) => ({
    id: String(i + 1), username, nickname: '', status: i === 3 ? 0 : 1, must_change_password: false, role_count: 0,
  }))
  const account = (name: string) => host.querySelector<HTMLInputElement>(`input[aria-label="选择 ${name}"]`)!

  beforeEach(() => {
    vi.spyOn(usersApi, 'list').mockImplementation(async ({ page = 1 }) => ({
      page, page_size: 20, total: 21, list: page === 1 ? users : [{ ...users[1], id: '21', username: 'last' }],
    }))
  })

  it('只读账号没有无效的批量控件，详情加载失败仍能关闭', async () => {
    vi.spyOn(usersApi, 'get').mockRejectedValue(new Error('offline'))
    await mount(<SystemUsersPage />, [])
    expect(host.querySelector('input[type=checkbox]')).toBeNull()
    await click(host.querySelector<HTMLButtonElement>('tbody button')!)
    expect(host.querySelector('.dialog [role=alert]')).toBeTruthy()
    await click('关闭')
    expect(host.querySelector('.dialog')).toBeNull()
  })

  it('内置 admin 不可单独禁用，也不会被全选后批量停用', async () => {
    const admin = { ...users[1], username: 'admin' }
    vi.mocked(usersApi.list).mockResolvedValue({ page: 1, page_size: 20, total: 2, list: [admin, users[2]] })
    const update = vi.spyOn(usersApi, 'updateStatus').mockResolvedValue({ ...users[2], role_ids: [] })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    await mount(<SystemUsersPage />, ['sys.user.disable'])
    expect(account('admin').disabled).toBe(true)
    expect(account('admin').closest('tr')?.querySelector('.row-actions')?.textContent).not.toContain('禁用')
    await click(host.querySelector<HTMLInputElement>('[aria-label="全选当前页"]')!)
    await click('批量停用')
    expect(update.mock.calls).toEqual([[users[2].id, 0]])
  })

  it('筛选与翻页均清空选择，批量操作仅提交当前页', async () => {
    const update = vi.spyOn(usersApi, 'updateStatus').mockResolvedValue({ ...users[1], role_ids: [] })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    await mount(<SystemUsersPage />, ['sys.user.disable'])
    await click(account('alice'))
    fill('.toolbar input', 'alice')
    expect(host.querySelector('.bulk-bar')).toBeNull()
    await act(async () => { await vi.advanceTimersByTimeAsync(300) })
    await click(account('alice'))
    await click('下一页')
    expect(host.querySelector('.bulk-bar')).toBeNull()
    await click(account('last'))
    await click('批量停用')
    expect(update.mock.calls).toEqual([['21', 0]])
  })

  it('管理员修改当前账号的角色后同步刷新本人的权限和导航', async () => {
    vi.spyOn(usersApi, 'get').mockResolvedValue({ ...users[0], role_ids: [] })
    vi.spyOn(usersApi, 'roleOptions').mockResolvedValue({
      list: [{ id: '9', code: 'ops', name: '运营', status: 1, is_super: false }],
    })
    vi.spyOn(usersApi, 'updateRoles').mockResolvedValue({ ...users[0], role_ids: ['9'] })
    const auth = await mount(<SystemUsersPage />, ['sys.user.assign_role'])
    await click('分配角色')
    await click(host.querySelector<HTMLInputElement>('.role-option-list input')!)
    await click('保存角色')
    expect(usersApi.updateRoles).toHaveBeenCalledWith('1', ['9'])
    expect(host.querySelector('.dialog')).toBeNull()
    expect(auth.reload).toHaveBeenCalledTimes(1)
  })

  it('跳过当前用户及无需改变状态的用户，部分失败时刷新列表并保留失败项', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValue(true)
    const update = vi.spyOn(usersApi, 'updateStatus')
      .mockResolvedValueOnce({ ...users[1], status: 0, role_ids: [] })
      .mockRejectedValueOnce(new Error('failed'))
    await mount(<SystemUsersPage />, ['sys.user.disable'])
    await click(host.querySelector<HTMLInputElement>('[aria-label="全选当前页"]')!)
    await click('批量停用')
    expect(update).not.toHaveBeenCalled()
    await click('批量停用')
    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('2 个用户'))
    expect(update.mock.calls).toEqual([['2', 0], ['3', 0]])
    expect(usersApi.list).toHaveBeenCalledTimes(2)
    expect(account('bob').checked).toBe(true)
    expect(account('alice').checked).toBe(false)
    expect(host.querySelector('.form-error')?.textContent).toContain('bob')
    expect(host.querySelector('.form-success')?.textContent).toContain('停用 1 个用户')
  })
})

describe('权限与角色', () => {
  const role = {
    id: '7', code: 'ops', name: '运营', remark: '', status: 1, is_super: false,
    menu_ids: [], permission_codes: ['sys.menu.read'],
  }
  const permissions = [
    { code: 'sys.menu.read', name: '查看菜单', module: 'sys', is_deprecated: false },
    { code: 'sys.user.disable', name: '禁用用户', module: 'sys', is_deprecated: false },
    { code: 'sys.user.legacy', name: '旧功能', module: 'sys', is_deprecated: true },
  ]
  beforeEach(() => {
    vi.spyOn(rolesApi, 'list').mockResolvedValue({ list: [role], page: 1, page_size: 20, total: 1 })
    vi.spyOn(rolesApi, 'get').mockResolvedValue(role)
    vi.spyOn(rolesApi, 'permissionOptions').mockResolvedValue({ list: permissions })
    vi.spyOn(rolesApi, 'updatePermissions').mockImplementation(async (_, codes) => ({ ...role, permission_codes: codes }))
  })

  const entry = {
    id: '2', parent_id: '0', type: 'menu', name: '菜单管理', path: '/system/menus', component: 'system/menus',
    permission_code: 'sys.menu.read', status: 1, visible: true, sort: 1,
  }
  const bindBoth = ['sys.role.bind_permission', 'sys.role.bind_menu']
  const open = async (grants = bindBoth) => {
    const auth = await mount(<SystemRolesPage />, grants)
    await act(async () => { await vi.advanceTimersByTimeAsync(0) })
    return auth
  }

  it('首次打开即展示权限，联动查看权限一次保存，提交失败可重试', async () => {
    vi.mocked(rolesApi.get).mockResolvedValue({ ...role, permission_codes: [] })
    vi.spyOn(rolesApi, 'menuOptions').mockResolvedValue({ list: [entry] })
    const combined = vi.spyOn(rolesApi, 'updateAccess').mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValue({ ...role, menu_ids: ['2'] })
    const auth = await open()
    expect(rolesApi.get).toHaveBeenCalledTimes(1)
    expect(button('保存权限').disabled).toBe(true)
    await click(host.querySelector<HTMLInputElement>('.perm-group input')!)
    expect(host.querySelector('.role-custom-head')?.textContent).toContain('已选 1 项')
    await click('保存权限')
    expect(combined).toHaveBeenCalledWith('7', ['sys.menu.read'], ['2'])
    expect(rolesApi.updatePermissions).not.toHaveBeenCalled()
    expect(auth.reload).not.toHaveBeenCalled()
    expect(button('保存权限').disabled).toBe(false)
    await click('保存权限')
    expect(auth.reload).toHaveBeenCalledTimes(1)
    expect(button('保存权限').disabled).toBe(true)
  })

  it('既有隐藏入口不会被无关权限覆盖，允许单独补齐', async () => {
    vi.spyOn(rolesApi, 'menuOptions').mockResolvedValue({ list: [entry] })
    const update = vi.spyOn(rolesApi, 'updateMenus').mockResolvedValue({ ...role, menu_ids: ['2'] })
    await open()
    await click('全选当前')
    expect(host.querySelector('.role-custom-head')?.textContent).toContain('补齐 1 个入口')
    await click('保存权限')
    expect(rolesApi.updatePermissions).toHaveBeenCalledWith('7', ['sys.menu.read', 'sys.user.disable'])
    expect(update).not.toHaveBeenCalled()
    await click('补齐 1 个入口')
    await click('保存权限')
    expect(update).toHaveBeenCalledWith('7', ['2'])
  })

  it('只有菜单授权能力时仅加载和写入菜单', async () => {
    vi.spyOn(rolesApi, 'menuOptions').mockResolvedValue({ list: [entry] })
    const update = vi.spyOn(rolesApi, 'updateMenus').mockResolvedValue({ ...role, menu_ids: ['2'] })
    await open(['sys.role.bind_menu'])
    expect(rolesApi.permissionOptions).not.toHaveBeenCalled()
    await click(host.querySelector<HTMLInputElement>('.role-menu-tree input')!)
    await click('保存菜单')
    expect(update).toHaveBeenCalledWith('7', ['2'])
    expect(rolesApi.updatePermissions).not.toHaveBeenCalled()
  })

  it('联动时菜单加载失败禁止保存，重试成功后再开放', async () => {
    vi.spyOn(rolesApi, 'menuOptions').mockRejectedValueOnce(new Error('offline')).mockResolvedValue({ list: [entry] })
    await open()
    expect(button('全选当前').disabled).toBe(true)
    expect(button('保存权限').disabled).toBe(true)
    await click('重新加载')
    expect(button('全选当前').disabled).toBe(false)
  })

  it('筛选后只全选或清空匹配项，保留其他绑定且不新增已废弃权限', async () => {
    await mount(<SystemRolesPage />, ['sys.role.bind_permission'])
    await click(host.querySelector<HTMLButtonElement>('.role-list-item')!)
    fill('.perm-tools input', 'sys.user')
    await click('全选当前')
    await click('保存权限')
    expect(rolesApi.updatePermissions).toHaveBeenLastCalledWith('7', ['sys.menu.read', 'sys.user.disable'])
    await click('清空当前')
    await click('保存权限')
    expect(rolesApi.updatePermissions).toHaveBeenLastCalledWith('7', ['sys.menu.read'])
  })

  it('有历史绑定时明确移除废弃权限后才能保存，失败时不允许空提交', async () => {
    vi.mocked(rolesApi.get).mockResolvedValueOnce({ ...role, permission_codes: ['sys.user.legacy', 'sys.menu.read'] })
    await mount(<SystemRolesPage />, ['sys.role.bind_permission'])
    const target = host.querySelector<HTMLButtonElement>('.role-list-item')!
    await click(target)
    expect(button('保存权限').disabled).toBe(true)
    expect(host.querySelector<HTMLInputElement>('.matrix-check.deprecated input')?.checked).toBe(true)
    await click('移除已废弃权限')
    expect(host.querySelector<HTMLInputElement>('.matrix-check.deprecated input')?.disabled).toBe(true)
    await click('保存权限')
    expect(rolesApi.updatePermissions).toHaveBeenCalledWith('7', ['sys.menu.read'])
    await click(host.querySelector<HTMLButtonElement>('.role-close')!)
    vi.mocked(rolesApi.permissionOptions).mockRejectedValueOnce(new Error('offline'))
    await click(target)
    expect(button('保存权限').disabled).toBe(true)
    expect(button('清空当前').disabled).toBe(true)
  })

  it('关键词防抖，与状态筛选合并为一次请求', async () => {
    await mount(<SystemRolesPage />, [])
    fill('.role-list-toolbar input', 'op')
    fill('.role-list-toolbar input', 'ops')
    expect(rolesApi.list).toHaveBeenCalledTimes(1)
    const status = host.querySelector('select')!
    await act(async () => {
      status.value = '0'
      status.dispatchEvent(new Event('change', { bubbles: true }))
    })
    await act(async () => { await vi.advanceTimersByTimeAsync(300) })
    expect(rolesApi.list).toHaveBeenCalledTimes(2)
    expect(rolesApi.list).toHaveBeenLastCalledWith(
      { keyword: 'ops', status: 0, page: 1, page_size: 20 },
      expect.any(AbortSignal),
    )
  })

  it('编辑角色保留未保存的权限选择，不再额外加载详情和选项', async () => {
    vi.spyOn(rolesApi, 'update').mockResolvedValue({ ...role, name: '运营二组' })
    await mount(<SystemRolesPage />, ['sys.role.bind_permission', 'sys.role.update'])
    await click(host.querySelector<HTMLButtonElement>('.role-list-item')!)
    await click('全选当前')
    await click('编辑')
    fill('.dialog input:not(:disabled)', '运营二组')
    await click('保存')
    expect(host.querySelector('.role-workspace-head h2')?.textContent).toBe('运营二组')
    expect(host.querySelectorAll('.perm-group input:checked')).toHaveLength(2)
    expect(rolesApi.get).toHaveBeenCalledTimes(1)
    expect(rolesApi.permissionOptions).toHaveBeenCalledTimes(1)
  })
})

describe('菜单管理', () => {
  const directory = {
    id: '1', parent_id: '0', name: '管理中心', path: '/system', component: '', icon: '', type: 'directory' as const,
    sort: 1, status: 1, permission_code: null, children: [], visible: true,
  }

  it('新增目录可分类浏览和搜索图标，选择后预览并随表单保存', async () => {
    vi.spyOn(menusApi, 'list').mockResolvedValue({ list: [directory] })
    vi.spyOn(menusApi, 'options').mockResolvedValue({ components: [], permission_codes: [] })
    const create = vi.spyOn(menusApi, 'create').mockResolvedValue({ ...directory, children_count: 0, role_count: 0 })
    const auth = await mount(<SystemMenusPage />, ['sys.menu.create'])
    await click('新增')
    fill('.dialog input', '商品中心')
    fill('.dialog input[name=path]', '/goods')
    await click('选择图标')
    await click('业务')
    expect(host.querySelector('[title="shopping-cart"]')).not.toBeNull()
    expect(host.querySelector('[title="settings"]')).toBeNull()
    fill('.menu-icon-panel input', '不存在的图标')
    expect(host.querySelector('.menu-icon-panel [role=status]')).not.toBeNull()
    fill('.menu-icon-panel input', '购物车')
    expect(host.querySelectorAll('.menu-icon-grid button')).toHaveLength(1)
    await click('购物车')
    expect(host.querySelector('.menu-icon-panel')).toBeNull()
    expect(host.querySelector('.menu-icon-trigger')?.textContent).toBe('购物车')
    await click('保存')
    expect(create).toHaveBeenCalledWith(expect.objectContaining({ type: 'directory', icon: 'shopping-cart' }))
    expect(auth.reload).toHaveBeenCalledOnce()
  })

  it('编辑时回显图标，支持英文搜索、关闭不更改和恢复默认', async () => {
    vi.spyOn(menusApi, 'list').mockResolvedValue({ list: [{ ...directory, icon: 'settings' }] })
    const update = vi.spyOn(menusApi, 'update').mockResolvedValue({ ...directory, children_count: 0, role_count: 0 })
    await mount(<SystemMenusPage />, ['sys.menu.update'])
    await click('编辑')
    const trigger = host.querySelector<HTMLButtonElement>('.menu-icon-trigger')!
    expect(trigger.textContent).toBe('设置')
    await click(trigger)
    expect(host.querySelector('.menu-icon-grid [aria-pressed=true]')?.textContent).toBe('设置')
    fill('.menu-icon-panel input', 'SHIELD')
    expect(host.querySelector('.menu-icon-grid button')?.textContent).toBe('权限角色')
    await click(host.querySelector<HTMLButtonElement>('[aria-label="关闭图标库"]')!)
    expect(trigger.textContent).toBe('设置')
    await click(trigger)
    await click('恢复默认')
    expect(trigger.textContent).toBe('选择图标')
    await click('保存')
    expect(update).toHaveBeenCalledWith('1', expect.objectContaining({ icon: '' }))
  })

  it('选项未返回时也能立即切换类型，并保留目录草稿', async () => {
    vi.spyOn(menusApi, 'list').mockResolvedValue({ list: [directory] })
    const options = vi.spyOn(menusApi, 'options').mockImplementation(() => new Promise(() => {}))
    await mount(<SystemMenusPage />, ['sys.menu.create'])
    await click('新增')
    const type = host.querySelector<HTMLSelectElement>('[aria-label="新增类型"]')!
    expect(host.querySelector('.dialog select')?.closest('label')?.textContent).toContain('上级目录')
    fill('.dialog input', '报表')
    const changeType = (value: string) => act(() => {
      type.value = value
      type.dispatchEvent(new Event('change', { bubbles: true }))
    })
    changeType('menu')
    expect(type.disabled).toBe(false)
    expect(host.querySelector('.state-loading')).toBeNull()
    expect(host.querySelector('[aria-label="绑定页面"]')).not.toBeNull()
    fill('.dialog input', '菜单草稿')
    changeType('directory')
    expect(host.querySelector<HTMLInputElement>('.dialog input')?.value).toBe('报表')
    expect(host.querySelector('[aria-label="绑定页面"]')).toBeNull()
    changeType('menu')
    expect(host.querySelector<HTMLInputElement>('.dialog input')?.value).toBe('菜单草稿')
    expect(options).toHaveBeenCalledTimes(1)
    await click(host.querySelector<HTMLElement>('.dialog-mask')!)
    expect(host.querySelector<HTMLInputElement>('.dialog input')?.value).toBe('菜单草稿')
    await click('取消')
    expect(host.querySelector('.dialog-mask')).toBeNull()
  })

  it('浏览时不加载选项，预取失败仅在菜单类型下提示', async () => {
    vi.spyOn(menusApi, 'list').mockResolvedValue({ list: [directory] })
    const options = vi.spyOn(menusApi, 'options').mockRejectedValue(new Error())
    await mount(<SystemMenusPage />, ['sys.menu.create'])
    expect(options).not.toHaveBeenCalled()
    await click('新增')
    expect(options).toHaveBeenCalledTimes(1)
    expect(host.querySelector('[role="alert"]')).toBeNull()
    const type = host.querySelector<HTMLSelectElement>('[aria-label="新增类型"]')!
    await act(async () => {
      type.value = 'menu'
      type.dispatchEvent(new Event('change', { bubbles: true }))
    })
    expect(host.querySelector('[role="alert"]')?.textContent).toContain('菜单选项加载失败')
    expect(host.querySelector('tbody')?.textContent).toContain('管理中心')
  })

  it('只提供前后端共同注册且未占用的页面，自动填充名称、路径和权限码', async () => {
    const existing = { ...directory, id: '2', parent_id: '1', type: 'menu' as const, path: '/system/users', component: 'system/users' }
    vi.spyOn(menusApi, 'list').mockResolvedValue({ list: [{ ...directory, children: [existing] }] })
    vi.spyOn(menusApi, 'options').mockResolvedValue({
      components: ['system/users', 'system/roles', 'system/permissions', 'unknown'].map((component) => ({
        component, path: '/' + component, label: component,
      })),
      permission_codes: [{ code: 'sys.role.read', name: '读取角色', module: 'sys' }],
    })
    const create = vi.spyOn(menusApi, 'create').mockRejectedValue(new Error())
    await mount(<SystemMenusPage />, ['sys.menu.create'])
    await click('新增')
    const type = host.querySelector<HTMLSelectElement>('[aria-label="新增类型"]')!
    await act(async () => {
      type.value = 'menu'
      type.dispatchEvent(new Event('change', { bubbles: true }))
    })
    expect(host.querySelector<HTMLSelectElement>('[aria-label="绑定页面"]')?.value).toBe('system/roles')
    await click('保存')
    expect(create).toHaveBeenCalledWith(expect.objectContaining({
      name: '权限与角色', component: 'system/roles', path: '/system/roles', permission_code: 'sys.role.read', parent_id: '1',
    }))
  })
})

describe('营销管理 · 优惠券', () => {
  const coupon = {
    id: '1', name: '会员满减', amount: 1500, min_spend: 10000, starts_on: '2020-01-01', ends_on: '2099-01-01',
    description: '', issued: 0, redeemed: 0, stock: 10, public_claim: 1, status: 1,
  }
  const page = { page: 1, page_size: 20, total: 1 }
  beforeEach(() => {
    vi.spyOn(couponsApi, 'list').mockResolvedValue({ ...page, list: [coupon] })
  })

  it('限定发放权限，仅向选择的会员发券', async () => {
    vi.spyOn(couponsApi, 'recipients').mockResolvedValue({
      ...page, list: [{ id: '42', nickname: '会员', mobile: '' }],
    })
    const issue = vi.spyOn(couponsApi, 'issue').mockResolvedValue({ issued: 1, skipped: 0 })
    await mount(<CouponsPage />, ['marketing.coupon.read', 'marketing.coupon.issue'])
    expect(() => button('核销优惠券')).toThrow('未找到按钮 核销优惠券')
    await click('发放')
    await act(async () => { await vi.advanceTimersByTimeAsync(0) })
    expect(button('确认发放（0）').disabled).toBe(true)
    await click(host.querySelector<HTMLInputElement>('[role=dialog] input[type=checkbox]')!)
    await click('确认发放（1）')
    expect(issue).toHaveBeenCalledWith('1', ['42'])
    expect(host.querySelector('[role=dialog]')).toBeNull()
  })

  it('核销必须先验券并满足门槛，金额以分提交', async () => {
    const ticket = { ...coupon, id: '91', member_id: '42', issued_at: '', issued_by: null, redeemed_by: null,
      redeemed_at: null, spend: null, state: 'available' as const }
    const preview = vi.spyOn(couponsApi, 'preview').mockResolvedValue(ticket)
    const redeem = vi.spyOn(couponsApi, 'redeem').mockResolvedValue({ ...ticket, state: 'used', spend: 10009 })
    await mount(<CouponsPage />, ['marketing.coupon.read', 'marketing.coupon.redeem'])
    await click('核销优惠券')
    const code = '0123456789ABCDEF'
    fill('[role=dialog] input', code)
    await click('查询优惠券')
    expect(preview).toHaveBeenCalledWith(code)
    fill('[role=dialog] input[type=number]', '99.99')
    expect(button('确认核销').disabled).toBe(true)
    expect(redeem).not.toHaveBeenCalled()
    fill('[role=dialog] input[type=number]', '100.09')
    expect(host.textContent).toContain('应收 ¥85.09')
    await click('确认核销')
    expect(redeem).toHaveBeenCalledWith(code, 10009)
    expect(host.querySelector('[role=dialog]')).toBeNull()
  })
})

describe('会员积分与优惠券', () => {
  const page = { page: 1, page_size: 20, total: 1 }
  const member = { id: '501', nickname: '会员甲', mobile: '138****0001', points: 32, openid: '', avatar: '', status: 1 as const, created_at: '2026-12-17 09:00' }
  const offer = { id: '92', name: '会员专享券', amount: 500, min_spend: 3000, starts_on: '2026-01-01', ends_on: '2099-12-31',
    description: '', issued: 1, redeemed: 1, stock: 10, public_claim: 0, status: 1 }
  const ticket = { ...offer, id: '77', member_id: member.id, issued_at: '', issued_by: '5', redeemed_by: '6',
    redeemed_at: '2026-12-17 10:00:00', spend: 3450, state: 'used' as const, redemption_version: 2, reversals: [] }
  const entry = { recordNo: '811', changeTypeName: '每日签到', changeAmount: 10, balanceAfter: 32,
    createTime: '2026-12-17 01:02:03', actorId: null, bizNo: '', remark: '每日签到', reversed: false }
  const advance = async () => act(async () => { await vi.advanceTimersByTimeAsync(0) })
  function reason() {
    const field = host.querySelector('textarea')!
    field.value = '操作纠错'
  }
  beforeEach(() => {
    vi.spyOn(membersApi, 'list').mockResolvedValue({ ...page, list: [member] })
    vi.spyOn(assetsApi, 'points').mockResolvedValue({ ...page, balance: member.points, list: [entry] })
    vi.spyOn(assetsApi, 'tickets').mockResolvedValue({ ...page, list: [ticket] })
  })

  it('管理会员等级时五档一并校验保存，展示倍率和折扣换算', async () => {
    const settings = { revision: 8, dailyBase: 10, tiers: ['普通会员', '白银会员', '黄金会员', '铂金会员', '黑金会员'].map((name, i) => ({
      id: i + 1, code: 'LV' + (i + 1), name, upgradeThreshold: [0, 100, 500, 1500, 3000][i],
      multiplierHundredths: 100, discountPercent: 100, benefits: [] as string[],
    })) }
    vi.spyOn(membersApi, 'levels').mockResolvedValue(settings)
    const save = vi.spyOn(membersApi, 'saveLevels').mockResolvedValue(settings)
    await mount(<SystemMembersPage />, ['sys.member.read', 'sys.member.level_manage'])
    await click('会员等级管理')
    await advance()
    expect(host.querySelectorAll('.tier-row')).toHaveLength(5)
    expect(host.querySelector('input[name=threshold1]')?.hasAttribute('readonly')).toBe(true)
    fill('input[name=threshold2]', '500')
    await click('保存全部等级')
    expect(host.textContent).toContain('LV3 的积分门槛须高于上一级')
    expect(save).not.toHaveBeenCalled()
    fill('input[name=threshold2]', '120')
    fill('input[name=rate2]', '1.55')
    fill('input[name=discount2]', '9.5')
    host.querySelector<HTMLTextAreaElement>('textarea[name=benefits2]')!.value = '生日礼\n 优先入场 '
    expect(host.textContent).toContain('签到 +15 分')
    expect(host.textContent).toContain('优惠 5%')
    await click('保存全部等级')
    expect(save).toHaveBeenCalledTimes(1)
    expect(save.mock.calls[0][0].tiers[1]).toMatchObject({
      upgradeThreshold: 120, multiplierHundredths: 155, discountPercent: 95, benefits: ['生日礼', '优先入场'],
    })
    expect(save.mock.calls[0][0].revision).toBe(8)
  })

  it('只读权限能查看余额与流水，不能操作积分和优惠券', async () => {
    await mount(<SystemMembersPage />, ['sys.member.read'])
    expect(host.textContent).toContain('32')
    await click('积分')
    await advance()
    expect(host.textContent).toContain('每日签到')
    expect(host.textContent).not.toMatch(/调整积分|回退|会员优惠券|会员等级管理/)
  })

  it('扣减积分与回退均绑定当前会员，回退使用原流水号', async () => {
    const adjust = vi.spyOn(assetsApi, 'adjust').mockResolvedValue({ recordNo: '812', balance: 27 })
    const reverse = vi.spyOn(assetsApi, 'reverse').mockResolvedValue({ recordNo: '813', balance: 17 })
    await mount(<SystemMembersPage />, ['sys.member.read', 'sys.member.points_adjust', 'sys.member.points_reverse'])
    await click('积分')
    await advance()
    await click('调整积分')
    host.querySelector<HTMLSelectElement>('select[name=direction]')!.value = '-1'
    fill('input[name=amount]', '5')
    reason()
    await click('确认调整积分')
    expect(adjust).toHaveBeenCalledWith(member.id, -5, '操作纠错', expect.stringMatching(/^[a-f0-9]{32}$/))
    await advance()
    await click('回退')
    expect(host.textContent).toContain('原流水继续保留')
    reason()
    await click('确认回退积分')
    expect(reverse).toHaveBeenCalledWith(member.id, '811', '操作纠错')
  })

  it('从会员列表发券只发给本人，撤销核销带原核销版本及原因', async () => {
    vi.spyOn(assetsApi, 'options').mockResolvedValue({ ...page, list: [offer] })
    const issue = vi.spyOn(couponsApi, 'issue').mockResolvedValue({ issued: 1, skipped: 0 })
    const undo = vi.spyOn(assetsApi, 'undo').mockResolvedValue({ ...ticket, state: 'available' })
    await mount(<SystemMembersPage />, ['sys.member.read', 'marketing.coupon.read', 'marketing.coupon.issue', 'marketing.coupon.undo_redeem'])
    await click('优惠券')
    await advance()
    await click('发放优惠券')
    await advance()
    await click('发放此券')
    await click('确认发放')
    expect(issue).toHaveBeenCalledWith(offer.id, [member.id])
    await advance()
    await click('撤销核销')
    expect(host.textContent).toContain('旧券码将失效')
    reason()
    await click('确认撤销核销')
    expect(undo).toHaveBeenCalledWith(member.id, ticket, '操作纠错')
  })
})

describe('积分兑换订单', () => {
  const order: Order = {
    orderNo: 'EX12345678901234567890', status: 2, statusName: '待核销', memberId: '17', nickname: '订单会员',
    mobile: '138****0000', totalPoints: 120, pickupLocation: '一楼服务台', createTime: '2026-12-18 11:00:00',
    verifiedAt: null, verifier: '', cancelledAt: null, recordNo: '8',
    items: [{ goodsName: '帆布袋', goodsCover: '', specification: '蓝色', unitPoints: 60, quantity: 2 }],
  }

  beforeEach(() => {
    vi.spyOn(ordersApi, 'list').mockResolvedValue({ page: 1, page_size: 20, total: 1, list: [order] })
  })

  it('只读人员查看详情和提货地点，不能核销', async () => {
    await mount(<PointsOrdersPage />, ['marketing.exchange.read'])
    expect(host.textContent).not.toContain('核销订单')
    await click('详情')
    expect(host.textContent).toContain('一楼服务台')
    await click(host.querySelector<HTMLElement>('.dialog-mask')!)
    expect(host.querySelector('[role=dialog]')).not.toBeNull()
    await click('关闭')
  })

  it('扫码只预览，人工确认绑定同一订单，完成后刷新列表', async () => {
    const preview = vi.spyOn(ordersApi, 'preview').mockResolvedValue(order)
    const verify = vi.spyOn(ordersApi, 'verify').mockResolvedValue({ ...order, status: 3, statusName: '已核销' })
    await mount(<PointsOrdersPage />, ['marketing.exchange.read', 'marketing.exchange.verify'])
    await click('核销订单')
    const code = '0123456789ABCDEF'
    fill('[role=dialog] input', code.toLowerCase())
    await click('查询订单')
    expect(preview).toHaveBeenCalledWith(code)
    expect(host.querySelector('[role=dialog]')?.textContent).toContain('2 件')
    expect(verify).not.toHaveBeenCalled()
    await click('确认核销')
    expect(verify).toHaveBeenCalledWith(code, order.orderNo)
    expect(ordersApi.list).toHaveBeenCalledTimes(2)
    expect(host.querySelector('[role=dialog]')).toBeNull()
  })
})
