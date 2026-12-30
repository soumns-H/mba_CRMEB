import { useState, type FormEvent, type ReactNode } from 'react'
import { Plus, ScanLine, Ticket as TicketIcon } from 'lucide-react'
import { couponsApi, type Coupon, type Ticket } from '../../shared/api/coupons'
import Can from '../../shared/auth/Can'
import { pushNotice } from '../../shared/errors/notifications'
import { usePagedQuery } from '../../shared/hooks/usePagedQuery'
import { useRequest } from '../../shared/hooks/useRequest'
import DeleteDialog from '../../shared/ui/DeleteDialog'
import EmptyState from '../../shared/ui/EmptyState'
import Loading from '../../shared/ui/Loading'
import PageHeader from '../../shared/ui/PageHeader'
import StatusBadge from '../../shared/ui/StatusBadge'
import { useStatusList } from '../system/useStatusList'
import '../../styles/coupons.css'

const money = (fen: number) => (fen / 100).toFixed(2).replace(/\.00$/, '')
const offer = (item: Coupon | Ticket) => item.min_spend
  ? '满 ' + money(item.min_spend) + ' 减 ' + money(item.amount)
  : '无门槛减 ' + money(item.amount) + ' 元'
const today = () => new Date(Date.now() + 8 * 3600000).toISOString().slice(0, 10)
const message = (error: unknown) => error instanceof Error ? error.message : '操作失败，请稍后重试'

function cents(value: string) {
  if (!/^\d{1,7}(\.\d{1,2})?$/.test(value)) throw new Error('金额最多保留两位小数')
  const [whole, fraction = ''] = value.split('.')
  return Number(whole) * 100 + Number(fraction.padEnd(2, '0'))
}

interface Actions { close: () => void; done: (notice: string) => void }
type Panel = { mode: 'create' | 'redeem' } | { mode: 'edit' | 'detail' | 'issue' | 'delete'; item: Coupon }

function Dialog({ title, children }: { title: string; children: ReactNode }) {
  return <div className="dialog-mask">
    <section className="dialog coupon-dialog" role="dialog" aria-modal="true" aria-label={title}>
      <h2>{title}</h2>{children}
    </section>
  </div>
}

function Pager({ data }: { data: {
  page: number; totalPages: number; loading: boolean; goTo: (page: number) => unknown
} }) {
  return <div className="pager">
    <button disabled={data.loading || data.page <= 1} onClick={() => data.goTo(data.page - 1)}>上一页</button>
    <span>第 {data.page} / {data.totalPages} 页</span>
    <button disabled={data.loading || data.page >= data.totalPages} onClick={() => data.goTo(data.page + 1)}>下一页</button>
  </div>
}

