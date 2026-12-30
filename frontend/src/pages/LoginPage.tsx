import { useState, type FormEvent } from 'react'
import { Navigate, useLocation } from 'react-router'
import { CheckCircle2, LayoutDashboard, ShieldCheck, Sparkles } from 'lucide-react'
import { NormalizedError } from '../shared/api'
import { authErrorMessage } from '../shared/auth/refresh'
import { useAuth } from '../shared/auth/authContext'
import { resolveAuthRedirect } from '../shared/auth/guards'

interface LocationState {
  from?: string
  message?: string
}

/**
 * 登录页：只负责收集凭据并调用 AuthProvider.login。
 * 已登录不得停留在本页，统一交给 resolveAuthRedirect 决策。
 */
export default function LoginPage() {
  const { status, login, error: authError, reload } = useAuth()
  const location = useLocation()
  const state = (location.state as LocationState | null) ?? null

  const [username, setUsername] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  const redirect = resolveAuthRedirect({
    status,
    pathname: '/login',
  })
  if (redirect !== null) {
    const from = state?.from
    const target = redirect === '/' && typeof from === 'string' && /^\/(?![\\/])/.test(from)
      ? from
      : redirect
    return <Navigate to={target} replace />
  }

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setError('')
    setSubmitting(true)
    try {
      await login(username.trim(), password)
    } catch (cause) {
      setError(cause instanceof NormalizedError ? authErrorMessage(cause) : '登录失败，请稍后重试')
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div className="login-page">
      <section className="login-brand-panel" aria-label="产品介绍">
        <div className="login-brand-top">
          <span className="login-logo"><LayoutDashboard size={22} /></span>
          <span className="login-brand-name">管理系统</span>
          <span className="login-version">V1.0</span>
        </div>

        <div className="login-brand-copy">
          <p className="login-eyebrow"><Sparkles size={14} /> 企业级后台基础能力</p>
          <h1>让管理回归清晰、<br />让每一步操作可信。</h1>
          <p className="login-brand-desc">
            统一的身份认证、权限控制与运营管理能力，为组织提供稳定、可审计的数字化工作台。
          </p>
          <ul className="login-feature-list">
            <li><ShieldCheck size={17} /><span>细粒度 RBAC 权限与路由保护</span></li>
            <li><CheckCircle2 size={17} /><span>完整审计、会话与安全治理</span></li>
            <li><LayoutDashboard size={17} /><span>统一、可扩展的管理界面</span></li>
          </ul>
        </div>

        <div className="login-visual" aria-hidden="true">
          <div className="login-visual-window">
            <div className="login-visual-bar"><i /><i /><i /></div>
            <div className="login-visual-body">
              <span className="login-visual-nav" />
              <div className="login-visual-content">
                <span className="login-visual-title" />
                <div className="login-visual-cards"><i /><i /></div>
                <span className="login-visual-line long" />
                <span className="login-visual-line" />
                <span className="login-visual-line short" />
              </div>
            </div>
          </div>
        </div>

        <p className="login-brand-foot">安全 · 稳定 · 可审计</p>
      </section>

      <section className="login-panel">
        <form className="login-form" onSubmit={onSubmit}>
          <div className="login-form-head">
            <span className="login-form-icon"><ShieldCheck size={20} /></span>
            <p className="login-kicker">账号登录</p>
            <h2 className="login-title">欢迎回来</h2>
            <p className="login-subtitle">请使用管理员分配的账号进入系统</p>
          </div>

          {state?.message && <p className="login-success" role="status">{state.message}</p>}

          <label className="login-field">
            <span>用户名</span>
            <input
              name="username"
              autoComplete="username"
              placeholder="请输入用户名"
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
              placeholder="请输入密码"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              required
            />
          </label>

          {(error !== '' || status === 'error') && (
            <p className="login-error" role="alert">
              {error || authError}
              {status === 'error' && (
                <button type="button" onClick={() => { setError(''); void reload() }}>重试</button>
              )}
            </p>
          )}
          <button className="login-submit" type="submit" disabled={submitting || status === 'loading'}>
            {submitting ? '正在登录…' : '登录系统'}
          </button>

          <p className="login-footnote">登录即表示您同意遵守组织的安全与数据使用规范。</p>
        </form>
      </section>
    </div>
  )
}
