import type { AuthorizedClient } from './authorizedClient'
import { authorized } from './authorizedClient'

export interface AuditRecord {
  id: string
  event_type: string
  actor_user_id: string | null
  target_type: string
  target_id: string
  result: string
  request_id: string
  ip: string
  created_at: string
  meta: Record<string, string | number> | null
}

export interface AuditListQuery {
  from?: string
  to?: string
  event_type?: string
  actor_user_id?: string
  request_id?: string
  page?: number
  page_size?: number
}

export interface AuditListResult {
  list: AuditRecord[]
  total: number
  page: number
  page_size: number
}

export function createAuditApi(client: AuthorizedClient = authorized) {
  return {
    list(query: AuditListQuery, signal?: AbortSignal): Promise<AuditListResult> {
      const params: Record<string, string | number> = {}
      for (const [key, value] of Object.entries(query)) {
        if (value !== undefined && value !== '') {
          params[key] = value
        }
      }
      return client.get<AuditListResult>('/system/audit', { query: params, signal })
    },
  }
}

export const auditApi = createAuditApi()
