import { createBrowserRouter, Navigate } from 'react-router'
import BasicLayout from '../layouts/BasicLayout'
import ChangePasswordPage from '../pages/ChangePasswordPage'
import HomePage from '../pages/HomePage'
import LoginPage from '../pages/LoginPage'
import NotFoundPage from '../pages/NotFoundPage'
import RequireAuth from './RequireAuth'
import RequirePermission from './RequirePermission'
import { ROUTE_REGISTRY, SYSTEM_HOME_ELEMENT, SYSTEM_HOME_PATH } from './routeRegistry'

/**
 * 路由表：
 *  - /login 公开；/change-password 受登录保护
 *  - 业务页面由静态注册表生成（未知 component 不可能进入路由）
 */
export const router = createBrowserRouter([
  { path: '/login', element: <LoginPage /> },
  {
    path: '/change-password',
    element: (
      <RequireAuth>
        <ChangePasswordPage />
      </RequireAuth>
    ),
  },
  {
    path: '/',
    element: (
      <RequireAuth>
        <BasicLayout />
      </RequireAuth>
    ),
    children: [
      { index: true, element: <HomePage /> },
      {
        path: SYSTEM_HOME_PATH.replace(/^\//, ''),
        element: SYSTEM_HOME_ELEMENT,
      },
      { path: 'system/permissions', element: <Navigate to="/system/roles" replace /> },
      ...ROUTE_REGISTRY.map((entry) => ({
        path: entry.path.replace(/^\//, ''),
        element: <RequirePermission permission={entry.permission}>{entry.element}</RequirePermission>,
      })),
      { path: '*', element: <NotFoundPage /> },
    ],
  },
])
