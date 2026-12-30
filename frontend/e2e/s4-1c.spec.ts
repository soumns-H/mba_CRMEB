import { expect, test, type APIRequestContext, type BrowserContext, type Page } from '@playwright/test'
import { backend } from './backend'
import { execFileSync } from 'node:child_process'
import path from 'node:path'

const PASSWORD = 'E2e-Pass-2026!'
const ADMIN = { username: 'e2e_users', password: PASSWORD }
const TARGET = { username: 'e2e_s4c_target', password: PASSWORD }
const SUPER = { username: 'e2e_super', password: PASSWORD }
const ROLE_A = 'e2e_s4c_user_read_role'
const ROLE_B = 'e2e_s4c_role_read_role'

test.describe.configure({ timeout: 120_000 })

async function login(page: Page, user: { username: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('用户名').fill(user.username)
  await page.getByLabel('密码').fill(user.password)
  await page.getByRole('button', { name: '登录' }).click()
  await expect(page.getByRole('button', { name: /账户菜单/ })).toBeVisible()
}

async function apiLogin(request: APIRequestContext, user: { username: string; password: string }): Promise<string> {
  const response = await request.post('/api/v1/auth/login', { data: user })
  expect(response.status()).toBe(200)
  const body = await response.json()
  const token = String(body?.data?.access_token ?? '')
  expect(token).not.toBe('')
  return token
}

async function apiGet(request: APIRequestContext, path: string, token: string) {
  return request.get(path, { headers: { Authorization: `Bearer ${token}` } })
}

function menuPaths(menus: Array<{ path: string; children?: unknown[] }>): string[] {
  const paths: string[] = []
  const walk = (nodes: Array<{ path: string; children?: unknown[] }>): void => {
    for (const node of nodes) {
      paths.push(node.path)
      walk((node.children ?? []) as Array<{ path: string; children?: unknown[] }>)
    }
  }
  walk(menus)
  return paths
}

async function reloadAndReadMe(page: Page): Promise<{ permissions: string[]; menus: Array<{ path: string; children?: unknown[] }> }> {
  const responsePromise = page.waitForResponse(
    (response) => response.url().includes('/api/v1/auth/me') && response.request().method() === 'GET' && response.status() === 200,
  )
  await page.reload()
  const response = await responsePromise
  const body = await response.json()
  return body.data
}

async function openRoleAssignment(page: Page) {
  await page.goto('/system/users')
  await page.getByPlaceholder('搜索用户名 / 昵称').fill(TARGET.username)
  const row = page.locator('table.data-table tbody tr', { hasText: TARGET.username }).first()
  await expect(row).toBeVisible()
  await row.getByRole('button', { name: '分配角色' }).click()
  await expect(page.getByRole('heading', { name: /分配角色/ })).toBeVisible()
}

/** 通过真实 e2e_users 管理页面设置目标用户角色。 */
async function setTargetRoles(page: Page, codes: string[]) {
  await openRoleAssignment(page)
  for (const code of [ROLE_A, ROLE_B]) {
    const option = page.locator('.role-option-list li', { hasText: code }).locator('input')
    if (codes.includes(code)) {
      await option.check()
    } else {
      await option.uncheck()
    }
  }
  await page.getByRole('button', { name: '保存角色' }).click()
  await expect(page.locator('.form-success')).toContainText('角色分配已保存')
  await expect(page.locator('.dialog')).toHaveCount(0)
}

async function restoreViaApi(request: APIRequestContext): Promise<void> {
  const token = await apiLogin(request, ADMIN)
  const list = await apiGet(request, `/api/v1/system/users?keyword=${encodeURIComponent(TARGET.username)}`, token)
  expect(list.status()).toBe(200)
  const listBody = await list.json()
  const matched = (listBody?.data?.list ?? []).filter((item: { username?: string }) => item.username === TARGET.username)
  expect(matched).toHaveLength(1)
  const targetId = String(matched[0].id)

  const options = await apiGet(request, '/api/v1/system/user-role-options', token)
  expect(options.status()).toBe(200)
  const optionsBody = await options.json()
  const roleOptions = optionsBody?.data?.list ?? []
  const roleIds = roleOptions
    .filter((item: { code?: string }) => item.code === ROLE_A || item.code === ROLE_B)
    .map((item: { id?: string }) => String(item.id))
  expect(roleIds).toHaveLength(2)

  const update = await request.put(`/api/v1/system/users/${targetId}/roles`, {
    headers: { Authorization: `Bearer ${token}` },
    data: { role_ids: roleIds },
  })
  expect(update.status()).toBe(200)

  const detail = await apiGet(request, `/api/v1/system/users/${targetId}`, token)
  expect(detail.status()).toBe(200)
  const detailBody = await detail.json()
  const finalRoles = [...(detailBody?.data?.role_ids ?? [])].map(String).sort()
  expect(finalRoles).toEqual([...roleIds].sort())
}

function superPermission(action: 'remove' | 'restore' | 'check') {
  const script = path.resolve(backend, 'tests/e2e_super_permission.php')
  const output = execFileSync(process.env.PHP_BINARY ?? 'php', [script, action], { encoding: 'utf8' })
  const payload = JSON.parse(output.trim())
  expect(payload.ok).toBe(true)
  expect(payload.role?.code).toBe('super_admin')
  expect(payload.role?.is_super).toBe(1)
  expect(payload.role?.status).toBe(1)
  return payload as { permission_id: number; role_id: number; exists: boolean; existed_before: boolean }
}

test('独立 BrowserContext：多角色并集、移除与恢复', async ({ browser, request }) => {
  let adminContext: BrowserContext | null = null
  let targetContext: BrowserContext | null = null
  let primaryError: unknown = null
  let restoreError: unknown = null
  try {
    adminContext = await browser.newContext()
    targetContext = await browser.newContext()
    const adminPage = await adminContext.newPage()
    const targetPage = await targetContext.newPage()

    await login(adminPage, ADMIN)
    await login(targetPage, TARGET)

    // 初始 A + B：/auth/me 并集、菜单无重复、页面与 API 均可访问
    let me = await reloadAndReadMe(targetPage)
    expect(me.permissions).toEqual(expect.arrayContaining(['sys.user.read', 'sys.role.read']))
    const initialPaths = menuPaths(me.menus)
    expect(initialPaths).toEqual(expect.arrayContaining(['/system', '/system/users', '/system/roles']))
    expect(new Set(initialPaths).size).toBe(initialPaths.length)
    await expect(targetPage.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '用户管理', exact: true })).toBeVisible()
    await expect(targetPage.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '权限与角色', exact: true })).toBeVisible()
    await targetPage.goto('/system/users')
    await expect(targetPage.getByRole('heading', { name: '用户管理' })).toBeVisible()
    await targetPage.goto('/system/roles')
    await expect(targetPage.getByRole('heading', { name: '权限与角色' })).toBeVisible()

    let targetToken = await apiLogin(request, TARGET)
    expect((await apiGet(request, '/api/v1/system/users', targetToken)).status()).toBe(200)
    expect((await apiGet(request, '/api/v1/system/roles', targetToken)).status()).toBe(200)

    // 场景一：移除角色 B
    await setTargetRoles(adminPage, [ROLE_A])
    me = await reloadAndReadMe(targetPage)
    expect(me.permissions).toContain('sys.user.read')
    expect(me.permissions).not.toContain('sys.role.read')
    expect(menuPaths(me.menus)).not.toContain('/system/roles')
    await expect(targetPage.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '用户管理', exact: true })).toBeVisible()
    await expect(targetPage.getByRole('navigation', { name: '主菜单' }).getByRole('link', { name: '权限与角色', exact: true })).toHaveCount(0)

    targetToken = await apiLogin(request, TARGET)
    expect((await apiGet(request, '/api/v1/system/users', targetToken)).status()).toBe(200)
    expect((await apiGet(request, '/api/v1/system/roles', targetToken)).status()).toBe(403)
    await targetPage.goto('/system/roles')
    await expect(targetPage.getByText('sys.role.read')).toBeVisible()

    // 场景二：恢复角色 B
    await setTargetRoles(adminPage, [ROLE_A, ROLE_B])
    me = await reloadAndReadMe(targetPage)
    expect(me.permissions).toEqual(expect.arrayContaining(['sys.user.read', 'sys.role.read']))
    expect(menuPaths(me.menus)).toEqual(expect.arrayContaining(['/system/users', '/system/roles']))
    await targetPage.goto('/system/roles')
    await expect(targetPage.getByRole('heading', { name: '权限与角色' })).toBeVisible()
    targetToken = await apiLogin(request, TARGET)
    expect((await apiGet(request, '/api/v1/system/roles', targetToken)).status()).toBe(200)

    // 场景三：移除角色 A，角色 B 保留
    await setTargetRoles(adminPage, [ROLE_B])
    me = await reloadAndReadMe(targetPage)
    expect(me.permissions).toContain('sys.role.read')
    expect(me.permissions).not.toContain('sys.user.read')
    const finalPaths = menuPaths(me.menus)
    expect(finalPaths).not.toContain('/system/users')
    expect(finalPaths).toContain('/system/roles')
    targetToken = await apiLogin(request, TARGET)
    expect((await apiGet(request, '/api/v1/system/users', targetToken)).status()).toBe(403)
    expect((await apiGet(request, '/api/v1/system/roles', targetToken)).status()).toBe(200)
    await targetPage.goto('/system/users')
    await expect(targetPage.getByText('sys.user.read')).toBeVisible()
  } catch (cause) {
    primaryError = cause
  } finally {
    try {
      await restoreViaApi(request)
    } catch (cause) {
      restoreError = cause
      console.error('[s4-1c] target role restore failed', cause)
    } finally {
      await targetContext?.close()
      await adminContext?.close()
    }
  }
  if (primaryError !== null) {
    throw primaryError
  }
  if (restoreError !== null) {
    throw restoreError
  }
})

