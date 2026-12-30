import { useEffect, useRef, useState } from 'react'
import { TriangleAlert } from 'lucide-react'
import { NormalizedError } from '../api'

interface Props {
  subject: string
  warning: string
  onClose: () => void
  onDelete: () => Promise<void>
}

export default function DeleteDialog({ subject, warning, onClose, onDelete }: Props) {
  const ref = useRef<HTMLDialogElement>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  useEffect(() => {
    const dialog = ref.current!
    dialog.showModal()
    return () => dialog.close()
  }, [])

  async function confirm() {
    if (busy) return
    setBusy(true)
    setError('')
    try {
      await onDelete()
    } catch (cause) {
      setError(cause instanceof NormalizedError ? cause.message : '删除失败，请稍后重试')
      setBusy(false)
    }
  }

  return (
    <dialog ref={ref} className="dialog delete-dialog" aria-labelledby="delete-title"
      onCancel={(event) => event.preventDefault()}>
      <h2 id="delete-title"><TriangleAlert size={18} />删除{subject}？</h2>
      <p>{warning}</p>
      {error && <p role="alert" className="form-error">{error}</p>}
      <div className="row-actions">
        <button type="button" disabled={busy} onClick={onClose}>取消</button>
        <button type="button" className="btn-danger" disabled={busy} onClick={() => void confirm()}>
          {busy ? '删除中…' : '确认删除'}
        </button>
      </div>
    </dialog>
  )
}
