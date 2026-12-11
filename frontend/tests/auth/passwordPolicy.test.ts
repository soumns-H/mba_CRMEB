import { describe, expect, it } from 'vitest'
import { validatePasswordChange } from '../../src/shared/auth/passwordPolicy'

describe('validatePasswordChange', () => {
  const ok = 'N3w-Password-2026!'

  it('合法输入通过', () => {
    expect(validatePasswordChange('old-password-1', ok, ok)).toBeNull()
  })

  it('新密码长度不足 12', () => {
    expect(validatePasswordChange('old', 'short', 'short')).toBe('新密码长度需为 12–128 位')
  })

  it('新密码超过 128', () => {
    const long = 'a'.repeat(129)
    expect(validatePasswordChange('old', long, long)).toBe('新密码长度需为 12–128 位')
  })

  it('新旧密码相同', () => {
    expect(validatePasswordChange(ok, ok, ok)).toBe('新密码不能与当前密码相同')
  })

  it('两次输入不一致', () => {
    expect(validatePasswordChange('old', ok, ok + 'x')).toBe('两次输入的新密码不一致')
  })

  it('缺少当前密码', () => {
    expect(validatePasswordChange('', ok, ok)).toBe('请输入当前密码')
  })
})
