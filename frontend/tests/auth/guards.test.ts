import { describe, expect, it } from 'vitest'
import { resolveAuthRedirect } from '../../src/shared/auth/guards'

describe('resolveAuthRedirect', () => {
  const cases: Array<[string, Parameters<typeof resolveAuthRedirect>[0], string | null]> = [
    ['普通用户访问首页', { status: 'authenticated', pathname: '/' }, null],
    ['普通用户访问改密页', { status: 'authenticated', pathname: '/change-password' }, null],
    ['普通用户停留登录页', { status: 'authenticated', pathname: '/login' }, '/'],
    ['未登录不拦截', { status: 'anonymous', pathname: '/' }, null],
    ['加载中不拦截', { status: 'loading', pathname: '/' }, null],
    ['故障态不拦截', { status: 'error', pathname: '/' }, null],
  ]

  it.each(cases)('%s', (_name, input, expected) => {
    expect(resolveAuthRedirect(input)).toBe(expected)
  })
})
