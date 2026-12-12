import { describe, expect, it } from 'vitest'
import type { AuthorizedClient } from '../../src/shared/api/authorizedClient'
import { createUsersApi } from '../../src/shared/api/users'
import { canToggleRole, toggleRole, validateCreateUser, validateResetPassword } from '../../src/shared/users/userUtils'

describe('users api', () => {
  it('使用约定的路径与请求体', async () => {
    const calls: Array<{ method: string; path: string; options?: unknown }> = []
    const client = {
      get: async (path: string, options?: unknown) => { calls.push({ method: 'GET', path, options }); return { list: [], total: 0, page: 1, page_size: 20 } },
      post: async (path: string, options?: unknown) => { calls.push({ method: 'POST', path, options }); return {} },
      put: async (path: string, options?: unknown) => { calls.push({ method: 'PUT', path, options }); return {} },
    } as unknown as AuthorizedClient

    const api = createUsersApi(client)
    await api.list({ page: 2, page_size: 20, keyword: 'ops', status: 1 })
    await api.create({ username: 'ops', nickname: '运维', password: 'Abc123' })
    await api.update('7', '新昵称')
    await api.updateStatus('7', 0)
    await api.updateRoles('7', ['1', '2'])
    await api.resetPassword('7', 'Abc123')
    await api.roleOptions()

    expect(calls.map((c) => `${c.method} ${c.path}`)).toEqual([
      'GET /system/users',
      'POST /system/users',
      'PUT /system/users/7',
      'PUT /system/users/7/status',
      'PUT /system/users/7/roles',
      'POST /system/users/7/reset-password',
      'GET /system/user-role-options',
    ])
    expect(calls[2]?.options).toEqual({ body: { nickname: '新昵称' } })
    expect(calls[4]?.options).toEqual({ body: { role_ids: ['1', '2'] } })
    expect(calls[5]?.options).toEqual({ body: { new_password: 'Abc123' } })
  })
})

describe('validateCreateUser', () => {
  const base = { username: 'ops_zhang', nickname: '张三', password: 'Abc123', confirmPassword: 'Abc123' }

  it('合法输入通过', () => {
    expect(validateCreateUser(base)).toBeNull()
  })

  it('用户名格式与长度', () => {
    expect(validateCreateUser({ ...base, username: 'ab' })).toContain('用户名')
    expect(validateCreateUser({ ...base, username: 'bad name' })).toContain('用户名')
  })

  it('密码 6–12 与一致性', () => {
    expect(validateCreateUser({ ...base, password: 'Abc12', confirmPassword: 'Abc12' })).toContain('6–12')
    expect(validateCreateUser({ ...base, password: 'Abc1234567890', confirmPassword: 'Abc1234567890' })).toContain('6–12')
    expect(validateCreateUser({ ...base, confirmPassword: 'Other1' })).toContain('不一致')
  })

  it('多字节密码按 UTF-8 字节计数（与后端 strlen 一致）', () => {
    // 4 个汉字 = 12 字节：合法
    expect(validateCreateUser({ ...base, password: '密码密码', confirmPassword: '密码密码' })).toBeNull()
    // 5 个汉字 = 15 字节：超限
    expect(validateCreateUser({ ...base, password: '密码密码密', confirmPassword: '密码密码密' })).toContain('6–12')
    // 2 个汉字 = 6 字节：合法
    expect(validateCreateUser({ ...base, password: '密码', confirmPassword: '密码' })).toBeNull()
  })
})

describe('validateResetPassword', () => {
  it('边界与一致性', () => {
    expect(validateResetPassword('Abc123', 'Abc123')).toBeNull()
    expect(validateResetPassword('Abc12', 'Abc12')).toContain('6–12')
    expect(validateResetPassword('Abc123', 'Abc124')).toContain('不一致')
  })

  it('多字节按字节计数', () => {
    expect(validateResetPassword('密码密码密', '密码密码密')).toContain('6–12')
    expect(validateResetPassword('密码', '密码')).toBeNull()
  })
})

describe('role selection', () => {
  const active = { id: '1', code: 'ops', name: '运营', is_super: false, status: 1 }
  const disabled = { id: '2', code: 'old', name: '旧角色', is_super: false, status: 0 }

  it('停用角色：已绑定可取消，未绑定不可选', () => {
    expect(canToggleRole(active, [])).toBe(true)
    expect(canToggleRole(disabled, [])).toBe(false)
    expect(canToggleRole(disabled, ['2'])).toBe(true)
  })

  it('切换集合不修改原数组', () => {
    const original = ['1']
    expect(toggleRole(original, '2')).toEqual(['1', '2'])
    expect(toggleRole(original, '1')).toEqual([])
    expect(original).toEqual(['1'])
  })
})
