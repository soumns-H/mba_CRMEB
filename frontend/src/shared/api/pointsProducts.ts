import { authorized } from './authorizedClient'

export interface ProductFields {
  name: string
  subtitle: string
  thumbnail: string | null
  specification: string
  pickup_location: string
  per_member_limit: number
  image_url: string
  points: number
  stock: number
  description: string
}
export interface Product extends ProductFields {
  id: string
  revision: number
  status: 0 | 1
  created_at: string
  updated_at: string
}
interface Query { page: number; page_size: number; keyword?: string; status: '' | 0 | 1 }
interface Page { page: number; page_size: number; total: number; list: Product[] }

const path = '/marketing/points-products'
export const productsApi = {
  list: (query: Query, signal: AbortSignal) => authorized.get<Page>(path, { query: { ...query }, signal }),
  create: (body: ProductFields) => authorized.post<Product>(path, { body }),
  update: ({ id, revision }: Product, fields: ProductFields) =>
    authorized.put<Product>(path + '/' + id, { body: { ...fields, revision } }),
  toggle: ({ id, status, revision }: Product) =>
    authorized.put<Product>(path + '/' + id + '/status', { body: { status: status ? 0 : 1, revision } }),
  remove: (id: string) => authorized.del<null>(path + '/' + id),
}
