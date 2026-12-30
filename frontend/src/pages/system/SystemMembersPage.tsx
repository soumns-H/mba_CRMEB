import { useState, type FormEvent } from 'react'
import { Crown, Plus } from 'lucide-react'
import { NormalizedError } from '../../shared/api'
import { membersApi, type Member, type MemberFields, type MemberRow } from '../../shared/api/members'
import Can from '../../shared/auth/Can'
import { pushNotice } from '../../shared/errors/notifications'
import { useRequest } from '../../shared/hooks/useRequest'
import DeleteDialog from '../../shared/ui/DeleteDialog'
import EmptyState from '../../shared/ui/EmptyState'
import Loading from '../../shared/ui/Loading'
import PageHeader from '../../shared/ui/PageHeader'
import StatusBadge from '../../shared/ui/StatusBadge'
import MemberLevelsDialog from './MemberLevelsDialog'
import MemberAssetsDialog from './MemberAssetsDialog'
import { useStatusList } from './useStatusList'

type Panel = { mode: 'create' } | { mode: 'edit' | 'detail'; id: string }

function MemberStatus({ status }: Pick<Member, 'status'>) {
  return <StatusBadge tone={status ? 'success' : 'neutral'}>{status ? '启用' : '停用'}</StatusBadge>
}

function MemberDialog({ panel, close, saved }: {
  panel: Panel
  close: () => void
  saved: () => void
}) {
  const [editing, setEditing] = useState(panel.mode !== 'detail')
  const [saving, setSaving] = useState(false)
  const [message, setMessage] = useState('')
  const id = panel.mode === 'create' ? '' : panel.id
  const { data, loading, error, run } = useRequest((signal) => membersApi.get(id, signal), { immediate: !!id })
  const title = !id ? '新增会员' : editing ? '编辑会员' : '会员详情'

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (saving || (id && !data)) return
    const form = new FormData(event.currentTarget)
    const text = (key: string) => String(form.get(key) ?? '').trim()
    const values: MemberFields = {
      nickname: text('nickname'), mobile: text('mobile'), openid: text('openid'),
      status: text('status') === '1' ? 1 : 0, remark: text('remark'),
    }
    if (!values.nickname) return setMessage('请填写会员昵称')
    if (!values.mobile && !values.openid) return setMessage('手机号和微信 OpenID 至少填写一项')
    if (values.mobile && !/^1[3-9][0-9]{9}$/.test(values.mobile)) return setMessage('请输入正确的 11 位手机号')
    setSaving(true)
    setMessage('')
    try {
      if (data) {
        const changes = Object.fromEntries(Object.entries(values).filter(([key, value]) => data[key as keyof MemberFields] !== value))
        if (!Object.keys(changes).length) return close()
        await membersApi.update(id, changes)
      } else {
        await membersApi.create(values)
      }
      pushNotice({ message: data ? '会员资料已保存' : '会员已新增' })
      saved()
    } catch (cause) {
      setMessage(cause instanceof NormalizedError ? cause.message : '保存失败，请稍后重试')
      setSaving(false)
    }
  }

  return (
    <div className="dialog-mask">
      <div className="dialog member-dialog" role="dialog" aria-modal="true" aria-labelledby="member-title">
        <h2 id="member-title">{title}</h2>
        {loading || error ? (
          <>
            {loading ? <Loading /> : <p role="alert" className="form-error">{error?.message}</p>}
            <div className="row-actions">
              <button type="button" onClick={close}>关闭</button>
              {error && <button type="button" className="btn-primary" onClick={() => void run()}>重试</button>}
            </div>
          </>
        ) : !editing && data ? (
          <>
            <dl className="detail-list">
              <dt>会员编号</dt><dd>{data.id}</dd>
              {data.avatar && <><dt>头像</dt><dd><img className="member-avatar" src={data.avatar} alt="会员头像" /></dd></>}
              <dt>昵称</dt><dd>{data.nickname}</dd>
              <dt>状态</dt><dd><MemberStatus status={data.status} /></dd>
              <dt>会员等级</dt><dd>{data.levelName ? data.levelCode + ' ' + data.levelName : '—'}</dd>
              <dt>累计有效积分</dt><dd>{data.totalEarned?.toLocaleString() ?? '—'}</dd>
              <dt>可用积分</dt><dd>{data.points.toLocaleString()}</dd>
              <dt>手机号</dt><dd>{data.mobile || '—'}</dd>
              <dt>微信 OpenID</dt><dd>{data.openid || '—'}</dd>
              <dt>创建时间</dt><dd>{data.created_at}</dd>
              <dt>更新时间</dt><dd>{data.updated_at}</dd>
              <dt>备注</dt><dd className="member-remark">{data.remark || '—'}</dd>
            </dl>
            <div className="row-actions">
              <button type="button" onClick={close}>关闭</button>
              <Can permission="sys.member.update">
                <button type="button" className="btn-primary" onClick={() => setEditing(true)}>编辑会员</button>
              </Can>
            </div>
          </>
        ) : (
          <form onSubmit={submit}>
            <div className="member-fields">
              <label className="form-field">
                <span>昵称</span>
                <input name="nickname" required maxLength={64} placeholder="请输入会员昵称" defaultValue={data?.nickname} />
              </label>
              <label className="form-field">
                <span>会员状态</span>
                <select name="status" defaultValue={data?.status ?? 1}>
                  <option value="1">启用</option><option value="0">停用</option>
                </select>
              </label>
            </div>
            <label className="form-field">
              <span>手机号</span>
              <input name="mobile" type="tel" inputMode="numeric" placeholder="11 位手机号" defaultValue={data?.mobile} />
            </label>
            <label className="form-field">
              <span>微信 OpenID</span>
              <input name="openid" maxLength={128} placeholder="请输入微信 OpenID" defaultValue={data?.openid} />
              <small>手机号和微信 OpenID 至少填写一项，每项只能关联一位会员。</small>
            </label>
            <label className="form-field">
              <span>备注</span>
              <textarea name="remark" maxLength={255} rows={3} placeholder="选填，最多 255 个字符" defaultValue={data?.remark} />
            </label>
            {message && <p className="form-error" role="alert">{message}</p>}
            <div className="row-actions">
              <button type="button" onClick={close} disabled={saving}>取消</button>
              <button className="btn-primary" disabled={saving} type="submit">{saving ? '保存中…' : '保存'}</button>
            </div>
          </form>
        )}
      </div>
    </div>
  )
}

