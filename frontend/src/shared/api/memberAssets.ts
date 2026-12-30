import { authorized } from './authorizedClient'
import type { Coupon, Ticket } from './coupons'

export interface PointEntry {
  recordNo: string
  changeTypeName: string
  changeAmount: number
  balanceAfter: number
  createTime: string
  actorId: string | null
  bizNo: string
  remark: string
  reversible?: boolean
  reversed: boolean
}

interface Reversal {
  id: number
  redeemed_at: string
  redeemed_by: number
  spend: number
  reversed_at: string
  reversed_by: number
  reason: string
}

export interface MemberTicket extends Ticket {
  redemption_version: number
  reversals: Reversal[]
}

interface Page<T> { page: number; page_size: number; total: number; list: T[] }
interface PointResult { recordNo: string; balance: number }
const member = (id: string) => '/system/members/' + id
export const assetsApi = {
  points: (id: string, page: number, page_size: number, signal: AbortSignal) =>
    authorized.get<Page<PointEntry> & { balance: number }>(member(id) + '/points', { query: { page, page_size }, signal }),
  adjust: (id: string, delta: number, reason: string, request_key: string) =>
    authorized.post<PointResult>(member(id) + '/points/adjust', { body: { delta, reason, request_key } }),
  reverse: (id: string, record_id: string, reason: string) =>
    authorized.post<PointResult>(member(id) + '/points/reverse', { body: { record_id, reason } }),
  tickets: (id: string, page: number, page_size: number, signal: AbortSignal) =>
    authorized.get<Page<MemberTicket>>(member(id) + '/coupons', { query: { page, page_size }, signal }),
  options: (id: string, keyword: string, page: number, page_size: number, signal: AbortSignal) =>
    authorized.get<Page<Coupon>>(member(id) + '/coupon-options', { query: { keyword, page, page_size }, signal }),
  undo: (id: string, ticket: MemberTicket, reason: string) =>
    authorized.post<Ticket>(member(id) + '/coupons/undo-redemption', {
      body: { ticket_id: ticket.id, redemption_version: ticket.redemption_version, reason },
    }),
}
