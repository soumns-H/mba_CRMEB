import { describe, expect, it } from 'vitest'
import { resolveAuthRedirect } from '../../src/shared/auth/guards'

describe('resolveAuthRedirect', () => {
  const cases: Array<[string, Parameters<typeof resolveAuthRedirect>[0], string | null]> = [
    ['普通用户访问首页', { status: 'authenticated', mustChangePassword: false, pathname: '/' }, null],
    ['普通用户访问改密页', { status: 'authenticated', mustChangePassword: false, pathname: '/change-password' }, '/'],
    ['普通用户停留登录页', { status: 'authenticated', mustChangePassword: false, pathname: '/login' }, '/'],
    ['强制改密访问首页', { status: 'authenticated', mustChangePassword: true, pathname: '/' }, '/change-password'],
    ['强制改密访问任意页', { status: 'authenticated', mustChangePassword: true, pathname: '/system/users' }, '/change-password'],
    ['强制改密停留在改密页', { status: 'authenticated', mustChangePassword: true, pathname: '/change-password' }, null],
    ['强制改密停留在登录页', { status: 'authenticated', mustChangePassword: true, pathname: '/login' }, '/change-password'],
    ['未登录不拦截', { status: 'anonymous', mustChangePassword: false, pathname: '/' }, null],
    ['加载中不拦截', { status: 'loading', mustChangePassword: false, pathname: '/' }, null],
    ['故障态不拦截', { status: 'error', mustChangePassword: false, pathname: '/' }, null],
  ]

  it.each(cases)('%s', (_name, input, expected) => {
    expect(resolveAuthRedirect(input)).toBe(expected)
  })
})
