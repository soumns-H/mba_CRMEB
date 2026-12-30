import { describe, expect, it } from 'vitest'
import type { AuthorizedClient } from '../../src/shared/api/authorizedClient'
import type { AdminSessionItem, AdminSessionListResult } from '../../src/shared/api/sessions'
import { createSessionsApi } from '../../src/shared/api/sessions'
import {
  buildAdminSessionQuery,
  canRevokeSession,
  endReasonLabel,
  formatSessionTime,
  sessionUserLabel,
  statusLabel,
} from '../../src/shared/sessions/sessionUtils'

const item: AdminSessionItem = {
  id: '01JABCDEFGHJKMNPQRSTVWXYZ0',
  user_id: '9007199254740993',
  username: 'alice',
  nickname: '爱丽丝',
  status: 'active',
  login_ip: '127.0.0.1',
  user_agent: 'Mozilla/5.0',
  device_label: 'Chrome',
  created_at: '2026-12-13T02:00:00Z',
  last_seen_at: '2026-12-13T03:00:00Z',
  absolute_expires_at: '2026-12-20T02:00:00Z',
  ended_at: null,
  end_reason: null,
}

const result: AdminSessionListResult = { list: [item], total: 1, page: 1, page_size: 20 }

describe('sessions api', () => {
  it('列表路径与参数、ID 字符串', async () => {
    const calls: Array<{ path: string; options?: unknown }> = []
    const client = {
      get: async (path: string, options?: unknown) => { calls.push({ path, options }); return result },
      del: async (path: string) => { calls.push({ path }); return null },
    } as unknown as AuthorizedClient
    const api = createSessionsApi(client)
    const { signal } = new AbortController()
    const data = await api.listAdmin({ keyword: 'alice', status: 'all', page: 2, page_size: 50 }, signal)
    expect(calls[0]?.path).toBe('/system/sessions')
    expect(calls[0]?.options).toEqual({ signal, query: { keyword: 'alice', status: 'all', page: 2, page_size: 50 } })
    expect(data.list[0]?.user_id).toBe('9007199254740993')
    await api.adminRevoke(item.user_id, item.id)
    expect(calls[1]?.path).toBe(`/auth/users/${item.user_id}/sessions/${item.id}`)
  })

  it('空查询参数不发送', async () => {
    let query: unknown
    const client = {
      get: async (_path: string, options?: { query?: unknown }) => { query = options?.query; return result },
    } as unknown as AuthorizedClient
    await createSessionsApi(client).listAdmin(buildAdminSessionQuery('  ', 'active', 1, 20))
    expect(query).toEqual({ status: 'active', page: 1, page_size: 20 })
  })
})

describe('session display utils', () => {
  it('状态与终止原因映射', () => {
    expect(statusLabel('active')).toBe('有效')
    expect(statusLabel('revoked')).toBe('已撤销')
    expect(statusLabel('expired')).toBe('已过期')
    expect(endReasonLabel('admin_revoked')).toBe('管理员强制下线')
    expect(endReasonLabel('unknown_reason')).toBe('unknown_reason')
    expect(endReasonLabel(null)).toBe('—')
  })

  it('用户展示与强制下线条件', () => {
    expect(sessionUserLabel(item)).toBe('alice（爱丽丝）')
    expect(sessionUserLabel({ ...item, nickname: null })).toBe('alice')
    expect(sessionUserLabel({ ...item, username: null })).toBe('#9007199254740993')
    expect(canRevokeSession(item)).toBe(true)
    expect(canRevokeSession({ ...item, username: 'Admin' })).toBe(false)
    expect(canRevokeSession({ ...item, status: 'revoked' })).toBe(false)
    expect(canRevokeSession({ ...item, username: null })).toBe(false)
  })

  it('时间格式化与空值', () => {
    expect(formatSessionTime(null)).toBe('—')
    expect(formatSessionTime('bad')).toBe('bad')
    expect(formatSessionTime('2026-12-13T02:00:00Z')).toMatch(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/)
  })
})
