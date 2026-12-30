import { buildMenuNav, buildMenuNavDetailed } from '../../app/routeRegistry'
import { buildPermissionMatrix, GRANT_LABELS, type MatrixGroup } from '../../shared/roles/permissionMatrix'
import DeleteDialog from '../../shared/ui/DeleteDialog'
import { useEffect, useEffectEvent, useRef, useState } from 'react'
import { ChevronDown, Folder, Plus, Search, X } from 'lucide-react'
import '../../styles/roles.css'
import { linkedMenus, sameSelection, syncMenuChanges } from '../../shared/roles/menuAccess'
import { NormalizedError } from '../../shared/api'
import type { MenuOption, PermissionItem, RoleDetail, RoleItem } from '../../shared/api/roles'
import { rolesApi } from '../../shared/api/roles'
import { useAuth } from '../../shared/auth/authContext'
import { refreshAuthAfterWrite } from '../../shared/auth/refreshAfterWrite'
import Can from '../../shared/auth/Can'
import Loading from '../../shared/ui/Loading'
import PageHeader from '../../shared/ui/PageHeader'
import EmptyState from '../../shared/ui/EmptyState'
import { useStatusList } from './useStatusList'
import {
  buildMenuTree,
  canTogglePermission,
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
            <input
              type="checkbox"
              checked={selected.includes(node.id)}
              onChange={() => onToggle(node.id)}
            />
            <span>{node.path === '/system/roles' && node.name === '角色管理' ? '权限与角色' : node.name}</span>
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
  { key: 'other', label: '专项操作' },
] as const