function CouponForm({ item, close, done }: Actions & { item?: Coupon }) {
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (busy) return
    const data = new FormData(event.currentTarget)
    const text = (field: string) => String(data.get(field) ?? '').trim()
    setBusy(true)
    setError('')
    try {
      const fields = {
        name: text('name'), amount: cents(text('amount')), min_spend: cents(text('min_spend') || '0'),
        starts_on: text('starts_on'), ends_on: text('ends_on'), stock: Number(text('stock')),
        public_claim: Number(text('public_claim')), status: Number(text('status')), description: text('description'),
      }
      if (fields.ends_on < fields.starts_on) throw new Error('截止日期不能早于开始日期')
      if (item) await couponsApi.update(item.id, fields)
      else await couponsApi.create(fields)
      done(item ? '优惠券已更新' : '优惠券已创建')
    } catch (cause) { setError(message(cause)) } finally { setBusy(false) }
  }

  return <Dialog title={item ? '编辑优惠券' : '新增优惠券'}>
    <form onSubmit={save}>
      <div className="coupon-fields">
        <label className="form-field"><span>优惠券名称</span>
          <input required name="name" maxLength={64} placeholder="例如 周末餐饮券" defaultValue={item?.name} /></label>
        <label className="form-field"><span>发行总量（张）</span>
          <input required name="stock" type="number" min={Math.max(1, item?.issued ?? 0)} max={10000000} defaultValue={item?.stock ?? 100} /></label>
        <label className="form-field"><span>优惠金额（元）</span>
          <input required name="amount" type="number" min="0.01" max="999999.99" step="0.01" placeholder="例如 20" defaultValue={item && money(item.amount)} /></label>
        <label className="form-field"><span>最低消费（元）</span>
          <input name="min_spend" type="number" min="0" step="0.01" max="999999.99" placeholder="不填或填 0 为无门槛"
            defaultValue={item && money(item.min_spend)} /></label>
        <label className="form-field"><span>开始日期</span>
          <input required type="date" name="starts_on" defaultValue={item?.starts_on ?? today()} /></label>
        <label className="form-field"><span>截止日期（含当天）</span>
          <input required type="date" name="ends_on" defaultValue={item?.ends_on} /></label>
        <label className="form-field"><span>发放方式</span>
          <select name="public_claim" defaultValue={item?.public_claim ?? 1}>
            <option value="1">公开领取及定向发放</option><option value="0">仅定向发放</option>
          </select></label>
        <label className="form-field"><span>状态</span>
          <select name="status" defaultValue={item?.status ?? 1}><option value="1">启用</option><option value="0">停发</option></select></label>
      </div>
      <label className="form-field"><span>使用说明</span>
        <textarea name="description" maxLength={255} placeholder="可填写适用门店、使用限制等" defaultValue={item?.description} /></label>
      <p className="hint">每位会员限领一张，领取与使用共用有效期。{item && '修改仅影响后续发放的券。'}</p>
      {error && <p role="alert" className="form-error">{error}</p>}
      <div className="row-actions"><button type="button" disabled={busy} onClick={close}>取消</button>
        <button type="submit" className="btn-primary" disabled={busy}>{busy ? '保存中…' : '保存'}</button></div>
    </form>
  </Dialog>
}

function IssuePanel({ item, close, done }: Actions & { item: Coupon }) {
  const data = useStatusList(couponsApi.recipients)
  const [selected, setSelected] = useState<string[]>([])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  async function issue() {
    if (busy || !selected.length) return
    setBusy(true)
    setError('')
    try {
      const result = await couponsApi.issue(item.id, selected)
      done('已发放 ' + result.issued + ' 张' + (result.skipped ? '，跳过已领取的 ' + result.skipped + ' 位会员' : ''))
    } catch (cause) { setError(message(cause)) } finally { setBusy(false) }
  }

  return <Dialog title="发放优惠券">
    <div className="coupon-summary"><strong>{item.name} · {offer(item)}</strong>
      剩余 {item.stock - item.issued} 张，已领取的会员将自动跳过</div>
    <label className="form-field"><span>选择会员（最多 100 位）</span>
      <input type="search" value={data.keyword} maxLength={64} placeholder="搜索昵称、会员 ID 或完整手机号"
        onChange={event => data.setKeyword(event.target.value)} /></label>
    <div className="coupon-recipients">
      {data.loading ? <Loading /> : data.error ? <p role="alert">{data.error}</p> : !data.list.length ? <p>暂无匹配的会员</p> :
        data.list.map(member => <label key={member.id}>
          <input type="checkbox" checked={selected.includes(member.id)}
            disabled={busy || (!selected.includes(member.id) && selected.length >= 100)}
            onChange={event => setSelected(event.target.checked ? [...selected, member.id] : selected.filter(id => id !== member.id))} />
          <span>{member.nickname}</span><small>ID {member.id}　{member.mobile}</small>
        </label>)}
    </div>
    {data.totalPages > 1 && <Pager data={data} />}
    {error && <p className="form-error" role="alert">{error}</p>}
    <div className="row-actions"><button disabled={busy} onClick={close}>取消</button>
      <button className="btn-primary" disabled={busy || !selected.length} onClick={() => void issue()}>
        {busy ? '发放中…' : '确认发放（' + selected.length + '）'}
      </button></div>
  </Dialog>
}

