import { expect, test, type Page } from '@playwright/test'

const MANAGER = { username: 'e2e_users', password: 'E2e-Pass-2026!' }
const VIEWER = { username: 'e2e_roles_viewer', password: 'E2e-Pass-2026!' }

async function login(page: Page, username: string, password: string) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(username)
  await page.getByLabel('密码').fill(password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: /账户菜单/ })).toBeVisible()
}

async function openUsers(page: Page) {
  await page.goto('/system/users')
  await expect(page.getByRole('heading', { name: '用户管理' })).toBeVisible()
}

async function createUser(page: Page, username: string, nickname: string) {
  await page.getByRole('button', { name: '新建用户' }).click()
  await page.getByLabel('用户名 *').fill(username)
  await page.getByLabel('昵称').fill(nickname)
  await page.locator('.dialog input[type="password"]').nth(0).fill('Abc12345')
  await page.locator('.dialog input[type="password"]').nth(1).fill('Abc12345')
  await page.getByRole('button', { name: '创建用户' }).click()
  await expect(page.locator('.form-success')).toContainText('用户创建成功')
  await page.getByPlaceholder('搜索用户名 / 昵称').fill(username)
  await expect(page.locator('table.data-table tbody tr', { hasText: username }).first()).toBeVisible()
}

test('用户列表、搜索与创建（不分配角色）', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openUsers(page)

  await expect(page.locator('table.data-table thead')).toContainText('角色数')
  const username = `e2e_user_${Date.now()}`

  await page.getByRole('button', { name: '新建用户' }).click()
  await expect(page.getByRole('heading', { name: '新建用户' })).toBeVisible()
  await page.getByLabel('用户名 *').fill(username)
  await page.getByLabel('昵称').fill('E2E 新建用户')
  const passwords = page.locator('.dialog input[type="password"]')
  await passwords.nth(0).fill('Abc12345')
  await passwords.nth(1).fill('Abc12345')
  await page.getByRole('button', { name: '创建用户' }).click()
  await expect(page.locator('.form-success')).toContainText('用户创建成功')

  await page.getByPlaceholder('搜索用户名 / 昵称').fill(username)
  const row = page.locator('table.data-table tbody tr', { hasText: username }).first()
  await expect(row).toBeVisible()
  await expect(row.locator('td').nth(4)).toHaveText('0')

  // 重复用户名 → 409
  await page.getByRole('button', { name: '新建用户' }).click()
  await page.getByLabel('用户名 *').fill(username)
  await page.locator('.dialog input[type="password"]').nth(0).fill('Abc12345')
  await page.locator('.dialog input[type="password"]').nth(1).fill('Abc12345')
  await page.getByRole('button', { name: '创建用户' }).click()
  await expect(page.locator('.dialog .form-error')).toContainText('已存在')
})

test('编辑昵称、分配角色、启停与重置密码', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openUsers(page)

  const username = `e2e_edit_${Date.now()}`
  await createUser(page, username, '待编辑用户')

  const row = page.locator('table.data-table tbody tr', { hasText: username }).first()
  await expect(row).toBeVisible()

  // 编辑昵称
  await row.getByRole('button', { name: '编辑' }).click()
  await expect(page.getByRole('heading', { name: '编辑用户' })).toBeVisible()
  await page.locator('.dialog input').first().fill('E2E 改名')
  await page.locator('.dialog').getByRole('button', { name: '保存' }).click()
  await expect(page.locator('.form-success')).toContainText('昵称已更新')

  // 分配角色：选择一个启用中的非超管角色
  const targetRow = page.locator('table.data-table tbody tr', { hasText: username }).first()
  await targetRow.getByRole('button', { name: '分配角色' }).click()
  await expect(page.getByRole('heading', { name: /分配角色/ })).toBeVisible()
  const option = page.locator('.role-option-list li', { hasText: 'e2e_limited_role' }).locator('input')
  await option.check()
  await page.getByRole('button', { name: '保存角色' }).click()
  await expect(page.locator('.form-success')).toContainText('角色分配已保存')
  await expect(page.locator('.dialog')).toHaveCount(0)

  // 重置密码（6–12）
  await targetRow.getByRole('button', { name: '重置密码' }).click()
  await expect(page.getByRole('heading', { name: /重置密码/ })).toBeVisible()
  const resetInputs = page.locator('.dialog input[type="password"]')
  await resetInputs.nth(0).fill('New12345')
  await resetInputs.nth(1).fill('New12345')
  await page.getByRole('button', { name: '确认重置' }).click()
  await expect(page.locator('.form-success')).toContainText('密码已重置')
  await expect(page.locator('.dialog')).toHaveCount(0)

  // 禁用 → 确认 → 再启用
  await targetRow.getByRole('button', { name: '禁用' }).click()
  await page.getByRole('button', { name: '确认禁用' }).click()
  await expect(page.locator('.form-success')).toContainText('用户已禁用')
  const disabledRow = page.locator('table.data-table tbody tr', { hasText: username }).first()
  await disabledRow.getByRole('button', { name: '启用' }).click()
  await page.getByRole('button', { name: '确认启用' }).click()
  await expect(page.locator('.form-success')).toContainText('用户已启用')
})