test('超管只绕过一般权限，不绕过认证与路由声明', async ({ request }) => {
  let restoreInfo: { exists: boolean } | null = null
  try {
    // role-permission-options 需要 sys.role.bind_permission；先精确移除 super_admin 这一条关联
    const removed = superPermission('remove')
    expect(removed.existed_before).toBe(true)
    expect(removed.exists).toBe(false)

    const superToken = await apiLogin(request, SUPER)
    const superResponse = await apiGet(request, '/api/v1/system/role-permission-options', superToken)
    expect(superResponse.status()).toBe(200)

    // 超管不能绕过 HTTP 方法约束：只声明 GET 的接口使用 POST
    const methodResponse = await request.post('/api/v1/system/role-permission-options', {
      headers: { Authorization: `Bearer ${superToken}` },
    })
    expect([403, 404, 405]).toContain(methodResponse.status())

    const targetToken = await apiLogin(request, TARGET)
    const normalResponse = await apiGet(request, '/api/v1/system/role-permission-options', targetToken)
    expect(normalResponse.status()).toBe(403)

    const anonymous = await request.get('/api/v1/system/role-permission-options')
    expect(anonymous.status()).toBe(401)

    const invalid = await request.get('/api/v1/system/role-permission-options', {
      headers: { Authorization: 'Bearer invalid-token' },
    })
    expect(invalid.status()).toBe(401)
  } finally {
    restoreInfo = superPermission('restore')
    expect(restoreInfo.exists).toBe(true)
  }
})
