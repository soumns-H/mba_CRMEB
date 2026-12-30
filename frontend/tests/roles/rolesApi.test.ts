import { describe, expect, it } from 'vitest'
import type { AuthorizedClient } from '../../src/shared/api/authorizedClient'
import { createRolesApi } from '../../src/shared/api/roles'

describe('roles api', () => {
  it('使用约定的路径、查询与请求体', async () => {
    const calls: Array<{ method: string; path: string; options?: unknown }> = []
    const client = {
      get: async (path: string, options?: unknown) => { calls.push({ method: 'GET', path, options }); return { list: [], total: 0, page: 1, page_size: 20 } },
      post: async (path: string, options?: unknown) => { calls.push({ method: 'POST', path, options }); return {} },
      put: async (path: string, options?: unknown) => { calls.push({ method: 'PUT', path, options }); return {} },
    } as unknown as AuthorizedClient

    const roles = createRolesApi(client)
    await roles.list({ page: 2, page_size: 10, keyword: 'ops', status: 1 })
    await roles.create({ code: 'ops', name: '运维' })
    await roles.update('7', { name: '运维2' })
    await roles.updateStatus('7', 0)
    await roles.updatePermissions('7', ['sys.user.read'])
    await roles.updateMenus('7', ['1', '2'])
    await roles.updateAccess('7', ['sys.user.read'], ['2'])
    await roles.permissions()
    await roles.permissionOptions()
    await roles.menuOptions()

    expect(calls.map((c) => `${c.method} ${c.path}`)).toEqual([
      'GET /system/roles',
      'POST /system/roles',
      'PUT /system/roles/7',
      'PUT /system/roles/7/status',
      'PUT /system/roles/7/permissions',
      'PUT /system/roles/7/menus',
      'PUT /system/roles/7/access',
      'GET /system/permissions',
      'GET /system/role-permission-options',
      'GET /system/role-menu-options',
    ])
    expect(calls[3]?.options).toEqual({ body: { status: 0 } })
    expect(calls[6]?.options).toEqual({ body: { permission_codes: ['sys.user.read'], menu_ids: ['2'] } })
    expect(calls[5]?.options).toEqual({ body: { menu_ids: ['1', '2'] } })
  })
})
