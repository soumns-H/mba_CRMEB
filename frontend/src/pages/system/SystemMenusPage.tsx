import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { ROUTE_REGISTRY, defaultMenuIcon, findRouteByComponent } from '../../app/routeRegistry'
import { useRequest } from '../../shared/hooks/useRequest'
import MenuIconPicker from '../../shared/menus/MenuIconPicker'
import { findMenuIcon } from '../../shared/menus/menuIcons'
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
  filterMenuTree,
  flattenVisible,
  parentCandidates,
  toWritePayload,
  pathInUse,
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

const INITIAL_FILTERS: MenuFilters = { keyword: '', type: '', status: '' }
const EMPTY_TREE: MenuItem[] = []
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
  const { run: fetchTree, data, loading, error } = useRequest(menusApi.list, { immediate: false })
  const tree = data?.list ?? EMPTY_TREE
  const optionRequest = useRequest(menusApi.options, { immediate: false })
  const options = optionRequest.data ?? EMPTY_OPTIONS
  const [actionError, setActionError] = useState('')
  const [notice, setNotice] = useState('')
  const [filters, setFilters] = useState<MenuFilters>(INITIAL_FILTERS)
  const [expanded, setExpanded] = useState<Set<string> | null>(null)

  const previousType = useRef<MenuFormValues | null>(null)
  const [formOpen, setFormOpen] = useState(false)
  const [editing, setEditing] = useState<MenuItem | null>(null)
  const [form, setForm] = useState<MenuFormValues>(EMPTY_FORM)
  const [formError, setFormError] = useState('')
  const [saving, setSaving] = useState(false)

  const [statusTarget, setStatusTarget] = useState<MenuItem | null>(null)
  const [statusError, setStatusError] = useState('')
  const [statusSaving, setStatusSaving] = useState(false)

  const [checkingDelete, setCheckingDelete] = useState(false)
  const [deleteTarget, setDeleteTarget] = useState<MenuDetail | null>(null)
  const [deleteError, setDeleteError] = useState('')
  const [deleting, setDeleting] = useState(false)

  const load = useCallback(async () => {
    setNotice('')
    setActionError('')
    const response = await fetchTree()
    if (response) setExpanded((current) => current ?? new Set(response.list.map((item) => item.id)))
  }, [fetchTree])

  useEffect(() => {
    const timer = setTimeout(() => { void load() }, 0)
    return () => clearTimeout(timer)
  }, [load])

  const filtering = filters.keyword.trim() !== '' || filters.type !== '' || filters.status !== ''
  const filtered = useMemo(() => filterMenuTree(tree, filters), [tree, filters])
  const rows = useMemo(
    () => flattenVisible(filtered, expanded ?? new Set(), filtering).map((row) => ({
      ...row,
      Icon: findMenuIcon(row.menu.icon)?.Icon ?? defaultMenuIcon(row.menu.type, row.menu.component),
    })),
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

  // 与前端已注册页面求交集，再排除已有路径，避免创建无效或重复入口。
  const unusedRoutes = useMemo(() =>
    ROUTE_REGISTRY.filter((route) => !tree.some((node) => pathInUse(node, route.path))), [tree])
  function availableRoutes(opts: MenuOptions) {
    return unusedRoutes.filter((route) => opts.components.some(
      (item) => item.component === route.component && item.path === route.path,
    ))
  }

  function componentDefaults(component: string, opts: MenuOptions) {
    const route = findRouteByComponent(component)
    return {
      component,
      path: route?.path ?? '',
      name: route?.title ?? '',
      permissionCode: opts.permission_codes.find((item) => item.code === route?.permission)?.code ?? '',
    }
  }

  function defaultPage(values: MenuFormValues, opts: MenuOptions) {
    if (values.type !== 'menu' || values.component) return values
    const routes = availableRoutes(opts)
    if (routes.length !== 1) return values
    const defaults = componentDefaults(routes[0].component, opts)
    return { ...values, ...defaults, name: values.name || defaults.name }
  }

  async function prepareOptions() {
    const opts = await optionRequest.run()
    if (opts) setForm((current) => defaultPage(current, opts))
  }

  function openCreate() {
    setActionError('')
    setNotice('')
    setEditing(null)
    setFormError('')
    previousType.current = null
    setForm({ ...EMPTY_FORM, type: 'directory', parentId: '0' })
    setFormOpen(true)
    // 有未使用页面时在打开表单时准备一次，切换类型仅变更本地字段。
    if (unusedRoutes.length && parentCandidates(tree).length) void prepareOptions()
  }

  function chooseType(type: MenuFormValues['type']) {
    if (type === form.type) return
    setFormError('')
    const previous = previousType.current
    previousType.current = form
    const directory = type === 'directory'
    const parentId = directory
      ? previous?.parentId ?? '0'
      : form.parentId !== '0' ? form.parentId : previous?.parentId || parentOptions[0]?.id || ''
    const next = {
      ...form, type, parentId,
      path: previous?.path ?? '',
      component: previous?.component ?? '',
      permissionCode: previous?.permissionCode ?? '',
      name: previous?.name ?? form.name,
      icon: previous?.icon ?? form.icon,
    }
    setForm(optionRequest.loading || optionRequest.error ? next : defaultPage(next, options))
  }

  async function openEdit(menu: MenuItem) {
    setNotice('')
    setActionError('')
    if (menu.type === 'menu' && !(await optionRequest.run())) {
      setActionError('菜单选项加载失败，请重新打开菜单表单。')
      return
    }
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
    setFormOpen(true)
  }

  function updateForm(patch: Partial<MenuFormValues>) {
    setForm((current) => ({ ...current, ...patch }))
  }

  function onComponentChange(component: string) {
    const defaults = componentDefaults(component, options)
    const previous = componentDefaults(form.component, options)
    updateForm({
      ...defaults,
      name: form.name && form.name !== previous.name ? form.name : defaults.name,
      permissionCode: form.permissionCode !== previous.permissionCode ? form.permissionCode : defaults.permissionCode,
    })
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
        if (form.parentId !== '0') {
          setExpanded((current) => new Set(current).add(form.parentId))
        }
        message = '菜单已创建'
      } else {
        await menusApi.update(editing.id, payload)
      }
      setFormOpen(false)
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
    setNotice('')
    setActionError('')
    setCheckingDelete(true)
    try {
      const detail = await menusApi.get(menu.id)
      if (detail.children_count || detail.role_count) {
        setActionError(detail.children_count
          ? '请先移动或删除「' + detail.name + '」下的子菜单。'
          : '请先在权限与角色中解除「' + detail.name + '」的角色绑定。')
        return
      }
      setDeleteTarget(detail)
    } catch (cause) {
      setActionError(messageOf(cause))
    } finally {
      setCheckingDelete(false)
    }
  }

  async function confirmDelete() {
    if (deleteTarget === null) {
      return
    }
    setDeleting(true)
    setDeleteError('')
    setNotice('')
    setActionError('')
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

  const parentOptions = parentCandidates(tree, editing?.id)
  const busy = loading || optionRequest.loading || checkingDelete || !data || !!error
  const creatingPage = !editing && form.type === 'menu'
  const pages = availableRoutes(options)
  const noPages = creatingPage && (!parentOptions.length || !unusedRoutes.length ||
    (!optionRequest.loading && !optionRequest.error && !pages.length))
  const pagePlaceholder = !parentOptions.length ? '请先创建上级目录'
    : !unusedRoutes.length ? '已注册页面均已添加'
    : noPages ? '暂无可绑定页面' : '请选择页面'
  const cannotSubmit = saving || noPages || (creatingPage && (optionRequest.loading || !form.component || !!optionRequest.error))

  return (
    <section className="page">
      <PageHeader
        title="菜单管理"
        description="配置导航层级、页面入口与显示状态。"
        actions={
          <Can permission="sys.menu.create">
            <button type="button" className="btn-primary" disabled={busy} onClick={openCreate}>新增</button>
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
        {filtering && <button type="button" onClick={() => setFilters(INITIAL_FILTERS)}>重置</button>}
        <button type="button" disabled={loading || optionRequest.loading || checkingDelete} className="btn btn-secondary" onClick={() => void load()}>刷新</button>
      </div>

      {notice !== '' && <p className="form-success" role="status">{notice}</p>}
      {error && <p className="form-error" role="alert">{messageOf(error)}</p>}
      {actionError && <p className="form-error" role="alert">{actionError}</p>}


      {!loading && data && rows.length === 0 && !error ? (
        <EmptyState
          title="没有匹配的菜单"
          description="调整筛选条件，或创建新的目录/菜单入口。"
          action={
            <Can permission="sys.menu.create">
              <button type="button" className="btn-primary" disabled={busy} onClick={openCreate}>去新建</button>
            </Can>
          }
        />
      ) : (
        <div className="table-card" inert={loading}>
          {loading && <Loading />}
          <div className="table-scroll">
            <table className="data-table menu-table table-sticky">
              <thead>
                <tr><th>名称</th><th>类型</th><th>路径</th><th>组件</th><th>排序</th><th>状态</th><th>显示</th><th>操作</th></tr>
              </thead>
              <tbody>
                {rows.map(({ menu, depth, hasChildren, Icon }) => (
                  <tr key={menu.id}>
                    <td>
                      <span className="menu-name" style={{ paddingLeft: `${(depth - 1) * 18}px` }}>
                        {hasChildren ? (
                          <button type="button" className="tree-toggle" disabled={filtering} aria-label="展开或收起" onClick={() => toggle(menu.id)}>
                            {expanded?.has(menu.id) || filtering ? '▾' : '▸'}
                          </button>
                        ) : <span className="tree-toggle-placeholder" />}
                        <Icon size={17} aria-hidden="true" />
                        <span>{menu.name}</span>
                      </span>
                    </td>
                    <td data-label="类型">{menu.type === 'directory' ? <StatusBadge tone="info">目录</StatusBadge> : '菜单'}</td>
                    <td data-label="路径"><code>{menu.path}</code></td>
                    <td data-label="组件">{menu.component || '—'}</td>
                    <td data-label="排序">{menu.sort}</td>
                    <td data-label="状态">
                      <StatusBadge tone={menu.status === 1 ? 'success' : 'neutral'}>
                        {menu.status === 1 ? '启用' : '停用'}
                      </StatusBadge>
                    </td>
                    <td data-label="显示">{menu.visible ? <StatusBadge tone="success">显示</StatusBadge> : <StatusBadge tone="neutral">隐藏</StatusBadge>}</td>
                    <td className="row-actions">
                      <Can permission="sys.menu.update">
                        <button type="button" disabled={busy} onClick={() => void openEdit(menu)}>编辑</button>
                        <button type="button" disabled={busy} onClick={() => askStatus(menu)}>{menu.status === 1 ? '停用' : '启用'}</button>
                      </Can>
                      <Can permission="sys.menu.delete">
                        {menu.is_protected ? (
                          <span className="hint" title="系统基础菜单只能停用或隐藏">基础菜单</span>
                        ) : (
                          <button type="button" disabled={busy} onClick={() => void askDelete(menu)}>删除</button>
                        )}
                      </Can>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {formOpen && (
        <div className="dialog-mask">
          <div className="dialog dialog--form">
            <h2>{!editing ? '新增导航项' : form.type === 'directory' ? '编辑目录' : '编辑菜单'}</h2>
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

            {!editing && (
              <label className="form-field">
                <span>类型</span>
                <select aria-label="新增类型" value={form.type}
                  onChange={(e) => chooseType(e.target.value as MenuFormValues['type'])}>
                  <option value="directory">目录</option>
                  <option value="menu">菜单</option>
                </select>
              </label>
            )}
            {creatingPage && optionRequest.error && !optionRequest.loading && (
              <p className="form-error" role="alert">
                菜单选项加载失败。<button type="button" className="btn-link" onClick={() => void prepareOptions()}>重试</button>
              </p>
            )}
            {formError !== '' && <p className="form-error" role="alert">{formError}</p>}

            <label className="form-field">
              <span>名称</span>
              <input value={form.name} onChange={(e) => updateForm({ name: e.target.value })} />
            </label>

            {form.type === 'directory' && !editing && (
              <label className="form-field">
                <span>路径</span>
                <input name="path" value={form.path} onChange={(e) => updateForm({ path: e.target.value })} />
              </label>
            )}
            {creatingPage && (
              <label className="form-field">
                <span>页面</span>
                <select aria-label="绑定页面" disabled={noPages || optionRequest.loading || !!optionRequest.error}
                  value={form.component} onChange={(e) => onComponentChange(e.target.value)}>
                  <option value="">{pagePlaceholder}</option>
                  {pages.map((route) => (
                    <option key={route.component} value={route.component}>{route.title}（{route.path}）</option>
                  ))}
                </select>
              </label>
            )}
            {editing && <p className="hint">路径 {editing.path}</p>}

            <label className="form-field">
              <span>排序</span>
              <input value={form.sort} onChange={(e) => updateForm({ sort: e.target.value })} />
            </label>

            <MenuIconPicker value={form.icon} fallback={defaultMenuIcon(form.type, form.component)}
              onChange={(icon) => updateForm({ icon })} />

            {form.type === 'menu' && !noPages && (
              <label className="form-field">
                <span>权限码</span>
                <select disabled={optionRequest.loading || !!optionRequest.error} value={form.permissionCode} onChange={(e) => updateForm({ permissionCode: e.target.value })}>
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
              <button type="button" className="btn-primary" disabled={cannotSubmit} onClick={() => void submit()}>
                {saving ? '提交中…' : '保存'}
              </button>
              <button type="button" disabled={saving} onClick={() => setFormOpen(false)}>取消</button>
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
              <button type="button" disabled={statusSaving} onClick={() => setStatusTarget(null)}>取消</button>
            </div>
          </div>
        </div>
      )}

      {deleteTarget !== null && (
        <div className="dialog-mask">
          <div className="dialog dialog--sm">
            <h2>删除菜单</h2>
            <p>确认删除「{deleteTarget.name}」？此操作不可恢复。</p>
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
