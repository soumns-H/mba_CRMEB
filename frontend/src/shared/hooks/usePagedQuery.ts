import { useCallback, useEffect, useRef, useState } from 'react'
import { useRequest } from './useRequest'

interface PageInfo {
  page: number
  page_size: number
  total: number
}

function pageCount(data: PageInfo) {
  return Math.max(1, Math.ceil(data.total / data.page_size))
}

/** 表单草稿留在页面，翻页、刷新和调整每页条数只复用已提交的条件。 */
export function usePagedQuery<F, R extends PageInfo>(
  initialFilters: F,
  fetchPage: (filters: F, page: number, size: number, signal: AbortSignal) => Promise<R>,
) {
  const query = useRef({ filters: initialFilters, page: 1, size: 20 })
  const [submitted, setSubmitted] = useState<{ filters: F; page: number } | null>(null)
  const { data, loading, error, run } = useRequest(async (signal) => {
    const { filters, page, size } = query.current
    let response = await fetchPage(filters, page, size, signal)
    // 撤销会话等操作可能让当前页消失。最多补查一次，避免数据持续变化时循环请求。
    const lastPage = pageCount(response)
    if (!signal.aborted && response.page > lastPage) {
      response = await fetchPage(filters, lastPage, response.page_size, signal)
    }
    if (!signal.aborted) {
      query.current = { filters, page: response.page, size: response.page_size }
    }
    return response
  }, { immediate: false })

  const refresh = useCallback(() => {
    setSubmitted(query.current)
    return run()
  }, [run])

  useEffect(() => {
    if (submitted) return
    // StrictMode 首次挂载会重放 effect，清理前一次定时器可避免重复发送。
    const timer = setTimeout(refresh, 0)
    return () => clearTimeout(timer)
  }, [submitted, refresh])

  const search = useCallback((filters: F, size = query.current.size) => {
    query.current = { filters, page: 1, size }
    return refresh()
  }, [refresh])

  const goTo = useCallback((page: number) => {
    query.current = { ...query.current, page }
    return refresh()
  }, [refresh])

  const resize = useCallback((size: number) => search(query.current.filters, size), [search])

  const result = loading || error ? null : data
  return {
    result,
    loading: !submitted || loading,
    filters: submitted ? submitted.filters : initialFilters,
    page: result?.page ?? submitted?.page ?? 1,
    error: error ? `${error.message}${error.code ? `（${error.code}）` : ''}` : '',
    totalPages: result ? pageCount(result) : 1,
    search,
    goTo,
    resize,
    refresh,
  }
}
