// @vitest-environment jsdom
import { act, StrictMode, type ReactNode } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SystemAuditPage from '../../src/pages/system/SystemAuditPage'
import SystemSessionsPage from '../../src/pages/system/SystemSessionsPage'
import { auditApi } from '../../src/shared/api/audit'
import { NormalizedError } from '../../src/shared/api/errors'
import { sessionsApi, type AdminSessionListResult } from '../../src/shared/api/sessions'
import { dismissNotice, getNotices } from '../../src/shared/errors/notifications'

vi.mock('../../src/shared/auth/authContext', () => ({
  useAuth: () => ({ hasPermission: (code: string) => code === 'sys.session.revoke' }),
}))

;(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true

const host = document.createElement('div')
let root: ReturnType<typeof createRoot>

beforeEach(() => {
  vi.useFakeTimers()
  document.body.append(host)
  root = createRoot(host)
})

afterEach(() => {
  act(() => root.unmount())
  host.remove()
  vi.useRealTimers()
  vi.restoreAllMocks()
  getNotices().forEach(({ id }) => dismissNotice(id))
})

async function mount(page: ReactNode) {
  act(() => root.render(<StrictMode>{page}</StrictMode>))
  await act(async () => { await vi.runOnlyPendingTimersAsync() })
}

function fill(selector: string, value: string) {
  const input = host.querySelector<HTMLInputElement>(selector)!
  act(() => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, value)
    input.dispatchEvent(new Event('input', { bubbles: true }))
  })
}

async function select(selector: string, value: string) {
  const field = host.querySelector<HTMLSelectElement>(selector)!
  await act(async () => {
    field.value = value
    field.dispatchEvent(new Event('change', { bubbles: true }))
  })
}

async function click(label: string) {
  const button = Array.from(host.querySelectorAll('button')).find((item) => item.textContent === label)!
  await act(async () => button.click())
}

const sessions: AdminSessionListResult = {
  page: 1, page_size: 20, total: 21,
  list: [{
    id: 'session-1', user_id: '7', username: 'alice', nickname: null, status: 'active',
    device_label: 'PC', login_ip: '127.0.0.1', user_agent: 'test', created_at: '2026-01-01T00:00:00Z',
    last_seen_at: null, absolute_expires_at: '2026-01-01T04:00:00Z', ended_at: null, end_reason: null,
  }],
}

describe('分页列表', () => {
  it('审计首载一次，翻页和调整条数不提交输入中的条件，提交从第一页开始', async () => {
    const list = vi.spyOn(auditApi, 'list').mockImplementation(async ({ page, page_size }) => ({
      page: page!, page_size: page_size!, total: 55, list: [],
    }))
    await mount(<SystemAuditPage />)
    expect(list).toHaveBeenCalledTimes(1)
    fill('[placeholder="login_success"]', ' login_success ')
    await click('下一页')
    expect(list.mock.calls.at(-1)?.[0]).toMatchObject({ event_type: undefined, page: 2 })
    await select('.pager select', '50')
    expect(list.mock.calls.at(-1)?.[0]).toMatchObject({ event_type: undefined, page: 1, page_size: 50 })
    await act(async () => host.querySelector('form')!.requestSubmit())
    expect(list.mock.calls.at(-1)?.[0]).toMatchObject({ event_type: 'login_success', page: 1, page_size: 50 })
  })

  it('审计收起的错误筛选自动展开，校验失败不请求、不展示旧分页，重置后恢复', async () => {
    const list = vi.spyOn(auditApi, 'list').mockResolvedValue({ page: 1, page_size: 20, total: 0, list: [] })
    await mount(<SystemAuditPage />)
    await click('展开筛选')
    fill('.audit-field:last-of-type input', 'bad')
    await click('收起筛选（1）')
    await click('查询')
    expect(host.querySelector('.filter-toggle')?.getAttribute('aria-expanded')).toBe('true')
    expect(host.querySelector('[role="alert"]')?.textContent).toContain('Request ID')
    expect(host.querySelector('.pager, .form-success')).toBeNull()
    expect(list).toHaveBeenCalledTimes(1)
    await click('重置')
    expect(list).toHaveBeenCalledTimes(2)
    expect(host.querySelector('.pager')).not.toBeNull()
  })

  it('切换会话状态立即搜索，旧响应迟到不改写已提交条件和结果', async () => {
    const old = Promise.withResolvers<AdminSessionListResult>()
    const list = vi.spyOn(sessionsApi, 'listAdmin').mockResolvedValue(sessions).mockReturnValueOnce(old.promise)
    await mount(<SystemSessionsPage />)
    fill('.toolbar input', ' alice ')
    await select('.toolbar select', 'all')
    expect(list).toHaveBeenCalledTimes(2)
    expect(list.mock.calls[0][1]?.aborted).toBe(true)
    expect(list.mock.calls[1][1]?.aborted).toBe(false)
    expect(list.mock.calls[1][0]).toEqual({ keyword: 'alice', status: 'all', page: 1, page_size: 20 })
    await act(async () => old.resolve({ ...sessions, total: 0, page: 3, list: [] }))
    expect(host.querySelector('.form-success')?.textContent).toContain('21')
    expect(list).toHaveBeenCalledTimes(2)
    fill('.toolbar input', 'bob')
    await click('刷新本页')
    expect(list.mock.calls.at(-1)?.[0]).toEqual({ keyword: 'alice', status: 'all', page: 1, page_size: 20 })
  })

  it('强制下线后复查原筛选和页码，尾页消失时回退到有效页', async () => {
    const list = vi.spyOn(sessionsApi, 'listAdmin').mockResolvedValueOnce(sessions)
      .mockResolvedValueOnce({ ...sessions, page: 2 })
      .mockResolvedValueOnce({ ...sessions, page: 2, total: 20, list: [] })
      .mockResolvedValueOnce({ ...sessions, total: 20 })
    const revoke = vi.spyOn(sessionsApi, 'adminRevoke').mockResolvedValue(null)
    await mount(<SystemSessionsPage />)
    await click('下一页')
    fill('.toolbar input', 'bob')
    await click('强制下线')
    expect(revoke).not.toHaveBeenCalled()
    await click('确认下线')
    expect(revoke).toHaveBeenCalledWith('7', 'session-1')
    expect(list.mock.calls.map(([query]) => query.page)).toEqual([1, 2, 2, 1])
    expect(list.mock.calls.every(([query]) => !query.keyword)).toBe(true)
    expect(host.querySelector('.pager')?.textContent).toContain('第 1 / 1 页')
  })

  it('强制下线成功但重查失败时分开反馈，隐藏旧表格', async () => {
    vi.spyOn(sessionsApi, 'listAdmin').mockResolvedValueOnce(sessions).mockRejectedValueOnce(
      new NormalizedError({ kind: 'http', code: '503', message: '认证服务暂时不可用' }),
    )
    vi.spyOn(sessionsApi, 'adminRevoke').mockResolvedValue(null)
    await mount(<SystemSessionsPage />)
    await click('强制下线')
    await click('确认下线')
    expect(getNotices()[0]?.message).toContain('已强制下线')
    expect(host.querySelector('.form-error')?.textContent).toContain('认证服务暂时不可用')
    expect(host.querySelector('table, .pager, .dialog, .form-success')).toBeNull()
  })
})
