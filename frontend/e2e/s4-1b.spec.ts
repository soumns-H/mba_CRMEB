import { expect, test, type Page } from '@playwright/test'

const MENU_MANAGER = { username: 'e2e_menus', password: 'E2e-Pass-2026!' }
const ROLE_MANAGER = { username: 'e2e_roles', password: 'E2e-Pass-2026!' }

async function login(page: Page, user: { username: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(user.username)
  await page.getByLabel('密码').fill(user.password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: /账户菜单/ })).toBeVisible()
}

function menuRow(page: Page, path: string) {
  return page.locator('table.data-table tbody tr', {
    has: page.locator('code', { hasText: new RegExp(`^${path.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`) }),
  }).first()
}

async function openRoleDetail(page: Page, code: string) {
  await page.goto('/system/roles')
  await page.getByRole('textbox', { name: '搜索角色' }).fill(code)
  const row = page.locator('.role-list-item', { hasText: code }).first()
  await row.click()
  await expect(page.getByRole('heading', { name: /角色详情/ })).toBeVisible()
}

async function setMenuChecked(page: Page, path: string, checked: boolean) {
  const custom = page.getByRole('button', { name: /自定义菜单/ })
  if (await custom.getAttribute('aria-expanded') !== 'true') await custom.click()
  const label = page.locator('.role-menu-tree label', {
    has: page.locator('code').filter({ hasText: new RegExp(`^${path.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`) }),
  }).first()
  const input = label.locator('input[type="checkbox"]')
  if (checked) {
    await input.check()
  } else {
    await input.uncheck()
  }
}

async function restoreMenuManagerRow(page: Page): Promise<void> {
  await page.goto('/system/menus')
  const row = menuRow(page, '/system/menus')
  if (await row.getByRole('button', { name: '启用' }).count() > 0) {
    await row.getByRole('button', { name: '启用' }).click()
    await page.getByRole('button', { name: '确认' }).click()
  }
  await row.getByRole('button', { name: '编辑' }).click()
  await page.getByLabel('名称').fill('菜单管理')
  await page.getByRole('button', { name: '保存', exact: true }).click()
}

test('菜单重命名与启停后侧栏即时刷新', async ({ page }) => {
  await login(page, MENU_MANAGER)
  await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '菜单管理' })).toBeVisible()
  await page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '菜单管理' }).click()

  try {
    const row = menuRow(page, '/system/menus')
    await row.getByRole('button', { name: '编辑' }).click()
    await page.getByLabel('名称').fill('菜单管理X')
    await page.getByRole('button', { name: '保存', exact: true }).click()
    await expect(page.locator('.form-success')).toContainText('菜单已更新')
    await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '菜单管理X' })).toBeVisible()
    await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '菜单管理', exact: true })).toHaveCount(0)

    // 恢复名称并验证刷新
    await menuRow(page, '/system/menus').getByRole('button', { name: '编辑' }).click()
    await page.getByLabel('名称').fill('菜单管理')
    await page.getByRole('button', { name: '保存', exact: true }).click()
    await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '菜单管理', exact: true })).toBeVisible()

    // 停用：侧栏立即消失
    await menuRow(page, '/system/menus').getByRole('button', { name: '停用' }).click()
    await page.getByRole('button', { name: '确认' }).click()
    await expect(page.locator('.form-success')).toContainText('菜单已停用')
    await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '菜单管理', exact: true })).toHaveCount(0)
    await expect(page.getByRole('heading', { name: '菜单管理' })).toBeVisible()

    // 启用：侧栏立即恢复
    await menuRow(page, '/system/menus').getByRole('button', { name: '启用' }).click()
    await page.getByRole('button', { name: '确认' }).click()
    await expect(page.locator('.form-success')).toContainText('菜单已启用')
    await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '菜单管理', exact: true })).toBeVisible()
  } finally {
    await restoreMenuManagerRow(page)
  }
})

test('当前账号角色权限变更后按钮即时刷新', async ({ page }) => {
  await login(page, ROLE_MANAGER)
  await openRoleDetail(page, 'e2e_roles_role')
  const createPerm = page.locator('.perm-group label', { hasText: 'sys.role.create' }).locator('input')

  try {
    await createPerm.uncheck()
    await page.getByRole('button', { name: '保存权限' }).click()
    await expect(page.locator('.form-success')).toContainText('权限绑定已保存')
    await expect(page.getByRole('button', { name: '新建角色' })).toHaveCount(0)

    await createPerm.check()
    await page.getByRole('button', { name: '保存权限' }).click()
    await expect(page.getByRole('button', { name: '新建角色' })).toBeVisible()
  } finally {
    if (await page.getByRole('button', { name: '保存权限' }).count() > 0) {
      await createPerm.check()
      const save = page.getByRole('button', { name: '保存权限' })
      if (await save.isEnabled()) await save.click()
    }
  }
})

test('当前账号角色菜单绑定后侧栏即时刷新', async ({ page }) => {
  await login(page, ROLE_MANAGER)
  await openRoleDetail(page, 'e2e_roles_role')

  try {
    await setMenuChecked(page, '/system', true)
    await setMenuChecked(page, '/system/roles', true)
    await page.getByRole('button', { name: '保存权限' }).click()
    await expect(page.locator('.form-success')).toContainText('菜单绑定已保存')
    await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '权限与角色', exact: true })).toBeVisible()

    await setMenuChecked(page, '/system', false)
    await setMenuChecked(page, '/system/roles', false)
    await page.getByRole('button', { name: '保存权限' }).click()
    await expect(page.locator('.form-success')).toContainText('菜单绑定已保存')
    await expect(page.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '权限与角色', exact: true })).toHaveCount(0)
  } finally {
    if (await page.getByRole('button', { name: '保存权限' }).count() > 0) {
      await setMenuChecked(page, '/system', false)
      await setMenuChecked(page, '/system/roles', false)
      const save = page.getByRole('button', { name: '保存权限' })
      if (await save.isEnabled()) await save.click()
    }
  }
})
