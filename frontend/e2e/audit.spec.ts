import { expect, test, type Page } from '@playwright/test'

const AUDIT_USER = { username: 'e2e_audit', password: 'E2e-Pass-2026!' }
const NO_AUDIT_USER = { username: 'e2e_users', password: 'E2e-Pass-2026!' }

async function login(page: Page, user: { username: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(user.username)
  await page.getByLabel('密码').fill(user.password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: /账户菜单/ })).toBeVisible()
}

test('审计只读用户从导航进入并查询、分页', async ({ page }) => {
  await login(page, AUDIT_USER)
  await page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '审计日志' }).click()
  await expect(page.getByRole('heading', { name: '审计日志' })).toBeVisible()
  await expect(page.locator('.form-success')).toContainText('共')

  // 登录产生 login_success 审计记录
  await page.getByLabel('事件类型').fill('login_success')
  await page.getByRole('button', { name: '查询' }).click()
  await expect(page.locator('.form-success')).toContainText('共')
  await expect(page.locator('table.audit-table tbody')).toContainText('login_success')
  const rows = page.locator('table.audit-table tbody tr')
  expect(await rows.count()).toBeGreaterThan(0)

  // 附加信息可展开，普通转义渲染
  const meta = page.locator('table.audit-table tbody details').first()
  if (await meta.count() > 0) {
    await meta.locator('summary').click()
    await expect(meta.locator('pre.meta-json')).toBeVisible()
  }

  // page_size 切换后仍以服务端结果为准
  await page.locator('.pager select').selectOption('50')
  await expect(page.locator('.form-success')).toContainText('共')
  await expect(page.locator('.pager')).toContainText('条')
})

test('无 sys.audit.read 权限直接访问被拒绝', async ({ page }) => {
  await login(page, NO_AUDIT_USER)
  await page.goto('/system/audit')
  await expect(page.getByText('sys.audit.read')).toBeVisible()
  await expect(page.getByRole('heading', { name: '审计日志' })).toHaveCount(0)
})

test('非法时间范围显示错误，不误报查询成功', async ({ page }) => {
  await login(page, AUDIT_USER)
  await page.goto('/system/audit')
  await expect(page.locator('.form-success')).toContainText('共')
  await expect(page.locator('table.audit-table tbody tr').first()).toBeVisible()
  await expect(page.locator('.pager')).toBeVisible()

  await page.getByLabel('开始时间').fill('2030-01-01T00:00')
  await page.getByRole('button', { name: '查询' }).click()
  await expect(page.locator('.form-error')).toContainText('不得晚于')
  await expect(page.locator('table.audit-table')).toHaveCount(0)
  await expect(page.locator('.pager')).toHaveCount(0)
  await expect(page.locator('.form-success')).toHaveCount(0)
})
