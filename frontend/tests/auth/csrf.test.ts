import { describe, expect, it } from 'vitest'
import { csrfHeaders, readCsrfToken } from '../../src/shared/auth/csrf'

describe('csrf cookie', () => {
  it('按精确名称读取 ms_csrf', () => {
    const cookie = 'a=1; ms_csrf=abc123; b=2'
    expect(readCsrfToken(cookie)).toBe('abc123')
    expect(csrfHeaders(cookie)).toEqual({ 'X-CSRF-Token': 'abc123' })
  })

  it('支持 __Host- 前缀且不误匹配相似名称', () => {
    expect(readCsrfToken('xms_csrf=bad; __Host-ms_csrf=good')).toBe('good')
    expect(readCsrfToken('ms_csrf_extra=bad')).toBeNull()
  })

  it('没有 Cookie 时返回空 header', () => {
    expect(readCsrfToken('')).toBeNull()
    expect(csrfHeaders('')).toEqual({})
  })

  it('解码 URL 编码值', () => {
    expect(readCsrfToken('ms_csrf=a%2Bb')).toBe('a+b')
  })
})
