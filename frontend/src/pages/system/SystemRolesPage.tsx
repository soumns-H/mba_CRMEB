import { useCallback, useEffect, useRef, useState } from 'react'
import { NormalizedError } from '../../shared/api'
import type { MenuOption, PermissionItem, RoleDetail, RoleItem } from '../../shared/api/roles'
import { rolesApi } from '../../shared/api/roles'
import { useAuth } from '../../shared/auth/authContext'
import { refreshAuthAfterWrite } from '../../shared/auth/refreshAfterWrite'
import Can from '../../shared/auth/Can'
import Loading from '../../shared/ui/Loading'
import PageHeader from '../../shared/ui/PageHeader'
import EmptyState from '../../shared/ui/EmptyState'
import {
  buildMenuTree,
  canTogglePermission,
  groupPermissions,
  toggleSelection,
  validateRoleForm,
  type MenuTreeNode,
} from '../../shared/roles/roleUtils'

interface FormState {
  code: string
  name: string
  remark: string
}

const EMPTY_FORM: FormState = { code: '', name: '', remark: '' }

function messageOf(cause: unknown): string {
  return cause instanceof NormalizedError ? `${cause.message}${cause.code ? `（${cause.code}）` : ''}` : '操作失败，请稍后重试'
}

const RESOURCE_LABELS: Record<string, string> = {
  'auth.session': '我的会话',
  'sys.user': '用户管理',
  'sys.role': '权限与角色',
  'sys.menu': '菜单管理',
  'sys.permission': '权限目录',
  'sys.audit': '审计日志',
  'sys.session': '会话管理',
  'sys.legacy': '历史权限',
}

const MODULE_LABELS: Record<string, string> = {
  auth: '认证',
  sys: '系统',
}

function permissionAction(code: string): 'read' | 'create' | 'update' | 'delete' | 'other' {
  const suffix = code.split('.').pop() ?? ''
  if (suffix === 'read') return 'read'
  if (suffix === 'create') return 'create'
  if (suffix === 'update') return 'update'
  if (suffix === 'delete') return 'delete'
  return 'other'
}

interface MatrixResource {
  key: string
  label: string
  cells: Record<string, PermissionItem[]>
}

interface MatrixModule {
  key: string
  label: string
  resources: MatrixResource[]
}

function buildPermissionMatrix(groups: Array<{ module: string; items: PermissionItem[] }>): MatrixModule[] {
  return groups.map((group) => {
    const resources = new Map<string, MatrixResource>()
    for (const item of group.items) {
      const key = item.code.split('.').slice(0, -1).join('.')
      let resource = resources.get(key)
      if (resource === undefined) {
        resource = { key, label: RESOURCE_LABELS[key] ?? key, cells: {} }
        resources.set(key, resource)
      }
      const action = permissionAction(item.code)
      resource.cells[action] = [...(resource.cells[action] ?? []), item]
    }
    return {
      key: group.module,
      label: MODULE_LABELS[group.module] ?? group.module,
      resources: [...resources.values()],
    }
  })
}

function MenuCheckList({ nodes, selected, onToggle, depth = 0 }: {
  nodes: MenuTreeNode[]
  selected: string[]
  onToggle: (id: string) => void
  depth?: number
}) {
  return (
    <ul className="role-menu-tree">
      {nodes.map((node) => (
        <li key={node.id}>
          <label style={{ paddingLeft: `${depth * 16}px` }}>
            <input type="checkbox" checked={selected.includes(node.id)} onChange={() => onToggle(node.id)} />
            <span>{node.name}</span>
            <code>{node.path}</code>
            {node.type === 'directory' && <em>目录</em>}
            {node.status === 0 && <em className="tag-off">停用</em>}
            {!node.visible && <em className="tag-off">隐藏</em>}
          </label>
          {node.children.length > 0 && (
            <MenuCheckList nodes={node.children} selected={selected} onToggle={onToggle} depth={depth + 1} />
          )}
        </li>
      ))}
    </ul>
  )
}

