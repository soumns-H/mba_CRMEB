import type { ErrorHook } from '../api/client'
import type { NormalizedError } from '../api/errors'
import { emitPasswordChangeRequired } from '../auth/authEvents'
import { pushNotice } from './notifications'

/** 局部处理错误的路径：不得再触发全局通知，避免与登录/改密/刷新页面重复提示。 */
const LOCAL_PATHS = ['/auth/login', '/auth/refresh', '/auth/logout', '/auth/change-password']

export type ApiErrorAction =
  | { type: 'ignore' }
  | { type: 'notice'; message: string; code: string }
  | { type: 'password_change' }

/**
 * 403 分类（纯函数）：
 *  - 401 一律交给认证重试/失效链路，全局不得提前拦截
 *  - 仅 403 产生统一提示
 */
export function classifyApiError(error: NormalizedError): ApiErrorAction {
  if (error.httpStatus !== 403) {
    return { type: 'ignore' }
  }

  switch (error.code) {
    case 'AUTH_PASSWORD_CHANGE_REQUIRED':
      return { type: 'password_change' }
    case 'AUTH_FORBIDDEN':
      return { type: 'notice', code: error.code, message: '无权执行该操作' }
    case 'AUTH_CSRF_FAILED':
      return { type: 'notice', code: error.code, message: '安全校验失败（CSRF），请刷新页面后重试' }
    case 'AUTH_ORIGIN_REJECTED':
      return { type: 'notice', code: error.code, message: '请求来源校验失败，请从系统页面内操作' }
    default:
      return { type: 'notice', code: error.code, message: error.message }
  }
}

export function createGlobalErrorHook(): ErrorHook {
  return (error, ctx) => {
    if (LOCAL_PATHS.some((path) => ctx.path === path)) {
      return
    }

    const action = classifyApiError(error)
    if (action.type === 'password_change') {
      emitPasswordChangeRequired()
      return
    }
    if (action.type === 'notice') {
      pushNotice({
        message: action.message,
        code: action.code,
        requestId: error.requestId,
      })
    }
  }
}
