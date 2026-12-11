import { createBrowserRouter } from 'react-router'
import BasicLayout from '../layouts/BasicLayout'
import ChangePasswordPage from '../pages/ChangePasswordPage'
import HomePage from '../pages/HomePage'
import LoginPage from '../pages/LoginPage'
import NotFoundPage from '../pages/NotFoundPage'
import RequireAuth from './RequireAuth'

/**
 * 路由表：
 *  - /login 公开
 *  - /change-password 需登录；must_change_password 用户被强制收敛到此页
 *  - 其余路由经 RequireAuth，强制改密期间统一重定向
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
      { path: '*', element: <NotFoundPage /> },
    ],
  },
])
