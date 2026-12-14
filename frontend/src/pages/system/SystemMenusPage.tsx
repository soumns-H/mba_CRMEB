import { useCallback, useEffect, useMemo, useState } from 'react'
import { Folder as FolderIcon } from 'lucide-react'
import { NormalizedError } from '../../shared/api'
import type { MenuDetail, MenuItem, MenuOptions } from '../../shared/api/menus'
import { menusApi } from '../../shared/api/menus'
import Can from '../../shared/auth/Can'
import { useAuth } from '../../shared/auth/authContext'
import { refreshAuthAfterWrite } from '../../shared/auth/refreshAfterWrite'
import Loading from '../../shared/ui/Loading'
import PageHeader from '../../shared/ui/PageHeader'
import StatusBadge from '../../shared/ui/StatusBadge'
import EmptyState from '../../shared/ui/EmptyState'
import {
  directoryOptions,
  filterMenuTree,
  flattenVisible,
  parentCandidates,
  toWritePayload,
  validateComponentPath,
  validateMenuForm,
  type MenuFilters,
  type MenuFormValues,
} from '../../shared/menus/menuUtils'

function messageOf(cause: unknown): string {
  if (cause instanceof NormalizedError) {
    return `${cause.message}${cause.code ? `（${cause.code}）` : ''}`
  }
  return '操作失败，请稍后重试'
}

const EMPTY_OPTIONS: MenuOptions = { components: [], permission_codes: [] }

const EMPTY_FORM: MenuFormValues = {
  type: 'menu',
  parentId: '',
  name: '',
  path: '',
  component: '',
  icon: '',
  sort: '1',
  permissionCode: '',
  visible: true,
  status: 1,
}

