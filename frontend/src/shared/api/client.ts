import { env } from '../config/env'
import type { ApiEnvelope } from './contracts'
import { ErrorCode, NormalizedError } from './errors'

export type HttpMethod = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'

export type QueryValue =
  | string
  | number
  | boolean
  | null
  | undefined
  | Array<string | number>

export type QueryParams = Record<string, QueryValue>

export interface RequestOptions {
  method?: HttpMethod
  /** 覆盖 client 默认 baseUrl（T01 的 /api/health 就靠它绕开 /api/v1） */
  baseUrl?: string
  query?: QueryParams
  body?: unknown
  timeout?: number
  signal?: AbortSignal
  headers?: Record<string, string>
}

/**
 * 请求上下文。
 *
 * 关键约定：hooks 执行时 `body` 已经是序列化后的字符串、`queryString` 已经算好，
 * 因此 hook 能直接看到"将要发送的内容"，而不是还要再序列化一次。
 */
export interface RequestContext {
  path: string
  /** 由 baseUrl hook 最终填入 */
  url: string
  baseUrl: string
  queryString: string
  method: HttpMethod
  headers: Record<string, string>
  body?: string
  timeout: number
  signal?: AbortSignal
}

/** 请求 hook：可以修改并返回 ctx（返回 undefined 表示就地修改） */
export type RequestHook = (ctx: RequestContext) => RequestContext | void
/** 响应 hook：只读观察 */
export type ResponseHook = (res: Response, ctx: RequestContext) => void
/**
 * 错误 hook：只读观察 / 记录 / 上报，**不负责重试**。
 * T05 的 refresh + 单次重试由后续认证请求协调层实现，不塞进这里。
 */
export type ErrorHook = (err: NormalizedError, ctx: RequestContext) => void

export interface ClientHooks {
  request?: RequestHook[]
  response?: ResponseHook[]
  error?: ErrorHook[]
}

export interface ClientOptions {
  baseUrl: string
  timeout?: number
  hooks?: ClientHooks
  /** 便于测试注入；默认用全局 fetch */
  fetchImpl?: typeof fetch
}

export interface ApiClient {
  request<T>(path: string, options?: RequestOptions): Promise<T>
  get<T>(path: string, options?: RequestOptions): Promise<T>
  post<T>(path: string, options?: RequestOptions): Promise<T>
  put<T>(path: string, options?: RequestOptions): Promise<T>
  del<T>(path: string, options?: RequestOptions): Promise<T>
}

const DEFAULT_TIMEOUT_MS = 15000

// ---------------------------------------------------------------------------
// URL / query / body 规范化（在 hooks 之前完成）
// ---------------------------------------------------------------------------

function joinUrl(baseUrl: string, path: string): string {
  if (/^https?:\/\//i.test(path)) {
    return path
  }

  const base = baseUrl.replace(/\/+$/, '')
  const tail = path.replace(/^\/+/, '')

  if (tail === '') {
    return base === '' ? '/' : base
  }

  return base === '' ? `/${tail}` : `${base}/${tail}`
}

function serializeQuery(query: QueryParams | undefined): string {
  if (!query) {
    return ''
  }

  const params = new URLSearchParams()

  for (const [key, value] of Object.entries(query)) {
    if (value === undefined || value === null) {
      continue
    }

    if (Array.isArray(value)) {
      value.forEach((item) => params.append(key, String(item)))
      continue
    }

    params.append(key, String(value))
  }

  return params.toString()
}

function serializeBody(body: unknown): string | undefined {
  if (body === undefined) {
    return undefined
  }

  return JSON.stringify(body)
}

// ---------------------------------------------------------------------------
// 默认请求 hook（顺序固定：baseUrl → requestId → contentType）
// ---------------------------------------------------------------------------

const baseUrlHook: RequestHook = (ctx) => {
  const query = ctx.queryString === '' ? '' : `?${ctx.queryString}`
  ctx.url = `${joinUrl(ctx.baseUrl, ctx.path)}${query}`
}

