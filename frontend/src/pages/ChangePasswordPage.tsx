import { useState, type FormEvent } from 'react'
import { Navigate, useNavigate } from 'react-router'
import { NormalizedError } from '../shared/api'
import { useAuth } from '../shared/auth/AuthProvider'
import { validatePasswordChange } from '../shared/auth/passwordPolicy'

/**
 * 强制修改初始密码。
 * 该页面不渲染业务菜单：must_change_password 期间其他受保护路由都会被重定向到这里。
 */
export default function ChangePasswordPage() {
  const { status, user, changePassword, logout } = useAuth()
  const navigate = useNavigate()

  const [oldPassword, setOldPassword] = useState('')
  const [newPassword, setNewPassword] = useState('')
  const [confirmPassword, setConfirmPassword] = useState('')
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  if (status !== 'authenticated') {
    return <Navigate to="/login" replace />
  }

  const mustChange = user?.must_change_password === true

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const validation = validatePasswordChange(oldPassword, newPassword, confirmPassword)
    if (validation !== null) {
      setError(validation)
      return
    }

    setError('')
    setSubmitting(true)
    try {
      await changePassword(oldPassword, newPassword)
      navigate('/login', {
        replace: true,
        state: { message: '密码修改成功，请使用新密码重新登录' },
      })
    } catch (cause) {
      setError(cause instanceof NormalizedError ? cause.message : '修改失败，请稍后重试')
    } finally {
      setSubmitting(false)
    }
  }

  async function onLogout() {
    await logout()
    navigate('/login', { replace: true })
  }

  return (
    <div className="login-page">
      <form className="login-form" onSubmit={onSubmit}>
        <h1 className="login-title">修改初始密码</h1>
        {mustChange && (
          <p className="login-hint">首次登录或密码已被重置，请先设置新密码后再进入系统。</p>
        )}

        <label className="login-field">
          <span>当前密码</span>
          <input
            name="old_password"
            type="password"
            autoComplete="current-password"
            value={oldPassword}
            onChange={(e) => setOldPassword(e.target.value)}
            required
          />
        </label>

        <label className="login-field">
          <span>新密码（12–128 位）</span>
          <input
            name="new_password"
            type="password"
            autoComplete="new-password"
            minLength={12}
            maxLength={128}
            value={newPassword}
            onChange={(e) => setNewPassword(e.target.value)}
            required
          />
        </label>

        <label className="login-field">
          <span>确认新密码</span>
          <input
            name="confirm_password"
            type="password"
            autoComplete="new-password"
            value={confirmPassword}
            onChange={(e) => setConfirmPassword(e.target.value)}
            required
          />
        </label>

        {error !== '' && <p className="login-error" role="alert">{error}</p>}

        <button className="login-submit" type="submit" disabled={submitting}>
          {submitting ? '提交中…' : '修改密码'}
        </button>

        <button className="login-link" type="button" onClick={() => void onLogout()}>
          退出登录
        </button>
      </form>
    </div>
  )
}