export default function SystemMenusPage() {
  const { reload } = useAuth()
  const [tree, setTree] = useState<MenuItem[]>([])
  const [options, setOptions] = useState<MenuOptions>(EMPTY_OPTIONS)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [filters, setFilters] = useState<MenuFilters>({ keyword: '', type: '', status: '' })
  const [expanded, setExpanded] = useState<Set<string>>(new Set())

  const [drawerOpen, setDrawerOpen] = useState(false)
  const [editing, setEditing] = useState<MenuItem | null>(null)
  const [form, setForm] = useState<MenuFormValues>(EMPTY_FORM)
  const [formError, setFormError] = useState('')
  const [saving, setSaving] = useState(false)

  const [statusTarget, setStatusTarget] = useState<MenuItem | null>(null)
  const [statusError, setStatusError] = useState('')
  const [statusSaving, setStatusSaving] = useState(false)

  const [deleteTarget, setDeleteTarget] = useState<MenuDetail | null>(null)
  const [deleteError, setDeleteError] = useState('')
  const [deleting, setDeleting] = useState(false)

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const [list, opts] = await Promise.all([menusApi.list(), menusApi.options()])
      setTree(list.list)
      setOptions(opts)
      setExpanded((current) => {
        if (current.size > 0) {
          return current
        }
        return new Set(list.list.map((item) => item.id))
      })
    } catch (cause) {
      setError(messageOf(cause))
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    const timer = setTimeout(() => { void load() }, 0)
    return () => clearTimeout(timer)
  }, [load])

  const filtering = filters.keyword.trim() !== '' || filters.type !== '' || filters.status !== ''
  const filtered = useMemo(() => filterMenuTree(tree, filters), [tree, filters])
  const rows = useMemo(
    () => flattenVisible(filtered, expanded, filtering),
    [filtered, expanded, filtering],
  )

  function toggle(id: string) {
    setExpanded((current) => {
      const next = new Set(current)
      if (next.has(id)) {
        next.delete(id)
      } else {
        next.add(id)
      }
      return next
    })
  }

  function openCreate(type: 'directory' | 'menu') {
    setEditing(null)
    setFormError('')
    const dirs = directoryOptions(tree)
    setForm({
      ...EMPTY_FORM,
      type,
      parentId: type === 'menu' ? (dirs[0]?.id ?? '') : '0',
    })
    setDrawerOpen(true)
  }

  function openEdit(menu: MenuItem) {
    setEditing(menu)
    setFormError('')
    setForm({
      type: menu.type,
      parentId: menu.parent_id,
      name: menu.name,
      path: menu.path,
      component: menu.component,
      icon: menu.icon,
      sort: String(menu.sort),
      permissionCode: menu.permission_code ?? '',
      visible: menu.visible,
      status: menu.status,
    })
    setDrawerOpen(true)
  }

  function updateForm(patch: Partial<MenuFormValues>) {
    setForm((current) => ({ ...current, ...patch }))
  }

  function onTypeChange(type: 'directory' | 'menu') {
    setForm((current) => ({
      ...current,
      type,
      component: '',
      permissionCode: type === 'directory' ? '' : current.permissionCode,
      parentId: type === 'directory' ? '0' : current.parentId,
    }))
  }

  function onComponentChange(component: string) {
    const path = validateComponentPath(component, options.components)
    setForm((current) => ({
      ...current,
      component,
      path: path ?? current.path,
    }))
  }

  async function submit() {
    const validation = validateMenuForm(form, options, tree, editing?.id)
    if (validation !== null) {
      setFormError(validation)
      return
    }
    setSaving(true)
    setFormError('')
    try {
      const payload = toWritePayload(form)
      let message = '菜单已更新'
      if (editing === null) {
        await menusApi.create(payload)
        message = '菜单已创建'
      } else {
        await menusApi.update(editing.id, payload)
      }
      setDrawerOpen(false)
      const refreshed = await refreshAuthAfterWrite(reload)
      await load()
      setNotice(refreshed ? message : `${message}（导航刷新失败，请刷新页面）`)
    } catch (cause) {
      setFormError(messageOf(cause))
    } finally {
      setSaving(false)
    }
  }

  function askStatus(menu: MenuItem) {
    setStatusTarget(menu)
    setStatusError('')
  }

  async function confirmStatus() {
    if (statusTarget === null) {
      return
    }
    setStatusSaving(true)
    setStatusError('')
    try {
      await menusApi.updateStatus(statusTarget.id, statusTarget.status === 1 ? 0 : 1)
      const message = statusTarget.status === 1 ? '菜单已停用' : '菜单已启用'
      setStatusTarget(null)
      const refreshed = await refreshAuthAfterWrite(reload)
      await load()
      setNotice(refreshed ? message : `${message}（导航刷新失败，请刷新页面）`)
    } catch (cause) {
      setStatusError(messageOf(cause))
    } finally {
      setStatusSaving(false)
    }
  }

  async function askDelete(menu: MenuItem) {
    setDeleteError('')
    try {
      const detail = await menusApi.get(menu.id)
      setDeleteTarget(detail)
    } catch (cause) {
      setNotice(messageOf(cause))
    }
  }

  async function confirmDelete() {
    if (deleteTarget === null) {
      return
    }
    setDeleting(true)
    setDeleteError('')
    try {
      await menusApi.remove(deleteTarget.id)
      setDeleteTarget(null)
      const refreshed = await refreshAuthAfterWrite(reload)
      await load()
      setNotice(refreshed ? '菜单已删除' : '菜单已删除（导航刷新失败，请刷新页面）')
    } catch (cause) {
      setDeleteError(messageOf(cause))
    } finally {
      setDeleting(false)
    }
  }

  const parentOptions = editing === null ? parentCandidates(tree) : parentCandidates(tree, editing.id)

  return (
    <section className="page">
      <PageHeader
        title="菜单管理"
        description="配置导航层级、页面入口与显示状态。"
        actions={
          <Can permission="sys.menu.create">
            <button type="button" className="btn-primary" onClick={() => openCreate('directory')}>新建目录</button>
            <button type="button" onClick={() => openCreate('menu')}>新建菜单</button>
          </Can>
        }
      />

      <div className="toolbar">
        <div className="filter-field filter-field--grow">
          <span>关键词</span>
          <input
            placeholder="搜索名称 / 路径"
            value={filters.keyword}
            onChange={(e) => setFilters({ ...filters, keyword: e.target.value })}
          />
        </div>
        <label className="filter-field">
          <span>类型</span>
          <select value={filters.type} onChange={(e) => setFilters({ ...filters, type: e.target.value as MenuFilters['type'] })}>
            <option value="">全部类型</option>
            <option value="directory">目录</option>
            <option value="menu">菜单</option>
          </select>
        </label>
        <label className="filter-field">
          <span>状态</span>
          <select
            value={String(filters.status)}
            onChange={(e) => setFilters({ ...filters, status: e.target.value === '' ? '' : (Number(e.target.value) as 0 | 1) })}
          >
            <option value="">全部状态</option>
            <option value="1">启用</option>
            <option value="0">停用</option>
          </select>
        </label>
        <button type="button" className="btn btn-secondary" onClick={() => void load()}>刷新</button>
      </div>

      {notice !== '' && <p className="form-success" role="status">{notice}</p>}
      {error !== '' && <p className="form-error" role="alert">{error}</p>}
      {loading ? <Loading text="正在加载菜单…" /> : null}

      {!loading && rows.length === 0 && error === '' ? (
        <EmptyState
          title="没有匹配的菜单"
          description="调整筛选条件，或创建新的目录/菜单入口。"
          action={
            <Can permission="sys.menu.create">
              <button type="button" className="btn-primary" onClick={() => openCreate('directory')}>去新建</button>
            </Can>
          }
        />
      ) : (
        <div className="table-card">
          <div className="table-scroll">
            <table className="data-table menu-table table-sticky">
              <thead>
                <tr><th>名称</th><th>类型</th><th>路径</th><th>组件</th><th>排序</th><th>状态</th><th>显示</th><th>操作</th></tr>
              </thead>
              <tbody>
                {rows.map(({ menu, depth, hasChildren }) => (
                  <tr key={menu.id}>
                    <td>
                      <span className="menu-name" style={{ paddingLeft: `${(depth - 1) * 18}px` }}>
                        {hasChildren ? (
                          <button type="button" className="tree-toggle" aria-label="展开或收起" onClick={() => toggle(menu.id)}>
                            {expanded.has(menu.id) || filtering ? '▾' : '▸'}
                          </button>
                        ) : <span className="tree-toggle-placeholder" />}
                        {menu.type === 'directory' ? <FolderIcon /> : null}
                        <span>{menu.name}</span>
                      </span>
                    </td>
                    <td>{menu.type === 'directory' ? <StatusBadge tone="info">目录</StatusBadge> : '菜单'}</td>
                    <td><code>{menu.path}</code></td>
                    <td>{menu.component || '—'}</td>
                    <td>{menu.sort}</td>
                    <td>
                      <StatusBadge tone={menu.status === 1 ? 'success' : 'neutral'}>
                        {menu.status === 1 ? '启用' : '停用'}
                      </StatusBadge>
                    </td>
                    <td>{menu.visible ? <StatusBadge tone="success">显示</StatusBadge> : <StatusBadge tone="neutral">隐藏</StatusBadge>}</td>
                    <td className="row-actions">
                      <Can permission="sys.menu.update">
                        <button type="button" onClick={() => openEdit(menu)}>编辑</button>
                        <button type="button" onClick={() => askStatus(menu)}>{menu.status === 1 ? '停用' : '启用'}</button>
                      </Can>
                      <Can permission="sys.menu.delete">
                        <button type="button" onClick={() => void askDelete(menu)}>删除</button>
                      </Can>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {drawerOpen && (
        <div className="dialog-mask" onClick={() => { if (!saving) setDrawerOpen(false) }}>
          <div className="dialog dialog--form" onClick={(e) => e.stopPropagation()}>
            <h2>{editing === null ? '新建菜单' : '编辑菜单'}</h2>
            {formError !== '' && <p className="form-error" role="alert">{formError}</p>}

            <label className="form-field">
              <span>类型</span>
              <select value={form.type} disabled={editing !== null} onChange={(e) => onTypeChange(e.target.value as 'directory' | 'menu')}>
                <option value="menu">菜单</option>
                <option value="directory">目录</option>
              </select>
            </label>

            <label className="form-field">
              <span>上级目录</span>
              <select value={form.parentId} onChange={(e) => updateForm({ parentId: e.target.value })}>
                {form.type === 'directory' && <option value="0">根节点</option>}
                {form.type === 'menu' && <option value="">请选择目录</option>}
                {parentOptions.map((option) => (
                  <option key={option.id} value={option.id}>{'　'.repeat(option.depth - 1)}{option.name}</option>
                ))}
              </select>
            </label>

            <label className="form-field">
              <span>名称</span>
              <input value={form.name} onChange={(e) => updateForm({ name: e.target.value })} />
            </label>

            <label className="form-field">
              <span>路径</span>
              <input
                value={form.path}
                disabled={editing !== null || form.type === 'menu'}
                onChange={(e) => updateForm({ path: e.target.value })}
              />
              {form.type === 'menu' && <small>由所选组件自动带出</small>}
            </label>

            <label className="form-field">
              <span>组件</span>
              <select value={form.component} disabled={form.type === 'directory' || editing !== null} onChange={(e) => onComponentChange(e.target.value)}>
                <option value="">{form.type === 'directory' ? '目录无组件' : '请选择组件'}</option>
                {options.components.map((option) => (
                  <option key={option.component} value={option.component}>{option.label}（{option.path}）</option>
                ))}
              </select>
            </label>

            <label className="form-field">
              <span>图标</span>
              <input value={form.icon} onChange={(e) => updateForm({ icon: e.target.value })} />
            </label>

            <label className="form-field">
              <span>排序</span>
              <input value={form.sort} onChange={(e) => updateForm({ sort: e.target.value })} />
            </label>

            {form.type === 'menu' && (
              <label className="form-field">
                <span>权限码</span>
                <select value={form.permissionCode} onChange={(e) => updateForm({ permissionCode: e.target.value })}>
                  <option value="">不关联</option>
                  {options.permission_codes.map((option) => (
                    <option key={option.code} value={option.code}>{option.code} · {option.name}</option>
                  ))}
                </select>
              </label>
            )}

            <label className="inline-check">
              <input type="checkbox" checked={form.visible} onChange={(e) => updateForm({ visible: e.target.checked })} />
              导航中显示
            </label>
            <label className="inline-check">
              <input type="checkbox" checked={form.status === 1} onChange={(e) => updateForm({ status: e.target.checked ? 1 : 0 })} />
              启用
            </label>

            <div className="row-actions">
              <button type="button" className="btn-primary" disabled={saving} onClick={() => void submit()}>
                {saving ? '提交中…' : '保存'}
              </button>
              <button type="button" disabled={saving} onClick={() => setDrawerOpen(false)}>取消</button>
            </div>
          </div>
        </div>
      )}

      {statusTarget !== null && (
        <div className="dialog-mask">
          <div className="dialog dialog--sm">
            <h2>{statusTarget.status === 1 ? '停用菜单' : '启用菜单'}</h2>
            <p>确认{statusTarget.status === 1 ? '停用' : '启用'}「{statusTarget.name}」？</p>
            {statusTarget.status === 1 && <p className="hint">停用后该菜单不再参与导航下发。</p>}
            {statusError !== '' && <p className="form-error" role="alert">{statusError}</p>}
            <div className="row-actions">
              <button type="button" className={statusTarget.status === 1 ? 'btn-danger' : 'btn-primary'} disabled={statusSaving} onClick={() => void confirmStatus()}>
                {statusSaving ? '提交中…' : '确认'}
              </button>
              <button type="button" onClick={() => setStatusTarget(null)}>取消</button>
            </div>
          </div>
        </div>
      )}

      {deleteTarget !== null && (
        <div className="dialog-mask">
          <div className="dialog dialog--sm">
            <h2>删除菜单</h2>
            <p>确认删除「{deleteTarget.name}」？此操作不可恢复。</p>
            <p className="hint">子菜单：{deleteTarget.children_count}；角色绑定：{deleteTarget.role_count}</p>
            {deleteError !== '' && <p className="form-error" role="alert">{deleteError}</p>}
            <div className="row-actions">
              <button type="button" className="btn-danger" disabled={deleting} onClick={() => void confirmDelete()}>
                {deleting ? '提交中…' : '确认删除'}
              </button>
              <button type="button" disabled={deleting} onClick={() => setDeleteTarget(null)}>取消</button>
            </div>
          </div>
        </div>
      )}
    </section>
  )
}
