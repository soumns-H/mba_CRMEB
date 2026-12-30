import { useEffect, useRef, useState, type KeyboardEvent } from 'react'
import { useNavigate } from 'react-router'
import { CornerDownLeft, KeyRound, LayoutDashboard, Search } from 'lucide-react'
import { navigationLinks, type NavGroup, type NavLeaf } from '../app/routeRegistry'

const home = { id: 'home', title: '工作台', path: '/', description: '快捷入口与服务状态', icon: LayoutDashboard }
const password = { id: 'password', title: '修改密码', path: '/change-password', description: '账号安全', icon: KeyRound }

export default function PageSearch({ groups, close }: { groups: NavGroup[]; close: () => void }) {
  const navigate = useNavigate()
  const dialog = useRef<HTMLDialogElement>(null)
  const [text, setText] = useState('')
  const [index, setIndex] = useState(0)
  const keyword = text.trim().toLowerCase()
  // 只检索当前账号的导航和两个公共入口，不能直接检索完整路由表。
  const matches = [home, ...navigationLinks(groups), password]
    .filter(({ title, path, description }) =>
      [title, path, description].some((value) => value.toLowerCase().includes(keyword)),
    )
    .sort((a, b) => Number(b.title.toLowerCase().includes(keyword)) - Number(a.title.toLowerCase().includes(keyword)))
  const active = Math.min(index, matches.length - 1)

  useEffect(() => {
    const element = dialog.current!
    element.showModal()
    element.querySelector('input')?.focus()
    return () => element.close()
  }, [])

  function select(item: NavLeaf) {
    close()
    void navigate(item.path)
  }

  function handleKey(event: KeyboardEvent<HTMLInputElement>) {
    if (event.nativeEvent.isComposing || !matches.length) return
    if (event.key === 'Enter') {
      event.preventDefault()
      select(matches[active])
    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault()
      const next = (active + (event.key === 'ArrowDown' ? 1 : -1) + matches.length) % matches.length
      setIndex(next)
      dialog.current?.querySelectorAll('[role="option"]')[next]?.scrollIntoView?.({ block: 'nearest' })
    }
  }

  return (
    <dialog
      className="page-search"
      aria-label="页面搜索"
      ref={dialog}
      onCancel={(event) => event.preventDefault()}
    >
      <div className="page-search-input">
        <Search size={19} aria-hidden="true" />
        <input
          role="combobox"
          aria-label="搜索页面"
          aria-expanded="true"
          aria-controls="page-options"
          aria-activedescendant={active >= 0 ? 'page-option-' + active : undefined}
          placeholder="输入页面名称、功能或路径…"
          value={text}
          onChange={(event) => { setText(event.target.value); setIndex(0) }}
          onKeyDown={handleKey}
        />
        <button type="button" aria-label="关闭搜索" onClick={close}>关闭</button>
      </div>
      <div id="page-options" role="listbox" aria-label="可用页面">
        {matches.map((item, i) => (
          <button
            key={item.path}
            type="button"
            role="option"
            id={'page-option-' + i}
            tabIndex={-1}
            aria-selected={active === i}
            onPointerMove={() => setIndex(i)}
            onMouseDown={(event) => event.preventDefault()}
            onClick={() => select(item)}
          >
            <item.icon size={17} aria-hidden="true" />
            <span>{item.title}</span>
            <small>{item.description}</small>
            {active === i && <CornerDownLeft size={14} aria-hidden="true" />}
          </button>
        ))}
      </div>
      {matches.length === 0 && <p role="status">没有匹配的页面</p>}
      <footer>↑ ↓ 选择　Enter 打开</footer>
    </dialog>
  )
}
