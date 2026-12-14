const PHP_INT_MAX = 9223372036854775807n
const MAX_SPAN_MS = 90 * 24 * 60 * 60 * 1000

function pad(value: number): string {
  return String(value).padStart(2, '0')
}

/** Date → datetime-local 的本地字符串（无时区，供 input 使用）。 */
export function toLocalInput(date: Date): string {
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

/** datetime-local（浏览器本地时间）→ 带 Z 的 UTC ISO-8601。 */
export function localToIso(value: string): string | null {
  if (value.trim() === '') {
    return null
  }
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) {
    return null
  }
  return date.toISOString().replace(/\.\d{3}Z$/, 'Z')
}

/** UTC ISO-8601 → 浏览器本地展示（固定短格式，宽表更易读）。 */
export function isoToLocalDisplay(iso: string): string {
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) {
    return iso
  }
  const pad = (value: number): string => String(value).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

export function defaultLocalRange(now = new Date()): { from: string; to: string } {
  const from = new Date(now.getTime() - 7 * 24 * 60 * 60 * 1000)
  // datetime-local 精度为分钟；上取整到下一分钟，避免刚写入的审计记录被当前分钟截断
  const to = new Date(now.getTime() + 60 * 1000)
  return { from: toLocalInput(from), to: toLocalInput(to) }
}

export interface AuditQueryInput {
  fromLocal: string
  toLocal: string
  eventType: string
  actorUserId: string
  requestId: string
}

export function validateAuditQuery(input: AuditQueryInput): string | null {
  if (input.fromLocal === '' || input.toLocal === '') {
    return '请选择开始时间和结束时间'
  }
  const from = new Date(input.fromLocal)
  const to = new Date(input.toLocal)
  if (Number.isNaN(from.getTime()) || Number.isNaN(to.getTime())) {
    return '时间格式非法'
  }
  if (from.getTime() > to.getTime()) {
    return '开始时间不得晚于结束时间'
  }
  if (to.getTime() - from.getTime() > MAX_SPAN_MS) {
    return '查询跨度不得超过 90 天'
  }
  if (input.eventType !== '' && !/^[a-z0-9_]{1,48}$/.test(input.eventType)) {
    return '事件类型格式非法'
  }
  if (input.actorUserId !== '') {
    if (!/^[1-9][0-9]*$/.test(input.actorUserId)) {
      return '操作者用户 ID 必须为正整数'
    }
    if (BigInt(input.actorUserId) > PHP_INT_MAX) {
      return '操作者用户 ID 超出范围'
    }
  }
  if (input.requestId !== '' && !/^[A-Za-z0-9_-]{8,64}$/.test(input.requestId)) {
    return 'Request ID 格式非法'
  }
  return null
}

/** 生成后端查询参数；空值不发送。 */
export function buildAuditQuery(input: AuditQueryInput, page: number, pageSize: number) {
  return {
    from: localToIso(input.fromLocal) ?? undefined,
    to: localToIso(input.toLocal) ?? undefined,
    event_type: input.eventType.trim() || undefined,
    actor_user_id: input.actorUserId.trim() || undefined,
    request_id: input.requestId.trim() || undefined,
    page,
    page_size: pageSize,
  }
}

export function metaText(meta: Record<string, string | number> | null): string {
  return meta === null ? '' : JSON.stringify(meta, null, 2)
}

/** 错误/加载状态不得继续展示旧表格与旧分页。 */
export function auditTableVisible(error: string, listLength: number, loading: boolean): boolean {
  return !loading && error === '' && listLength > 0
}

export function auditPagerVisible(error: string, loading: boolean): boolean {
  return !loading && error === ''
}
