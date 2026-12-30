import { useState, type FormEvent, type ReactNode } from 'react'
import { Coins, Ticket as TicketIcon } from 'lucide-react'
import { assetsApi, type MemberTicket, type PointEntry } from '../../shared/api/memberAssets'
import { couponsApi, type Coupon } from '../../shared/api/coupons'
import type { MemberRow } from '../../shared/api/members'
import Can from '../../shared/auth/Can'
import { usePagedQuery } from '../../shared/hooks/usePagedQuery'
import Loading from '../../shared/ui/Loading'
import '../../styles/memberAssets.css'

type Tab = 'points' | 'tickets'
type Action = { type: 'adjust'; key: string } | { type: 'reverse'; row: PointEntry }
  | { type: 'undo'; ticket: MemberTicket } | { type: 'issue'; offer: Coupon }
type Open = (action: Action) => void
type Paging = { loading: boolean; error: string; page: number; totalPages: number; goTo(page: number): unknown }
const money = (amount: number) => (amount / 100).toFixed(2).replace(/\.00$/, '')
const label = (row: Coupon | MemberTicket) => row.min_spend
  ? '满 ' + money(row.min_spend) + ' 减 ' + money(row.amount) : '无门槛减 ' + money(row.amount) + ' 元'
const signed = (value: number) => (value > 0 ? '+' : '') + value.toLocaleString()
const titles = { adjust: '调整积分', reverse: '回退积分', issue: '确认发放', undo: '撤销核销' }

function Results({ page, empty, children }: { page: Paging; empty: string; children: ReactNode }) {
  return <>
    <div className="asset-list" aria-busy={page.loading}>
      {page.loading ? <Loading /> : page.error ? <p className="form-error" role="alert">{page.error}</p>
        : empty ? <p className="asset-empty">{empty}</p> : children}
    </div>
    {page.totalPages > 1 && <div className="pager">
      <button disabled={page.page <= 1} onClick={() => page.goTo(page.page - 1)}>上一页</button>
      <span>{page.page} / {page.totalPages}</span>
      <button disabled={page.page >= page.totalPages} onClick={() => page.goTo(page.page + 1)}>下一页</button>
    </div>}
  </>
}

