import { useState, type FormEvent } from 'react'
import { Navigate, useLocation, useNavigate } from 'react-router'
import { NormalizedError } from '../shared/api'
import { useAuth } from '../shared/auth/AuthProvider'
import { resolveAuthRedirect } from '../shared/auth/guards'

interface LocationState {
  from?: string
  message?: string
}

/**
 * 登录页：只负责收集凭据并调用 AuthProvider.login。
 * 已登录（含强制改密）不得停留在本页，统一交给 resolveAuthRedirect 决策。
 */
export default function LoginPage() {
  const { status, user, login } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const state = (location.state as LocationState | null) ?? null

  const [username, setUsername] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  const redirect = resolveAuthRedirect({
    status,
    mustChangePassword: user?.must_change_password === true,
    pathname: '/login',
  })
  if (redirect !== null) {
    return <Navigate to={redirect} replace />
  }

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setError('')
    setSubmitting(true)
    try {
      await login(username.trim(), password)
      navigate(state?.from ?? '/', { replace: true })
    } catch (cause) {
      setError(cause instanceof NormalizedError ? cause.message : '登录失败，请稍后重试')
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div className="login-page">
      <form className="login-form" onSubmit={onSubmit}>
        <h1 className="login-title">登录管理系统</h1>

        {state?.message && <p className="login-success" role="status">{state.message}</p>}

        <label className="login-field">
          <span>用户名</span>
          <input
            name="username"
            autoComplete="username"
            value={username}
            onChange={(e) => setUsername(e.target.value)}
            required
          />
        </label>

        <label className="login-field">
          <span>密码</span>
          <input
            name="password"
            type="password"
            autoComplete="current-password"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            required
          />
        </label>

        {error !== '' && <p className="login-error">{error}</p>}

        <button className="login-submit" type="submit" disabled={submitting}>
          {submitting ? '登录中…' : '登录'}
        </button>
      </form>
    </div>
  )
}
