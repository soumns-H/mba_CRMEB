/**
 * CSRF Header 读取（T04：Header 必须等于可读 CSRF Cookie）。
 * 只读取可读的 CSRF Cookie，绝不触碰 HttpOnly 的 Refresh Cookie。
 */

const CSRF_COOKIE_NAMES = ['ms_csrf', '__Host-ms_csrf'] as const

export function readCsrfToken(cookie: string | undefined = typeof document === 'undefined' ? undefined : document.cookie): string | null {
  if (!cookie) {
    return null
  }

  for (const name of CSRF_COOKIE_NAMES) {
    const value = readCookie(cookie, name)
    if (value !== null && value !== '') {
      return value
    }
  }
  return null
}

function readCookie(cookie: string, name: string): string | null {
  for (const part of cookie.split(';')) {
    const trimmed = part.trim()
    if (trimmed.startsWith(name + '=')) {
      return decodeURIComponent(trimmed.slice(name.length + 1))
    }
  }
  return null
}

export function csrfHeaders(cookie?: string): Record<string, string> {
  const token = readCsrfToken(cookie)
  return token === null ? {} : { 'X-CSRF-Token': token }
}
