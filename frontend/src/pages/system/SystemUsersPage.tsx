import DeleteDialog from '../../shared/ui/DeleteDialog'
import { useState } from 'react'
import { NormalizedError } from '../../shared/api'
import type { UserDetail, UserItem, UserRoleOption } from '../../shared/api/users'
import { usersApi } from '../../shared/api/users'
import { useAuth } from '../../shared/auth/authContext'
import { refreshAuthAfterWrite } from '../../shared/auth/refreshAfterWrite'
import Can from '../../shared/auth/Can'
import Loading from '../../shared/ui/Loading'
import PageHeader from '../../shared/ui/PageHeader'
import StatusBadge from '../../shared/ui/StatusBadge'
import BulkActionBar from '../../shared/ui/BulkActionBar'
import EmptyState from '../../shared/ui/EmptyState'
import { useStatusList } from './useStatusList'
import { canToggleRole, isSystemAdmin, toggleRole, validateCreateUser, validateResetPassword } from '../../shared/users/userUtils'

function messageOf(cause: unknown): string {
  if (cause instanceof NormalizedError) {
    return `${cause.message}${cause.code ? `（${cause.code}）` : ''}`
  }
  return '操作失败，请稍后重试'
}

const EMPTY_CREATE = { username: '', nickname: '', password: '', confirmPassword: '' }

