import { expect, test, type Page } from '@playwright/test'

const SUPER = { username: 'e2e_super', password: 'E2e-Pass-2026!' }

async function login(page: Page, username: string, password: string) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(username)
  await page.getByLabel('密码').fill(password)
  await page.getByRole('button', { name: '登录' }).click()
}

test('正常登录进入首页', async ({ page }) => {
  await login(page, SUPER.username, SUPER.password)
  await expect(page).toHaveURL(/\/$/)
  await expect(page.locator('.app-brand')).toHaveText('管理系统基座')
  await expect(page.getByText('E2E 超管')).toBeVisible()
})

test('错误密码显示登录错误且不触发全局退出', async ({ page }) => {
  await login(page, SUPER.username, 'wrong-password-123')
  await expect(page).toHaveURL(/\/login$/)
  await expect(page.locator('.login-error')).toBeVisible()
  await expect(page.getByText('管理系统基座')).toHaveCount(0)
})