const MATRIX_ACTIONS = [
  { key: 'read', label: '查看' },
  { key: 'create', label: '新建' },
  { key: 'update', label: '编辑' },
  { key: 'delete', label: '删除' },
  { key: 'other', label: '其他' },
] as const

function PermissionMatrix({
  modules,
  selected,
  readOnly,
  onToggle,
}: {
  modules: MatrixModule[]
  selected: string[]
  readOnly: boolean
  onToggle: (code: string) => void
}) {
  return (
    <div className="perm-matrix-wrap">
      <table className="perm-matrix">
        <thead>
          <tr>
            <th>模块</th>
            {MATRIX_ACTIONS.map((action) => <th key={action.key}>{action.label}</th>)}
          </tr>
        </thead>
        {modules.map((module) => (
          <tbody className="perm-group" key={module.key}>
            <tr className="perm-matrix-group"><td colSpan={6}>{module.label}</td></tr>
            {module.resources.map((resource) => (
              <tr key={resource.key}>
                <td>{resource.label}</td>
                {MATRIX_ACTIONS.map((action) => {
                  const items = resource.cells[action.key] ?? []
                  return (
                    <td key={action.key}>
                      {items.length === 0 ? <span className="matrix-none">—</span> : items.map((item) => (
                        <label
                          key={item.code}
                          className={item.is_deprecated ? 'matrix-check deprecated' : 'matrix-check'}
                          title={`${item.name} ${item.code}`}
                        >
                          <input
                            type="checkbox"
                            disabled={readOnly || !canTogglePermission(item, selected)}
                            checked={selected.includes(item.code)}
                            onChange={() => onToggle(item.code)}
                          />
                          <span
                            className="sr-only"
                            style={{ position: 'absolute', width: 1, height: 1, overflow: 'hidden', clipPath: 'inset(50%)' }}
                          >
                            {item.code} {item.name}
                          </span>
                        </label>
                      ))}
                    </td>
                  )
                })}
              </tr>
            ))}
          </tbody>
        ))}
      </table>
    </div>
  )
}

