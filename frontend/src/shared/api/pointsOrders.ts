import { authorized } from './authorizedClient'

export interface Order {
  orderNo: string
  status: 2 | 3 | 4
  statusName: string
  memberId: string
  nickname: string
  mobile: string
  totalPoints: number
  pickupLocation: string
  createTime: string
  verifiedAt: string | null
  verifier: string
  cancelledAt: string | null
  recordNo: string
  items: { goodsName: string; goodsCover: string; specification: string; unitPoints: number; quantity: number }[]
}

const path = '/marketing/points-orders'
type Page = { list: Order[]; page: number; page_size: number; total: number }
export const ordersApi = {
  list: (filters: { keyword: string; status: string }, page: number, page_size: number, signal: AbortSignal) =>
    authorized.get<Page>(path, { query: { ...filters, page, page_size }, signal }),
  preview: (code: string) => authorized.post<Order>(path + '/preview', { body: { code } }),
  verify: (code: string, orderNo: string) => authorized.post<Order>(path + '/verify', { body: { code, orderNo } }),
}
