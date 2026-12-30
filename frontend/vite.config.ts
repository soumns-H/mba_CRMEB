import react from '@vitejs/plugin-react'
import { loadEnv } from 'vite'
// 从 vitest/config 导入，才能拿到 `test` 字段的类型
import { defineConfig } from 'vitest/config'

// https://vite.dev/config/
export default defineConfig(({ mode }) => ({
  plugins: [react()],

  server: {
    // Vite 8 默认绑定 localhost（解析到 ::1），不显式指定会导致 127.0.0.1 打不开
    host: '127.0.0.1',
    port: 5173,
    // 端口被占用时直接失败，不静默换端口——否则所有验收都会对不上端口号
    strictPort: true,
    proxy: {
      '/api': {
        target: loadEnv(mode, process.cwd(), 'API_PROXY_').API_PROXY_TARGET || 'http://127.0.0.1:8000',
        changeOrigin: true,
        // 不做 rewrite：后端路由自带 /api 前缀
      },
    },
  },

  // B3 正式用例；hooks 测试需要 DOM，用文件级 @vitest-environment jsdom 覆盖
  test: {
    environment: 'node',
    include: ['tests/**/*.test.{ts,tsx}'],
  },
}))
