import { useState, type FormEvent } from 'react'
import { Package, Plus } from 'lucide-react'
import { NormalizedError } from '../../shared/api'
import { productsApi, type Product } from '../../shared/api/pointsProducts'
import { productThumbnail } from './productThumbnail'
import Can from '../../shared/auth/Can'
import { pushNotice } from '../../shared/errors/notifications'
import DeleteDialog from '../../shared/ui/DeleteDialog'
import EmptyState from '../../shared/ui/EmptyState'
import Loading from '../../shared/ui/Loading'
import PageHeader from '../../shared/ui/PageHeader'
import StatusBadge from '../../shared/ui/StatusBadge'
import { useStatusList } from '../system/useStatusList'

type Panel = { mode: 'create'; item?: undefined } | { mode: 'edit' | 'detail' | 'delete'; item: Product }

function ProductImage({ item }: { item: Product }) {
  const [failed, setFailed] = useState(false)
  const src = item.thumbnail || item.image_url
  return <span className="product-image">{src && !failed
    ? <img loading="lazy" src={src} referrerPolicy="no-referrer" alt="" onError={() => setFailed(true)} />
    : <Package size={20} />}</span>
}

function ProductDialog({ panel, close, saved }: { panel: Panel; close: () => void; saved: () => void }) {
  const { item, mode } = panel
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [thumbnail, setThumbnail] = useState(item?.thumbnail ?? null)
  const [processing, setProcessing] = useState(false)
  async function choose(file: File) {
    setProcessing(true)
    setError('')
    try {
      setThumbnail(await productThumbnail(file))
    } catch (e) {
      setError(e instanceof Error && !(e instanceof DOMException) ? e.message : '无法读取图片，请重新选择')
    } finally {
      setProcessing(false)
    }
  }
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (saving || processing) return
    const form = new FormData(event.currentTarget)
    const fields = {
      name: String(form.get('name')).trim(), image_url: String(form.get('image_url')).trim(),
      thumbnail, subtitle: String(form.get('subtitle')).trim(),
      specification: String(form.get('specification')).trim(),
      pickup_location: String(form.get('pickup_location')).trim(),
      per_member_limit: Number(form.get('per_member_limit')),
      points: Number(form.get('points')), stock: Number(form.get('stock')),
      description: String(form.get('description')).trim(),
    }
    setSaving(true)
    setError('')
    try {
      if (item) await productsApi.update(item, fields)
      else await productsApi.create(fields)
      pushNotice({ message: item ? '商品已保存' : '商品已新增，可在列表中上架' })
      saved()
    } catch (e) {
      setError(e instanceof NormalizedError ? e.message : '保存失败，请稍后重试')
      setSaving(false)
    }
  }
  return <div className="dialog-mask">
    <div className="dialog member-dialog product-dialog" role="dialog" aria-modal="true" aria-labelledby="product-title">
      <h2 id="product-title">{mode === 'detail' ? '商品详情' : item ? '编辑积分商品' : '新增积分商品'}</h2>
      {mode === 'detail' ? <>
        <dl className="detail-list">
          <dt>商品</dt><dd><ProductImage item={item} /> {item.name}</dd>
          <dt>副标题</dt><dd>{item.subtitle || '—'}</dd>
          <dt>规格</dt><dd>{item.specification || '—'}</dd>
          <dt>提货地点</dt><dd>{item.pickup_location || '—'}</dd>
          <dt>每人限兑</dt><dd>{item.per_member_limit || '不限'}</dd>
          <dt>兑换积分</dt><dd>{item.points.toLocaleString()}</dd>
          <dt>库存</dt><dd>{item.stock.toLocaleString()}</dd>
          <dt>状态</dt><dd>{item.status ? '已上架' : '已下架'}</dd>
          <dt>商品说明</dt><dd className="member-remark">{item.description || '—'}</dd>
          <dt>创建时间</dt><dd>{item.created_at}</dd>
          <dt>修改时间</dt><dd>{item.updated_at}</dd>
        </dl>
        <div className="row-actions"><button onClick={close}>关闭</button></div>
      </> : <form onSubmit={submit}>
        <label className="form-field"><span>商品名称</span>
          <input name="name" maxLength={80} required defaultValue={item?.name} placeholder="请输入商品名称" /></label>
        <div className="member-fields">
          <label className="form-field"><span>兑换积分</span>
            <input type="number" name="points" required min={1} max={999999999} defaultValue={item?.points} /></label>
          <label className="form-field"><span>库存</span>
            <input type="number" name="stock" required min={item?.status ? 1 : 0} max={99999999} defaultValue={item?.stock} /></label>
        </div>
        <label className="form-field"><span>副标题</span>
          <input name="subtitle" maxLength={100} defaultValue={item?.subtitle} placeholder="选填，简述商品亮点" /></label>
        <div className="member-fields">
          <label className="form-field"><span>规格</span>
            <input name="specification" maxLength={80} defaultValue={item?.specification} placeholder="如 250 ml × 6 瓶" /></label>
          <label className="form-field"><span>每人累计限兑（0 为不限）</span>
            <input name="per_member_limit" type="number" min={0} max={99999} defaultValue={item?.per_member_limit ?? 0} /></label>
        </div>
        <label className="form-field"><span>提货地点</span>
          <input name="pickup_location" maxLength={160} defaultValue={item?.pickup_location} placeholder="如一楼服务台" /></label>
        <div className="product-name product-thumbnail">
          {thumbnail && <img width="96" height="72" src={thumbnail} alt="缩略图预览" />}
          <label className="form-field"><span>缩略图 · 5 MB 以内，自动居中裁剪为 4∶3</span>
            <input type="file" accept="image/png,image/jpeg,image/webp" disabled={processing || saving}
              onChange={e => { const file = e.target.files?.[0]; e.target.value = ''; if (file) void choose(file) }} /></label>
          {thumbnail && <button type="button" disabled={processing || saving} onClick={() => setThumbnail(null)}>移除</button>}
        </div>
        <label className="form-field"><span>详情大图（未上传缩略图时也用作封面）</span>
          <input name="image_url" type="url" pattern="https://.+" maxLength={1024} defaultValue={item?.image_url} placeholder="选填，输入 HTTPS 图片地址" /></label>
        <label className="form-field"><span>商品说明</span>
          <textarea rows={4} name="description" maxLength={1000} defaultValue={item?.description} placeholder="选填，填写商品规格或兑换须知" /></label>
        {error && <p role="alert" className="form-error">{error}</p>}
        <div className="row-actions">
          <button type="button" onClick={close} disabled={saving || processing}>取消</button>
          <button type="submit" className="btn-primary" disabled={saving || processing}>{saving ? '保存中…' : item ? '保存' : '保存为下架商品'}</button>
        </div>
      </form>}
    </div>
  </div>
}

