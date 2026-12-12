import { describe, expect, it } from 'vitest'
import { createElement, type ReactElement } from 'react'
import { renderToStaticMarkup } from 'react-dom/server'
import RequirePermission from '../../src/app/RequirePermission'
import { AuthContext } from '../../src/shared/auth/AuthProvider'

function render(permissions: string[], node: ReactElement): string {
  const value = {
    status: 'authenticated' as const,
    user: { id: '1', username: 'u', nickname: 'n', must_change_password: false },
    permissions,
    menus: [],
    error: null,
    login: async () => undefined,
    logout: async () => undefined,
    reload: async () => undefined,
    resetAuth: () => undefined,
    changePassword: async () => undefined,
    hasPermission: (code: string) => permissions.includes(code),
  }
  return renderToStaticMarkup(createElement(AuthContext.Provider, { value }, node))
}

describe('RequirePermission', () => {
  it('有页面权限时渲染页面', () => {
    const html = render(
      ['sys.user.read'],
      createElement(RequirePermission, { permission: 'sys.user.read' }, '用户页面'),
    )
    expect(html).toBe('用户页面')
  })

  it('无页面权限时显示无权限状态', () => {
    const html = render(
      [],
      createElement(RequirePermission, { permission: 'sys.user.read' }, '用户页面'),
    )
    expect(html).toContain('无访问权限')
    expect(html).toContain('sys.user.read')
    expect(html).not.toContain('用户页面')
  })
})
