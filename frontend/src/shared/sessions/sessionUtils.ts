import type { AdminSessionItem, AdminSessionStatus } from '../api/sessions'
import { isSystemAdmin } from '../users/userUtils'

const STATUS_LABELS: Record<AdminSessionStatus, string> = {
  active: '有效',
  revoked: '已撤销',
  expired: '已过期',
}

const END_REASON_LABELS: Record<string, string> = {
  user_deleted: '用户已删除',
  admin_revoked: '管理员强制下线',
  user_revoke: '用户退出',
  idle_timeout: '空闲超时',
  absolute_timeout: '绝对超时',
  password_reset: '密码重置',
  password_changed: '密码修改',
  replay_detected: '刷新令牌重放',
  rotated: '令牌轮换',
}

export function statusLabel(status: string): string {
  return STATUS_LABELS[status as AdminSessionStatus] ?? status
}

export function endReasonLabel(reason: string | null): string {
  if (reason === null || reason === '') {
    return '—'
  }
  return END_REASON_LABELS[reason] ?? reason
}

export function formatSessionTime(iso: string | null): string {
  if (iso === null || iso === '') {
    return '—'
  }
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) {
    return iso
  }
  const pad = (value: number): string => String(value).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

export function sessionUserLabel(item: AdminSessionItem): string {
  if (item.username === null) {
    return `#${item.user_id}`
  }
  return item.nickname !== null && item.nickname !== '' && item.nickname !== item.username
    ? `${item.username}（${item.nickname}）`
    : item.username
}

export function canRevokeSession(item: AdminSessionItem): boolean {
  return item.status === 'active' && item.username !== null && !isSystemAdmin(item.username) && item.user_id !== ''
}

export function buildAdminSessionQuery(
  keyword: string,
  status: 'active' | 'revoked' | 'expired' | 'all',
  page: number,
  pageSize: number,
) {
  return {
    keyword: keyword.trim() || undefined,
    status,
    page,
    page_size: pageSize,
  }
}
