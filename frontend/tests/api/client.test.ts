import { describe, expect, it, vi } from 'vitest'
import { createClient } from '../../src/shared/api/client'
import { NormalizedError } from '../../src/shared/api/errors'

const REQUEST_ID = '00000000-0000-4000-8000-000000000001'

function envelope(data: unknown, code = 'OK', message = '操作成功') {
  return { code, message, data, request_id: REQUEST_ID }
}

function jsonFetch(body: unknown, status = 200) {
  return async (): Promise<Response> =>
    new Response(JSON.stringify(body), {
      status,
      headers: {
        'Content-Type': 'application/json',
        'X-Request-Id': REQUEST_ID,
      },
    })
}

function makeClient(fetchImpl: typeof fetch, timeout = 1000) {
  return createClient({ baseUrl: '/api/v1', timeout, fetchImpl })
}

/** 永不 resolve 的 fetch，仅在 abort 时 reject —— 用于超时/取消用例 */
const hangingFetch: typeof fetch = (_input, init) =>
  new Promise<Response>((_resolve, reject) => {
    init?.signal?.addEventListener('abort', () => {
      reject(new DOMException('Aborted', 'AbortError'))
    })
  })

// ---------------------------------------------------------------------------
// F1 正常响应
// ---------------------------------------------------------------------------
describe('F1 正常响应', () => {
  it('返回 data 本身，而不是 envelope', async () => {
    const client = makeClient(jsonFetch(envelope({ app: 'management-system' })))

    const data = await client.get<{ app: string }>('/ping')

    expect(data).toEqual({ app: 'management-system' })
    expect(data).not.toHaveProperty('code')
    expect(data).not.toHaveProperty('request_id')
  })

  it('data 为 null 时原样返回 null', async () => {
    const client = makeClient(jsonFetch(envelope(null)))

    await expect(client.get('/noop')).resolves.toBeNull()
  })
})

// ---------------------------------------------------------------------------
// F2 业务错误
// ---------------------------------------------------------------------------
describe('F2 业务错误', () => {
  it('HTTP 200 + code !== OK → kind=business，透传 code/message/requestId', async () => {
    const client = makeClient(jsonFetch(envelope({ field: 'x' }, 'SYS_DEMO_FAIL', '演示业务失败')))

    await expect(client.get('/biz')).rejects.toMatchObject({
      kind: 'business',
      code: 'SYS_DEMO_FAIL',
      message: '演示业务失败',
      httpStatus: 200,
      requestId: REQUEST_ID,
      details: { field: 'x' },
    })
  })
})

// ---------------------------------------------------------------------------
// F3 HTTP 错误
// ---------------------------------------------------------------------------
describe('F3 HTTP 错误', () => {
  it('503 保留 code / requestId / details（健康检查依赖这条）', async () => {
    const payload = {
      status: 'down',
      checks: {
        mysql: { status: 'down', latency_ms: 2136, error_code: 'DB_CONNECT_FAILED' },
        redis: { status: 'up', latency_ms: 25 },
      },
    }

    const client = makeClient(
      jsonFetch(envelope(payload, 'COMMON_DEPENDENCY_UNAVAILABLE', '服务暂时不可用，请稍后重试'), 503),
    )

    await expect(client.get('/health')).rejects.toMatchObject({
      kind: 'http',
      code: 'COMMON_DEPENDENCY_UNAVAILABLE',
      httpStatus: 503,
      requestId: REQUEST_ID,
      details: payload,
    })
  })

  it('404 同样保留后端 code', async () => {
    const client = makeClient(jsonFetch(envelope(null, 'COMMON_NOT_FOUND', '资源不存在'), 404))

    await expect(client.get('/nope')).rejects.toMatchObject({
      kind: 'http',
      code: 'COMMON_NOT_FOUND',
      httpStatus: 404,
    })
  })
})