function DetailPanel({ id, close }: { id: string; close: () => void }) {
  const detail = useRequest(signal => couponsApi.detail(id, signal))
  const records = usePagedQuery({}, (_, page, size, signal) => couponsApi.records(id, page, size, signal))
  const item = detail.data
  return <Dialog title="优惠券详情">
    {detail.error && <p role="alert">{detail.error.message}</p>}
    {item && <div className="coupon-summary">
      <strong>{item.name} · {offer(item)}</strong>
      <span>{item.starts_on} 至 {item.ends_on}　已发 {item.issued} / {item.stock} 张　已核销 {item.redeemed} 张</span>
      {item.description && <span>{item.description}</span>}
    </div>}
    <h3>发放与核销记录</h3>
    {records.loading ? <Loading /> : records.error ? <p role="alert">{records.error}</p> :
      !records.result?.list.length ? <p className="hint">暂无发放记录</p> :
        <div className="coupon-records">{records.result.list.map(row => (
          <div key={row.id}>
            <strong>{row.member_id ? '会员 ' + row.member_id : '会员已删除'} · {offer(row)}</strong>
            <StatusBadge tone={row.state === 'used' ? 'success' : 'neutral'}>
              {row.state === 'used' ? '已核销' : row.state === 'available' ? '待使用' : '已过期'}
            </StatusBadge>
            <small>{row.issued_by ? '管理员 ' + row.issued_by + ' 发放' : '会员自领'}　{row.issued_at}</small>
            {row.redeemed_at && <small>管理员 {row.redeemed_by} 核销　{row.redeemed_at}　消费 ¥{money(row.spend ?? 0)}</small>}
          </div>
        ))}</div>}
    {records.totalPages > 1 && <Pager data={records} />}
    <div className="row-actions"><button onClick={close}>关闭</button></div>
  </Dialog>
}

function RedeemPanel({ close, done }: Actions) {
  const [ticket, setTicket] = useState<Ticket | null>(null)
  const [code, setCode] = useState('')
  const [spend, setSpend] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const amount = /^\d{1,7}(\.\d{1,2})?$/.test(spend) ? cents(spend) : 0
  async function submit(event: FormEvent) {
    event.preventDefault()
    if (busy) return
    setBusy(true)
    setError('')
    try {
      if (!ticket) {
        setTicket(await couponsApi.preview(code))
      } else {
        if (!amount || amount < ticket.min_spend) throw new Error('请检查消费金额和用券门槛')
        const result = await couponsApi.redeem(code, amount)
        done('核销成功，应收 ¥' + money(Math.max(0, amount - result.amount)))
      }
    } catch (cause) { setError(message(cause)) } finally { setBusy(false) }
  }

  return <Dialog title="优惠券核销">
    <form onSubmit={submit}>
      <label className="form-field"><span>核销码</span>
        <input required autoFocus maxLength={24} placeholder="使用扫码枪或输入会员出示的 16 位核销码" value={code}
          disabled={busy} autoComplete="off" onChange={event => { setCode(event.target.value); setTicket(null); setSpend(''); setError('') }} /></label>
      {ticket && <>
        <div className="coupon-summary"><strong>{ticket.name} · {offer(ticket)}</strong>
          <span>会员 ID {ticket.member_id}　有效期至 {ticket.ends_on}</span>{ticket.description}</div>
        <label className="form-field"><span>优惠前消费金额（元）</span>
          <input required type="number" min="0.01" step="0.01" max="9999999.99" value={spend} disabled={busy}
            onChange={event => setSpend(event.target.value)} /></label>
        {amount > 0 && <p className="coupon-pay">{amount < ticket.min_spend ? '未达到用券门槛'
          : '抵扣 ¥' + money(Math.min(amount, ticket.amount)) + '　应收 ¥' + money(Math.max(0, amount - ticket.amount))}</p>}
        <p className="hint">请核对实际交易。确认后此券将立即失效，系统不代收款。</p>
      </>}
      {error && <p className="form-error" role="alert">{error}</p>}
      <div className="row-actions"><button type="button" disabled={busy} onClick={close}>取消</button>
        <button type="submit" className="btn-primary" disabled={busy || (ticket !== null && (!amount || amount < ticket.min_spend))}>
          {busy ? '处理中…' : ticket ? '确认核销' : '查询优惠券'}
        </button></div>
    </form>
  </Dialog>
}

