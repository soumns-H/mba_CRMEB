import { api } from '../api'
import { createAuthApi } from './authApi'
import { refreshAccessToken } from './refresh'
import { createRefreshCoordinator } from './refreshCoordinator'

/**
 * 认证运行时单例：全局唯一的 Refresh 协调器与 AuthApi。
 * 业务 API 的 401 重试必须复用它，避免每个模块各自刷新。
 */
export const refreshCoordinator = createRefreshCoordinator<string>(() => refreshAccessToken(api))
export const authApi = createAuthApi(api, refreshCoordinator)
