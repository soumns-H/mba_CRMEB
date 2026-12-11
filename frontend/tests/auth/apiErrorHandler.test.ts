import { afterEach, describe, expect, it } from 'vitest'
import { NormalizedError } from '../../src/shared/api'
import { classifyApiError, createGlobalErrorHook } from '../../src/shared/errors/apiErrorHandler'
import { dismissNotice, getNotices } from '../../src/shared/errors/notifications'

function err(code: string, httpStatus: number, message = 'msg'): NormalizedError {
  return new NormalizedError({ kind: 'http', code, message, httpStatus, requestId: 'req-123' })
}

function ctx(path: string) {
  return { path, url: '', baseUrl: '', queryString: '', method: 'GET' as const, headers: {}, timeout: 1000 }
}

afterEach(() => {
  for (const notice of getNotices()) {
    dismissNotice(notice.id)
  }
})

describe('classifyApiError', () => {
  it('AUTH_FORBIDDEN → 统一无权限提示', () => {
    expect(classifyApiError(err('AUTH_FORBIDDEN', 403))).toEqual({
      type: 'notice',
      code: 'AUTH_FORBIDDEN',
      message: '无权执行该操作',
    })
  })

  it('AUTH_PASSWORD_CHANGE_REQUIRED → 强制改密事件', () => {
    expect(classifyApiError(err('AUTH_PASSWORD_CHANGE_REQUIRED', 403)).type).toBe('password_change')
  })

  it('CSRF / ORIGIN 有独立提示', () => {
    expect(classifyApiError(err('AUTH_CSRF_FAILED', 403))).toMatchObject({ code: 'AUTH_CSRF_FAILED' })
    expect(classifyApiError(err('AUTH_ORIGIN_REJECTED', 403))).toMatchObject({ code: 'AUTH_ORIGIN_REJECTED' })
  })

  it('其它 403 保留原始 message', () => {
    expect(classifyApiError(err('CUSTOM_DENIED', 403, '自定义拒绝'))).toMatchObject({ message: '自定义拒绝' })
  })

  it('401 与其它状态不产生全局动作', () => {
    expect(classifyApiError(err('AUTH_TOKEN_INVALID', 401)).type).toBe('ignore')
    expect(classifyApiError(err('COMMON_INTERNAL_ERROR', 500)).type).toBe('ignore')
  })
})

describe('createGlobalErrorHook', () => {
  const hook = createGlobalErrorHook()

  it('403 产生全局通知并保留 code/request_id', () => {
    hook(err('AUTH_FORBIDDEN', 403), ctx('/system/users'))
    const notices = getNotices()
    expect(notices).toHaveLength(1)
    expect(notices[0]).toMatchObject({ code: 'AUTH_FORBIDDEN', requestId: 'req-123' })
  })

  it('登录/刷新/改密路径不全局通知', () => {
    for (const path of ['/auth/login', '/auth/refresh', '/auth/change-password', '/auth/logout']) {
      hook(err('AUTH_FORBIDDEN', 403), ctx(path))
    }
    expect(getNotices()).toHaveLength(0)
  })

  it('首次 401 不被全局拦截', () => {
    hook(err('AUTH_TOKEN_EXPIRED', 401), ctx('/auth/me'))
    expect(getNotices()).toHaveLength(0)
  })
})