// ---------------------------------------------------------------------------
// F4 超时与主动取消
// ---------------------------------------------------------------------------
describe('F4 超时与主动取消', () => {
  it('内部超时 → kind=timeout / code=TIMEOUT', async () => {
    const client = makeClient(hangingFetch, 20)

    await expect(client.get('/slow')).rejects.toMatchObject({
      kind: 'timeout',
      code: 'TIMEOUT',
    })
  })

  it('外部取消 → kind=abort / code=ABORTED', async () => {
    const client = makeClient(hangingFetch, 5000)
    const controller = new AbortController()

    const pending = client.get('/slow', { signal: controller.signal })
    controller.abort()

    await expect(pending).rejects.toMatchObject({ kind: 'abort', code: 'ABORTED' })
  })

  it('请求发起前 signal 已取消 → 仍判 abort，不漏判成 timeout', async () => {
    const client = makeClient(hangingFetch, 20)
    const controller = new AbortController()
    controller.abort()

    await expect(client.get('/slow', { signal: controller.signal })).rejects.toMatchObject({
      kind: 'abort',
      code: 'ABORTED',
    })
  })
})

// ---------------------------------------------------------------------------
// F5 网络错误与 unknown 兜底
// ---------------------------------------------------------------------------
describe('F5 网络错误与 unknown 兜底', () => {
  it('fetch 自身 reject → kind=network', async () => {
    const client = makeClient(async () => {
      throw new TypeError('Failed to fetch')
    })

    await expect(client.get('/x')).rejects.toMatchObject({
      kind: 'network',
      code: 'NETWORK_ERROR',
    })
  })

  it('序列化阶段抛错（BigInt）→ kind=unknown 兜底，不漏原始错误', async () => {
    const client = makeClient(jsonFetch(envelope({ ok: true })))

    await expect(client.post('/x', { body: { big: BigInt(1) } })).rejects.toMatchObject({
      kind: 'unknown',
      code: 'UNKNOWN_ERROR',
    })
  })
})

// ---------------------------------------------------------------------------
// F6 解析失败与 envelope 结构校验
// ---------------------------------------------------------------------------
describe('F6 解析失败与 envelope 校验', () => {
  const htmlFetch = async (): Promise<Response> =>
    new Response('<html>oops</html>', { status: 200, headers: { 'Content-Type': 'text/html' } })

  const rawJsonFetch = (text: string, status = 200) => async (): Promise<Response> =>
    new Response(text, { status, headers: { 'Content-Type': 'application/json' } })

  it('2xx 返回 HTML → parse', async () => {
    await expect(makeClient(htmlFetch).get('/x')).rejects.toMatchObject({
      kind: 'parse',
      code: 'PARSE_ERROR',
    })
  })

  it('2xx 返回非法 JSON → parse', async () => {
    await expect(makeClient(rawJsonFetch('{not json')).get('/x')).rejects.toMatchObject({
      kind: 'parse',
    })
  })

  it('2xx 缺少契约字段 → parse', async () => {
    await expect(
      makeClient(rawJsonFetch(JSON.stringify({ code: 'OK', message: 'ok' }))).get('/x'),
    ).rejects.toMatchObject({ kind: 'parse' })
  })

  it('2xx 的 data 是数组 → 拒绝（顶层 data 只能是对象或 null）', async () => {
    const broken = { code: 'OK', message: 'ok', data: [1, 2], request_id: REQUEST_ID }

    await expect(makeClient(rawJsonFetch(JSON.stringify(broken))).get('/list')).rejects.toMatchObject({
      kind: 'parse',
      code: 'PARSE_ERROR',
    })
  })

  it('非 2xx 且响应不是 JSON → parse（而不是 http）', async () => {
    await expect(makeClient(htmlFetch).get('/x')).rejects.toMatchObject({ kind: 'parse' })
  })
})

