export interface LoadingProps {
  text?: string
}

/** 统一加载态：纯文本占位，不引入 spinner 库 */
export default function Loading({ text = '加载中…' }: LoadingProps) {
  return <p className="state-loading">{text}</p>
}
