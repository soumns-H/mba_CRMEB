import { expect, test, type Page } from '@playwright/test'

const MANAGER = { username: 'e2e_menus', password: 'E2e-Pass-2026!' }

async function login(page: Page) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(MANAGER.username)
  await page.getByLabel('密码').fill(MANAGER.password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: '退出' })).toBeVisible()
}

async function createDirectory(page: Page, name: string, path: string, parentLabel?: string) {
  await page.getByRole('button', { name: '新建目录' }).click()
  await page.getByLabel('名称').fill(name)
  await page.getByLabel('路径').fill(path)
  if (parentLabel !== undefined) {
    await page.getByLabel('上级目录').selectOption({ label: parentLabel })
  }
  await page.getByRole('button', { name: '保存' }).click()
  await expect(page.locator('.form-success')).toContainText('菜单已创建')
}

test('菜单树展示、创建目录/子目录、编辑、启停与删除保护', async ({ page }) => {
  await login(page)
  await page.goto('/system/menus')
  await expect(page.getByRole('heading', { name: '菜单管理' })).toBeVisible()
  await expect(page.locator('table.data-table tbody')).toContainText('/system')

  const tag = Date.now()
  const rootName = `E2E目录${tag}`
  const rootPath = `/e2e-${tag}`
  const childName = `E2E子目录${tag}`

  await createDirectory(page, rootName, rootPath)
  await expect(page.locator('table.data-table tbody')).toContainText(rootName)
  await createDirectory(page, childName, `${rootPath}/sub`, rootName)
  // 子目录创建后展开父目录
  await page.locator('table.data-table tbody tr', { hasText: rootName }).first()
    .getByRole('button', { name: '展开或收起' }).click()
  await expect(page.locator('table.data-table tbody')).toContainText(childName)

  // 编辑根目录名称
  const rootRow = page.locator('table.data-table tbody tr', { hasText: rootName }).first()
  await rootRow.getByRole('button', { name: '编辑' }).click()
  await page.getByLabel('名称').fill(`${rootName}改`)
  await page.getByRole('button', { name: '保存' }).click()
  await expect(page.locator('.form-success')).toContainText('菜单已更新')
  await expect(page.locator('table.data-table tbody')).toContainText(`${rootName}改`)

  // 停用根目录
  const renamedRow = page.locator('table.data-table tbody tr', { hasText: `${rootName}改` }).first()
  await renamedRow.getByRole('button', { name: '停用' }).click()
  await page.getByRole('button', { name: '确认' }).click()
  await expect(page.locator('.form-success')).toContainText('菜单已停用')

  // 删除有子节点的目录 → 409
  await renamedRow.getByRole('button', { name: '删除' }).click()
  await page.getByRole('button', { name: '确认删除' }).click()
  await expect(page.locator('.dialog .form-error')).toContainText('子菜单')
  await page.locator('.dialog').getByRole('button', { name: '取消' }).click()

  // 删除子目录后再删父目录
  const childRow = page.locator('table.data-table tbody tr', { hasText: childName }).first()
  await childRow.getByRole('button', { name: '删除' }).click()
  await page.getByRole('button', { name: '确认删除' }).click()
  await expect(page.locator('.form-success')).toContainText('菜单已删除')

  const parentRow = page.locator('table.data-table tbody tr', { hasText: `${rootName}改` }).first()
  await parentRow.getByRole('button', { name: '删除' }).click()
  await page.getByRole('button', { name: '确认删除' }).click()
  await expect(page.locator('.form-success')).toContainText('菜单已删除')
})

test('受保护系统菜单删除返回 409 且不误报成功', async ({ page }) => {
  await login(page)
  await page.goto('/system/menus')
  const row = page.locator('table.data-table tbody tr', {
    has: page.locator('code', { hasText: /^\/system$/ }),
  }).first()
  await row.getByRole('button', { name: '删除' }).click()
  await page.getByRole('button', { name: '确认删除' }).click()
  await expect(page.locator('.dialog .form-error')).toContainText('基础菜单')
  await expect(page.locator('.form-success')).toHaveCount(0)
})