// ---------------------------------------------------------------------------
// F7 Hook 机制
// ---------------------------------------------------------------------------
describe('F7 Hook 机制', () => {
  it('请求 hook 在 body 序列化之后执行；响应 hook 拿到 Response；ErrorHook 只观察', async () => {
    const order: string[] = []
    const seen: { body?: string; auth?: string; url?: string } = {}

    let capturedUrl = ''

    const fetchImpl: typeof fetch = async (input, init) => {
      capturedUrl = String(input)
      order.push('fetch')

      expect(init?.body).toBe(JSON.stringify({ name: 'x' }))

      return new Response(JSON.stringify(envelope({ ok: true })), {
        status: 200,
        headers: { 'Content-Type': 'application/json', 'X-Request-Id': REQUEST_ID },
      })
    }

    const client = createClient({
      baseUrl: '/api/v1',
      fetchImpl,
      hooks: {
        request: [
          (ctx) => {
            // 关键：此时 body 已经是字符串，query 已经算好
            seen.body = ctx.body
            seen.url = ctx.url
            order.push('request-hook')
            ctx.headers['Authorization'] = 'Bearer test'
            seen.auth = ctx.headers.Authorization
          },
        ],
        response: [
          (res) => {
            order.push(`response-hook:${res.status}`)
            throw new Error('响应 hook 抛错不应影响结果')
          },
        ],
        error: [
          () => {
            order.push('error-hook')
            throw new Error('错误 hook 抛错不应覆盖原错误')
          },
        ],
      },
    })

    const data = await client.post<{ ok: boolean }>('/thing', {
      body: { name: 'x' },
      query: { page: 2, tag: ['a', 'b'] },
    })

    expect(data).toEqual({ ok: true })
    expect(seen.body).toBe(JSON.stringify({ name: 'x' }))
    expect(seen.auth).toBe('Bearer test')
    expect(capturedUrl).toBe('/api/v1/thing?page=2&tag=a&tag=b')
    expect(order).toEqual(['request-hook', 'fetch', 'response-hook:200'])
  })

  it('ErrorHook 观察到的原始错误不被 hook 抛错覆盖', async () => {
    const observed: string[] = []

    const client = createClient({
      baseUrl: '/api/v1',
      fetchImpl: jsonFetch(envelope(null, 'SYS_FAIL', '失败'), 400),
      hooks: {
        error: [
          (err) => {
            observed.push(`${err.kind}:${err.code}`)
            throw new Error('observer crash')
          },
        ],
      },
    })

    await expect(client.get('/x')).rejects.toMatchObject({
      kind: 'http',
      code: 'SYS_FAIL',
    })

    expect(observed).toEqual(['http:SYS_FAIL'])
  })

  it('非安全 HTTP 环境没有 randomUUID 时仍能发送请求并生成独立的 UUID v4', async () => {
    const ids: string[] = []
    const client = makeClient(async (_url, init) => {
      ids.push(new Headers(init?.headers).get('X-Request-Id') ?? '')
      return jsonFetch(envelope(null))()
    })
    vi.stubGlobal('crypto', { getRandomValues: globalThis.crypto.getRandomValues.bind(globalThis.crypto) })
    try {
      await client.post('/auth/refresh', { body: {} })
      await client.get('/auth/me')
      expect(new Set(ids).size).toBe(2)
      for (const id of ids) expect(id).toMatch(/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/)
    } finally {
      vi.unstubAllGlobals()
    }
  })

  it('浏览器没有随机源时交由服务器生成请求编号', async () => {
    vi.stubGlobal('crypto', undefined)
    try {
      await expect(makeClient(jsonFetch(envelope(null))).get('/auth/me')).resolves.toBeNull()
    } finally {
      vi.unstubAllGlobals()
    }
  })

  it('默认钩子注入 X-Request-Id 与 Content-Type', async () => {
    let headers: Record<string, string> = {}

    const client = createClient({
      baseUrl: '/api/v1',
      fetchImpl: async (_input, init) => {
        headers = init?.headers as Record<string, string>

        return new Response(JSON.stringify(envelope({ ok: true })), {
          status: 200,
          headers: { 'Content-Type': 'application/json', 'X-Request-Id': REQUEST_ID },
        })
      },
    })

    await client.post('/x', { body: { a: 1 } })

    expect(headers['X-Request-Id']).toMatch(/^[0-9a-f-]{36}$/)
    expect(headers['Content-Type']).toBe('application/json')
  })
})

// ---------------------------------------------------------------------------
// 其它：DEV 下 request_id 不一致只告警、不阻断
// ---------------------------------------------------------------------------
describe('request_id 一致性', () => {
  it('响应头与 body 不一致时只 warn，不影响结果', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)

    const client = makeClient(async () =>
      new Response(JSON.stringify(envelope({ ok: true })), {
        status: 200,
        headers: { 'Content-Type': 'application/json', 'X-Request-Id': 'different-id' },
      }),
    )

    await expect(client.get('/x')).resolves.toEqual({ ok: true })
    expect(warn).toHaveBeenCalled()

    warn.mockRestore()
  })
})

// ---------------------------------------------------------------------------
// 守护：错误类型是 NormalizedError 而不是原生 Error
// ---------------------------------------------------------------------------
describe('错误类型', () => {
  it('所有失败路径都归一为 NormalizedError', async () => {
    const client = makeClient(jsonFetch(envelope(null, 'X'), 500))

    await expect(client.get('/x')).rejects.toBeInstanceOf(NormalizedError)
  })
})
