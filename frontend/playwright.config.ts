import { defineConfig, devices } from '@playwright/test'

const baseURL = process.env.E2E_BASE_URL ?? 'http://127.0.0.1:5173'
const chromiumPath =
  process.env.E2E_CHROMIUM ??
  `${process.env.USERPROFILE}\\AppData\\Local\\ms-playwright\\chromium-1181\\chrome-win\\chrome.exe`

export default defineConfig({
  testDir: './e2e',
  timeout: 30_000,
  fullyParallel: false,
  workers: 1,
  retries: 0,
  reporter: [['list']],
  use: {
    baseURL,
    trace: 'retain-on-failure',
    launchOptions: { executablePath: chromiumPath },
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
  webServer: {
    command: 'npm run dev -- --port ' + (new URL(baseURL).port || '5173'),
    url: baseURL,
    reuseExistingServer: true,
    timeout: 60_000,
  },
})
