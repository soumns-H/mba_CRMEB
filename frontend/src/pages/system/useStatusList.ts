import { useEffect, useState } from 'react'
import { usePagedQuery } from '../../shared/hooks/usePagedQuery'

interface Filters {
  keyword?: string
  status: '' | 0 | 1
}

type Page = { page: number; page_size: number }
const INITIAL: Filters = { status: '' }

/** 用户和角色使用相同的筛选协议。切换状态、手动刷新时立即合并尚在防抖的关键词。 */
export function useStatusList<T>(
  fetchList: (query: Filters & Page, signal: AbortSignal) => Promise<Page & { list: T[]; total: number }>,
) {
  const [keyword, setKeyword] = useState('')
  const { filters, search, refresh, result, ...paging } = usePagedQuery(
    INITIAL,
    (filters, page, page_size, signal) => fetchList({ ...filters, page, page_size }, signal),
  )
  const trimmed = keyword.trim() || undefined
  const pending = trimmed !== filters.keyword

  useEffect(() => {
    if (!pending) return
    const timer = setTimeout(() => void search({ ...filters, keyword: trimmed }), 300)
    return () => clearTimeout(timer)
  }, [pending, trimmed, filters, search])

  return {
    ...paging,
    list: result?.list ?? [],
    total: result?.total ?? 0,
    keyword,
    setKeyword,
    statusFilter: filters.status,
    setStatusFilter: (value: string) => search({
      keyword: trimmed,
      status: value === '1' ? 1 : value === '0' ? 0 : '',
    }),
    pending,
    refresh,
    applySearch: () => pending ? search({ ...filters, keyword: trimmed }) : refresh(),
  }
}
