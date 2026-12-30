import { expect, test, type Page } from '@playwright/test'

const MANAGER = { username: 'e2e_roles', password: 'E2e-Pass-2026!' }
const VIEWER = { username: 'e2e_roles_viewer', password: 'E2e-Pass-2026!' }

async function login(page: Page, username: string, password: string) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(username)
  await page.getByLabel('密码').fill(password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: /账户菜单/ })).toBeVisible()
}

async function openRoles(page: Page) {
  await page.goto('/system/roles')
  await expect(page.getByRole('heading', { name: '权限与角色' })).toBeVisible()
}

test('角色列表、新建与重复 code 409', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)
  await expect(page.locator('.role-list-item').first()).toBeVisible()

  const code = 'e2e_ui_role'
  await page.getByRole('button', { name: '新建角色' }).click()
  await page.getByLabel('code').fill(code)
  await page.getByLabel('名称').fill('E2E 新建角色')
  await page.getByRole('button', { name: '保存', exact: true }).click()
  await expect(page.locator('.form-success')).toContainText('创建成功')
  await page.getByRole('textbox', { name: '搜索角色' }).fill(code)
  await expect(page.locator('.role-list-item', { hasText: code })).toBeVisible()

  // 重复 code → 409 错误展示
  await page.getByRole('button', { name: '新建角色' }).click()
  await page.getByLabel('code').fill(code)
  await page.getByLabel('名称').fill('重复角色')
  await page.getByRole('button', { name: '保存', exact: true }).click()
  await expect(page.locator('.form-error')).toContainText('已存在')
})

test('角色详情、权限绑定与菜单绑定', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)
  await page.getByRole('textbox', { name: '搜索角色' }).fill('e2e_ui_role')

  const row = page.locator('.role-list-item', { hasText: 'e2e_ui_role' })
  await row.first().click()
  await expect(page.getByRole('heading', { name: /角色详情/ })).toBeVisible()

  const writes: string[] = []
  page.on('request', (request) => {
    if (request.method() === 'PUT') writes.push(new URL(request.url()).pathname)
  })
  const readUsers = page.locator('.perm-group label', { hasText: 'sys.user.read' }).locator('input')
  await readUsers.check()
  await page.getByRole('button', { name: '保存权限' }).click()
  await expect(page.locator('.form-success')).toContainText('权限与菜单已保存')
  expect(writes).toEqual([expect.stringMatching(/\/roles\/\d+\/access$/)])

  await page.getByRole('button', { name: '关闭', exact: true }).click()
  await row.first().click()
  await expect(readUsers).toBeChecked()
  await page.getByRole('button', { name: /自定义菜单/ }).click()
  await expect(page.locator('.role-menu-tree label', { hasText: '/system/users' }).locator('input')).toBeChecked()
})

test('只读角色：详情可看，绑定不可操作', async ({ page }) => {
  await login(page, VIEWER.username, VIEWER.password)
  await openRoles(page)

  await page.getByRole('textbox', { name: '搜索角色' }).fill('e2e_roles_viewer_role')
  await page.getByRole('button', { name: '角色 e2e_roles_viewer_role', exact: true }).click()
  await expect(page.getByRole('heading', { name: /角色详情/ })).toBeVisible()
  await expect(page.getByText('无权限修改权限绑定')).toBeVisible()
  await expect(page.getByText('无权限修改菜单绑定')).toBeVisible()
  await expect(page.getByRole('button', { name: '保存权限' })).toHaveCount(0)
})

test('超管角色启停入口禁用', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)

  await page.locator('.role-list-item', { hasText: '超级管理员' }).first().click()
  await expect(page.getByRole('heading', { name: /角色详情/ })).toBeVisible()
  await expect(page.getByRole('button', { name: /禁用|启用/ })).toBeDisabled()
})

test('权限与角色：权限目录搜索与废弃筛选', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)
  await page.locator('.role-list-item').first().click()
  await expect(page.getByRole('heading', { name: /角色详情/ })).toBeVisible()

  await page.getByRole('searchbox', { name: '搜索权限' }).fill('sys.role.read')
  await expect(page.locator('.perm-group label', { hasText: 'sys.role.read' }).first()).toBeVisible()

  await page.getByLabel('显示已废弃').check()
  await page.getByRole('searchbox', { name: '搜索权限' }).fill('sys.legacy.read')
  await expect(page.locator('.perm-group label', { hasText: 'sys.legacy.read' }).first()).toBeVisible()
  await page.getByLabel('显示已废弃').uncheck()
  await expect(page.locator('.perm-group label', { hasText: 'sys.legacy.read' })).toHaveCount(0)
})

test('内置角色受保护，普通角色删除前提示授权影响', async ({ page }) => {
  await login(page, 'e2e_super', MANAGER.password)
  await openRoles(page)
  for (const code of ['super_admin', 'ops', 'e2e_page_05']) {
    await page.getByRole('textbox', { name: '搜索角色' }).fill(code)
    await page.getByRole('button', { name: '角色 ' + code, exact: true }).click()
    await expect(page.locator('.role-summary')).toContainText(code)
    if (code !== 'e2e_page_05') await expect(page.locator('.role-title .action-delete')).toHaveCount(0)
  }
  await page.locator('.role-title .action-delete').click()
  await expect(page.getByRole('dialog')).toContainText('失去该角色授予的全部权限')
  await page.getByRole('button', { name: '确认删除' }).click()
  await expect(page.locator('.form-success')).toContainText('角色已删除')
  await expect(page.getByText('暂无角色')).toBeVisible()
})