export default function SystemMembersPage() {
  const { keyword, setKeyword, statusFilter, setStatusFilter, list, total, page, totalPages, goTo,
    error, loading, pending, applySearch, refresh } = useStatusList(membersApi.list)
  const [panel, setPanel] = useState<Panel | null>(null)
  const [levelsOpen, setLevelsOpen] = useState(false)
  const [assets, setAssets] = useState<{ member: MemberRow; tab: 'points' | 'tickets' } | null>(null)
  const [target, setTarget] = useState<MemberRow | null>(null)
  const filtered = !!keyword.trim() || statusFilter !== ''
  return (
    <section className="page">
      <PageHeader title="会员管理" description="管理微信会员资料、积分与优惠券" actions={
        <>
          <Can permission="sys.member.level_manage">
            <button type="button" className="btn" onClick={() => setLevelsOpen(true)}><Crown size={16} />会员等级管理</button>
          </Can>
          <Can permission="sys.member.create">
            <button type="button" className="btn-primary" onClick={() => setPanel({ mode: 'create' })}><Plus size={16} />新增会员</button>
          </Can>
        </>
      } />
      <form className="toolbar" onSubmit={(event) => { event.preventDefault(); void applySearch() }}>
        <label className="filter-field filter-field--grow">
          <span>关键词</span>
          <input type="search" placeholder="搜索昵称 / 手机号 / 微信 OpenID" maxLength={128}
            value={keyword} onChange={(e) => setKeyword(e.target.value)} />
        </label>
        <label className="filter-field">
          <span>会员状态</span>
          <select value={statusFilter} onChange={(e) => void setStatusFilter(e.target.value)}>
            <option value="">全部状态</option><option value="1">启用</option><option value="0">停用</option>
          </select>
        </label>
        <button type="submit" className="btn btn-secondary" disabled={loading}>刷新</button>
      </form>
      {error ? <p className="form-error" role="alert">{error}</p> : !loading && !list.length ? (
        <EmptyState title={filtered ? '没有符合条件的会员' : '暂无会员'}
          description={filtered ? '请调整关键词或会员状态。' : '微信端会员资料将在这里显示。'} />
      ) : (
        <div className="table-card" aria-busy={loading}>
          {loading && <Loading />}
          <div className="table-scroll">
            <table className="data-table table-sticky">
              <thead><tr>
                <th>ID</th><th>会员头像</th><th>会员昵称</th><th>微信 OpenID</th><th>手机号</th>
                <th>会员等级</th><th>可用积分</th><th>创建时间</th><th>操作</th>
              </tr></thead>
              <tbody>
                {list.map((member) => (
                  <tr key={member.id}>
                    <td data-label="ID">{member.id}</td>
                    <td data-label="会员头像">
                      <div className="member-name">
                        {member.avatar ? <img className="member-avatar" src={member.avatar} alt="会员头像" loading="lazy" />
                          : <span aria-hidden="true">{Array.from(member.nickname)[0] || '会'}</span>}
                      </div>
                    </td>
                    <td data-label="会员昵称"><strong className="member-nickname" title={member.nickname}>{member.nickname}</strong></td>
                    <td data-label="微信 OpenID">{member.openid || '—'}</td>
                    <td data-label="手机号">{member.mobile || '—'}</td>
                    <td data-label="会员等级">{member.levelName ? member.levelCode + ' ' + member.levelName : '—'}</td>
                    <td data-label="可用积分"><strong>{member.points.toLocaleString()}</strong></td>
                    <td data-label="创建时间">{member.created_at.slice(0, 16)}</td>
                    <td className="row-actions">
                      <button type="button" onClick={() => setPanel({ mode: 'detail', id: member.id })}>详情</button>
                      <button type="button" onClick={() => setAssets({ member, tab: 'points' })}>积分</button>
                      <Can permission="marketing.coupon.read">
                        <button type="button" onClick={() => setAssets({ member, tab: 'tickets' })}>优惠券</button>
                      </Can>
                      <Can permission="sys.member.update">
                        <button type="button" onClick={() => setPanel({ mode: 'edit', id: member.id })}>编辑</button>
                      </Can>
                      <Can permission="sys.member.delete">
                        <button type="button" className="action-delete" onClick={() => setTarget(member)}>删除</button>
                      </Can>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
      <div className="pager" aria-busy={loading}>
        <button type="button" disabled={loading || pending || page <= 1} onClick={() => void goTo(page - 1)}>上一页</button>
        <span>第 {page} / {totalPages} 页，共 {total} 条</span>
        <button type="button" disabled={loading || pending || page >= totalPages} onClick={() => void goTo(page + 1)}>下一页</button>
      </div>
      {levelsOpen && <MemberLevelsDialog close={() => setLevelsOpen(false)} saved={() => { setLevelsOpen(false); void refresh() }} />}
      {assets && <MemberAssetsDialog {...assets} close={() => setAssets(null)} refresh={() => void refresh()} />}
      {panel && <MemberDialog panel={panel} close={() => setPanel(null)} saved={() => { setPanel(null); void refresh() }} />}
      {target && <DeleteDialog subject={'会员「' + target.nickname + '」'} warning={'该会员（ID ' + target.id + '）的资料将永久删除，无法恢复。'}
        onClose={() => setTarget(null)} onDelete={async () => {
          await membersApi.remove(target.id)
          setTarget(null)
          pushNotice({ message: '会员已删除' })
          await refresh()
        }} />}
    </section>
  )
}
