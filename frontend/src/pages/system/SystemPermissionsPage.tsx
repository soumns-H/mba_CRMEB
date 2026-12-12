import { useCallback, useEffect, useState } from 'react'
import { NormalizedError } from '../../shared/api'
import type { PermissionItem } from '../../shared/api/roles'
import { rolesApi } from '../../shared/api/roles'
import { groupPermissions } from '../../shared/roles/roleUtils'
import Loading from '../../shared/ui/Loading'

/** 只读权限清单：不提供权限码编辑入口（唯一声明源是 config/permissions.php + perm:sync）。 */
export default function SystemPermissionsPage() {
  const [items, setItems] = useState<PermissionItem[]>([])
  const [keyword, setKeyword] = useState('')
  const [showDeprecated, setShowDeprecated] = useState(true)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const load = useCallback(async (initial = false) => {
    if (!initial) {
      setLoading(true)
      setError('')
    }
    try {
      const data = await rolesApi.permissions()
      setItems(data.list)
    } catch (cause) {
      setError(cause instanceof NormalizedError ? cause.message : '权限清单加载失败')
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    const timer = setTimeout(() => { void load(true) }, 0)
    return () => clearTimeout(timer)
  }, [load])

  const filtered = items.filter((item) => {
    if (!showDeprecated && item.is_deprecated) {
      return false
    }
    const q = keyword.trim().toLowerCase()
    return q === '' || item.code.toLowerCase().includes(q) || item.name.toLowerCase().includes(q)
  })
  const groups = groupPermissions(filtered)

  return (
    <section className="page">
      <h1 className="page-title">权限清单</h1>
      <p className="hint">
        权限码由后端 <code>config/permissions.php</code> 统一声明并通过 <code>perm:sync</code> 同步，本页只读。
      </p>

      <div className="toolbar">
        <input placeholder="搜索 code / 名称" value={keyword} onChange={(e) => setKeyword(e.target.value)} />
        <label className="inline-check">
          <input
            type="checkbox"
            checked={showDeprecated}
            onChange={(e) => setShowDeprecated(e.target.checked)}
          />
          显示已废弃
        </label>
      </div>

      {error !== '' && <p className="form-error" role="alert">{error}</p>}
      {loading ? <Loading text="正在加载权限清单…" /> : null}
      {!loading && groups.length === 0 && error === '' ? <p className="empty-state">没有匹配的权限</p> : null}

      {groups.map((group) => (
        <fieldset key={group.module} className="perm-group">
          <legend>{group.module}（{group.items.length}）</legend>
          <ul className="perm-list">
            {group.items.map((item) => (
              <li key={item.code} className={item.is_deprecated ? 'deprecated' : undefined}>
                <code>{item.code}</code>
                <span>{item.name}</span>
                {item.is_deprecated && <em>已废弃</em>}
              </li>
            ))}
          </ul>
        </fieldset>
      ))}
    </section>
  )
}
