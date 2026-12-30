import { useState, type FormEvent } from 'react'
import { NormalizedError } from '../../shared/api'
import { membersApi, type MemberTier } from '../../shared/api/members'
import { pushNotice } from '../../shared/errors/notifications'
import { useRequest } from '../../shared/hooks/useRequest'
import Loading from '../../shared/ui/Loading'
import '../../styles/memberLevels.css'

function TierRow({ tier, base }: { tier: MemberTier; base: number }) {
  const [rate, setRate] = useState(String(tier.multiplierHundredths / 100))
  const [discount, setDiscount] = useState(String(tier.discountPercent / 10))
  const reward = Math.floor(base * Math.round(Number(rate) * 100) / 100)
  return (
    <div className="tier-row">
      <div className="tier-id"><b>{tier.code}</b><strong>{tier.name}</strong></div>
      <label className="form-field">
        <span>升级积分门槛</span>
        <input aria-label={tier.code + ' 升级积分门槛'} name={'threshold' + tier.id} type="number" required
          min="0" max="4294967295" step="1" readOnly={tier.id === 1} defaultValue={tier.upgradeThreshold} />
        <small>{tier.id === 1 ? '注册即享' : '累计有效积分'}</small>
      </label>
      <label className="form-field">
        <span>积分倍率</span>
        <input aria-label={tier.code + ' 积分倍率'} name={'rate' + tier.id} type="number" required
          min="1" max="10" step="0.01" value={rate} onChange={e => setRate(e.target.value)} />
        <small>{Number(rate) >= 1 && Number(rate) <= 10 ? '签到 +' + reward + ' 分' : '1 至 10 倍'}</small>
      </label>
      <label className="form-field">
        <span>专属折扣（折）</span>
        <input aria-label={tier.code + ' 专属折扣'} name={'discount' + tier.id} type="number" required
          min="0.1" max="10" step="0.1" value={discount} onChange={e => setDiscount(e.target.value)} />
        <small>{Number(discount) === 10 ? '无折扣' : Number(discount) > 0 && Number(discount) < 10
          ? '优惠 ' + (100 - Math.round(Number(discount) * 10)) + '%' : '0.1 至 10 折'}</small>
      </label>
      <label className="form-field tier-benefits">
        <span>会员权益</span>
        <textarea aria-label={tier.code + ' 会员权益'} name={'benefits' + tier.id} rows={2}
          placeholder="每行一条，可留空" defaultValue={tier.benefits.join('\n')} />
      </label>
    </div>
  )
}

export default function MemberLevelsDialog({ close, saved }: { close: () => void; saved: () => void }) {
  const { data, loading, error, run } = useRequest(membersApi.levels)
  const [message, setMessage] = useState('')
  const [saving, setSaving] = useState(false)
  const [conflict, setConflict] = useState(false)

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!data || saving || conflict) return
    const fields = new FormData(event.currentTarget)
    const tiers = data.tiers.map(tier => ({
      ...tier,
      upgradeThreshold: Number(fields.get('threshold' + tier.id)),
      multiplierHundredths: Math.round(Number(fields.get('rate' + tier.id)) * 100),
      discountPercent: Math.round(Number(fields.get('discount' + tier.id)) * 10),
      benefits: String(fields.get('benefits' + tier.id)).split(/\r?\n/).map(item => item.trim()).filter(Boolean),
    }))
    for (const [index, tier] of tiers.entries()) {
      if (index && tier.upgradeThreshold <= tiers[index - 1].upgradeThreshold) {
        return setMessage(tier.code + ' 的积分门槛须高于上一级')
      }
      if (tier.benefits.length > 10 || tier.benefits.some(item => Array.from(item).length > 80)
          || new Set(tier.benefits).size !== tier.benefits.length) {
        return setMessage(tier.code + ' 最多 10 条权益，每条不超过 80 字且不能重复')
      }
    }
    setSaving(true)
    setMessage('')
    try {
      await membersApi.saveLevels({ revision: data.revision, tiers })
      pushNotice({ message: '会员等级与权益已更新' })
      saved()
    } catch (cause) {
      setConflict(cause instanceof NormalizedError && cause.httpStatus === 409)
      setMessage(cause instanceof NormalizedError ? cause.message : '保存失败，请稍后重试')
      setSaving(false)
    }
  }

  return <div className="dialog-mask">
    <form className="dialog member-levels" role="dialog" aria-modal="true" aria-labelledby="levels-title" onSubmit={save}>
      <h2 id="levels-title">会员等级管理</h2>
      <div className="tier-content">
        {loading ? <Loading /> : error ? <p role="alert" className="form-error">{error.message}</p> : data && <>
          <p className="tier-note">按累计有效积分定级。门槛须逐级递增，保存后所有会员按新规则定级，积分余额不变。</p>
          <div className="tier-grid">
            <div className="tier-head"><span>会员等级</span><span>升级积分门槛</span><span>积分倍率</span><span>专属折扣（折）</span><span>会员权益 · 每行一条，最多 10 条</span></div>
            {data.tiers.map(tier => <TierRow key={tier.id} tier={tier} base={data.dailyBase} />)}
          </div>
          <p className="tier-note">签到基础奖励 {data.dailyBase} 分，乘以签到前的等级倍率后向下取整。手动调分不乘倍率。</p>
          <p className="tier-note">10 折表示无折扣。折扣及自定义权益在小程序展示，暂不自动抵扣订单金额或发放权益。</p>
        </>}
      </div>
      {message && <p role="alert" className="form-error">{message}</p>}
      <div className="row-actions">
        <button type="button" disabled={saving} onClick={close}>关闭</button>
        {error || conflict
          ? <button type="button" className="btn-primary" disabled={loading} onClick={() => {
            setMessage(''); setConflict(false); void run()
          }}>{conflict ? '放弃修改并重新读取' : '重试'}</button>
          : <button type="submit" className="btn-primary" disabled={loading || saving}>{saving ? '保存中…' : '保存全部等级'}</button>}
      </div>
    </form>
  </div>
}
