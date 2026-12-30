import { describe, expect, it } from 'vitest'
import type { AuthorizedClient } from '../../src/shared/api/authorizedClient'
import { createAuditApi, type AuditListResult } from '../../src/shared/api/audit'
import {
  auditPagerVisible,
  auditTableVisible,
  buildAuditQuery,
  defaultLocalRange,
  isoToLocalDisplay,
  localToIso,
  metaText,
  validateAuditQuery,
} from '../../src/shared/audit/auditUtils'

const result: AuditListResult = {
  list: [{
    id: '9007199254740993',
    event_type: 'login_success',
    actor_user_id: '1',
    target_type: 'auth',
    target_id: 'auth.login',
    result: 'success',
    request_id: 'req-12345678',
    ip: '127.0.0.1',
    created_at: '2026-12-13T05:00:00Z',
    meta: { source: 'web', count: 1 },
  }],
  total: 1,
  page: 1,
  page_size: 20,
}

const validInput = {
  fromLocal: '2026-12-06T10:00',
  toLocal: '2026-12-13T10:00',
  eventType: '',
  actorUserId: '',
  requestId: '',
}

describe('audit api', () => {
  it('发送非空查询参数', async () => {
    const calls: Array<{ path: string; options?: unknown }> = []
    const client = {
      get: async (path: string, options?: unknown) => {
        calls.push({ path, options })
        return result
      },
    } as unknown as AuthorizedClient
    const { signal } = new AbortController()
    const data = await createAuditApi(client).list({
      from: '2026-12-06T02:00:00Z',
      to: '2026-12-13T02:00:00Z',
      event_type: 'login_success',
      actor_user_id: '9007199254740993',
      request_id: 'req-12345678',
      page: 1,
      page_size: 20,
    }, signal)
    expect(calls[0]?.path).toBe('/system/audit')
    expect(calls[0]?.options).toEqual({
      signal,
      query: {
        from: '2026-12-06T02:00:00Z',
        to: '2026-12-13T02:00:00Z',
        event_type: 'login_success',
        actor_user_id: '9007199254740993',
        request_id: 'req-12345678',
        page: 1,
        page_size: 20,
      },
    })
    expect(data.list[0]?.id).toBe('9007199254740993')
  })

  it('空参数不发送', async () => {
    let query: unknown
    const client = {
      get: async (_path: string, options?: { query?: unknown }) => {
        query = options?.query
        return result
      },
    } as unknown as AuthorizedClient
    await createAuditApi(client).list({ page: 1, page_size: 20 })
    expect(query).toEqual({ page: 1, page_size: 20 })
  })
})

describe('audit time conversion', () => {
  it('本地时间转换为 UTC Z', () => {
    const iso = localToIso('2026-12-13T10:00')
    expect(iso).toBe(new Date('2026-12-13T10:00').toISOString().replace(/\.\d{3}Z$/, 'Z'))
    expect(iso?.endsWith('Z')).toBe(true)
  })

  it('空值和非法时间', () => {
    expect(localToIso('')).toBeNull()
    expect(localToIso('not-a-date')).toBeNull()
    expect(isoToLocalDisplay('bad')).toBe('bad')
    expect(isoToLocalDisplay('2026-12-13T02:00:00Z')).toMatch(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/)
  })

  it('默认最近 7 天，结束时间上取整到下一分钟', () => {
    const range = defaultLocalRange(new Date('2026-12-13T10:00:00'))
    expect(range.to).toBe('2026-12-13T10:01')
    expect(range.from).toBe('2026-12-06T10:00')
    expect(validateAuditQuery({ ...validInput, fromLocal: range.from, toLocal: range.to })).toBeNull()
  })
})

describe('audit query validation', () => {
  it('from 不得晚于 to，跨度不超过 90 天', () => {
    expect(validateAuditQuery({ ...validInput, fromLocal: '2026-12-13T10:01' })).toContain('不得晚于')
    expect(validateAuditQuery({ ...validInput, fromLocal: '2026-01-01T00:00' })).toContain('90 天')
  })

  it('event_type / actor / request_id 格式', () => {
    expect(validateAuditQuery({ ...validInput, eventType: 'Bad-Code' })).toContain('事件类型')
    expect(validateAuditQuery({ ...validInput, actorUserId: '0' })).toContain('正整数')
    expect(validateAuditQuery({ ...validInput, actorUserId: '9223372036854775808' })).toContain('超出范围')
    expect(validateAuditQuery({ ...validInput, actorUserId: '9007199254740993' })).toBeNull()
    expect(validateAuditQuery({ ...validInput, requestId: 'short' })).toContain('Request ID')
    expect(validateAuditQuery({ ...validInput, requestId: 'req_12345678' })).toBeNull()
  })
})

describe('audit payload/display', () => {
  it('buildAuditQuery 省略空过滤并携带分页', () => {
    expect(buildAuditQuery(validInput, 2, 50)).toMatchObject({
      event_type: undefined,
      actor_user_id: undefined,
      request_id: undefined,
      page: 2,
      page_size: 50,
    })
    const built = buildAuditQuery({ ...validInput, eventType: 'login_success' }, 1, 20)
    expect(built.event_type).toBe('login_success')
    expect(built.from?.endsWith('Z')).toBe(true)
  })

  it('meta 空/非空', () => {
    expect(metaText(null)).toBe('')
    expect(metaText({ a: 1 })).toContain('"a": 1')
  })

  it('错误或加载状态不渲染旧表格/旧分页', () => {
    expect(auditTableVisible('', 1, false)).toBe(true)
    expect(auditPagerVisible('', false)).toBe(true)
    expect(auditTableVisible('查询失败', 1, false)).toBe(false)
    expect(auditPagerVisible('查询失败', false)).toBe(false)
    expect(auditTableVisible('', 1, true)).toBe(false)
    expect(auditPagerVisible('', true)).toBe(false)
  })
})
