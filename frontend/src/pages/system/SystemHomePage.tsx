import PageHeader from '../../shared/ui/PageHeader'

export default function SystemHomePage() {
  return (
    <section className="page">
      <PageHeader
        title="系统管理"
        description="从左侧导航进入用户、角色、菜单、权限、审计或 Session 管理。"
      />
      <div className="surface empty-panel">
        <p>选择一个管理功能开始</p>
        <span>所有入口均按当前账号权限动态展示。</span>
      </div>
    </section>
  )
}
