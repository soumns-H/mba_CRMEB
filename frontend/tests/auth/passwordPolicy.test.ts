import { describe, expect, it } from 'vitest'
import { validatePasswordChange } from '../../src/shared/auth/passwordPolicy'

describe('validatePasswordChange', () => {
  const ok = 'N3w-Pass' // 8 位

  it('合法输入通过（6 位与 12 位边界）', () => {
    expect(validatePasswordChange('old', 'Abc123', 'Abc123')).toBeNull()
    expect(validatePasswordChange('old', 'Abc123456789', 'Abc123456789')).toBeNull()
    expect(validatePasswordChange('old', ok, ok)).toBeNull()
  })

  it('新密码长度不足 6', () => {
    expect(validatePasswordChange('old', 'Abc12', 'Abc12')).toBe('新密码长度需为 6–12 位')
  })

  it('新密码超过 12', () => {
    const long = 'a'.repeat(13)
    expect(validatePasswordChange('old', long, long)).toBe('新密码长度需为 6–12 位')
  })

  it('新旧密码相同', () => {
    expect(validatePasswordChange(ok, ok, ok)).toBe('新密码不能与当前密码相同')
  })

  it('两次输入不一致', () => {
    expect(validatePasswordChange('old', ok, ok + 'x')).toBe('两次输入的新密码不一致')
  })

  it('多字节密码按 UTF-8 字节计数', () => {
    expect(validatePasswordChange('old', '密码', '密码')).toBeNull() // 6 字节
    expect(validatePasswordChange('old', '密码密码密码', '密码密码密码')).toBe('新密码长度需为 6–12 位') // 18 字节
  })

  it('缺少当前密码', () => {
    expect(validatePasswordChange('', ok, ok)).toBe('请输入当前密码')
  })
})
