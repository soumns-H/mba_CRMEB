import { expect, test, type Page } from '@playwright/test'

const MANAGER = { username: 'e2e_roles', password: 'E2e-Pass-2026!' }
const VIEWER = { username: 'e2e_roles_viewer', password: 'E2e-Pass-2026!' }

async function login(page: Page, username: string, password: string) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(username)
  await page.getByLabel('密码').fill(password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: '退出' })).toBeVisible()
}

async function openRoles(page: Page) {
  await page.goto('/system/roles')
  await expect(page.getByRole('heading', { name: '权限与角色' })).toBeVisible()
}

test('角色列表、新建与重复 code 409', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)
  await expect(page.locator('table.data-table tbody tr').first()).toBeVisible()

  const code = 'e2e_ui_role'
  await page.getByRole('button', { name: '新建角色' }).click()
  await page.getByLabel('code').fill(code)
  await page.getByLabel('名称').fill('E2E 新建角色')
  await page.getByRole('button', { name: '保存' }).click()
  await expect(page.locator('.form-success')).toContainText('创建成功')
  await page.getByPlaceholder('搜索 code / 名称').fill(code)
  await expect(page.getByText(code)).toBeVisible()

  // 重复 code → 409 错误展示
  await page.getByRole('button', { name: '新建角色' }).click()
  await page.getByLabel('code').fill(code)
  await page.getByLabel('名称').fill('重复角色')
  await page.getByRole('button', { name: '保存' }).click()
  await expect(page.locator('.form-error')).toContainText('已存在')
})

test('角色详情、权限绑定与菜单绑定', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)
  await page.getByPlaceholder('搜索 code / 名称').fill('e2e_ui_role')

  const row = page.locator('table.data-table tbody tr', { hasText: 'e2e_ui_role' })
  await row.first().getByRole('button', { name: '详情' }).click()
  await expect(page.getByRole('heading', { name: /角色详情/ })).toBeVisible()

  // 权限绑定：勾选一个权限并保存
  const permLabel = page.locator('.perm-group label:not(.deprecated) input').first()
  await permLabel.check()
  await page.getByRole('button', { name: '保存权限绑定' }).click()
  await expect(page.locator('.form-success')).toContainText('权限绑定已保存')

  // 菜单绑定：勾选第一个菜单并保存
  const menuInput = page.locator('.role-menu-tree input[type="checkbox"]').first()
  await menuInput.check()
  await page.getByRole('button', { name: '保存菜单绑定' }).click()
  await expect(page.locator('.form-success')).toContainText('菜单绑定已保存')
})

test('只读角色：详情可看，绑定不可操作', async ({ page }) => {
  await login(page, VIEWER.username, VIEWER.password)
  await openRoles(page)

  await page.locator('table.data-table tbody tr').first().getByRole('button', { name: '详情' }).click()
  await expect(page.getByRole('heading', { name: /角色详情/ })).toBeVisible()
  await expect(page.getByText('无权限修改权限绑定')).toBeVisible()
  await expect(page.getByText('无权限修改菜单绑定')).toBeVisible()
  await expect(page.getByRole('button', { name: '保存权限绑定' })).toHaveCount(0)
})

test('超管角色启停入口禁用', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)

  const superRow = page.locator('table.data-table tbody tr', { hasText: '超级管理员' }).first()
  await expect(superRow.getByRole('button', { name: /禁用|启用/ })).toBeDisabled()
})

test('权限与角色：权限目录搜索与废弃筛选', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)
  await page.locator('table.data-table tbody tr').first().getByRole('button', { name: '详情' }).click()
  await expect(page.getByRole('heading', { name: /角色详情/ })).toBeVisible()

  await page.getByPlaceholder('搜索权限 code / 名称').fill('sys.role.read')
  await expect(page.locator('.perm-group label', { hasText: 'sys.role.read' }).first()).toBeVisible()

  await page.getByPlaceholder('搜索权限 code / 名称').fill('sys.legacy.read')
  await expect(page.locator('.perm-group label', { hasText: 'sys.legacy.read' }).first()).toBeVisible()
  await page.getByLabel('显示已废弃').uncheck()
  await expect(page.locator('.perm-group label', { hasText: 'sys.legacy.read' })).toHaveCount(0)
})