export default function PointsProductsPage() {
  const data = useStatusList(productsApi.list)
  const [panel, setPanel] = useState<Panel | null>(null)
  const [busy, setBusy] = useState(false)
  function saved() {
    setPanel(null)
    void data.refresh()
  }
  async function toggle(item: Product) {
    setBusy(true)
    try {
      await productsApi.toggle(item)
      pushNotice({ message: item.status ? '商品已下架' : '商品已上架' })
    } catch (e) {
      pushNotice({ message: e instanceof NormalizedError ? e.message : '更新状态失败，请重试' })
    } finally {
      await data.refresh()
      setBusy(false)
    }
  }
  return <section className="page">
    <PageHeader title="积分商城" description="管理积分商品、兑换积分与库存" actions={
      <Can permission="marketing.product.create"><button className="btn-primary" onClick={() => setPanel({ mode: 'create' })}><Plus size={16} />新增商品</button></Can>
    } />
    <form className="toolbar" onSubmit={e => { e.preventDefault(); void data.applySearch() }}>
      <label className="filter-field filter-field--grow"><span>商品名称</span>
        <input type="search" placeholder="搜索商品名称" maxLength={80} value={data.keyword} onChange={e => data.setKeyword(e.target.value)} /></label>
      <label className="filter-field"><span>上架状态</span>
        <select value={data.statusFilter} onChange={e => void data.setStatusFilter(e.target.value)}>
          <option value="">全部状态</option><option value="1">已上架</option><option value="0">已下架</option>
        </select></label>
      <button type="submit" className="btn btn-secondary" disabled={data.loading}>刷新</button>
    </form>
    {data.error ? <p className="form-error" role="alert">{data.error}</p> : !data.loading && !data.list.length ?
      <EmptyState title={data.keyword || data.statusFilter !== '' ? '没有匹配的商品' : '暂无积分商品'} description="新增商品并设置兑换积分和库存后即可上架。" /> :
      <div className="table-card" aria-busy={data.loading}>
        {data.loading && <Loading />}
        <div className="table-scroll"><table className="data-table table-sticky">
          <thead><tr><th>ID</th><th>商品</th><th>兑换积分</th><th>库存</th><th>每人限兑</th><th>状态</th><th>创建时间</th><th>操作</th></tr></thead>
          <tbody>{data.list.map(item => <tr key={item.id}>
            <td data-label="ID">{item.id}</td>
            <td data-label="商品"><div className="product-name"><ProductImage key={item.revision} item={item} /><div><strong title={item.name}>{item.name}</strong>{item.specification && <small>{item.specification}</small>}</div></div></td>
            <td data-label="兑换积分"><strong>{item.points.toLocaleString()}</strong></td>
            <td data-label="库存">{item.stock ? item.stock.toLocaleString() : '已售罄'}</td>
            <td data-label="每人限兑">{item.per_member_limit || '不限'}</td>
            <td data-label="状态"><StatusBadge tone={item.status ? 'success' : 'neutral'}>{item.status ? '已上架' : '已下架'}</StatusBadge></td>
            <td data-label="创建时间">{item.created_at.slice(0, 16)}</td>
            <td className="row-actions">
              <button onClick={() => setPanel({ mode: 'detail', item })}>详情</button>
              <Can permission="marketing.product.update"><button onClick={() => setPanel({ mode: 'edit', item })}>编辑</button></Can>
              <Can permission="marketing.product.publish"><button disabled={busy || (!item.status && !item.stock)}
                title={!item.status && !item.stock ? '请先补充库存' : undefined} onClick={() => void toggle(item)}>{item.status ? '下架' : '上架'}</button></Can>
              <Can permission="marketing.product.delete"><button className="action-delete" disabled={!!item.status || busy}
                title={item.status ? '请先下架商品' : undefined} onClick={() => setPanel({ mode: 'delete', item })}>删除</button></Can>
            </td>
          </tr>)}</tbody>
        </table></div>
      </div>}
    <div className="pager">
      <button disabled={data.loading || data.pending || data.page <= 1} onClick={() => void data.goTo(data.page - 1)}>上一页</button>
      <span>第 {data.page} / {data.totalPages} 页，共 {data.total} 条</span>
      <button disabled={data.loading || data.pending || data.page >= data.totalPages} onClick={() => void data.goTo(data.page + 1)}>下一页</button>
    </div>
    {panel && (panel.mode === 'delete' ?
      <DeleteDialog subject={'商品「' + panel.item.name + '」'} warning="删除后商品将从积分商城移除，请确认。" onClose={() => setPanel(null)}
        onDelete={async () => { await productsApi.remove(panel.item.id); pushNotice({ message: '商品已删除' }); saved() }} />
      : <ProductDialog panel={panel} close={() => setPanel(null)} saved={saved} />)}
  </section>
}