function PermissionMatrix({
  groups,
  selected,
  readOnly,
  onToggle,
}: {
  groups: MatrixGroup[]
  selected: string[]
  readOnly: boolean
  onToggle: (code: string) => void
}) {
  return (
    <div className="perm-matrix-wrap">
      <table className="perm-matrix">
        <thead>
          <tr>
            <th>目录 / 菜单</th>
            {MATRIX_ACTIONS.map((action) => <th key={action.key}>{action.label}</th>)}
          </tr>
        </thead>
        {groups.map(({ key, label, resources, icon: Icon = Folder }) => (
          <tbody className="perm-group" key={key}>
            <tr className="perm-matrix-group">
              <th scope="rowgroup" colSpan={6}><Icon size={15} aria-hidden="true" />{label}</th>
            </tr>
            {resources.map((resource) => (
              <tr key={resource.key}>
                <td className="perm-menu-name">{resource.label}</td>
                {MATRIX_ACTIONS.map((action) => {
                  const items = resource.cells[action.key] ?? []
                  return (
                    <td key={action.key} className={items.length === 0 ? 'matrix-empty' : undefined}>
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
                          <span className="sr-only">{item.code}</span>
                          {action.key === 'other' ? <span>{GRANT_LABELS[item.code] ?? item.name}</span> : (
                            <>
                              <span className="sr-only">{item.name}</span>
                              <span className="mobile-action" aria-hidden="true">{action.label}</span>
                            </>
                          )}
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
  const { menus, hasPermission, reload } = useAuth()
  const {
    list, total, page, totalPages, goTo, loading, error: listError, refresh,
    keyword, setKeyword, statusFilter, setStatusFilter, pending,
  } = useStatusList(rolesApi.list)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')

  const [formMode, setFormMode] = useState<'create' | 'edit' | null>(null)
  const [form, setForm] = useState<FormState>(EMPTY_FORM)
  const [editingId, setEditingId] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [formError, setFormError] = useState('')

  const [deleteRole, setDeleteRole] = useState<RoleDetail | null>(null)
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
  const [showDeprecated, setShowDeprecated] = useState(false)
  const [customizing, setCustomizing] = useState(false)
  const detailSeq = useRef(0)

  // 首次进入自动打开第一个角色，筛选或翻页不替换正在编辑的内容。
  const openInitial = useEffectEvent((id: string) => {
    if (detailSeq.current === 0) void openDetail(id)
  })
  const firstId = list[0]?.id
  useEffect(() => {
    if (!firstId) return
    const timer = window.setTimeout(() => openInitial(firstId), 0)
    return () => window.clearTimeout(timer)
  }, [firstId])

  function openCreate() {
    if (!allowSwitch()) return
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
        const created = await rolesApi.create({ code: form.code, name: form.name, remark: form.remark })
        void openDetail(created.id)
        setNotice('角色创建成功')
      } else if (editingId !== null) {
        const updated = await rolesApi.update(editingId, { name: form.name, remark: form.remark })
        setDetail((current) => current?.id === editingId ? updated : current)
        setNotice('角色更新成功')
      }
      setFormMode(null)
      await refresh()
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
      const updated = await rolesApi.updateStatus(role.id, next)
      setDetail((current) => current?.id === role.id ? updated : current)
      const refreshed = await refreshAuthAfterWrite(reload)
      await refresh()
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
    setNotice('')
    setCustomizing(!hasPermission('sys.role.bind_permission'))
    setPermKeyword('')
    setShowDeprecated(false)
    setSelectedPerms([])
    setSelectedMenus([])
    setPermissionItems([])
    setMenuOptions([])
    setPermOptionsError('')
    setMenuOptionsError('')
    setDetailLoading(true)
    setDetailError('')
    setError('')

    let role: RoleDetail
    try {
      role = await rolesApi.get(id)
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

    const fetchPermissions = hasPermission('sys.role.bind_permission')
      ? rolesApi.permissionOptions
      : hasPermission('sys.permission.read') ? rolesApi.permissions : null
    if (fetchPermissions) {
      tasks.push((async () => {
        try {
          const data = await fetchPermissions()
          if (seq === detailSeq.current) {
            setPermissionItems(data.list)
            setShowDeprecated(data.list.some((item) => item.is_deprecated && role.permission_codes.includes(item.code)))
          }
        } catch (cause) {
          if (seq === detailSeq.current) {
            setPermOptionsError(messageOf(cause))
          }
        }
      })())
    }

    if (!role.is_super && hasPermission('sys.role.bind_menu')) {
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

  const managePermissions = !!detail && !detail.is_super && hasPermission('sys.role.bind_permission')
  const manageMenus = !!detail && !detail.is_super && hasPermission('sys.role.bind_menu')
  const linked = managePermissions && manageMenus
  const menuTree = buildMenuTree(menuOptions)
  const links = linked ? linkedMenus(menuTree) : new Map<string, string>()
  const missing = [...links].filter(([id, code]) => selectedPerms.includes(code) && !selectedMenus.includes(id))
  const permissionsChanged = !!detail && !sameSelection(selectedPerms, detail.permission_codes)
  const menusChanged = !!detail && !sameSelection(selectedMenus, detail.menu_ids)
  const dirty = permissionsChanged || menusChanged
  const deprecated = permissionItems.filter((item) => item.is_deprecated && selectedPerms.includes(item.code))
  const blocked = savingBind || detailLoading || (managePermissions && !!permOptionsError) || (manageMenus && !!menuOptionsError)
  const canEditPerms = managePermissions && !blocked
  const canSave = dirty && !blocked
    && (!permissionsChanged || (managePermissions && deprecated.length === 0))
    && (!menusChanged || manageMenus)

  function allowSwitch() {
    if (savingBind) return false
    return !dirty || window.confirm('当前授权尚未保存，确定放弃这些更改？')
  }

  function changePermissions(next: string[]) {
    if (!detail || !canEditPerms) return
    if (linked) setSelectedMenus(syncMenuChanges(links, detail, selectedMenus, selectedPerms, next))
    setSelectedPerms(next)
    setNotice('')
    setError('')
  }

  function changeMenus(next: string[]) {
    if (!manageMenus || blocked) return
    setSelectedMenus(next)
    setNotice('')
    setError('')
  }

  async function saveAccess() {
    if (!detail || !canSave) return
    const seq = detailSeq.current
    setSavingBind(true)
    setError('')
    setNotice('')
    try {
      // 单项写入沿用原权限要求；双项写入必须原子提交，不降级为两次 PUT。
      let updated: RoleDetail
      if (permissionsChanged && menusChanged) {
        updated = await rolesApi.updateAccess(detail.id, selectedPerms, selectedMenus)
      } else if (permissionsChanged) {
        updated = await rolesApi.updatePermissions(detail.id, selectedPerms)
      } else {
        updated = await rolesApi.updateMenus(detail.id, selectedMenus)
      }
      const refreshed = await refreshAuthAfterWrite(reload)
      if (seq !== detailSeq.current) return
      setDetail(updated)
      setSelectedPerms(updated.permission_codes)
      setSelectedMenus(updated.menu_ids)
      const message = permissionsChanged && menusChanged ? '权限与菜单已保存'
        : permissionsChanged ? '权限绑定已保存' : '菜单绑定已保存'
      setNotice(refreshed ? message : message + '（导航刷新失败，请刷新页面）')
    } catch (cause) {
      if (seq === detailSeq.current) setError(messageOf(cause))
    } finally {
      setSavingBind(false)
    }
  }

  // 有菜单配置权时按完整的启用目录授权，不依赖目标角色已经绑定了哪些菜单。
  // 仅查看或无菜单配置权时复用当前侧栏，不额外请求受限接口。
  const navigation = manageMenus && !menuOptionsError
    ? buildMenuNav(menuTree)
    : buildMenuNavDetailed(menus, hasPermission).items
  const { groups: permissionGroups, visible: filteredPermissionItems } = buildPermissionMatrix(
    navigation, permissionItems, permKeyword, showDeprecated,
  )
  // 绑定接口全量替换。筛选时只增减可见项，保留其他权限，废弃项只能解绑。
  const visibleCodes = new Set(filteredPermissionItems.map((item) => item.code))
  const addable = filteredPermissionItems
    .filter((item) => !item.is_deprecated && !selectedPerms.includes(item.code))
    .map((item) => item.code)

  return (
    <section className="page roles-page">
      <PageHeader
        title="权限与角色"
        description={linked ? '勾选「查看」同步对应菜单，可单独调整入口。' : '查看角色配置，管理成员的访问权限。'}
        actions={
          <Can permission="sys.role.create">
            <button type="button" className="btn-primary" onClick={openCreate}><Plus size={16} />新建角色</button>
          </Can>
        }
      />

      {notice !== '' && <p className="form-success" role="status">{notice}</p>}
      {listError !== '' && <p className="form-error" role="alert">{listError} <button type="button" onClick={() => void refresh()}>重试</button></p>}
      {error !== '' && <p className="form-error" role="alert">{error}</p>}

      <div className="roles-layout">
        <aside className="role-list-card surface">
          <div className="role-list-head">
            <h2>角色列表</h2>
            <span className="role-list-count">{total}</span>
          </div>
          <div className="role-list-toolbar">
            <input
              aria-label="搜索角色"
              placeholder="名称或编码"
              value={keyword}
              onChange={(e) => setKeyword(e.target.value)}
            />
            <select
              aria-label="角色状态"
              value={String(statusFilter)}
              onChange={(e) => setStatusFilter(e.target.value)}
            >
              <option value="">全部状态</option>
              <option value="1">启用</option>
              <option value="0">禁用</option>
            </select>
          </div>

          {loading ? <Loading text="正在加载角色…" /> : null}

          {!loading && list.length === 0 && listError === '' ? (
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
                  aria-pressed={detail?.id === role.id}
                  onClick={() => {
                    if (role.id === detail?.id && !permOptionsError && !menuOptionsError) return
                    if (allowSwitch()) void openDetail(role.id)
                  }}
                >
                  <strong>{role.name}</strong>
                  <span>{role.is_super ? '全部权限' : role.status === 1 ? '启用' : '禁用'} · {role.code}</span>
                </button>
              ))}
            </div>
          )}

          {totalPages > 1 && <div className="role-list-pager">
            <button type="button" disabled={loading || pending || page <= 1} onClick={() => void goTo(page - 1)}>上一页</button>
            <span>第 {page} / {totalPages} 页</span>
            <button type="button" disabled={loading || pending || page >= totalPages} onClick={() => void goTo(page + 1)}>下一页</button>
          </div>}
        </aside>

        <section className="role-workspace-card surface">
          {detailError !== '' && <p className="form-error" role="alert">{detailError}</p>}
          {detailLoading && detail === null ? <Loading text="正在加载角色详情…" /> : null}
          {!detailLoading && detail === null && detailError === '' ? (
            <div className="empty-panel role-workspace-empty">
              <p>选择一个角色查看权限</p>
            </div>
          ) : null}
          {detail !== null && (
            <div className="role-workspace" key={detail.id}>
              <div className="role-workspace-head">
                <div className="role-summary">
                  <div className="role-title">
                    <h2 aria-label={'角色详情：' + detail.name + '（' + detail.code + '）'}>{detail.name}</h2>
                    <span className={detail.status === 1 ? 'tag-on' : 'tag-off'}>{detail.status === 1 ? '启用' : '禁用'}</span>
                    <Can permission="sys.role.update">
                      <button type="button" disabled={savingBind} onClick={() => openEdit(detail)}>编辑</button>
                      <button type="button" disabled={detail.is_super || savingBind}
                        onClick={() => void toggleStatus(detail)}>{detail.status === 1 ? '禁用' : '启用'}</button>
                    </Can>
                    {!detail.is_super && !detail.is_protected && !['super_admin', 'ops'].includes(detail.code) && (
                      <Can permission="sys.role.delete">
                        <button type="button" className="action-delete" disabled={savingBind}
                          onClick={() => setDeleteRole(detail)}>删除</button>
                      </Can>
                    )}
                  </div>
                  <p>{detail.code}{detail.remark && ' · ' + detail.remark}</p>
                </div>
                <div className="role-workspace-actions">
                  {managePermissions && (
                    <>
                      <button type="button" className="btn" title="选择筛选结果中所有有效权限" disabled={!canEditPerms || addable.length === 0}
                        onClick={() => changePermissions([...selectedPerms, ...addable])}>全选当前</button>
                      <button type="button" className="btn" title="仅清空当前筛选结果" disabled={!canEditPerms || !selectedPerms.some((code) => visibleCodes.has(code))}
                        onClick={() => changePermissions(selectedPerms.filter((code) => !visibleCodes.has(code)))}>清空当前</button>
                    </>
                  )}
                  {(managePermissions || manageMenus) && (
                    <button type="button" className="btn-primary" disabled={!canSave} onClick={() => void saveAccess()}>
                      {savingBind ? '保存中…' : managePermissions ? '保存权限' : '保存菜单'}
                    </button>
                  )}
                  <button type="button" className="role-close" aria-label="关闭" title="关闭" disabled={savingBind}
                    onClick={() => {
                      if (!allowSwitch()) return
                      detailSeq.current += 1
                      setDetail(null)
                      setDetailLoading(false)
                      setDetailError('')
                      setError('')
                      setNotice('')
                    }}><X size={17} /></button>
                </div>
              </div>

              <div className="role-workspace-body">
                {detail.is_super ? <p className="hint">超级管理员拥有全部权限，无需配置菜单。</p> : (
                  <>
                    {!managePermissions && <p className="hint">无权限修改权限绑定。</p>}
                    {!manageMenus && <p className="hint">无权限修改菜单绑定。</p>}
                  </>
                )}
                {permOptionsError && <p className="form-error" role="alert">权限选项加载失败：{permOptionsError}</p>}
                {menuOptionsError && <p className="form-error" role="alert">菜单选项加载失败：{menuOptionsError}</p>}
                {(permOptionsError || menuOptionsError) && (
                  <button type="button" className="btn" onClick={() => void openDetail(detail.id)}>重新加载</button>
                )}
                {detailLoading && <Loading text="正在加载授权选项…" />}
                {!detailLoading && !permOptionsError && permissionItems.length === 0 && !detail.is_super && (
                  <div className="role-codes">
                    {selectedPerms.length ? selectedPerms.map((code) => <code key={code}>{code}</code>) : <span>尚未分配权限</span>}
                  </div>
                )}
                {manageMenus && !menuOptionsError && !detailLoading && (
                  <div className="role-custom">
                    <div className="role-custom-head">
                      <button type="button" aria-expanded={customizing} onClick={() => setCustomizing(!customizing)}>
                        <ChevronDown size={16} />自定义菜单 <span>已选 {selectedMenus.length} 项</span>
                      </button>
                      {missing.length > 0 && (
                        <button type="button" disabled={blocked}
                          onClick={() => changeMenus([...selectedMenus, ...missing.map(([id]) => id)])}>
                          补齐 {missing.length} 个入口
                        </button>
                      )}
                    </div>
                    {customizing && (
                      <div inert={blocked}>
                        <p className="hint">目录自动补齐。隐藏入口会保留相关权限，添加入口也不会授予权限。</p>
                        {menuTree.length === 0 ? <p className="empty-state">暂无菜单</p> : (
                          <MenuCheckList nodes={menuTree} selected={selectedMenus}
                            onToggle={(id) => changeMenus(toggleSelection(selectedMenus, id))} />
                        )}
                      </div>
                    )}
                  </div>
                )}
                {!detailLoading && permissionItems.length > 0 && (
                  <>
                    <div className="perm-tools">
                      <label className="perm-search">
                        <Search size={15} />
                        <input type="search" placeholder="搜索目录、菜单、权限或编码" aria-label="搜索权限"
                          value={permKeyword} onChange={(e) => setPermKeyword(e.target.value)} />
                      </label>
                      <label className="inline-check">
                        <input type="checkbox" checked={showDeprecated} onChange={(e) => setShowDeprecated(e.target.checked)} />
                        显示已废弃
                      </label>
                      {!detail.is_super && <span>已选 {selectedPerms.length} 项权限</span>}
                    </div>
                    {managePermissions && deprecated.length > 0 && (
                      <p className="hint">
                        保存前请移除已废弃的权限（{deprecated.map((item) => item.name).join('、')}）。
                        <button type="button" disabled={!canEditPerms}
                          onClick={() => changePermissions(selectedPerms.filter((code) => !deprecated.some((item) => item.code === code)))}>
                          移除已废弃权限
                        </button>
                      </p>
                    )}
                    {permissionGroups.length === 0 ? <p className="empty-state">没有匹配的权限</p> : (
                      <PermissionMatrix
                        groups={permissionGroups}
                        selected={detail.is_super ? permissionItems.filter((item) => !item.is_deprecated).map((item) => item.code) : selectedPerms}
                        readOnly={!canEditPerms}
                        onToggle={(code) => changePermissions(toggleSelection(selectedPerms, code))}
                      />
                    )}
                  </>
                )}
              </div>
            </div>
          )}
        </section>
      </div>

      {deleteRole && (
        <DeleteDialog subject={'角色「' + deleteRole.name + '」'}
          warning="所有绑定该角色的用户都将失去该角色授予的全部权限。用户与该角色的关联、角色权限和菜单绑定将一并删除。其他角色授予的权限不受影响。此操作无法撤销。"
          onClose={() => setDeleteRole(null)}
          onDelete={async () => {
            await rolesApi.remove(deleteRole.id)
            setDeleteRole(null)
            detailSeq.current += 1
            setDetail(null)
            setDetailLoading(false)
            setError('')
            const refreshed = await refreshAuthAfterWrite(reload)
            await refresh()
            setNotice(refreshed ? '角色已删除' : '角色已删除，请刷新页面更新导航')
          }}
        />
      )}

      {formMode !== null && (
        <div className="dialog-mask">
          <div className="dialog dialog--form">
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
