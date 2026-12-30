import { useId, useRef, useState } from 'react'
import { ChevronDown, Search, X, type LucideIcon } from 'lucide-react'
import { findMenuIcon, ICON_CATEGORIES, MENU_ICONS } from './menuIcons'
import '../../styles/menuIcons.css'

interface Props {
  value: string
  fallback: LucideIcon
  onChange: (value: string) => void
}

export default function MenuIconPicker({ value, fallback, onChange }: Props) {
  const id = useId()
  const trigger = useRef<HTMLButtonElement>(null)
  const [open, setOpen] = useState(false)
  const [keyword, setKeyword] = useState('')
  const [category, setCategory] = useState('')
  const current = findMenuIcon(value)
  const Preview = current?.Icon ?? fallback
  const query = keyword.trim().toLowerCase()
  const choices = MENU_ICONS.filter((item) =>
    (!category || item.category === category) &&
    (!query || item.label.includes(query) || item.key.includes(query) || item.category.includes(query)))

  function close() {
    setOpen(false)
    setKeyword('')
    setCategory('')
    trigger.current?.focus()
  }

  function select(key: string) {
    onChange(key)
    close()
  }

  return (
    <>
      <div className="form-field menu-icon-field">
        <span>图标</span>
        <button type="button" ref={trigger} aria-label="选择图标" aria-expanded={open}
          aria-controls={open ? id : undefined} className="menu-icon-trigger"
          onClick={() => open ? close() : setOpen(true)}>
          <Preview size={18} aria-hidden="true" />
          <span>{current?.label ?? (value ? '原图标 · ' + value : '选择图标')}</span>
          <ChevronDown size={15} aria-hidden="true" />
        </button>
      </div>
      {open && (
        <section id={id} className="menu-icon-panel" aria-label="Lucide 图标库"
          onKeyDown={(event) => {
            if (event.key === 'Escape') {
              event.preventDefault()
              event.stopPropagation()
              close()
            }
          }}>
          <div className="menu-icon-tools">
            <label>
              <Search size={15} aria-hidden="true" />
              <input type="search" autoFocus aria-label="搜索图标" placeholder="搜索图标名称或英文标识"
                value={keyword} onChange={(event) => { setKeyword(event.target.value); setCategory('') }} />
            </label>
            <button type="button" onClick={() => select('')}>恢复默认</button>
            <button type="button" aria-label="关闭图标库" onClick={close}><X size={16} /></button>
          </div>
          <div className="menu-icon-tabs">
            {['', ...ICON_CATEGORIES].map((name) => (
              <button key={name} type="button" aria-pressed={category === name}
                onClick={() => { setCategory(name); setKeyword('') }}>{name || '全部'}</button>
            ))}
            <small>Lucide · {choices.length}</small>
          </div>
          <div className="menu-icon-grid" key={category + ':' + query}>
            {choices.map(({ key, label, Icon }) => (
              <button type="button" key={key} title={key} aria-pressed={current?.key === key}
                onClick={() => select(key)}>
                <Icon size={20} strokeWidth={1.8} aria-hidden="true" />
                <span>{label}</span>
              </button>
            ))}
            {!choices.length && <p role="status">没有匹配的图标，试试「用户」或「user」</p>}
          </div>
        </section>
      )}
    </>
  )
}