export default function SystemUsersPage() {
  const { user: currentUser, hasPermission, reload, resetAuth } = useAuth()
  const {
    list, total, page, totalPages, goTo, loading, error, refresh, applySearch,
    keyword, setKeyword, statusFilter, setStatusFilter, pending,
  } = useStatusList(usersApi.list)
  const [notice, setNotice] = useState('')
  const [selectedIds, setSelectedIds] = useState<Set<string>>(() => new Set())
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkError, setBulkError] = useState('')

  const [createOpen, setCreateOpen] = useState(false)
  const [createForm, setCreateForm] = useState(EMPTY_CREATE)
  const [createError, setCreateError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  const [editUser, setEditUser] = useState<UserItem | null>(null)
  const [editNickname, setEditNickname] = useState('')
  const [editError, setEditError] = useState('')

  const [roleUser, setRoleUser] = useState<UserDetail | null>(null)
  const [roleOptions, setRoleOptions] = useState<UserRoleOption[]>([])
  const [selectedRoles, setSelectedRoles] = useState<string[]>([])
  const [roleError, setRoleError] = useState('')
  const [roleLoading, setRoleLoading] = useState(false)
  const [roleSaving, setRoleSaving] = useState(false)

  const [resetUser, setResetUser] = useState<UserItem | null>(null)
  const [resetPassword, setResetPassword] = useState('')
  const [resetConfirm, setResetConfirm] = useState('')
  const [resetError, setResetError] = useState('')
  const [resetSaving, setResetSaving] = useState(false)

  const [deleteUser, setDeleteUser] = useState<UserItem | null>(null)
  const [confirmUser, setConfirmUser] = useState<UserItem | null>(null)
  const [confirmError, setConfirmError] = useState('')
  const [statusSaving, setStatusSaving] = useState(false)

  const [detailUser, setDetailUser] = useState<UserDetail | null>(null)
  const [detailError, setDetailError] = useState('')
  const [detailLoading, setDetailLoading] = useState(false)

  function clearSelection() {
    setSelectedIds(new Set())
    setBulkError('')
  }

  async function refreshAfterEdit(id: string, message: string) {
    const refreshed = id !== currentUser?.id || await refreshAuthAfterWrite(reload)
    setNotice(refreshed ? message : `${message}（认证刷新失败，请刷新页面）`)
    await refresh()
  }

  function openCreate() {
    setCreateForm(EMPTY_CREATE)
    setCreateError('')
    setCreateOpen(true)
  }

  async function openDetail(user: UserItem) {
    setDetailUser(null)
    setDetailError('')
    setDetailLoading(true)
    try {
      setDetailUser(await usersApi.get(user.id))
    } catch (cause) {
      setDetailError(messageOf(cause))
    } finally {
      setDetailLoading(false)
    }
  }

  async function submitCreate() {
    const validation = validateCreateUser(createForm)
    if (validation !== null) {
      setCreateError(validation)
      return
    }
    setSubmitting(true)
    setCreateError('')
    try {
      await usersApi.create({
        username: createForm.username.trim().toLowerCase(),
        nickname: createForm.nickname.trim(),
        password: createForm.password,
      })
      setCreateOpen(false)
      setCreateForm(EMPTY_CREATE)
      setNotice('用户创建成功')
      await refresh()
    } catch (cause) {
      setCreateError(messageOf(cause))
    } finally {
      setSubmitting(false)
    }
  }

  function openEdit(user: UserItem) {
    setEditUser(user)
    setEditNickname(user.nickname)
    setEditError('')
  }

  async function submitEdit() {
    if (editUser === null) {
      return
    }
    if (editNickname.trim().length > 64) {
      setEditError('昵称不得超过 64 字符')
      return
    }
    setSubmitting(true)
    setEditError('')
    try {
      await usersApi.update(editUser.id, editNickname.trim())
      setEditUser(null)
      await refreshAfterEdit(editUser.id, '昵称已更新')
    } catch (cause) {
      setEditError(messageOf(cause))
    } finally {
      setSubmitting(false)
    }
  }

  async function openRoles(user: UserItem) {
    setRoleError('')
    setRoleUser(null)
    setRoleOptions([])
    setRoleLoading(true)
    try {
      const [detail, options] = await Promise.all([usersApi.get(user.id), usersApi.roleOptions()])
      setRoleUser(detail)
      setSelectedRoles(detail.role_ids)
      setRoleOptions(options.list)
    } catch (cause) {
      setRoleError(messageOf(cause))
    } finally {
      setRoleLoading(false)
    }
  }

  async function saveRoles() {
    if (roleUser === null || roleLoading) {
      return
    }
    setRoleSaving(true)
    setRoleError('')
    try {
      await usersApi.updateRoles(roleUser.id, selectedRoles)
      setRoleUser(null)
      await refreshAfterEdit(roleUser.id, '角色分配已保存')
    } catch (cause) {
      setRoleError(messageOf(cause))
    } finally {
      setRoleSaving(false)
    }
  }

  function openReset(user: UserItem) {
    setResetUser(user)
    setResetPassword('')
    setResetConfirm('')
    setResetError('')
  }

  async function submitReset() {
    if (resetUser === null) {
      return
    }
    const validation = validateResetPassword(resetPassword, resetConfirm)
    if (validation !== null) {
      setResetError(validation)
      return
    }
    setResetSaving(true)
    setResetError('')
    try {
      await usersApi.resetPassword(resetUser.id, resetPassword)
      setResetUser(null)
      setResetPassword('')
      setResetConfirm('')
      setNotice('密码已重置，用户可用新密码登录')
      await refresh()
    } catch (cause) {
      setResetError(messageOf(cause))
    } finally {
      setResetSaving(false)
    }
  }

  function askStatus(user: UserItem) {
    setConfirmUser(user)
    setConfirmError('')
  }

  async function confirmStatus() {
    if (confirmUser === null) {
      return
    }
    const next = confirmUser.status === 1 ? 0 : 1
    setStatusSaving(true)
    setConfirmError('')
    try {
      await usersApi.updateStatus(confirmUser.id, next as 0 | 1)
      setConfirmUser(null)
      setNotice(next === 1 ? '用户已启用' : '用户已禁用，会话已失效')
      await refresh()
    } catch (cause) {
      setConfirmError(messageOf(cause))
    } finally {
      setStatusSaving(false)
    }
  }

  const canBulk = hasPermission('sys.user.disable')
  const canChangeStatus = (user: UserItem) => user.status === 0 || !isSystemAdmin(user.username)
  const selectable = canBulk ? list.filter((item) => item.id !== currentUser?.id && canChangeStatus(item)) : []
  const selected = selectable.filter((item) => selectedIds.has(item.id))
  const allSelected = selectable.length > 0 && selected.length === selectable.length

  function toggleSelected(id: string): void {
    setSelectedIds((current) => {
      const next = new Set(current)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
  }

  function toggleAll(): void {
    setSelectedIds(allSelected ? new Set() : new Set(selectable.map((item) => item.id)))
  }

  async function bulkSetStatus(next: 0 | 1): Promise<void> {
    const targets = selected.filter((user) => user.status !== next)
    if (bulkBusy || pending || targets.length === 0) return
    if (next === 0 && !window.confirm(`确认停用 ${targets.length} 个用户？这些用户的全部会话将立即失效。`)) return
    setBulkBusy(true)
    setBulkError('')
    setNotice('')
    try {
      const results = await Promise.allSettled(targets.map((user) => usersApi.updateStatus(user.id, next)))
      const failed = results.flatMap((result, i) =>
        result.status === 'rejected' ? [{ user: targets[i], reason: messageOf(result.reason) }] : [],
      )
      const action = next === 1 ? '启用' : '停用'
      const count = targets.length - failed.length
      if (count > 0) setNotice(`已批量${action} ${count} 个用户`)
      if (failed.length > 0) {
        const failures = failed.map(({ user, reason }) => `${user.username}（${reason}）`)
        setBulkError(`${failed.length} 个用户${action}失败：${failures.join('、')}`)
      }
      setSelectedIds(new Set(failed.map(({ user }) => user.id)))
      await refresh()
    } finally {
      setBulkBusy(false)
    }
  }

  return (
    <section className="page">
      <PageHeader
        title="用户管理"
        description="维护账号资料、角色分配与登录状态。"
        actions={
          <Can permission="sys.user.create">
            <button type="button" className="btn-primary" disabled={bulkBusy} onClick={openCreate}>新建用户</button>
          </Can>
        }
      />

      <div className="toolbar">
        <div className="filter-field filter-field--grow">
          <span>关键词</span>
          <input
            placeholder="搜索用户名 / 昵称"
            disabled={bulkBusy}
            value={keyword}
            onChange={(e) => { clearSelection(); setKeyword(e.target.value) }}
          />
        </div>
        <label className="filter-field">
          <span>账号状态</span>
          <select
            value={String(statusFilter)}
            disabled={bulkBusy}
            onChange={(e) => { clearSelection(); void setStatusFilter(e.target.value) }}
          >
            <option value="">全部状态</option>
            <option value="1">启用</option>
            <option value="0">禁用</option>
          </select>
        </label>
        <button type="button" className="btn btn-secondary" disabled={bulkBusy || loading}
          onClick={() => { clearSelection(); void applySearch() }}>刷新</button>
      </div>

      {bulkBusy ? <Loading text="正在更新用户状态…" /> : (
        <BulkActionBar count={selected.length} onClear={clearSelection}>
          <button type="button" disabled={!selected.some((user) => user.status === 0)} onClick={() => void bulkSetStatus(1)}>批量启用</button>
          <button type="button" disabled={!selected.some((user) => user.status === 1)} onClick={() => void bulkSetStatus(0)}>批量停用</button>
        </BulkActionBar>
      )}

      {notice !== '' && <p className="form-success" role="status">{notice}</p>}
      {bulkError !== '' && <p className="form-error" role="alert">{bulkError}</p>}
      {error !== '' && <p className="form-error" role="alert">{error}</p>}

      {!loading && list.length === 0 && error === '' ? (
        <EmptyState
          title="暂无用户"
          description="调整筛选条件，或创建第一个用户开始使用。"
          action={
            <Can permission="sys.user.create">
              <button type="button" className="btn-primary" onClick={openCreate}>去新建</button>
            </Can>
          }
        />
      ) : (
        <div className="table-card" inert={bulkBusy}>
          {(loading) && <Loading />}
          <div className="table-scroll">
            <table className="data-table user-table table-sticky">
              <thead>
                <tr>
                  <th>
                    <span className="cell-select">
                      {canBulk && <input
                        type="checkbox"
                        aria-label="全选当前页"
                        checked={allSelected}
                        disabled={pending || bulkBusy || selectable.length === 0}
                        onChange={toggleAll}
                      />}
                      <span>用户名</span>
                    </span>
                  </th>
                  <th>昵称</th><th>状态</th><th>改密提醒</th><th>角色数</th><th>操作</th>
                </tr>
              </thead>
              <tbody>
                {list.map((user) => (
                  <tr key={user.id}>
                    <td>
                      <span className="cell-select">
                        {canBulk && <input
                          type="checkbox"
                          aria-label={`选择 ${user.username}`}
                          checked={selectedIds.has(user.id)}
                          disabled={pending || bulkBusy || user.id === currentUser?.id || !canChangeStatus(user)}
                          onChange={() => toggleSelected(user.id)}
                        />}
                        <code>{user.username}</code>
                      </span>
                    </td>
                    <td data-label="昵称">{user.nickname || '—'}</td>
                    <td data-label="状态">
                      <StatusBadge tone={user.status === 1 ? 'success' : 'danger'}>
                        {user.status === 1 ? '启用' : '禁用'}
                      </StatusBadge>
                    </td>
                    <td data-label="改密提醒">{user.must_change_password ? <StatusBadge tone="warning">待改密</StatusBadge> : '—'}</td>
                    <td data-label="角色数">{user.role_count}</td>
                    <td className="row-actions">
                      <button type="button" onClick={() => void openDetail(user)}>详情</button>
                      <Can permission="sys.user.update">
                        <button type="button" onClick={() => openEdit(user)}>编辑</button>
                      </Can>
                      <Can permission="sys.user.assign_role">
                        <button type="button" onClick={() => void openRoles(user)}>分配角色</button>
                      </Can>
                      <Can permission="sys.user.reset_password">
                        {currentUser?.id !== user.id && (
                          <button type="button" onClick={() => openReset(user)}>重置密码</button>
                        )}
                      </Can>
                      {canChangeStatus(user) && (
                        <Can permission="sys.user.disable">
                          <button type="button" onClick={() => askStatus(user)}>
                            {user.status === 1 ? '禁用' : '启用'}
                          </button>
                        </Can>
                      )}
                      {!isSystemAdmin(user.username) && (
                        <Can permission="sys.user.delete">
                          <button type="button" className="action-delete" onClick={() => setDeleteUser(user)}>删除</button>
                        </Can>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      <div className="pager" aria-busy={loading}>
        <button type="button" disabled={bulkBusy || loading || pending || page <= 1}
          onClick={() => { clearSelection(); void goTo(page - 1) }}>上一页</button>
        <span>第 {page} / {totalPages} 页，共 {total} 条</span>
        <button type="button" disabled={bulkBusy || loading || pending || page >= totalPages}
          onClick={() => { clearSelection(); void goTo(page + 1) }}>下一页</button>
      </div>

      {(detailLoading || detailUser !== null || detailError !== '') && (
        <div className="dialog-mask">
          <div className="dialog dialog--wide">
            <h2>用户详情</h2>
            {detailLoading && <Loading text="正在加载详情…" />}
            {detailError !== '' && <p className="form-error" role="alert">{detailError}</p>}
            {detailUser !== null && (
              <dl className="detail-list">
                <dt>用户名</dt><dd><code>{detailUser.username}</code></dd>
                <dt>昵称</dt><dd>{detailUser.nickname || '—'}</dd>
                <dt>状态</dt><dd>{detailUser.status === 1 ? '启用' : '禁用'}</dd>
                <dt>改密提醒</dt><dd>{detailUser.must_change_password ? '是' : '否'}</dd>
                <dt>角色数</dt><dd>{detailUser.role_count}</dd>
                <dt>角色 ID</dt><dd>{detailUser.role_ids.length > 0 ? detailUser.role_ids.join(', ') : '—'}</dd>
              </dl>
            )}
            <button type="button" disabled={detailLoading} onClick={() => { setDetailUser(null); setDetailError('') }}>关闭</button>
          </div>
        </div>
      )}

      {createOpen && (
        <div className="dialog-mask">
          <div className="dialog dialog--form">
            <h2>新建用户</h2>
            {createError !== '' && <p className="form-error" role="alert">{createError}</p>}
            <label className="form-field">
              <span>用户名 *</span>
              <input value={createForm.username} onChange={(e) => setCreateForm({ ...createForm, username: e.target.value })} />
              <small>3–64 位小写字母、数字或 . _ -</small>
            </label>
            <label className="form-field">
              <span>昵称</span>
              <input value={createForm.nickname} onChange={(e) => setCreateForm({ ...createForm, nickname: e.target.value })} />
            </label>
            <label className="form-field">
              <span>初始密码 *（6–12 位）</span>
              <input type="password" minLength={6} maxLength={12} value={createForm.password} onChange={(e) => setCreateForm({ ...createForm, password: e.target.value })} />
            </label>
            <label className="form-field">
              <span>确认初始密码 *</span>
              <input type="password" minLength={6} maxLength={12} value={createForm.confirmPassword} onChange={(e) => setCreateForm({ ...createForm, confirmPassword: e.target.value })} />
            </label>
            <p className="hint">创建后不自动分配角色；首次登录会提示修改密码，可稍后处理。</p>
            <div className="row-actions">
              <button type="button" className="btn-primary" disabled={submitting} onClick={() => void submitCreate()}>
                {submitting ? '提交中…' : '创建用户'}
              </button>
              <button type="button" disabled={submitting} onClick={() => setCreateOpen(false)}>取消</button>
            </div>
          </div>
        </div>
      )}

      {editUser !== null && (
        <div className="dialog-mask">
          <div className="dialog">
            <h2>编辑用户</h2>
            <p className="hint">用户名：{editUser.username}（不可修改）</p>
            {editError !== '' && <p className="form-error" role="alert">{editError}</p>}
            <label className="form-field">
              <span>昵称</span>
              <input value={editNickname} onChange={(e) => setEditNickname(e.target.value)} />
            </label>
            <div className="row-actions">
              <button type="button" className="btn-primary" disabled={submitting} onClick={() => void submitEdit()}>保存</button>
              <button type="button" onClick={() => setEditUser(null)}>取消</button>
            </div>
          </div>
        </div>
      )}

      {hasPermission('sys.user.assign_role') && (roleUser !== null || roleLoading || roleError !== '') && (
        <div className="dialog-mask">
          <div className="dialog dialog--wide">
            <h2>分配角色{roleUser ? ` · ${roleUser.nickname || roleUser.username}` : ''}</h2>
            {roleLoading && <Loading text="正在加载角色…" />}
            {roleError !== '' && <p className="form-error" role="alert">{roleError}</p>}
            {roleError !== '' && roleUser === null && (
              <button type="button" onClick={() => setRoleError('')}>关闭</button>
            )}
            {roleUser !== null && !roleLoading && (
              <>
                <ul className="role-option-list">
                  {roleOptions.map((option) => (
                    <li key={option.id}>
                      <label>
                        <input
                          type="checkbox"
                          checked={selectedRoles.includes(option.id)}
                          disabled={roleSaving || !canToggleRole(option, selectedRoles)}
                          onChange={() => setSelectedRoles(toggleRole(selectedRoles, option.id))}
                        />
                        <span>{option.name}</span>
                        <code>{option.code}</code>
                        {option.is_super && <em className="tag-super">超管</em>}
                        {option.status === 0 && <em className="tag-off">已停用</em>}
                      </label>
                    </li>
                  ))}
                </ul>
                <div className="row-actions">
                  <button type="button" className="btn-primary" disabled={roleSaving} onClick={() => void saveRoles()}>
                    {roleSaving ? '保存中…' : '保存角色'}
                  </button>
                  <button type="button" disabled={roleSaving} onClick={() => { setRoleUser(null); setRoleError('') }}>取消</button>
                </div>
              </>
            )}
          </div>
        </div>
      )}

      {resetUser !== null && (
        <div className="dialog-mask">
          <div className="dialog">
            <h2>重置密码 · {resetUser.username}</h2>
            <p className="hint">重置会撤销该用户的全部会话，下次登录时将提示修改密码。</p>
            {resetError !== '' && <p className="form-error" role="alert">{resetError}</p>}
            <label className="form-field">
              <span>新密码（6–12 位）</span>
              <input type="password" value={resetPassword} onChange={(e) => setResetPassword(e.target.value)} />
            </label>
            <label className="form-field">
              <span>确认新密码</span>
              <input type="password" value={resetConfirm} onChange={(e) => setResetConfirm(e.target.value)} />
            </label>
            <div className="row-actions">
              <button type="button" className="btn-danger" disabled={resetSaving} onClick={() => void submitReset()}>
                {resetSaving ? '提交中…' : '确认重置'}
              </button>
              <button type="button" onClick={() => setResetUser(null)}>取消</button>
            </div>
          </div>
        </div>
      )}

      {deleteUser && (
        <DeleteDialog
          subject={'用户「' + deleteUser.username + '」'}
          warning={(deleteUser.id === currentUser?.id ? '你正在删除自己的账号，确认后将退出登录。' : '') +
            '删除后该账号的全部会话将立即失效，已分配的角色关联将被清除。此操作无法撤销。'}
          onClose={() => setDeleteUser(null)}
          onDelete={async () => {
            await usersApi.remove(deleteUser.id)
            setDeleteUser(null)
            if (deleteUser.id === currentUser?.id) {
              resetAuth()
              return
            }
            clearSelection()
            setNotice('用户已删除')
            await refresh()
          }}
        />
      )}

      {confirmUser !== null && (
        <div className="dialog-mask">
          <div className="dialog dialog--sm">
            <h2>{confirmUser.status === 1 ? '禁用用户' : '启用用户'}</h2>
            <p>确认{confirmUser.status === 1 ? '禁用' : '启用'}「{confirmUser.nickname || confirmUser.username}（{confirmUser.username}）」？</p>
            {confirmUser.status === 1 && <p className="hint">禁用后其全部会话立即失效，历史会话不会恢复。</p>}
            {confirmError !== '' && <p className="form-error" role="alert">{confirmError}</p>}
            <div className="row-actions">
              <button type="button" className={confirmUser.status === 1 ? 'btn-danger' : 'btn-primary'} disabled={statusSaving} onClick={() => void confirmStatus()}>
                {statusSaving ? '提交中…' : confirmUser.status === 1 ? '确认禁用' : '确认启用'}
              </button>
              <button type="button" onClick={() => setConfirmUser(null)}>取消</button>
            </div>
          </div>
        </div>
      )}
    </section>
  )
}