export default function SystemRolesPage() {
  const { hasPermission, reload } = useAuth()
  const [list, setList] = useState<RoleItem[]>([])
  const [total, setTotal] = useState(0)
  const [page, setPage] = useState(1)
  const [keyword, setKeyword] = useState('')
  const [statusFilter, setStatusFilter] = useState<'' | 0 | 1>('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')

  const [formMode, setFormMode] = useState<'create' | 'edit' | null>(null)
  const [form, setForm] = useState<FormState>(EMPTY_FORM)
  const [editingId, setEditingId] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [formError, setFormError] = useState('')

  const [detail, setDetail] = useState<RoleDetail | null>(null)
  const [detailLoading, setDetailLoading] = useState(false)
  const [detailError, setDetailError] = useState('')
  const [permissionItems, setPermissionItems] = useState<PermissionItem[]>([])
  const [menuOptions, setMenuOptions] = useState<MenuOption[]>([])
  const [selectedPerms, setSelectedPerms] = useState<string[]>([])
  const [selectedMenus, setSelectedMenus] = useState<string[]>([])
  const [permOptionsError, setPermOptionsError] = useState('')
  const [menuOptionsError, setMenuOptionsError] = useState('')
  const [savingBind, setSavingBind] = useState(false)
  const [permKeyword, setPermKeyword] = useState('')
  const [showDeprecated, setShowDeprecated] = useState(true)
  const detailSeq = useRef(0)

  const pageSize = 20

  const load = useCallback(async (initial = false) => {
    if (!initial) {
      setLoading(true)
      setError('')
    }
    try {
      const data = await rolesApi.list({
        page,
        page_size: pageSize,
        keyword: keyword.trim() || undefined,
        status: statusFilter === '' ? '' : statusFilter,
      })
      setList(data.list)
      setTotal(data.total)
    } catch (cause) {
      setError(messageOf(cause))
    } finally {
      setLoading(false)
    }
  }, [page, keyword, statusFilter])

  useEffect(() => {
    // 首屏加载放到宏任务，避免 effect 同步 setState
    const timer = setTimeout(() => { void load(true) }, 0)
    return () => clearTimeout(timer)
  }, [load])

  function openCreate() {
    setFormMode('create')
    setEditingId(null)
    setForm(EMPTY_FORM)
    setFormError('')
  }

  function openEdit(role: RoleItem) {
    setFormMode('edit')
    setEditingId(role.id)
    setForm({ code: role.code, name: role.name, remark: role.remark })
    setFormError('')
  }

  async function submitForm() {
    if (formMode === null) {
      return
    }
    const validation = validateRoleForm(form, formMode === 'edit')
    if (validation !== null) {
      setFormError(validation)
      return
    }

    setSubmitting(true)
    setFormError('')
    try {
      if (formMode === 'create') {
        await rolesApi.create({ code: form.code, name: form.name, remark: form.remark })
        setNotice('角色创建成功')
      } else if (editingId !== null) {
        await rolesApi.update(editingId, { name: form.name, remark: form.remark })
        setNotice('角色更新成功')
      }
      setFormMode(null)
      await load()
      if (detail !== null && editingId === detail.id) {
        await openDetail(detail.id)
      }
    } catch (cause) {
      setFormError(messageOf(cause))
    } finally {
      setSubmitting(false)
    }
  }

  async function toggleStatus(role: RoleItem) {
    const next = role.status === 1 ? 0 : 1
    if (!window.confirm(`确认${next === 1 ? '启用' : '禁用'}角色「${role.name}」？`)) {
      return
    }
    try {
      await rolesApi.updateStatus(role.id, next as 0 | 1)
      const refreshed = await refreshAuthAfterWrite(reload)
      await load()
      setNotice(refreshed ? '状态已更新' : '状态已更新（认证刷新失败，请刷新页面）')
    } catch (cause) {
      setError(messageOf(cause))
    }
  }

  /**
   * 详情只依赖 sys.role.read；权限/菜单选项按各自权限独立加载，
   * 任一选项失败不得阻断详情，也不得把失败当空集合提交。
   */
  async function openDetail(id: string) {
    const seq = ++detailSeq.current
    setDetail(null)
    setSelectedPerms([])
    setSelectedMenus([])
    setPermissionItems([])
    setMenuOptions([])
    setPermOptionsError('')
    setMenuOptionsError('')
    setDetailLoading(true)
    setDetailError('')
    setError('')

    try {
      const role = await rolesApi.get(id)
      if (seq !== detailSeq.current) {
        return
      }
      setDetail(role)
      setSelectedPerms(role.permission_codes)
      setSelectedMenus(role.menu_ids)
    } catch (cause) {
      if (seq === detailSeq.current) {
        setDetailError(messageOf(cause))
        setDetailLoading(false)
      }
      return
    }

    const tasks: Array<Promise<void>> = []

    if (hasPermission('sys.role.bind_permission')) {
      tasks.push((async () => {
        try {
          const data = await rolesApi.permissionOptions()
          if (seq === detailSeq.current) {
            setPermissionItems(data.list)
          }
        } catch (cause) {
          if (seq === detailSeq.current) {
            setPermOptionsError(messageOf(cause))
          }
        }
      })())
    } else if (hasPermission('sys.permission.read')) {
      tasks.push((async () => {
        try {
          const data = await rolesApi.permissions()
          if (seq === detailSeq.current) {
            setPermissionItems(data.list)
          }
        } catch (cause) {
          if (seq === detailSeq.current) {
            setPermOptionsError(messageOf(cause))
          }
        }
      })())
    }

    if (hasPermission('sys.role.bind_menu')) {
      tasks.push((async () => {
        try {
          const data = await rolesApi.menuOptions()
          if (seq === detailSeq.current) {
            setMenuOptions(data.list)
          }
        } catch (cause) {
          if (seq === detailSeq.current) {
            setMenuOptionsError(messageOf(cause))
          }
        }
      })())
    }

    await Promise.all(tasks)
    if (seq === detailSeq.current) {
      setDetailLoading(false)
    }
  }

  const canSavePerms = !savingBind && !detailLoading && permOptionsError === ''
  const canSaveMenus = !savingBind && !detailLoading && menuOptionsError === ''

  async function savePermissions() {
    if (detail === null || !canSavePerms) {
      return
    }
    const seq = detailSeq.current
    const roleId = detail.id
    setSavingBind(true)
    setError('')
    try {
      const updated = await rolesApi.updatePermissions(roleId, selectedPerms)
      // 写操作已提交：即使详情请求序号已过期，也必须刷新认证状态
      const refreshed = await refreshAuthAfterWrite(reload)
      if (seq !== detailSeq.current) {
        return
      }
      setDetail(updated)
      setSelectedPerms(updated.permission_codes)
      setNotice(refreshed ? '权限绑定已保存' : '权限绑定已保存（认证刷新失败，请刷新页面）')
    } catch (cause) {
      setError(messageOf(cause))
    } finally {
      setSavingBind(false)
    }
  }

  async function saveMenus() {
    if (detail === null || !canSaveMenus) {
      return
    }
    const seq = detailSeq.current
    const roleId = detail.id
    setSavingBind(true)
    setError('')
    try {
      const updated = await rolesApi.updateMenus(roleId, selectedMenus)
      // 写操作已提交：即使详情请求序号已过期，也必须刷新认证状态
      const refreshed = await refreshAuthAfterWrite(reload)
      if (seq !== detailSeq.current) {
        return
      }
      setDetail(updated)
      setSelectedMenus(updated.menu_ids)
      setNotice(refreshed ? '菜单绑定已保存' : '菜单绑定已保存（认证刷新失败，请刷新页面）')
    } catch (cause) {
      setError(messageOf(cause))
    } finally {
      setSavingBind(false)
    }
  }

  const totalPages = Math.max(1, Math.ceil(total / pageSize))
  const menuTree = buildMenuTree(menuOptions)
  const filteredPermissionItems = permissionItems.filter((item) => {
    if (!showDeprecated && item.is_deprecated) return false
    const q = permKeyword.trim().toLowerCase()
    return q === '' || item.code.toLowerCase().includes(q) || item.name.toLowerCase().includes(q)
  })
  const permissionGroups = groupPermissions(filteredPermissionItems)
  const permissionMatrix = buildPermissionMatrix(permissionGroups)
  const allPermissionCodes = permissionItems.map((item) => item.code)

  return (
    <section className="page">
      <PageHeader
        title="权限与角色"
        description={`共 ${total} 个角色 · 选择角色查看并配置权限与菜单`}
        actions={
          <Can permission="sys.role.create">
            <button type="button" className="btn-primary" onClick={openCreate}>新建角色</button>
          </Can>
        }
      />

      {notice !== '' && <p className="form-success" role="status">{notice}</p>}
      {error !== '' && <p className="form-error" role="alert">{error}</p>}

      <div className="roles-layout">
        <aside className="role-list-card surface">
          <div className="role-list-head">
            <div>
              <h2>角色列表</h2>
              <p>共 {total} 个角色</p>
            </div>
            <span className="role-list-count">{total}</span>
          </div>
          <div className="role-list-toolbar">
            <input
              placeholder="搜索 code / 名称"
              value={keyword}
              onChange={(e) => { setKeyword(e.target.value); setPage(1) }}
            />
            <select
              value={String(statusFilter)}
              onChange={(e) => {
                const value = e.target.value
                setStatusFilter(value === '' ? '' : (Number(value) as 0 | 1))
                setPage(1)
              }}
            >
              <option value="">全部状态</option>
              <option value="1">启用</option>
              <option value="0">禁用</option>
            </select>
          </div>

          {loading ? <Loading text="正在加载角色…" /> : null}

          {!loading && list.length === 0 && error === '' ? (
            <EmptyState
              title="暂无角色"
              description="创建角色后即可分配权限和可见菜单。"
              action={
                <Can permission="sys.role.create">
                  <button type="button" className="btn-primary" onClick={openCreate}>去新建</button>
                </Can>
              }
            />
          ) : (
            <div className="role-list-scroll">
              {list.map((role) => (
                <button
                  type="button"
                  key={role.id}
                  className={detail?.id === role.id ? 'role-list-item active' : 'role-list-item'}
                  aria-label={`角色 ${role.code}`}
                  onClick={() => void openDetail(role.id)}
                >
                  <strong>{role.name}</strong>
                  <span>{role.is_super ? '全部权限' : role.status === 1 ? '启用' : '禁用'} · {role.code}</span>
                </button>
              ))}
            </div>
          )}

          <div className="role-list-pager">
            <button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>上一页</button>
            <span>第 {page} / {totalPages} 页</span>
            <button type="button" disabled={page >= totalPages} onClick={() => setPage(page + 1)}>下一页</button>
          </div>
        </aside>

        <section className="role-workspace-card surface">
          {detailLoading && detail === null ? <Loading text="正在加载角色详情…" /> : null}
          {!detailLoading && detail === null && detailError === '' ? (
            <div className="empty-panel role-workspace-empty">
              <p>选择一个角色查看权限</p>
              <span>在左侧选择角色后，可查看并配置该角色的权限与菜单。</span>
            </div>
          ) : null}
          {detail !== null && (
            <div className="role-workspace">
              <div className="role-workspace-head">
                <div>
                  <h2 aria-label={`角色详情：${detail.name}（${detail.code}）`}>{detail.name}</h2>
                  <p>
                    {detail.code} · {detail.remark || '暂无角色说明'} · {detail.status === 1 ? '启用' : '禁用'}
                  </p>
                  <div className="role-workspace-meta-actions">
                    <Can permission="sys.role.update">
                      <button type="button" onClick={() => openEdit(detail)}>编辑</button>
                      <button
                        type="button"
                        disabled={detail.is_super}
                        title={detail.is_super ? '超级管理员角色不可禁用' : undefined}
                        onClick={() => void toggleStatus(detail)}
                      >
                        {detail.status === 1 ? '禁用' : '启用'}
                      </button>
                    </Can>
                    <button
                      type="button"
                      onClick={() => { detailSeq.current += 1; setDetail(null); setDetailError('') }}
                    >
                      关闭
                    </button>
                  </div>
                </div>
                <div className="role-workspace-actions">
                  {hasPermission('sys.role.bind_permission') && !detail.is_super ? (
                    <>
                      <button type="button" className="btn btn-secondary" onClick={() => setSelectedPerms(allPermissionCodes)}>全选</button>
                      <button type="button" className="btn btn-secondary" onClick={() => setSelectedPerms([])}>清空</button>
                      <button
                        type="button"
                        className="btn-primary"
                        aria-label="保存权限绑定"
                        disabled={!canSavePerms}
                        title={permOptionsError !== '' ? '选项加载失败，禁止提交' : undefined}
                        onClick={() => void savePermissions()}
                      >
                        {savingBind ? '保存中…' : '保存权限'}
                      </button>
                    </>
                  ) : null}
                </div>
              </div>
              {detailError !== '' && <p className="form-error" role="alert">{detailError}</p>}
              {detail.is_super && <p className="hint">超级管理员角色的状态与绑定不可修改。</p>}

              <div className="role-section-head">
                <div>
                  <h3>权限绑定</h3>
                  <p>按模块查看和配置该角色可使用的权限。</p>
                </div>
              </div>
              {permissionItems.length > 0 ? (
                <div className="perm-tools perm-tools--below">
                  <input
                    placeholder="搜索权限 code / 名称"
                    value={permKeyword}
                    onChange={(e) => setPermKeyword(e.target.value)}
                  />
                  <label className="inline-check">
                    <input
                      type="checkbox"
                      checked={showDeprecated}
                      onChange={(e) => setShowDeprecated(e.target.checked)}
                    />
                    显示已废弃
                  </label>
                </div>
              ) : null}

              {hasPermission('sys.role.bind_permission') && !detail.is_super ? (
                <>
                  {permOptionsError !== '' && (
                    <p className="form-error" role="alert">权限选项加载失败：{permOptionsError}。已禁用保存，避免误清空。</p>
                  )}
                  {permissionGroups.length === 0 && permOptionsError === '' && !detailLoading ? (
                    <p className="empty-state">暂无权限选项</p>
                  ) : (
                    <PermissionMatrix
                      modules={permissionMatrix}
                      selected={selectedPerms}
                      readOnly={false}
                      onToggle={(code) => setSelectedPerms(toggleSelection(selectedPerms, code))}
                    />
                  )}
                </>
              ) : (
                <div className="role-readonly-permissions">
                  <p>{detail.is_super ? '超管角色不通过绑定获得权限。' : '无权限修改权限绑定，仅查看权限目录。'}</p>
                  <PermissionMatrix
                    modules={permissionMatrix}
                    selected={selectedPerms}
                    readOnly
                    onToggle={() => undefined}
                  />
                </div>
              )}

              <div className="role-section-head role-section-head--menu">
                <div>
                  <h3>菜单绑定</h3>
                  <p>控制该角色登录后可见的导航入口。</p>
                </div>
              </div>
              {hasPermission('sys.role.bind_menu') && !detail.is_super ? (
                <>
                  {menuOptionsError !== '' && (
                    <p className="form-error" role="alert">菜单选项加载失败：{menuOptionsError}。已禁用保存，避免误清空。</p>
                  )}
                  {menuTree.length === 0 && menuOptionsError === '' && !detailLoading ? (
                    <p className="empty-state">暂无菜单</p>
                  ) : (
                    <MenuCheckList
                      nodes={menuTree}
                      selected={selectedMenus}
                      onToggle={(id) => setSelectedMenus(toggleSelection(selectedMenus, id))}
                    />
                  )}
                  <button
                    type="button"
                    className="btn-primary role-save-button"
                    disabled={!canSaveMenus}
                    title={menuOptionsError !== '' ? '选项加载失败，禁止提交' : undefined}
                    onClick={() => void saveMenus()}
                  >
                    {savingBind ? '保存中…' : '保存菜单绑定'}
                  </button>
                </>
              ) : (
                <p>{detail.is_super ? '超管角色不依赖菜单绑定。' : '无权限修改菜单绑定。'}</p>
              )}
            </div>
          )}
        </section>
      </div>

      {formMode !== null && (
        <div className="dialog-mask" onClick={() => { if (!submitting) setFormMode(null) }}>
          <div className="dialog dialog--form" onClick={(e) => e.stopPropagation()}>
            <h2>{formMode === 'create' ? '新建角色' : '编辑角色'}</h2>
            {formError !== '' && <p className="form-error" role="alert">{formError}</p>}
            <label className="form-field">
              <span>code</span>
              <input value={form.code} disabled={formMode === 'edit'} onChange={(e) => setForm({ ...form, code: e.target.value })} />
            </label>
            <label className="form-field">
              <span>名称</span>
              <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
            </label>
            <label className="form-field">
              <span>备注</span>
              <input value={form.remark} onChange={(e) => setForm({ ...form, remark: e.target.value })} />
            </label>
            <div className="row-actions">
              <button type="button" className="btn-primary" disabled={submitting} onClick={() => void submitForm()}>
                {submitting ? '提交中…' : '保存'}
              </button>
              <button type="button" onClick={() => setFormMode(null)}>取消</button>
            </div>
          </div>
        </div>
      )}

    </section>
  )
}
