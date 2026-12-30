import {
  Activity, Bell, Blocks, BookOpen, Bookmark, BriefcaseBusiness, Building2, CalendarDays,
  Camera, ChartColumn, ChartNoAxesCombined, ChartPie, ClipboardList, Clock, Cloud, CodeXml,
  Coins, ContactRound, CreditCard, Crown, Database, Download, FileText, Files, Folder, Gift,
  Globe, HardDrive, Heart, House, IdCard, Image, Inbox, KeyRound, Layers, LayoutDashboard,
  LayoutGrid, ListChecks, LockKeyhole, Mail, MapPin, Megaphone, Menu, MessageSquare,
  MonitorSmartphone, Network, NotebookPen, Package, Printer, QrCode, Receipt, ScrollText,
  Search, Server, Settings, ShieldCheck, ShoppingBag, ShoppingCart, SlidersHorizontal, Star,
  Store, Table2, Tags, Ticket, Trash2, Truck, Upload, UserRound, UserRoundCog, Users, Wallet,
  Wrench,
  type LucideIcon,
} from 'lucide-react'

// 本地图标源。只注册可供导航使用的图标，数据库只保存稳定的名称。
export interface MenuIcon {
  key: string
  label: string
  category: string
  Icon: LucideIcon
}

export const MENU_ICONS: readonly MenuIcon[] = [
  { key: 'folder', label: '文件夹', category: '常用', Icon: Folder },
  { key: 'house', label: '首页', category: '常用', Icon: House },
  { key: 'layout-dashboard', label: '工作台', category: '常用', Icon: LayoutDashboard },
  { key: 'layout-grid', label: '应用', category: '常用', Icon: LayoutGrid },
  { key: 'menu', label: '菜单', category: '常用', Icon: Menu },
  { key: 'settings', label: '设置', category: '常用', Icon: Settings },
  { key: 'star', label: '收藏', category: '常用', Icon: Star },
  { key: 'heart', label: '喜欢', category: '常用', Icon: Heart },
  { key: 'bell', label: '通知', category: '常用', Icon: Bell },
  { key: 'search', label: '搜索', category: '常用', Icon: Search },
  { key: 'bookmark', label: '书签', category: '常用', Icon: Bookmark },
  { key: 'layers', label: '分层', category: '常用', Icon: Layers },
  { key: 'users', label: '用户管理', category: '管理', Icon: Users },
  { key: 'contact-round', label: '会员管理', category: '管理', Icon: ContactRound },
  { key: 'user-round', label: '个人', category: '管理', Icon: UserRound },
  { key: 'shield-check', label: '权限角色', category: '管理', Icon: ShieldCheck },
  { key: 'key-round', label: '密钥', category: '管理', Icon: KeyRound },
  { key: 'lock-keyhole', label: '安全锁', category: '管理', Icon: LockKeyhole },
  { key: 'network', label: '组织架构', category: '管理', Icon: Network },
  { key: 'building2', label: '企业', category: '管理', Icon: Building2 },
  { key: 'crown', label: '等级', category: '管理', Icon: Crown },
  { key: 'id-card', label: '证件', category: '管理', Icon: IdCard },
  { key: 'user-round-cog', label: '账号设置', category: '管理', Icon: UserRoundCog },
  { key: 'monitor-smartphone', label: '终端会话', category: '管理', Icon: MonitorSmartphone },
  { key: 'store', label: '店铺', category: '业务', Icon: Store },
  { key: 'shopping-bag', label: '商品', category: '业务', Icon: ShoppingBag },
  { key: 'shopping-cart', label: '购物车', category: '业务', Icon: ShoppingCart },
  { key: 'package', label: '库存', category: '业务', Icon: Package },
  { key: 'truck', label: '物流', category: '业务', Icon: Truck },
  { key: 'receipt', label: '订单', category: '业务', Icon: Receipt },
  { key: 'wallet', label: '钱包', category: '业务', Icon: Wallet },
  { key: 'credit-card', label: '支付', category: '业务', Icon: CreditCard },
  { key: 'gift', label: '礼品', category: '业务', Icon: Gift },
  { key: 'ticket', label: '优惠券', category: '业务', Icon: Ticket },
  { key: 'tags', label: '标签', category: '业务', Icon: Tags },
  { key: 'coins', label: '积分', category: '业务', Icon: Coins },
  { key: 'chart-no-axes-combined', label: '趋势', category: '数据', Icon: ChartNoAxesCombined },
  { key: 'chart-column', label: '柱状图', category: '数据', Icon: ChartColumn },
  { key: 'chart-pie', label: '饼图', category: '数据', Icon: ChartPie },
  { key: 'activity', label: '监控', category: '数据', Icon: Activity },
  { key: 'database', label: '数据库', category: '数据', Icon: Database },
  { key: 'server', label: '服务器', category: '数据', Icon: Server },
  { key: 'hard-drive', label: '存储', category: '数据', Icon: HardDrive },
  { key: 'cloud', label: '云端', category: '数据', Icon: Cloud },
  { key: 'table2', label: '数据表', category: '数据', Icon: Table2 },
  { key: 'list-checks', label: '清单', category: '数据', Icon: ListChecks },
  { key: 'sliders-horizontal', label: '配置', category: '数据', Icon: SlidersHorizontal },
  { key: 'scroll-text', label: '审计日志', category: '数据', Icon: ScrollText },
  { key: 'file-text', label: '文档', category: '办公', Icon: FileText },
  { key: 'files', label: '文件', category: '办公', Icon: Files },
  { key: 'clipboard-list', label: '任务', category: '办公', Icon: ClipboardList },
  { key: 'notebook-pen', label: '笔记', category: '办公', Icon: NotebookPen },
  { key: 'calendar-days', label: '日历', category: '办公', Icon: CalendarDays },
  { key: 'clock', label: '时间', category: '办公', Icon: Clock },
  { key: 'mail', label: '邮件', category: '办公', Icon: Mail },
  { key: 'message-square', label: '消息', category: '办公', Icon: MessageSquare },
  { key: 'megaphone', label: '公告', category: '办公', Icon: Megaphone },
  { key: 'inbox', label: '收件箱', category: '办公', Icon: Inbox },
  { key: 'book-open', label: '知识库', category: '办公', Icon: BookOpen },
  { key: 'briefcase-business', label: '项目', category: '办公', Icon: BriefcaseBusiness },
  { key: 'wrench', label: '工具', category: '工具', Icon: Wrench },
  { key: 'blocks', label: '模块', category: '工具', Icon: Blocks },
  { key: 'code-xml', label: '开发', category: '工具', Icon: CodeXml },
  { key: 'globe', label: '地球', category: '工具', Icon: Globe },
  { key: 'map-pin', label: '位置', category: '工具', Icon: MapPin },
  { key: 'image', label: '图片', category: '工具', Icon: Image },
  { key: 'camera', label: '相机', category: '工具', Icon: Camera },
  { key: 'qr-code', label: '二维码', category: '工具', Icon: QrCode },
  { key: 'printer', label: '打印', category: '工具', Icon: Printer },
  { key: 'download', label: '下载', category: '工具', Icon: Download },
  { key: 'upload', label: '上传', category: '工具', Icon: Upload },
  { key: 'trash2', label: '回收站', category: '工具', Icon: Trash2 },
]
export const ICON_CATEGORIES = [...new Set(MENU_ICONS.map((item) => item.category))]

const byKey = new Map(MENU_ICONS.map((item) => [item.key, item]))
// 兼容基座早期的内置菜单标识，编辑其他字段时保留原值。
const aliases = new Map([
  ['roles', 'shield-check'], ['menus', 'menu'], ['audit', 'scroll-text'],
  ['sessions', 'monitor-smartphone'], ['members', 'contact-round'],
])

export function findMenuIcon(value?: string) {
  const key = value?.trim().toLowerCase() ?? ''
  return byKey.get(aliases.get(key) ?? key)
}
