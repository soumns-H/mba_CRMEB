import { expect, test, type Page } from '@playwright/test'
import { ROUTE_REGISTRY } from '../src/app/routeRegistry'
import type { MenuOptions } from '../src/shared/api/menus'

const MANAGER = { username: 'e2e_menus', password: 'E2e-Pass-2026!' }

async function login(page: Page) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(MANAGER.username)
  await page.getByLabel('密码').fill(MANAGER.password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: /账户菜单/ })).toBeVisible()
}

async function createDirectory(page: Page, name: string, path: string, parentLabel?: string) {
  await page.getByRole('button', { name: '新增' }).click()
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
  // 子目录创建后自动展开父目录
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

  // 详情已确认有子菜单，不再要求确认一次不可能成功的操作。
  await renamedRow.getByRole('button', { name: '删除' }).click()
  await expect(page.locator('.form-error')).toContainText('子菜单')
  await expect(page.locator('.dialog')).toHaveCount(0)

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

test('系统基础菜单无删除入口且不误报成功', async ({ page }) => {
  await login(page)
  await page.goto('/system/menus')
  const row = page.locator('table.data-table tbody tr', {
    has: page.locator('code', { hasText: /^\/system$/ }),
  }).first()
  await expect(row).toContainText('基础菜单')
  await expect(row.getByRole('button', { name: '删除' })).toHaveCount(0)
  await expect(page.locator('.form-success')).toHaveCount(0)
})

test('前端页面在后端均有匹配的组件、路径及权限，浏览列表不预取表单选项', async ({ page }) => {
  await login(page)
  let requests = 0
  page.on('request', (request) => {
    if (request.url().endsWith('/system/menu-options')) requests++
  })
  await page.goto('/system/menus')
  const row = page.locator('table.data-table tbody tr', {
    has: page.locator('code', { hasText: /^\/system\/users$/ }),
  })
  await expect(row).toBeVisible()
  expect(requests).toBe(0)
  const response = page.waitForResponse('**/system/menu-options')
  await row.getByRole('button', { name: '编辑' }).click()
  const options: MenuOptions = (await (await response).json()).data
  await expect(page.getByRole('heading', { name: '编辑菜单' })).toBeVisible()
  expect(requests).toBe(1)
  for (const { component, path, permission } of ROUTE_REGISTRY) {
    expect(options.components).toContainEqual(expect.objectContaining({ component, path }))
    expect(options.permission_codes.map((item) => item.code)).toContain(permission)
  }
})

test('菜单刷新保持高度，新增表单可以切换类型，权限清单已移除', async ({ page }) => {
  await login(page)
  await page.goto('/system/menus')
  await expect(page.locator('tbody tr').first()).toBeVisible()
  await expect(page.locator('tbody')).not.toContainText('/system/permissions')
  for (const { path, title } of ROUTE_REGISTRY) {
    const row = page.locator('tbody tr').filter({ has: page.locator('code', { hasText: path }) })
    await expect(row).toContainText(title)
  }
  const table = page.locator('.table-card')
  const height = (await table.boundingBox())!.height
  await page.route('**/api/v1/system/menus', async (route) => {
    await new Promise((resolve) => setTimeout(resolve, 500))
    await route.continue()
  })
  await page.getByRole('button', { name: '刷新' }).click()
  await expect(table.locator('.spin')).toBeVisible()
  expect((await table.boundingBox())!.height).toBe(height)
  await page.getByRole('button', { name: '新增' }).click()
  const type = page.getByLabel('新增类型')
  await expect(type).toHaveValue('directory')
  await expect(page.locator('.dialog label').first()).toContainText('上级目录')
  await page.getByLabel('路径', { exact: true }).fill('/draft')
  await type.selectOption('menu')
  await expect(page.locator('.spin')).toHaveCount(0)
  await expect(page.getByText('页面', { exact: true })).toBeVisible()
  await type.selectOption('directory')
  await page.mouse.click(4, 4)
  await expect(page.getByLabel('路径', { exact: true })).toHaveValue('/draft')
  await page.getByRole('button', { name: '取消', exact: true }).click()
  await expect(page.locator('.dialog-mask')).toHaveCount(0)
  await expect(page.getByText('页面', { exact: true })).toHaveCount(0)
})
