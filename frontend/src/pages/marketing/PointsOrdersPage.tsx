import { useState, type SyntheticEvent } from 'react'
import { ScanLine } from 'lucide-react'
import { NormalizedError } from '../../shared/api'
import { ordersApi, type Order } from '../../shared/api/pointsOrders'
import Can from '../../shared/auth/Can'
import { pushNotice } from '../../shared/errors/notifications'
import { usePagedQuery } from '../../shared/hooks/usePagedQuery'
import EmptyState from '../../shared/ui/EmptyState'
import Loading from '../../shared/ui/Loading'
import PageHeader from '../../shared/ui/PageHeader'
import StatusBadge from '../../shared/ui/StatusBadge'

function OrderDetails({ order }: { order: Order }) {
  const item = order.items[0]
  return <dl className="detail-list">
    <dt>订单号</dt><dd>{order.orderNo}</dd>
    <dt>会员</dt><dd>{order.nickname} {order.memberId && ' · ID ' + order.memberId} {order.mobile}</dd>
    <dt>商品</dt><dd>{item.goodsCover && <span className="product-image"><img src={item.goodsCover} alt="" referrerPolicy="no-referrer" /></span>} {item.goodsName}</dd>
    <dt>规格</dt><dd>{item.specification || '—'}</dd>
    <dt>兑换数量</dt><dd><strong>{item.quantity} 件</strong> × {item.unitPoints} 积分</dd>
    <dt>积分合计</dt><dd>{order.totalPoints.toLocaleString()}（流水 #{order.recordNo}）</dd>
    <dt>提货地点</dt><dd>{order.pickupLocation || '—'}</dd>
    <dt>兑换时间</dt><dd>{order.createTime}</dd>
    <dt>状态</dt><dd>{order.statusName}</dd>
    {order.verifiedAt && <><dt>核销人</dt><dd>{order.verifier}</dd><dt>核销时间</dt><dd>{order.verifiedAt}</dd></>}
    {order.cancelledAt && <><dt>取消时间</dt><dd>{order.cancelledAt}</dd></>}
  </dl>
}

function OrderDialog({ detail, close, refresh }: { detail: Order | null; close: () => void; refresh: () => void }) {
  const [code, setCode] = useState('')
  const [preview, setPreview] = useState<Order | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  async function submit(e: SyntheticEvent) {
    e.preventDefault()
    if (busy || detail || (preview && e.type === 'submit')) return
    setBusy(true)
    setError('')
    try {
      if (!preview) {
        setPreview(await ordersApi.preview(code))
      } else {
        await ordersApi.verify(code, preview.orderNo)
        pushNotice({ message: '订单 ' + preview.orderNo + ' 已核销' })
        close()
        refresh()
      }
    } catch (err) {
      setError(err instanceof NormalizedError ? err.message : '操作失败，请刷新核对订单状态')
      if (preview) {
        setPreview(null)
        refresh()
      }
    } finally {
      setBusy(false)
    }
  }
  return <div className="dialog-mask">
    <div className="dialog member-dialog" role="dialog" aria-modal="true" aria-labelledby="order-title">
      <h2 id="order-title">{detail ? '兑换详情' : '核销兑换订单'}</h2>
      {detail ? <><OrderDetails order={detail} /><div className="row-actions"><button onClick={close}>关闭</button></div></>
        : <form onSubmit={submit}>
          {preview ? <><OrderDetails order={preview} /><p>请核对会员、商品和数量，确认交付后核销。核销后无法取消。</p></> :
            <label className="form-field"><span>会员核销码</span>
              <input autoFocus autoComplete="off" placeholder="使用扫码枪或输入 16 位核销码" required maxLength={24}
                disabled={busy} value={code} onChange={e => setCode(e.target.value.toUpperCase())} /></label>}
          {error && <p role="alert" className="form-error">{error}</p>}
          <div className="row-actions">
            <button type="button" onClick={close} disabled={busy}>关闭</button>
            {preview && <button type="button" disabled={busy} onClick={() => { setPreview(null); setCode('') }}>重新扫码</button>}
            {preview ? <button type="button" className="btn-primary" disabled={busy} onClick={submit}>确认核销</button>
              : <button type="submit" className="btn-primary" disabled={busy || !code.trim()}>查询订单</button>}
          </div>
        </form>}
    </div>
  </div>
}

export default function PointsOrdersPage() {
  const [keyword, setKeyword] = useState('')
  const [dialog, setDialog] = useState<Order | 'scan' | null>(null)
  const data = usePagedQuery({ keyword: '', status: '' }, ordersApi.list)
  const { status } = data.filters
  return <section className="page">
    <PageHeader title="兑换订单" description="查询兑换记录与到店提货状态" actions={
      <Can permission="marketing.exchange.verify"><button className="btn-primary" onClick={() => setDialog('scan')}><ScanLine size={16} />核销订单</button></Can>
    } />
    <form className="toolbar" onSubmit={e => { e.preventDefault(); void data.search({ keyword: keyword.trim(), status }) }}>
      <label className="filter-field filter-field--grow"><span>关键词</span>
        <input type="search" value={keyword} maxLength={100} onChange={e => setKeyword(e.target.value)} placeholder="订单号 / 商品 / 会员昵称 / 手机号" /></label>
      <label className="filter-field"><span>订单状态</span>
        <select value={status} onChange={e => void data.search({ keyword: keyword.trim(), status: e.target.value })}>
          <option value="">全部状态</option><option value="2">待核销</option><option value="3">已核销</option><option value="4">已取消</option>
        </select></label>
      <button className="btn btn-secondary" disabled={data.loading}>查询</button>
    </form>
    {data.error ? <p role="alert" className="form-error">{data.error}</p> : !data.loading && !data.result?.total ?
      <EmptyState title="暂无兑换订单" description="可尝试更换关键词或订单状态。" /> :
      <div className="table-card" aria-busy={data.loading}>
        {data.loading && <Loading />}
        <div className="table-scroll"><table className="data-table table-sticky">
          <thead><tr><th>订单号</th><th>会员</th><th>商品</th><th>数量</th><th>积分</th><th>状态</th><th>兑换时间</th><th>操作</th></tr></thead>
          <tbody>{data.result?.list.map(order => <tr key={order.orderNo}>
            <td data-label="订单号">{order.orderNo}</td>
            <td data-label="会员">{order.nickname}<br />{order.mobile}</td>
            <td data-label="商品"><strong>{order.items[0].goodsName}</strong><br />{order.items[0].specification}</td>
            <td data-label="数量">{order.items[0].quantity}</td>
            <td data-label="积分">{order.totalPoints.toLocaleString()}</td>
            <td data-label="状态"><StatusBadge tone={order.status === 2 ? 'warning' : order.status === 3 ? 'success' : 'neutral'}>{order.statusName}</StatusBadge></td>
            <td data-label="兑换时间">{order.createTime.slice(0, 16)}</td>
            <td className="row-actions"><button onClick={() => setDialog(order)}>详情</button></td>
          </tr>)}</tbody>
        </table></div>
      </div>}
    <div className="pager">
      <button disabled={data.loading || data.page <= 1} onClick={() => void data.goTo(data.page - 1)}>上一页</button>
      <span>第 {data.page} / {data.totalPages} 页，共 {data.result?.total ?? 0} 条</span>
      <button disabled={data.loading || data.page >= data.totalPages} onClick={() => void data.goTo(data.page + 1)}>下一页</button>
    </div>
    {dialog && <OrderDialog detail={dialog === 'scan' ? null : dialog} close={() => setDialog(null)} refresh={() => void data.refresh()} />}
  </section>
}