const requestIdHook: RequestHook = (ctx) => {
  const rng = globalThis.crypto
  if (typeof rng?.randomUUID === 'function') {
    ctx.headers['X-Request-Id'] = rng.randomUUID()
    return
  }

  // HTTP 站点可能没有 randomUUID。使用随机字节生成 UUID v4，缺少随机源时由后端补齐。
  if (typeof rng?.getRandomValues !== 'function') return
  const bytes = rng.getRandomValues(new Uint8Array(16))
  bytes[6] = (bytes[6] & 0x0f) | 0x40
  bytes[8] = (bytes[8] & 0x3f) | 0x80
  const hex = Array.from(bytes, value => value.toString(16).padStart(2, '0')).join('')
  ctx.headers['X-Request-Id'] = [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-')
}

const contentTypeHook: RequestHook = (ctx) => {
  // ctx.body 此时已是序列化后的字符串，判断才准确
  if (ctx.body !== undefined && ctx.headers['Content-Type'] === undefined) {
    ctx.headers['Content-Type'] = 'application/json'
  }
}

const DEFAULT_REQUEST_HOOKS: RequestHook[] = [baseUrlHook, requestIdHook, contentTypeHook]

// ---------------------------------------------------------------------------
// envelope 校验（前端也验，不信任网络）
// ---------------------------------------------------------------------------

function isEnvelope(value: unknown): value is ApiEnvelope {
  if (typeof value !== 'object' || value === null) {
    return false
  }

  const obj = value as Record<string, unknown>

  const dataOk =
    obj.data === null ||
    (typeof obj.data === 'object' && obj.data !== null && !Array.isArray(obj.data))

  return (
    typeof obj.code === 'string' &&
    typeof obj.message === 'string' &&
    typeof obj.request_id === 'string' &&
    'data' in obj &&
    dataOk
  )
}

// ---------------------------------------------------------------------------
// client 工厂
// ---------------------------------------------------------------------------

export function createClient(options: ClientOptions): ApiClient {
  const defaultBaseUrl = options.baseUrl
  const defaultTimeout = options.timeout ?? DEFAULT_TIMEOUT_MS
  const fetchImpl: typeof fetch = options.fetchImpl ?? ((input, init) => fetch(input, init))

  const requestHooks: RequestHook[] = [
    ...DEFAULT_REQUEST_HOOKS,
    ...(options.hooks?.request ?? []),
  ]
  const responseHooks: ResponseHook[] = [...(options.hooks?.response ?? [])]
  const errorHooks: ErrorHook[] = [...(options.hooks?.error ?? [])]

  /** hook 抛错不得覆盖原始错误，也不得影响主流程 */
  function notifyErrorHooks(err: NormalizedError, ctx: RequestContext): void {
    for (const hook of errorHooks) {
      try {
        hook(err, ctx)
      } catch {
        // 静默：观察者出问题不能改变请求结果
      }
    }
  }

  function notifyResponseHooks(res: Response, ctx: RequestContext): void {
    for (const hook of responseHooks) {
      try {
        hook(res, ctx)
      } catch {
        // 同上
      }
    }
  }

  function buildContext(path: string, opts: RequestOptions): RequestContext {
    const method = opts.method ?? 'GET'

    // 规范化顺序：query 与 body 在任何 hook 之前完成
    const queryString = serializeQuery(opts.query)
    const body = method === 'GET' ? undefined : serializeBody(opts.body)

    return {
      path,
      url: '',
      baseUrl: opts.baseUrl ?? defaultBaseUrl,
      queryString,
      method,
      headers: { ...(opts.headers ?? {}) },
      body,
      timeout: opts.timeout ?? defaultTimeout,
      signal: opts.signal,
    }
  }

  async function execute<T>(ctx: RequestContext): Promise<T> {
    for (const hook of requestHooks) {
      const next = hook(ctx)
      if (next) {
        ctx = next
      }
    }

    // 首次触发原因优先：先到者写死，后续原因不得覆盖。
    // 用对象属性承载而不是局部 let ——TS 的控制流分析看不到回调里的赋值，
    // 会把这个 let 收窄成初始值类型，导致下面的 'timeout' 比较被判为无交集。
    const abortState: { cause: 'timeout' | 'abort' | null } = {
      cause: ctx.signal?.aborted ? 'abort' : null,
    }

    const controller = new AbortController()

    const onExternalAbort = (): void => {
      if (abortState.cause === null) {
        abortState.cause = 'abort'
      }
      controller.abort()
    }

    if (ctx.signal) {
      ctx.signal.addEventListener('abort', onExternalAbort, { once: true })
    }

    const timer = setTimeout(() => {
      if (abortState.cause === null) {
        abortState.cause = 'timeout'
      }
      controller.abort()
    }, ctx.timeout)

    let res: Response

    try {
      res = await fetchImpl(ctx.url, {
        method: ctx.method,
        headers: { ...ctx.headers },
        body: ctx.body,
        signal: controller.signal,
        credentials: 'same-origin',
        cache: 'no-store',
      })
    } catch (cause) {
      const resolvedCause = abortState.cause

      if (resolvedCause !== null) {
        const timedOut = resolvedCause === 'timeout'
        throw new NormalizedError({
          kind: timedOut ? 'timeout' : 'abort',
          code: timedOut ? ErrorCode.TIMEOUT : ErrorCode.ABORTED,
          message: timedOut ? `请求超时（${ctx.timeout}ms）` : '请求已取消',
          cause,
        })
      }

      throw new NormalizedError({
        kind: 'network',
        code: ErrorCode.NETWORK,
        message: '网络连接失败，请检查后端是否已启动',
        cause,
      })
    } finally {
      clearTimeout(timer)
      ctx.signal?.removeEventListener('abort', onExternalAbort)
    }

    const httpStatus = res.status
    const headerRequestId = res.headers.get('X-Request-Id') ?? undefined

    let parsed: unknown = null
    const text = await res.text()
    let jsonParsed = true

    if (text !== '') {
      try {
        parsed = JSON.parse(text)
      } catch {
        jsonParsed = false
      }
    }

    const envelope = isEnvelope(parsed) ? parsed : null

    if (env.isDev && envelope && headerRequestId && envelope.request_id !== headerRequestId) {
      console.warn('[api] body.request_id 与响应头不一致', {
        header: headerRequestId,
        body: envelope.request_id,
      })
    }

    notifyResponseHooks(res, ctx)

    // 非 2xx：优先保留合法 envelope 的业务信息与 data（健康检查 503 就靠这条展示真实故障）
    if (!res.ok) {
      if (envelope) {
        throw new NormalizedError({
          kind: 'http',
          code: envelope.code,
          message: envelope.message,
          httpStatus,
          requestId: headerRequestId ?? envelope.request_id,
          details: envelope.data ?? undefined,
        })
      }

      throw new NormalizedError({
        kind: 'parse',
        code: ErrorCode.PARSE,
        message: `HTTP ${httpStatus}：响应不是合法的 JSON 契约`,
        httpStatus,
        requestId: headerRequestId,
      })
    }

    // 2xx 但内容不是契约
    if (!jsonParsed || envelope === null) {
      throw new NormalizedError({
        kind: 'parse',
        code: ErrorCode.PARSE,
        message: '响应不是合法的 JSON 契约',
        httpStatus,
        requestId: headerRequestId,
      })
    }

    // 2xx 但业务码非 OK
    if (envelope.code !== 'OK') {
      throw new NormalizedError({
        kind: 'business',
        code: envelope.code,
        message: envelope.message,
        httpStatus,
        requestId: headerRequestId ?? envelope.request_id,
        details: envelope.data ?? undefined,
      })
    }

    return envelope.data as T
  }

  async function request<T>(path: string, opts: RequestOptions = {}): Promise<T> {
    // ctx 放在 try 内构造：body 序列化（如循环引用、BigInt）失败也要走归一化，
    // 否则会漏出一个未归一化的原始错误，unknown 兜底分支就永远不可达。
    let ctx: RequestContext | null = null

    try {
      ctx = buildContext(path, opts)

      return await execute<T>(ctx)
    } catch (error) {
      const normalized =
        error instanceof NormalizedError
          ? error
          : new NormalizedError({
              kind: 'unknown',
              code: ErrorCode.UNKNOWN,
              message: '未知错误',
              cause: error,
            })

      if (ctx !== null) {
        notifyErrorHooks(normalized, ctx)
      }

      throw normalized
    }
  }

  return {
    request,
    get: <T>(path: string, opts: RequestOptions = {}) => request<T>(path, { ...opts, method: 'GET' }),
    post: <T>(path: string, opts: RequestOptions = {}) => request<T>(path, { ...opts, method: 'POST' }),
    put: <T>(path: string, opts: RequestOptions = {}) => request<T>(path, { ...opts, method: 'PUT' }),
    del: <T>(path: string, opts: RequestOptions = {}) => request<T>(path, { ...opts, method: 'DELETE' }),
  }
}
