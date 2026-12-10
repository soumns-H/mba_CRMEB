import { Outlet } from 'react-router'

/**
 * 基础布局：顶栏 + 侧栏占位 + 主内容区。
 *
 * 全部使用原生元素与 global.css 类名，不引入任何 UI 库。
 * 侧栏只放静态占位文案，刻意不做「假菜单」——避免后续误以为已有菜单数据。
 */
export default function BasicLayout() {
  return (
    <div className="app-shell">
      <header className="app-header">
        <span className="app-brand">管理系统基座</span>
        <span className="app-meta">v1.0.0</span>
      </header>

      <div className="app-body">
        <aside className="app-sidebar">
          <p className="app-sidebar-title">导航</p>
          <p className="app-sidebar-hint">菜单将在 T02 接入</p>
        </aside>

        <main className="app-main">
          <Outlet />
        </main>
      </div>
    </div>
  )
}
