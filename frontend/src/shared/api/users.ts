import type { AuthorizedClient } from './authorizedClient'
import { authorized } from './authorizedClient'

export interface UserItem {
  id: string
  username: string
  nickname: string
  status: number
  must_change_password: boolean
  role_count: number
}

export interface UserDetail extends UserItem {
  role_ids: string[]
}

export interface UserRoleOption {
  id: string
  code: string
  name: string
  is_super: boolean
  status: number
}

export interface UserListQuery {
  page?: number
  page_size?: number
  keyword?: string
  status?: number | ''
}

export interface UserListResult {
  list: UserItem[]
  total: number
  page: number
  page_size: number
}

export function createUsersApi(client: AuthorizedClient = authorized) {
  return {
    list(query: UserListQuery, signal?: AbortSignal): Promise<UserListResult> {
      return client.get<UserListResult>('/system/users', { query: { ...query }, signal })
    },
    get(id: string): Promise<UserDetail> {
      return client.get<UserDetail>(`/system/users/${id}`)
    },
    create(payload: { username: string; nickname: string; password: string }): Promise<UserDetail> {
      return client.post<UserDetail>('/system/users', { body: payload })
    },
    remove(id: string): Promise<null> {
      return client.del<null>('/system/users/' + id)
    },
    update(id: string, nickname: string): Promise<UserDetail> {
      return client.put<UserDetail>(`/system/users/${id}`, { body: { nickname } })
    },
    updateStatus(id: string, status: 0 | 1): Promise<UserDetail> {
      return client.put<UserDetail>(`/system/users/${id}/status`, { body: { status } })
    },
    updateRoles(id: string, roleIds: string[]): Promise<UserDetail> {
      return client.put<UserDetail>(`/system/users/${id}/roles`, { body: { role_ids: roleIds } })
    },
    resetPassword(id: string, newPassword: string): Promise<UserDetail> {
      return client.post<UserDetail>(`/system/users/${id}/reset-password`, { body: { new_password: newPassword } })
    },
    roleOptions(): Promise<{ list: UserRoleOption[] }> {
      return client.get<{ list: UserRoleOption[] }>('/system/user-role-options')
    },
  }
}

export const usersApi = createUsersApi()
