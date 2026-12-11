import { createBrowserRouter } from 'react-router'
import BasicLayout from '../layouts/BasicLayout'
import HomePage from '../pages/HomePage'
import LoginPage from '../pages/LoginPage'
import NotFoundPage from '../pages/NotFoundPage'
import RequireAuth from './RequireAuth'

/**
 * 路由表：
 *  - /login 公开
 *  - 其余路由经 RequireAuth（Access Token 恢复失败 → 跳登录并记录来源）
 */
export const router = createBrowserRouter([
  { path: '/login', element: <LoginPage /> },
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
