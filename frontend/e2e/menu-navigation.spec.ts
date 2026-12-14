import { expect, test, type Page } from '@playwright/test'

const SUPER = { username: 'e2e_super', password: 'E2e-Pass-2026!' }
const LIMITED = { username: 'e2e_limited', password: 'E2e-Pass-2026!' }

async function login(page: Page, username: string, password: string) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(username)
  await page.getByLabel('密码').fill(password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: '退出' })).toBeVisible()
}

test('超管看到完整系统菜单并可进入占位页', async ({ page }) => {
  await login(page, SUPER.username, SUPER.password)

  for (const name of ['用户管理', '角色管理', '菜单管理', '权限清单']) {
    await expect(page.getByRole('link', { name })).toBeVisible()
  }

  await page.getByRole('link', { name: '用户管理' }).click()
  await expect(page).toHaveURL(/\/system\/users$/)
  await expect(page.getByRole('heading', { name: '用户管理' })).toBeVisible()

  await page.getByRole('link', { name: '角色管理' }).click()
  await expect(page).toHaveURL(/\/system\/roles$/)
  await expect(page.getByRole('heading', { name: '角色管理' })).toBeVisible()

  await page.getByRole('link', { name: '菜单管理' }).click()
  await expect(page).toHaveURL(/\/system\/menus$/)
  await expect(page.getByRole('heading', { name: '菜单管理' })).toBeVisible()

  await page.getByRole('link', { name: '权限清单' }).click()
  await expect(page).toHaveURL(/\/system\/permissions$/)
  await expect(page.getByRole('heading', { name: '权限清单' })).toBeVisible()

  // 刷新后菜单仍从 /auth/me 恢复（完整套件下 Refresh 可能排队，放宽等待）
  await page.reload()
  await expect(page.getByRole('button', { name: '退出' })).toBeVisible({ timeout: 15_000 })
  for (const name of ['用户管理', '角色管理', '菜单管理', '权限清单']) {
    await expect(page.getByRole('link', { name })).toBeVisible()
  }
})

test('已登录但未绑定菜单时显示明确的空状态', async ({ page }) => {
  await login(page, 'e2e_nomenu', 'E2e-Pass-2026!')
  await expect(page.getByText('暂无已授权菜单，请联系管理员为账号绑定菜单')).toBeVisible()
  await expect(page.getByRole('link', { name: '用户管理' })).toHaveCount(0)
})

test('菜单接口失败显示错误并可重试，不伪装为空菜单', async ({ page }) => {
  await login(page, SUPER.username, SUPER.password)

  await page.route('**/api/v1/auth/me', (route) =>
    route.fulfill({
      status: 503,
      contentType: 'application/json',
      body: JSON.stringify({ code: 'COMMON_DEPENDENCY_UNAVAILABLE', message: '认证服务不可用', data: null, request_id: 'e2e' }),
    }),
  )
  await page.reload()

  await expect(page.locator('.state-error')).toBeVisible()
  await expect(page.locator('.state-error')).not.toContainText('暂无已授权菜单')

  await page.unroute('**/api/v1/auth/me')
  await page.getByRole('button', { name: '重试' }).click()
  await expect(page.getByRole('button', { name: '退出' })).toBeVisible()
  await expect(page.getByRole('link', { name: '用户管理' })).toBeVisible()
})

test('受限用户菜单只显示已授权项，直接访问受限页面被拒绝', async ({ page }) => {
  await login(page, LIMITED.username, LIMITED.password)

  await expect(page.getByRole('link', { name: '用户管理' })).toBeVisible()
  await expect(page.getByRole('link', { name: '角色管理' })).toHaveCount(0)

  await page.goto('/system/roles')
  await expect(page.getByRole('heading', { name: '无访问权限' })).toBeVisible()

  await page.goto('/definitely-not-exists')
  await expect(page.getByRole('heading', { name: '404' })).toBeVisible()
})
