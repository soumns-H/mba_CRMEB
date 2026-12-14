import { useState, type FormEvent } from 'react'
import { Navigate, useNavigate } from 'react-router'
import { KeyRound, LayoutDashboard, LockKeyhole, ShieldCheck } from 'lucide-react'
import { NormalizedError } from '../shared/api'
import { useAuth } from '../shared/auth/authContext'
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
    <div className="login-page auth-page">
      <section className="login-brand-panel login-brand-panel--security" aria-label="安全提示">
        <div className="login-brand-top">
          <span className="login-logo"><LayoutDashboard size={22} /></span>
          <span className="login-brand-name">管理系统基座</span>
          <span className="login-version">V1.0</span>
        </div>
        <div className="login-brand-copy">
          <p className="login-eyebrow"><ShieldCheck size={14} /> 账号安全</p>
          <h1>设置新密码，<br />保护您的账号。</h1>
          <p className="login-brand-desc">
            新密码将立即生效，已有登录会话会全部失效。请使用 6–12 位密码并妥善保管。
          </p>
          <ul className="login-feature-list">
            <li><LockKeyhole size={17} /><span>密码不会以明文存储</span></li>
            <li><ShieldCheck size={17} /><span>修改后需要重新登录</span></li>
            <li><KeyRound size={17} /><span>管理员不会向您索取密码</span></li>
          </ul>
        </div>
        <p className="login-brand-foot">安全 · 稳定 · 可审计</p>
      </section>

      <section className="login-panel">
        <form className="login-form" onSubmit={onSubmit}>
          <div className="login-form-head">
            <span className="login-form-icon"><KeyRound size={20} /></span>
            <p className="login-kicker">安全设置</p>
            <h1 className="login-title">修改初始密码</h1>
            {mustChange && (
              <p className="login-hint">首次登录或密码已被重置，请先设置新密码后再进入系统。</p>
            )}
          </div>

          <label className="login-field">
            <span>当前密码</span>
            <input
              name="old_password"
              type="password"
              autoComplete="current-password"
              placeholder="请输入当前密码"
              value={oldPassword}
              onChange={(e) => setOldPassword(e.target.value)}
              required
            />
          </label>

          <label className="login-field">
            <span>新密码（6–12 位）</span>
            <input
              name="new_password"
              type="password"
              autoComplete="new-password"
              placeholder="请输入 6–12 位新密码"
              minLength={6}
              maxLength={12}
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
              placeholder="请再次输入新密码"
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
      </section>
    </div>
  )
}
