import { expect, test, type Page } from '@playwright/test'

async function login(page: Page, username: string) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(username)
  await page.getByLabel('密码').fill('E2e-Pass-2026!')
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: /账户菜单/ })).toBeVisible()
}

test('微信会员新增、查询、详情、编辑与删除', async ({ page }) => {
  await login(page, 'e2e_super')
  await page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '会员管理' }).click()
  const nickname = '微信会员' + Date.now()
  const openid = 'wx_test_' + Date.now()
  const phone = '139' + Date.now().toString().slice(-8)
  const panel = page.getByRole('dialog')
  const submit = panel.getByRole('button', { name: '保存' })
  const add = page.getByRole('button', { name: '新增会员' })
  const keyword = page.getByPlaceholder('搜索昵称 / 手机号 / 微信 OpenID')
  await add.click()
  await panel.getByLabel('昵称').fill(nickname)
  await submit.click()
  await expect(panel.getByRole('alert')).toContainText('至少填写一项')
  await panel.getByLabel('手机号', { exact: true }).fill(phone)
  await panel.getByLabel('微信 OpenID', { exact: false }).fill(openid)
  await page.mouse.click(3, 3)
  await expect(panel.getByLabel('昵称')).toHaveValue(nickname)
  await submit.click()
  await expect(panel).toHaveCount(0)
  const row = page.getByRole('row').filter({ hasText: nickname })
  for (const term of [nickname, phone, openid]) {
    const query = page.waitForResponse((response) =>
      new URL(response.url()).searchParams.get('keyword') === term && response.status() === 200)
    await keyword.fill(term)
    await query
    await expect(row).toContainText('139****' + phone.slice(-4))
  }
  await add.click()
  await panel.getByLabel('昵称').fill('重复录入')
  await panel.getByLabel('手机号', { exact: true }).fill(phone)
  await submit.click()
  await expect(panel.getByRole('alert')).toContainText('手机号已关联其他会员')
  await panel.getByRole('button', { name: '取消' }).click()

  await row.getByRole('button', { name: '详情' }).click()
  await expect(panel).toContainText(openid)
  await expect(panel).toContainText(phone)
  await panel.getByRole('button', { name: '编辑会员' }).click()
  await panel.getByLabel('昵称').fill(nickname + '新')
  await panel.getByLabel('会员状态').selectOption('0')
  await panel.getByLabel('备注').fill('测试备注')
  await submit.click()
  await expect(row).toContainText(nickname + '新')
  await expect(row).toContainText('停用')
  await page.locator('.toolbar select').selectOption('1')
  await expect(page.getByText('没有符合条件的会员')).toBeVisible()
  await page.locator('.toolbar select').selectOption('0')
  await expect(row).toBeVisible()
  await page.setViewportSize({ width: 390, height: 844 })
  await row.getByRole('button', { name: '编辑' }).click()
  await expect(panel.getByLabel('备注')).toHaveValue('测试备注')
  expect(await panel.evaluate(el => el.scrollWidth - el.clientWidth)).toBe(0)
  await panel.getByRole('button', { name: '取消' }).click()
  await row.getByRole('button', { name: '删除' }).click()
  await expect(panel).toContainText('无法恢复')
  await panel.getByRole('button', { name: '确认删除' }).click()
  await expect(page.getByText('没有符合条件的会员')).toBeVisible()
})

test('无会员权限的后台账号不能访问会员资料', async ({ page, request }) => {
  await login(page, 'e2e_limited')
  await expect(page.getByRole('link', { name: '会员管理' })).toHaveCount(0)
  await page.goto('/system/members')
  await expect(page.getByText('sys.member.read')).toBeVisible()
  const loginRes = await request.post('/api/v1/auth/login', { data: { username: 'e2e_limited', password: 'E2e-Pass-2026!' } })
  const headers = { Authorization: 'Bearer ' + (await loginRes.json()).data.access_token }
  for (const method of ['GET', 'POST', 'PUT', 'DELETE']) {
    const url = '/api/v1/system/members' + (method === 'PUT' || method === 'DELETE' ? '/1' : '')
    expect((await request.fetch(url, { headers, method })).status()).toBe(403)
  }
})
