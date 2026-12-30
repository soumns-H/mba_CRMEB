import type { AuthorizedClient } from './authorizedClient'
import { authorized } from './authorizedClient'

export type AdminSessionStatus = 'active' | 'revoked' | 'expired'

export interface AdminSessionItem {
  id: string
  user_id: string
  username: string | null
  nickname: string | null
  status: AdminSessionStatus
  login_ip: string
  user_agent: string
  device_label: string
  created_at: string
  last_seen_at: string
  absolute_expires_at: string
  ended_at: string | null
  end_reason: string | null
}

export interface AdminSessionListQuery {
  keyword?: string
  status?: 'active' | 'revoked' | 'expired' | 'all'
  page?: number
  page_size?: number
}

export interface AdminSessionListResult {
  list: AdminSessionItem[]
  total: number
  page: number
  page_size: number
}

export function createSessionsApi(client: AuthorizedClient = authorized) {
  return {
    listAdmin(query: AdminSessionListQuery, signal?: AbortSignal): Promise<AdminSessionListResult> {
      const params: Record<string, string | number> = {}
      for (const [key, value] of Object.entries(query)) {
        if (value !== undefined && value !== '') {
          params[key] = value
        }
      }
      return client.get<AdminSessionListResult>('/system/sessions', { query: params, signal })
    },
    adminRevoke(userId: string, sessionId: string): Promise<null> {
      return client.del<null>(`/auth/users/${userId}/sessions/${sessionId}`)
    },
  }
}

export const sessionsApi = createSessionsApi()