export default function CouponsPage() {
  const data = useStatusList(couponsApi.list)
  const [panel, setPanel] = useState<Panel | null>(null)
  const close = () => setPanel(null)
  function done(notice: string) {
    close()
    pushNotice({ message: notice })
    void data.refresh()
  }
  const date = today()
  return <section className="page">
    <PageHeader title="优惠券" description="管理领券活动、定向发放与到店核销" actions={<>
      <Can permission="marketing.coupon.redeem"><button className="btn" onClick={() => setPanel({ mode: 'redeem' })}><ScanLine size={16} />核销优惠券</button></Can>
      <Can permission="marketing.coupon.create"><button className="btn-primary" onClick={() => setPanel({ mode: 'create' })}><Plus size={16} />新增优惠券</button></Can>
    </>} />
    <form className="toolbar" onSubmit={event => { event.preventDefault(); void data.applySearch() }}>
      <label className="filter-field filter-field--grow"><span>优惠券名称</span>
        <input type="search" placeholder="搜索优惠券名称" maxLength={64} value={data.keyword} onChange={event => data.setKeyword(event.target.value)} /></label>
      <label className="filter-field"><span>发放状态</span><select value={data.statusFilter} onChange={event => void data.setStatusFilter(event.target.value)}>
        <option value="">全部状态</option><option value="1">启用</option><option value="0">停发</option>
      </select></label>
      <button type="submit" className="btn btn-secondary" disabled={data.loading}>刷新</button>
    </form>
    {data.error ? <p className="form-error" role="alert">{data.error}</p> : !data.loading && !data.list.length ?
      <EmptyState title={data.keyword || data.statusFilter !== '' ? '暂无匹配的优惠券' : '暂无优惠券'} description="创建优惠券后，可在小程序公开领取或直接发给指定会员。" /> :
      <div className="table-card" aria-busy={data.loading}>
        {data.loading && <Loading />}
        <div className="table-scroll"><table className="data-table table-sticky coupon-table">
          <thead><tr><th>优惠券</th><th>适用日期</th><th>发放方式</th><th>已发 / 总量</th><th>已核销</th><th>状态</th><th>操作</th></tr></thead>
          <tbody>{data.list.map(item => {
            const state = !item.status ? '停发' : date > item.ends_on ? '已过期' : date < item.starts_on ? '未开始'
              : item.issued >= item.stock ? '已发完' : '发放中'
            return <tr key={item.id}>
              <td><div className="coupon-title"><TicketIcon size={20} /><div><strong>{item.name}</strong><small>{offer(item)}</small></div></div></td>
              <td data-label="适用日期">{item.starts_on}<small>至 {item.ends_on}</small></td>
              <td data-label="发放方式">{item.public_claim ? '公开领取' : '定向发放'}</td>
              <td data-label="已发 / 总量">{item.issued} / {item.stock}</td>
              <td data-label="已核销">{item.redeemed}</td>
              <td data-label="状态"><StatusBadge tone={state === '发放中' ? 'success' : 'neutral'}>{state}</StatusBadge></td>
              <td className="row-actions">
                <button onClick={() => setPanel({ mode: 'detail', item })}>详情</button>
                <Can permission="marketing.coupon.issue"><button disabled={state !== '发放中'} onClick={() => setPanel({ mode: 'issue', item })}>发放</button></Can>
                <Can permission="marketing.coupon.update"><button onClick={() => setPanel({ mode: 'edit', item })}>编辑</button></Can>
                <Can permission="marketing.coupon.delete"><button className="text-danger" onClick={() => setPanel({ mode: 'delete', item })}>删除</button></Can>
              </td>
            </tr>
          })}</tbody>
        </table></div>
      </div>}
    <Pager data={data} />
    {panel?.mode === 'create' && <CouponForm close={close} done={done} />}
    {panel?.mode === 'edit' && <CouponForm item={panel.item} close={close} done={done} />}
    {panel?.mode === 'detail' && <DetailPanel id={panel.item.id} close={close} />}
    {panel?.mode === 'issue' && <IssuePanel item={panel.item} close={close} done={done} />}
    {panel?.mode === 'redeem' && <RedeemPanel close={close} done={done} />}
    {panel?.mode === 'delete' && <DeleteDialog subject={'优惠券「' + panel.item.name + '」'} warning="删除后停止发放，会员已获得的优惠券仍可在原有效期内使用。"
      onClose={close} onDelete={async () => { await couponsApi.remove(panel.item.id); done('优惠券已删除') }} />}
  </section>
}
