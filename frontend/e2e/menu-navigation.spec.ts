import { expect, test, type Page } from '@playwright/test'

const SUPER = { username: 'e2e_super', password: 'E2e-Pass-2026!' }
const LIMITED = { username: 'e2e_limited', password: 'E2e-Pass-2026!' }

async function login(page: Page, username: string, password: string) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(username)
  await page.getByLabel('密码').fill(password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: /账户菜单/ })).toBeVisible()
}

test('超管看到完整系统菜单并可进入业务页', async ({ page }) => {
  await login(page, SUPER.username, SUPER.password)

  for (const name of ['用户管理', '权限与角色', '菜单管理']) {
    await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name })).toBeVisible()
  }

  await page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '用户管理' }).click()
  await expect(page).toHaveURL(/\/system\/users$/)
  await expect(page.getByRole('heading', { name: '用户管理' })).toBeVisible()

  await page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '权限与角色' }).click()
  await expect(page).toHaveURL(/\/system\/roles$/)
  await expect(page.getByRole('heading', { name: '权限与角色' })).toBeVisible()

  await page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '菜单管理' }).click()
  await expect(page).toHaveURL(/\/system\/menus$/)
  await expect(page.getByRole('heading', { name: '菜单管理' })).toBeVisible()

  // 旧的权限清单地址合并到权限与角色页面
  await page.goto('/system/permissions')
  await expect(page).toHaveURL(/\/system\/roles$/)
  await expect(page.getByRole('heading', { name: '权限与角色' })).toBeVisible()

  // 刷新后菜单仍从 /auth/me 恢复（完整套件下 Refresh 可能排队，放宽等待）
  await page.reload()
  await expect(page.getByRole('button', { name: /账户菜单/ })).toBeVisible({ timeout: 15_000 })
  for (const name of ['用户管理', '权限与角色', '菜单管理']) {
    await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name })).toBeVisible()
  }
})

test('已登录但未绑定菜单时显示明确的空状态', async ({ page }) => {
  await login(page, 'e2e_nomenu', 'E2e-Pass-2026!')
  await expect(page.getByText('暂无已授权菜单，请联系管理员为账号绑定菜单')).toBeVisible()
  await expect(page.locator('.quick-card')).toHaveCount(0)
  await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '用户管理' })).toHaveCount(0)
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
  await expect(page.getByRole('button', { name: /账户菜单/ })).toBeVisible()
  await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '用户管理' })).toBeVisible()
})

test('受限用户菜单只显示已授权项，直接访问受限页面被拒绝', async ({ page }) => {
  await login(page, LIMITED.username, LIMITED.password)
  await expect(page.locator('.quick-card')).toHaveCount(1)
  await expect(page.locator('.quick-card')).toHaveAttribute('href', '/system/users')

  await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '用户管理' })).toBeVisible()
  await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '权限与角色' })).toHaveCount(0)

  await page.goto('/system/roles')
  await expect(page.getByRole('heading', { name: '无访问权限' })).toBeVisible()

  await page.goto('/definitely-not-exists')
  await expect(page.getByRole('heading', { name: '404' })).toBeVisible()
})

test('登录回到目标页，普通账号可主动进入改密并取消，旧系统首页回到工作台', async ({ page }) => {
  await page.goto('/system/users?src=bookmark#list')
  await expect(page).toHaveURL(/\/login$/)
  await page.getByLabel('用户名').fill(LIMITED.username)
  await page.getByLabel('密码').fill(LIMITED.password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page).toHaveURL(/\/system\/users\?src=bookmark#list$/)
  await page.getByRole('button', { name: /账户菜单/ }).hover()
  await page.getByRole('link', { name: '修改密码' }).click()
  await expect(page.getByRole('heading', { name: '修改密码' })).toBeVisible()
  await page.getByRole('button', { name: '返回工作台' }).click()
  await expect(page).toHaveURL(/\/$/)
  await page.goto('/system')
  await expect(page.getByRole('heading', { name: '工作台' })).toBeVisible()
  await expect(page).toHaveURL(/\/$/)
})

test('侧栏与顶栏齐顶，缩放、折叠和移动布局适应可视高度', async ({ page }) => {
  await login(page, SUPER.username, SUPER.password)
  await page.keyboard.press('Control+k')
  await page.getByRole('combobox', { name: '搜索页面' }).fill('角色')
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL(/\/system\/roles$/)
  await expect(page.locator('.role-workspace-head')).toBeVisible({ timeout: 12000 })
  await expect(page.locator('.perm-matrix')).toBeVisible()
  for (const [width, height] of [[1440, 900], [1024, 620], [980, 510], [390, 844]]) {
    await page.setViewportSize({ width, height })
    const sidebar = await page.locator('.app-sidebar').boundingBox()
    const header = await page.locator('.app-header').boundingBox()
    const main = await page.locator('.app-main').boundingBox()
    expect(header!.y).toBe(0)
    expect(header!.x + header!.width).toBe(width)
    expect(main!.y + main!.height).toBe(height)
    expect(main!.x).toBe(header!.x)
    expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBe(height)
    expect(await page.locator('.app-main').evaluate((el) => el.scrollWidth - el.clientWidth)).toBe(0)
    if (width > 900) {
      expect(sidebar!.y).toBe(0)
      expect(sidebar!.height).toBe(height)
      expect(sidebar!.width).toBe(header!.x)
      if (width === 1440) await page.getByRole('button', { name: '折叠侧边栏' }).click()
    } else {
      expect(header!.x).toBe(0)
      await page.locator('.role-workspace').evaluate((el) => el.scrollIntoView())
      expect((await page.locator('.app-header').boundingBox())!.y).toBe(0)
      await page.getByRole('button', { name: '打开导航' }).click()
      await expect(page.locator('.app-sidebar')).toBeInViewport()
      await expect(page.locator('.app-sidebar')).toHaveCSS('height', height + 'px')
      await page.keyboard.press('Escape')
      await expect(page.locator('.app-sidebar')).not.toBeInViewport()
    }
  }
})
