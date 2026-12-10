import { createBrowserRouter } from 'react-router'
import BasicLayout from '../layouts/BasicLayout'
import HomePage from '../pages/HomePage'
import NotFoundPage from '../pages/NotFoundPage'

/**
 * 静态路由表。T01 只有两条：首页与 404。
 *
 * 刻意不做的事情：
 *   - 不做动态菜单 / 权限过滤（T02、T05 再谈）
 *   - 不注册插件路由
 *   - `*` 只处理「未知路径」，路由加载异常属于另一类错误，不在此混为一谈
 */
export const router = createBrowserRouter([
  {
    path: '/',
    element: <BasicLayout />,
    children: [
      { index: true, element: <HomePage /> },
      { path: '*', element: <NotFoundPage /> },
    ],
  },
])
