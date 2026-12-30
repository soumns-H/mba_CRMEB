import { backend } from './backend'
import { execFileSync } from 'node:child_process'
import { expect, test, type Page } from '@playwright/test'

const MANAGER = { username: 'e2e_roles', password: 'E2e-Pass-2026!' }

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

async function openDetail(page: Page, code: string) {
  await page.getByRole('textbox', { name: '搜索角色' }).fill(code)
  const row = page.locator('.role-list-item', { hasText: code }).first()
  await expect(row).toBeVisible()
  await row.click()
  await expect(page.getByRole('heading', { name: /角色详情/ })).toBeVisible()
}

test('列表搜索与分页', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)

  await page.getByRole('textbox', { name: '搜索角色' }).fill('e2e_page_01')
  await expect(page.locator('.role-list-item')).toHaveCount(1)
  await expect(page.getByText('e2e_page_01')).toBeVisible()

  await page.getByRole('textbox', { name: '搜索角色' }).fill('')
  await expect(page.getByText(/第 1 \/ \d+ 页/)).toBeVisible()
  await page.getByRole('button', { name: '下一页' }).click()
  await expect(page.getByText('第 2 /')).toBeVisible()
})

test('权限清空与废弃权限解绑', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)
  await openDetail(page, 'e2e_legacy_role')

  const legacy = page.locator('.perm-group label', { hasText: 'sys.legacy.read' }).first()
  await expect(legacy).toBeVisible()
  const legacyInput = legacy.locator('input')
  await expect(legacyInput).toBeChecked()
  await expect(legacyInput).toBeEnabled()

  await legacyInput.uncheck()
  // 清空其余所有已选权限
  let checked = page.locator('.perm-group input:checked')
  while (await checked.count() > 0) {
    await checked.first().uncheck()
  }

  await page.getByRole('button', { name: '保存权限' }).click()
  await expect(page.locator('.form-success')).toContainText('权限绑定已保存')

  await page.getByRole('button', { name: '关闭' }).click()
  await openDetail(page, 'e2e_legacy_role')
  await expect(page.locator('.perm-group input:checked')).toHaveCount(0)
})

test('菜单绑定全量替换与清空', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)
  await openDetail(page, 'e2e_page_02')
  await page.getByRole('button', { name: /自定义菜单/ }).click()

  const menus = page.locator('.role-menu-tree input[type="checkbox"]')
  await expect.poll(async () => menus.count(), { timeout: 10000 }).toBeGreaterThan(0)
  const count = await menus.count()
  expect(count).toBeGreaterThan(0)

  await menus.first().check()
  await page.getByRole('button', { name: '保存权限' }).click()
  await expect(page.locator('.form-success')).toContainText('菜单绑定已保存')

  let checked = page.locator('.role-menu-tree input:checked')
  while (await checked.count() > 0) {
    await checked.first().uncheck()
  }
  await page.getByRole('button', { name: '保存权限' }).click()
  await expect(page.locator('.form-success')).toContainText('菜单绑定已保存')

  await page.getByRole('button', { name: '关闭' }).click()
  await openDetail(page, 'e2e_page_02')
  await page.getByRole('button', { name: /自定义菜单/ }).click()
  await expect(page.locator('.role-menu-tree input:checked')).toHaveCount(0)
})

test('真实后端 403 触发统一通知', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)

  execFileSync(process.env.PHP_BINARY ?? 'php', [`${backend}/tests/e2e_seed.php`, 'demote'], { cwd: backend })
  try {
    await page.getByRole('button', { name: '新建角色' }).click()
    await page.getByLabel('code').fill('e2e_forbidden_' + Date.now())
    await page.getByLabel('名称').fill('403 角色')
    await page.getByRole('button', { name: '保存', exact: true }).click()

    await expect(page.locator('.notice-item')).toContainText('无权执行该操作')
    await expect(page.locator('.form-error')).toContainText('无权限')
  } finally {
    execFileSync(process.env.PHP_BINARY ?? 'php', [`${backend}/tests/e2e_seed.php`, 'promote'], { cwd: backend })
  }
})

test('保存中阻止切换，完成后可切换角色', async ({ page }) => {
  await login(page, MANAGER.username, MANAGER.password)
  await openRoles(page)

  await page.route('**/api/v1/system/roles/*/permissions', async (route) => {
    await new Promise((resolve) => setTimeout(resolve, 800))
    await route.continue()
  })

  await openDetail(page, 'e2e_page_03')
  const first = page.locator('.perm-group label', { hasText: 'sys.user.create' }).locator('input')
  await first.check()

  await page.getByRole('button', { name: '保存权限' }).click()
  await expect(page.getByRole('button', { name: '关闭' })).toBeDisabled()
  await page.getByRole('button', { name: '关闭' }).click()
  await page.getByRole('textbox', { name: '搜索角色' }).fill('e2e_page_04')
  await page.locator('.role-list-item', { hasText: 'e2e_page_04' }).first().click()

  await expect(page.getByRole('heading', { name: /e2e_page_04/ })).toBeVisible()
  await expect(page.getByRole('heading', { name: /e2e_page_03/ })).toHaveCount(0)
})