function Ledger({ member, open }: { member: MemberRow; open: Open }) {
  const page = usePagedQuery(member.id, assetsApi.points)
  const records = page.result?.list
  return <>
    <div className="asset-bar">
      <span>可用积分 <strong>{(page.result?.balance ?? member.points).toLocaleString()}</strong></span>
      <Can permission="sys.member.points_adjust">
        <button className="btn-primary" disabled={!member.status || !records}
          onClick={() => open({ type: 'adjust', key: Array.from(crypto.getRandomValues(new Uint32Array(4)), n => n.toString(16).padStart(8, '0')).join('') })}>调整积分</button>
      </Can>
    </div>
    <Results page={page} empty={records?.length ? '' : '暂无积分流水'}>
      {records?.map(row => <article key={row.recordNo}>
        <div>
          <strong>{row.changeTypeName} <span className={row.changeAmount > 0 ? 'credit' : 'debit'}>{signed(row.changeAmount)}</span></strong>
          <small>流水 #{row.recordNo}　{row.createTime}　余额 {row.balanceAfter}{row.actorId && '　操作人 ID ' + row.actorId}</small>
          {row.bizNo && <small>原流水 #{row.bizNo}</small>}
          {row.remark !== row.changeTypeName && <p>{row.remark}</p>}
        </div>
        {row.reversed ? <small>已回退</small> : row.reversible !== false && !row.bizNo && <Can permission="sys.member.points_reverse">
          <button className="btn" disabled={!member.status} onClick={() => open({ type: 'reverse', row })}>回退</button>
        </Can>}
      </article>)}
    </Results>
  </>
}

function Tickets({ member, open, choose }: { member: MemberRow; open: Open; choose: () => void }) {
  const page = usePagedQuery(member.id, assetsApi.tickets)
  const tickets = page.result?.list
  return <>
    <div className="asset-bar">
      <span>持券记录 <strong>{page.result?.total ?? '—'}</strong></span>
      <Can permission="marketing.coupon.issue"><button className="btn-primary" disabled={!member.status} onClick={choose}>发放优惠券</button></Can>
    </div>
    <Results page={page} empty={tickets?.length ? '' : '该会员暂未获得优惠券'}>
      {tickets?.map(ticket => <article key={ticket.id}>
        <div>
          <strong>{ticket.name} · {label(ticket)}</strong>
          <small>券 #{ticket.id}　{ticket.issued_by ? '管理员 ' + ticket.issued_by + ' 发放' : '会员自领'}　{ticket.issued_at}</small>
          <small>有效期 {ticket.starts_on} 至 {ticket.ends_on}</small>
          {ticket.redeemed_at && <p>核销于 {ticket.redeemed_at}　消费 ¥{money(ticket.spend ?? 0)}　操作人 ID {ticket.redeemed_by}</p>}
          {!!ticket.reversals.length && <details>
            <summary>查看撤销记录（{ticket.reversals.length}）</summary>
            {ticket.reversals.map(item => <p key={item.id}>
              {item.redeemed_at} 由管理员 {item.redeemed_by} 核销，消费 ¥{money(item.spend)}<br />
              {item.reversed_at} 由管理员 {item.reversed_by} 撤销 · {item.reason}
            </p>)}
          </details>}
        </div>
        <div className="asset-state">
          <span>{{ available: '待使用', used: '已核销', expired: '已过期' }[ticket.state]}</span>
          {ticket.state === 'used' && <Can permission="marketing.coupon.undo_redeem">
            <button className="btn" onClick={() => open({ type: 'undo', ticket })}>撤销核销</button>
          </Can>}
        </div>
      </article>)}
    </Results>
  </>
}

function ChooseOffer({ member, open, back }: { member: MemberRow; open: Open; back: () => void }) {
  const [keyword, setKeyword] = useState('')
  const page = usePagedQuery('', (term, current, size, signal) => assetsApi.options(member.id, term, current, size, signal))
  const offers = page.result?.list
  return <>
    <form className="asset-bar" onSubmit={event => { event.preventDefault(); void page.search(keyword.trim()) }}>
      <button type="button" className="btn" onClick={back}>返回券包</button>
      <input aria-label="优惠券名称" placeholder="搜索可发放的券" value={keyword} maxLength={64} onChange={e => setKeyword(e.target.value)} />
      <button className="btn-primary">搜索</button>
    </form>
    <Results page={page} empty={offers?.length ? '' : '暂无可发放的券，已过滤已领、停发、无库存和非有效期的券'}>
      {offers?.map(offer => <article key={offer.id}>
        <div><strong>{offer.name} · {label(offer)}</strong>
          <small>{offer.starts_on} 至 {offer.ends_on}　剩余 {offer.stock - offer.issued} 张</small>
          <p>{offer.description}</p>
        </div>
        <button className="btn" onClick={() => open({ type: 'issue', offer })}>发放此券</button>
      </article>)}
    </Results>
  </>
}

export default function MemberAssetsDialog({ member, tab, close, refresh }: {
  member: MemberRow; tab: Tab; close: () => void; refresh: () => void
}) {
  const [view, setView] = useState<Tab | 'choose'>(tab)
  const [action, setAction] = useState<Action | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  function navigate(next: typeof view) {
    setNotice('')
    setView(next)
  }
  function open(next: Action | null) {
    setNotice('')
    setError('')
    setAction(next)
  }
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!action || busy) return
    const form = new FormData(event.currentTarget)
    const reason = String(form.get('reason') ?? '').trim()
    if (action.type !== 'issue' && !reason) return setError('请填写操作原因')
    setBusy(true)
    setError('')
    try {
      if (action.type === 'issue') {
        const result = await couponsApi.issue(action.offer.id, [member.id])
        setNotice(result.issued ? '已发放「' + action.offer.name + '」' : '会员已领取该券，未重复发放')
        setView('tickets')
      } else if (action.type === 'undo') {
        const result = await assetsApi.undo(member.id, action.ticket, reason)
        setNotice(result.state === 'expired' ? '已撤销核销，该券已过期' : '已撤销核销，会员可重新出示新券码')
      } else {
        const result = action.type === 'reverse'
          ? await assetsApi.reverse(member.id, action.row.recordNo, reason)
          : await assetsApi.adjust(member.id, Number(form.get('amount')) * Number(form.get('direction')), reason, action.key)
        setNotice('操作成功，当前可用积分 ' + result.balance.toLocaleString())
        refresh()
      }
      setAction(null)
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : '操作失败，请重试')
    } finally { setBusy(false) }
  }
  return <div className="dialog-mask">
    <section className="dialog member-assets" role="dialog" aria-modal="true" aria-label="会员积分与优惠券">
      <header><div><h2>{member.nickname}</h2><small>会员 ID {member.id}　{member.mobile || '未绑定手机'}{!member.status && ' · 已停用'}</small></div>
        <button className="btn" disabled={busy} onClick={close}>关闭</button></header>
      {action ? <form className="asset-action" onSubmit={submit}>
        <h3>{titles[action.type]}</h3>
        {action.type === 'adjust' && <div className="member-fields">
          <label className="form-field"><span>调整方向</span><select name="direction"><option value="1">增加积分</option><option value="-1">扣减积分</option></select></label>
          <label className="form-field"><span>积分数量</span><input autoFocus type="number" name="amount" min="1" max="1000000" step="1" required /></label>
        </div>}
        {action.type === 'reverse' && <p>将整笔回退流水 #{action.row.recordNo}（{action.row.changeTypeName}），本次变动 <strong>{signed(-action.row.changeAmount)}</strong> 积分。原流水继续保留。</p>}
        {action.type === 'issue' && <p>向 {member.nickname} 发放一张「{action.offer.name}」，{label(action.offer)}，有效期至 {action.offer.ends_on}。</p>}
        {action.type === 'undo' && <p>撤销「{action.ticket.name}」于 {action.ticket.redeemed_at} 的核销，原消费 ¥{money(action.ticket.spend ?? 0)}。旧券码将失效，原有效期不变。此操作不办理退款。</p>}
        {action.type !== 'issue' && <label className="form-field"><span>操作原因{action.type !== 'undo' && '（会员可见）'}</span>
          <textarea name="reason" required maxLength={160} rows={3} /></label>}
        {error && <p role="alert" className="form-error">{error}</p>}
        <div className="row-actions">
          <button type="button" className="btn" disabled={busy} onClick={() => open(null)}>取消</button>
          <button className="btn-primary" disabled={busy}>{busy ? '提交中…' : action.type === 'issue' ? '确认发放' : '确认' + titles[action.type]}</button>
        </div>
      </form> : <>
        <nav>
          <button aria-pressed={view === 'points'} onClick={() => navigate('points')}><Coins size={16} />积分明细</button>
          <Can permission="marketing.coupon.read"><button aria-pressed={view !== 'points'} onClick={() => navigate('tickets')}><TicketIcon size={16} />会员优惠券</button></Can>
        </nav>
        {notice && <p className="asset-notice" role="status">{notice}</p>}
        {view === 'points' ? <Ledger member={member} open={open} /> : view === 'choose'
          ? <ChooseOffer member={member} open={open} back={() => navigate('tickets')} />
          : <Tickets member={member} open={open} choose={() => navigate('choose')} />}
      </>}
    </section>
  </div>
}
