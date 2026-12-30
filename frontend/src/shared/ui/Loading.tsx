import { LoaderCircle } from 'lucide-react'

export default function Loading({ text = '加载中' }: { text?: string }) {
  return (
    <div className="state-loading" role="status">
      <LoaderCircle size={24} className="spin" aria-hidden="true" />
      <span className="sr-only">{text}</span>
    </div>
  )
}