test('无用户读取权限的账号被页面拒绝', async ({ page }) => {
  await login(page, VIEWER.username, VIEWER.password)
  await page.goto('/system/users')
  await expect(page.getByRole('heading', { name: '无访问权限' })).toBeVisible()
})

test('create-only 权限组合：仅可新建，无编辑/分配/重置/启停', async ({ page }) => {
  await login(page, 'e2e_create_only', MANAGER.password)
  await openUsers(page)

  await expect(page.getByRole('button', { name: '新建用户' })).toBeVisible()
  await expect(page.getByRole('button', { name: '编辑' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: '分配角色' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: '重置密码' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: /禁用|启用/ })).toHaveCount(0)

  const username = `e2e_create_only_${Date.now()}`
  await createUser(page, username, '仅创建')
  await expect(page.locator('table.data-table tbody tr', { hasText: username }).first()).toBeVisible()
})

test('reset-only 权限组合：仅可重置他人密码，不能重置自己', async ({ page }) => {
  await login(page, 'e2e_reset_only', MANAGER.password)
  await openUsers(page)

  await expect(page.getByRole('button', { name: '新建用户' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: '编辑' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: '分配角色' })).toHaveCount(0)

  // 自己的行不显示重置密码
  await page.getByPlaceholder('搜索用户名 / 昵称').fill('e2e_reset_only')
  const selfRow = page.locator('table.data-table tbody tr', { hasText: 'e2e_reset_only' }).first()
  await expect(selfRow).toBeVisible()
  await expect(selfRow.getByRole('button', { name: '重置密码' })).toHaveCount(0)

  await page.getByPlaceholder('搜索用户名 / 昵称').fill('e2e_reset_target')
  const targetRow = page.locator('table.data-table tbody tr', { hasText: 'e2e_reset_target' }).first()
  await expect(targetRow.getByRole('button', { name: '重置密码' })).toBeVisible()
  await targetRow.getByRole('button', { name: '重置密码' }).click()
  const inputs = page.locator('.dialog input[type="password"]')
  await inputs.nth(0).fill('New12345')
  await inputs.nth(1).fill('New12345')
  await page.getByRole('button', { name: '确认重置' }).click()
  await expect(page.locator('.form-success')).toContainText('密码已重置')
})

test('只读详情对话框展示用户信息', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openUsers(page)

  await page.locator('table.data-table tbody tr').first().getByRole('button', { name: '详情' }).click()
  await expect(page.getByRole('heading', { name: '用户详情' })).toBeVisible()
  await expect(page.locator('.detail-list')).toContainText('角色数')
  await expect(page.locator('.detail-list')).toContainText('改密提醒')
  await page.getByRole('button', { name: '关闭' }).click()
  await expect(page.locator('.detail-list')).toHaveCount(0)
})

test('删除普通用户需要确认且 admin 没有删除入口', async ({ page }) => {
  await login(page, 'e2e_super', MANAGER.password)
  await openUsers(page)
  const search = page.getByPlaceholder('搜索用户名 / 昵称')
  await search.fill('admin')
  const admin = page.locator('tbody tr').filter({ has: page.getByText('admin', { exact: true }) })
  await expect(admin).toBeVisible()
  await expect(admin.getByRole('button', { name: '删除' })).toHaveCount(0)
  await search.clear()
  const name = 'e2e_user_remove'
  await createUser(page, name, '临时用户')
  await page.locator('tbody tr', { hasText: name }).getByRole('button', { name: '删除' }).click()
  await expect(page.getByRole('dialog')).toContainText('全部会话')
  await page.getByRole('button', { name: '确认删除' }).click()
  await expect(page.locator('.form-success')).toContainText('用户已删除')
  await expect(page.getByText('暂无用户')).toBeVisible()
})
