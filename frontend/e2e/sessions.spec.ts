import { expect, test, type Browser, type Page } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import path from 'node:path'

const PASSWORD = 'E2e-Pass-2026!'
const MANAGER = { username: 'e2e_sessions', password: PASSWORD }
const VIEWER = { username: 'e2e_sessions_viewer', password: PASSWORD }
const TARGET = { username: 'e2e_session_target', password: PASSWORD }
const NO_READ = { username: 'e2e_users', password: PASSWORD }

async function login(page: Page, user: { username: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(user.username)
  await page.getByLabel('密码').fill(user.password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: '退出' })).toBeVisible()
}

/** 通过独立浏览器上下文登录目标用户，产生真实 active Session。 */
async function createTargetSession(browser: Browser): Promise<void> {
  const context = await browser.newContext()
  const page = await context.newPage()
  await login(page, TARGET)
  await context.close()
}

test('管理员查看并强制下线目标 Session', async ({ page, browser }) => {
  await createTargetSession(browser)
  await login(page, MANAGER)
  await page.getByRole('link', { name: 'Session 管理' }).click()
  await expect(page.getByRole('heading', { name: 'Session 管理' })).toBeVisible()

  await page.getByPlaceholder('用户名 / 昵称 / Session ID').fill('e2e_session_target')
  await page.getByRole('button', { name: '查询' }).click()
  await expect(page.locator('.form-success')).toContainText('共')
  await expect(page.locator('table.session-table tbody')).toContainText('e2e_session_target')

  await page.getByRole('button', { name: '强制下线' }).click()
  await expect(page.locator('.dialog')).toContainText('e2e_session_target')
  await page.getByRole('button', { name: '确认下线' }).click()
  await expect(page.locator('table.session-table tbody')).toHaveCount(0)
  // 撤销成功会触发 T04 持久熔断，读接口短暂 503；按运维恢复流程释放后继续查询
  await expect(page.locator('.form-error')).toContainText('认证服务暂时不可用')
  execFileSync(process.env.PHP_BINARY ?? 'php', [path.resolve(process.cwd(), '../backend/tests/e2e_recover.php')], { stdio: 'ignore' })
  await page.getByRole('button', { name: '查询' }).click()
  await expect(page.locator('.form-error')).toHaveCount(0)

  // 切换已撤销并核对结果
  await page.locator('.toolbar select').selectOption('revoked')
  await page.getByRole('button', { name: '查询' }).click()
  await expect(page.locator('table.session-table tbody')).toContainText('已撤销')
  await expect(page.locator('table.session-table tbody')).toContainText('管理员强制下线')
})

test('只读账号可查看但无强制下线按钮，后端 DELETE 返回 403', async ({ page, browser, request }) => {
  await createTargetSession(browser)
  await login(page, VIEWER)
  await page.getByRole('link', { name: 'Session 管理' }).click()
  await page.getByPlaceholder('用户名 / 昵称 / Session ID').fill('e2e_session_target')
  await page.getByRole('button', { name: '查询' }).click()
  await expect(page.locator('table.session-table tbody')).toContainText('e2e_session_target')
  await expect(page.getByRole('button', { name: '强制下线' })).toHaveCount(0)

  // 真实后端权限校验：只读账号调用既有 DELETE 必须 403
  const loginRes = await request.post('/api/v1/auth/login', { data: VIEWER })
  expect(loginRes.status()).toBe(200)
  const body = await loginRes.json()
  const token = String(body?.data?.access_token ?? '')
  expect(token).not.toBe('')

  const targetRes = await request.post('/api/v1/auth/login', { data: TARGET })
  expect(targetRes.status()).toBe(200)
  const targetBody = await targetRes.json()
  const targetUserId = String(targetBody?.data?.user?.id ?? '')
  expect(targetUserId).not.toBe('')

  // 从管理页表格取真实 Session ID（只读页面）
  const sid = (await page.locator('table.session-table tbody code').first().innerText()).trim()
  expect(sid).toHaveLength(26)
  const del = await request.delete(`/api/v1/auth/users/${targetUserId}/sessions/${sid}`, {
    headers: { Authorization: `Bearer ${token}` },
  })
  expect(del.status()).toBe(403)
})

test('无 sys.session.read 直接访问被拒绝', async ({ page }) => {
  await login(page, NO_READ)
  await page.goto('/system/sessions')
  await expect(page.getByText('sys.session.read')).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Session 管理' })).toHaveCount(0)
})
