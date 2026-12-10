/**
 * 环境配置读取 + 有效性校验。
 *
 * 不做「读到什么就用什么」：空串、NaN、0、负数都不是合法的超时时间，
 * 一律回落到默认值，避免把 0ms 超时这类配置错误带进运行期。
 */

const DEFAULT_API_BASE_URL = '/api/v1'
const DEFAULT_TIMEOUT_MS = 15000

function readBaseUrl(raw: string | undefined): string {
  const value = (raw ?? '').trim()
  if (value === '') {
    return DEFAULT_API_BASE_URL
  }

  // 去掉尾部斜杠，避免拼接出 //health
  return value.replace(/\/+$/, '')
}

function readTimeout(raw: string | undefined): number {
  const value = (raw ?? '').trim()
  if (value === '') {
    return DEFAULT_TIMEOUT_MS
  }

  const parsed = Number(value)

  // 有限的正数才有效：NaN / Infinity / 0 / 负数全部回落
  if (!Number.isFinite(parsed) || parsed <= 0) {
    return DEFAULT_TIMEOUT_MS
  }

  return Math.floor(parsed)
}

export const env = {
  apiBaseUrl: readBaseUrl(import.meta.env.VITE_API_BASE_URL),
  timeoutMs: readTimeout(import.meta.env.VITE_REQUEST_TIMEOUT_MS),
  isDev: import.meta.env.DEV,
} as const
