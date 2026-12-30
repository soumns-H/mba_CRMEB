import { authorized } from './authorizedClient'

export interface CouponFields {
  name: string
  amount: number
  min_spend: number
  stock: number
  starts_on: string
  ends_on: string
  description: string
  public_claim: number
  status: number
}

export interface Coupon extends CouponFields {
  id: string
  issued: number
  redeemed: number
}

export interface Ticket extends Pick<CouponFields, 'name' | 'amount' | 'min_spend' | 'starts_on' | 'ends_on' | 'description'> {
  id: string
  member_id: string | null
  issued_at: string
  issued_by: string | null
  redeemed_at: string | null
  redeemed_by: string | null
  spend: number | null
  state: 'used' | 'available' | 'expired'
}

export interface Recipient { id: string; nickname: string; mobile: string }
interface Page<T> { page: number; page_size: number; total: number; list: T[] }
interface Query { page: number; page_size: number; keyword?: string; status: '' | 0 | 1 }

const path = '/marketing/coupons'
export const couponsApi = {
  list: (query: Query, signal: AbortSignal) => authorized.get<Page<Coupon>>(path, { query: { ...query }, signal }),
  detail: (id: string, signal: AbortSignal) => authorized.get<Coupon>(path + '/' + id, { signal }),
  create: (body: CouponFields) => authorized.post<Coupon>(path, { body }),
  update: (id: string, body: CouponFields) => authorized.put<Coupon>(path + '/' + id, { body }),
  remove: (id: string) => authorized.del<null>(path + '/' + id),
  recipients: ({ keyword, page, page_size }: Query, signal: AbortSignal) =>
    authorized.get<Page<Recipient>>('/marketing/coupon-recipients', { query: { keyword, page, page_size }, signal }),
  issue: (id: string, member_ids: string[]) =>
    authorized.post<{ issued: number; skipped: number }>(path + '/' + id + '/issue', { body: { member_ids } }),
  records: (id: string, page: number, page_size: number, signal: AbortSignal) =>
    authorized.get<Page<Ticket>>(path + '/' + id + '/records', { query: { page, page_size }, signal }),
  preview: (code: string) => authorized.post<Ticket>('/marketing/coupon-preview', { body: { code } }),
  redeem: (code: string, spend: number) => authorized.post<Ticket>('/marketing/coupon-redeem', { body: { code, spend } }),
}
