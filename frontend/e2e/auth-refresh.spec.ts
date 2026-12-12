import { expect, test, type Page } from '@playwright/test'

const SUPER = { username: 'e2e_super', password: 'E2e-Pass-2026!' }

async function login(page: Page, username: string, password: string) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(username)
  await page.getByLabel('密码').fill(password)
  await page.getByRole('button', { name: '登录' }).click()
}

test('刷新浏览器通过 Refresh Cookie 恢复登录，并携带 CSRF Header', async ({ page }) => {
  await login(page, SUPER.username, SUPER.password)
  await expect(page.getByText('E2E 超管')).toBeVisible()

  const refreshRequests: Array<{ url: string; csrf?: string }> = []
  page.on('request', (request) => {
    if (request.url().includes('/api/v1/auth/refresh')) {
      refreshRequests.push({ url: request.url(), csrf: request.headers()['x-csrf-token'] })
    }
  })

  await page.reload()

  await expect(page.getByText('E2E 超管')).toBeVisible()
  expect(refreshRequests.length).toBeGreaterThanOrEqual(1)
  expect(refreshRequests[0]?.csrf).toBeTruthy()

  const cookies = await page.context().cookies()
  expect(cookies.some((cookie) => cookie.name === 'ms_rt' || cookie.name === '__Host-ms_rt')).toBe(true)
})
