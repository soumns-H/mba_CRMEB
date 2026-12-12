import { expect, test } from '@playwright/test'

const SUPER = { username: 'e2e_super', password: 'E2e-Pass-2026!' }

test('退出后清除 Cookie，旧 Refresh 不能恢复会话', async ({ page }) => {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(SUPER.username)
  await page.getByLabel('密码').fill(SUPER.password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByText('E2E 超管')).toBeVisible()

  await page.getByRole('button', { name: '退出' }).click()
  await expect(page).toHaveURL(/\/login$/)

  const afterLogout = await page.context().cookies()
  expect(afterLogout.some((cookie) => cookie.name === 'ms_rt' || cookie.name === '__Host-ms_rt')).toBe(false)

  await page.reload()
  await expect(page).toHaveURL(/\/login$/)
})
