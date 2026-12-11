import { describe, expect, it } from 'vitest'
import { createElement, type ReactElement } from 'react'
import { renderToStaticMarkup } from 'react-dom/server'
import Can from '../../src/shared/auth/Can'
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

describe('Can', () => {
  it('有权限显示 children', () => {
    const html = render(['sys.user.create'], createElement(Can, { permission: 'sys.user.create' }, '新增用户'))
    expect(html).toContain('新增用户')
  })

  it('无权限不渲染', () => {
    const html = render([], createElement(Can, { permission: 'sys.user.create' }, '新增用户'))
    expect(html).toBe('')
  })

  it('无权限显示 fallback', () => {
    const html = render(
      ['sys.user.read'],
      createElement(Can, { permission: 'sys.user.create', fallback: '无权限' }, '新增用户'),
    )
    expect(html).toBe('无权限')
    expect(html).not.toContain('新增用户')
  })
})
