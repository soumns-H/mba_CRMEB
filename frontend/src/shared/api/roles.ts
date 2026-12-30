import { authorized, type AuthorizedClient } from './authorizedClient'

export interface RoleItem {
  id: string
  code: string
  name: string
  remark: string
  is_super: boolean
  is_protected?: boolean
  status: number
}

export interface RoleDetail extends RoleItem {
  permission_codes: string[]
  menu_ids: string[]
}

export interface PermissionItem {
  code: string
  name: string
  module: string
  is_deprecated: boolean
}

export interface MenuOption {
  id: string
  parent_id: string
  type: string
  name: string
  path: string
  component: string
  icon?: string
  permission_code: string | null
  sort: number
  status: number
  visible: boolean
}

export interface RoleListQuery {
  page?: number
  page_size?: number
  keyword?: string
  status?: number | ''
}

export interface RoleListResult {
  list: RoleItem[]
  total: number
  page: number
  page_size: number
}

export interface RoleWritePayload {
  code?: string
  name: string
  remark?: string
}

export function createRolesApi(client: AuthorizedClient = authorized) {
  return {
    list(query: RoleListQuery, signal?: AbortSignal): Promise<RoleListResult> {
      return client.get<RoleListResult>('/system/roles', { query: { ...query }, signal })
    },
    get(id: string): Promise<RoleDetail> {
      return client.get<RoleDetail>(`/system/roles/${id}`)
    },
    create(payload: RoleWritePayload): Promise<RoleDetail> {
      return client.post<RoleDetail>('/system/roles', { body: payload })
    },
    remove(id: string): Promise<null> {
      return client.del<null>('/system/roles/' + id)
    },
    update(id: string, payload: RoleWritePayload): Promise<RoleDetail> {
      return client.put<RoleDetail>(`/system/roles/${id}`, { body: payload })
    },
    updateStatus(id: string, status: 0 | 1): Promise<RoleDetail> {
      return client.put<RoleDetail>(`/system/roles/${id}/status`, { body: { status } })
    },
    updateAccess(id: string, codes: string[], menuIds: string[]): Promise<RoleDetail> {
      return client.put<RoleDetail>('/system/roles/' + id + '/access', {
        body: { permission_codes: codes, menu_ids: menuIds },
      })
    },
    updatePermissions(id: string, codes: string[]): Promise<RoleDetail> {
      return client.put<RoleDetail>(`/system/roles/${id}/permissions`, { body: { permission_codes: codes } })
    },
    updateMenus(id: string, menuIds: string[]): Promise<RoleDetail> {
      return client.put<RoleDetail>(`/system/roles/${id}/menus`, { body: { menu_ids: menuIds } })
    },
    permissions(): Promise<{ list: PermissionItem[] }> {
      return client.get<{ list: PermissionItem[] }>('/system/permissions')
    },
    permissionOptions(): Promise<{ list: PermissionItem[] }> {
      return client.get<{ list: PermissionItem[] }>('/system/role-permission-options')
    },
    menuOptions(): Promise<{ list: MenuOption[] }> {
      return client.get<{ list: MenuOption[] }>('/system/role-menu-options')
    },
  }
}

export const rolesApi = createRolesApi()
