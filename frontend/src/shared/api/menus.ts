import type { AuthorizedClient } from './authorizedClient'
import { authorized } from './authorizedClient'

export interface MenuItem {
  id: string
  parent_id: string
  type: 'directory' | 'menu'
  name: string
  path: string
  component: string
  icon: string
  sort: number
  permission_code: string | null
  status: number
  visible: boolean
  is_protected?: boolean
  children: MenuItem[]
}

export interface MenuDetail extends MenuItem {
  children_count: number
  role_count: number
}

export interface MenuComponentOption {
  component: string
  path: string
  label: string
}

export interface MenuPermissionOption {
  code: string
  name: string
  module: string
}

export interface MenuOptions {
  components: MenuComponentOption[]
  permission_codes: MenuPermissionOption[]
}

export interface MenuWritePayload {
  type: 'directory' | 'menu'
  name: string
  path: string
  component: string
  icon: string
  sort: number
  parent_id: string
  permission_code: string | null
  visible: boolean
  status: number
}

export function createMenusApi(client: AuthorizedClient = authorized) {
  return {
    list(signal?: AbortSignal): Promise<{ list: MenuItem[] }> {
      return client.get<{ list: MenuItem[] }>('/system/menus', { signal })
    },
    get(id: string): Promise<MenuDetail> {
      return client.get<MenuDetail>(`/system/menus/${id}`)
    },
    options(signal?: AbortSignal): Promise<MenuOptions> {
      return client.get<MenuOptions>('/system/menu-options', { signal })
    },
    create(payload: MenuWritePayload): Promise<MenuDetail> {
      return client.post<MenuDetail>('/system/menus', { body: payload })
    },
    update(id: string, payload: Partial<MenuWritePayload>): Promise<MenuDetail> {
      return client.put<MenuDetail>(`/system/menus/${id}`, { body: payload })
    },
    updateStatus(id: string, status: 0 | 1): Promise<MenuDetail> {
      return client.put<MenuDetail>(`/system/menus/${id}/status`, { body: { status } })
    },
    remove(id: string): Promise<null> {
      return client.del<null>(`/system/menus/${id}`)
    },
  }
}

export const menusApi = createMenusApi()
