import { expect, test } from '@playwright/test'

const FORCE = { username: 'e2e_force', password: 'E2e-Pass-2026!' }
const NEW_PASSWORD = 'E2e-NewPass-2026!'

test('强制改密：门禁、刷新保持、成功改密后重新登录', async ({ page }) => {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(FORCE.username)
  await page.getByLabel('密码').fill(FORCE.password)
  await page.getByRole('button', { name: '登录' }).click()

  await expect(page).toHaveURL(/\/change-password$/)
  await expect(page.getByRole('heading', { name: '修改初始密码' })).toBeVisible()

  // 直接访问首页仍被拦截
  await page.goto('/')
  await expect(page).toHaveURL(/\/change-password$/)

  // 刷新后仍保持强制改密
  await page.reload()
  await expect(page).toHaveURL(/\/change-password$/)

  // 前端校验：两次输入不一致
  await page.locator('input[name="old_password"]').fill(FORCE.password)
  await page.locator('input[name="new_password"]').fill(NEW_PASSWORD)
  await page.locator('input[name="confirm_password"]').fill(NEW_PASSWORD + 'x')
  await page.getByRole('button', { name: '修改密码' }).click()
  await expect(page.locator('.login-error')).toContainText('不一致')

  // 成功改密
  await page.locator('input[name="confirm_password"]').fill(NEW_PASSWORD)
  await page.getByRole('button', { name: '修改密码' }).click()
  await expect(page).toHaveURL(/\/login$/)
  await expect(page.getByText('密码修改成功')).toBeVisible()

  // 旧密码失效
  await page.getByLabel('用户名').fill(FORCE.username)
  await page.getByLabel('密码').fill(FORCE.password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page).toHaveURL(/\/login$/)
  await expect(page.locator('.login-error')).toBeVisible()

  // 新密码可登录
  await page.getByLabel('密码').fill(NEW_PASSWORD)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page).toHaveURL(/\/$/)
  await expect(page.getByRole('button', { name: '退出' })).toBeVisible()
})
