import { expect, test } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import path from 'node:path'

// Exercise the actual built Shopify bundle, using the existing browser-test runner.
const assets = path.resolve(import.meta.dirname, '../../backend/public/shopify')
const report = included => ({
  store: { id: 1, name: 'SharkAds Testing', domain: 'fixture.myshopify.com', timezone: 'Asia/Manila' },
  orders: included ? 85 : 23, filters: { include_test_orders: included },
  order_counts: { regular: 23, test: 62, excluded_test: included ? 0 : 62 },
  revenue: [{ currency: 'USD', net_sales: included ? '170807.79' : '80640.99' }, { currency: 'EUR', net_sales: included ? '396' : '99' }, { currency: 'ILS', net_sales: '85999' }],
  trend: [{ date: '2026-11-25', revenue: { EUR: included ? '396' : '99' } }, { date: '2026-11-26', revenue: { USD: '-12345678.125', ILS: '85999' } }],
  range: { from: '2026-11-08', to: '2026-12-07' }, warnings: [],
  connection: { status: 'active', run: { status: 'completed', stage: 'done', records: 159 } },
  coverage: { complete: true, last_synced_at: '2026-12-07T14:32:10Z', test_orders_included: included },
  definitions: { orders: 'Non-cancelled placed orders include unpaid/COD.', revenue: 'Net merchandise sales exclude taxes and shipping.' },
})

async function openEmbedded(page, { expireFirstRead = false, linked = true, syncing = false } = {}) {
  const state = { linked, syncing }
  const manifest = JSON.parse(await readFile(path.join(assets, 'manifest.json'), 'utf8'))['src/main.jsx']
  await page.route('**/shopify/assets/*', async route => {
    const file = path.basename(new URL(route.request().url()).pathname)
    await route.fulfill({ body: await readFile(path.join(assets, 'assets', file)), contentType: file.endsWith('.css') ? 'text/css' : 'text/javascript' })
  })
  await page.route('**/embedded-preview', route => route.fulfill({ contentType: 'text/html', body: `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="shopify-registration" content="fixture">${manifest.css.map(css => `<link rel="stylesheet" href="/shopify/${css}">`).join('')}</head><body><div id="root"></div><script type="module" src="/shopify/${manifest.file}"></script></body></html>` }))
  await page.addInitScript(() => { window.shopify = { idToken: async () => 'synthetic-browser-token' } })
  let expired = false
  await page.route('**/api/shopify/embedded/**', route => {
    const url = new URL(route.request().url())
    if (expireFirstRead && !expired && url.pathname.endsWith('/report')) {
      expired = true
      return route.fulfill({ status: 401, headers: { 'X-Shopify-Token-Expired': '1' }, json: { message: 'invalid_identity' } })
    }
    if (url.pathname.endsWith('/link')) {
      state.linked = true
      return route.fulfill({ status: 204 })
    }
    const data = report(url.searchParams.get('include_test_orders') === '1')
    data.store.client_id = state.linked ? 15 : null
    if (state.syncing) data.connection.run = { status: 'running', stage: 'order', records: 789 }
    return route.fulfill({ json: url.pathname.endsWith('/session') ? { registration: { distribution: 'public' } } : url.pathname.endsWith('/privacy') ? [] : data })
  })
  await page.goto('/embedded-preview')
  await expect(page.getByRole('heading', { name: 'SharkAds Testing' })).toBeVisible()
  return state
}

test('merchant can reconcile both modes and recover a short-lived expired identity', async ({ page }) => {
  await openEmbedded(page, { expireFirstRead: true })
  await expect(page.getByText('62 test orders excluded from count')).toBeVisible()
  await expect(page.getByRole('alert')).toHaveCount(0)
  await expect(page.getByText('Records processed this sync')).toHaveCount(0)
  const metrics = page.getByRole('region', { name: 'Store metrics' })
  await expect(metrics.getByRole('term')).toHaveText(['EUR', 'ILS', 'USD'])
  await page.getByRole('checkbox', { name: 'Include test orders' }).check()
  await expect(metrics.getByText('85', { exact: true })).toBeVisible()
  await expect(page.getByText('Test orders included', { exact: true })).toBeVisible()
  await expect(metrics.getByText('396.00', { exact: true })).toBeVisible()
  await page.getByLabel('Reporting period').selectOption('last_7_days')
  await expect(page.getByRole('checkbox', { name: 'Include test orders' })).toBeChecked()
  await page.getByRole('checkbox', { name: 'Include test orders' }).uncheck()
  await expect(metrics.getByText('23', { exact: true })).toBeVisible()
  await expect(page.getByText('62 test orders excluded from count')).toBeVisible()
  await page.getByText('About these figures', { exact: true }).click()
  await expect(page.getByText(/Adjustments can relate to orders placed before this period/)).toBeVisible()
  await page.screenshot({ path: 'test-results/shopify-reporting-desktop.png', fullPage: true })
})

test('currency rows and controls fit a narrow embedded dashboard', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await openEmbedded(page)
  await expect(page.getByText('62 test orders excluded from count')).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  const cards = page.getByRole('region', { name: 'Store metrics' }).locator('article')
  const order = await cards.nth(0).boundingBox(), sales = await cards.nth(1).boundingBox()
  expect(sales.y).toBeGreaterThanOrEqual(order.y + order.height)
  await page.getByRole('checkbox', { name: 'Include test orders' }).check()
  await expect(page.getByText('Test orders included', { exact: true })).toBeVisible()
  await page.screenshot({ path: 'test-results/shopify-reporting-mobile.png', fullPage: true })
})

test('shows sync progress and only offers agency linking while the store is unlinked', async ({ page }) => {
  const state = await openEmbedded(page, { syncing: true, linked: false })
  await expect(page.getByRole('heading', { name: 'Importing orders and sales' })).toBeVisible()
  await expect(page.getByRole('status')).toContainText('789 orders processed in this sync')
  await expect(page.getByRole('heading', { name: 'Optional agency connection' })).toBeVisible()
  await page.getByLabel('Linking code').fill('a'.repeat(48))
  await page.getByLabel('I authorize this store to be linked using this code.').check()
  await page.getByRole('button', { name: 'Confirm connection' }).click()
  await expect(page.getByRole('heading', { name: 'Optional agency connection' })).toHaveCount(0)
  await page.screenshot({ path: 'test-results/shopify-sync-desktop.png', fullPage: true })
  state.linked = false
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')))
  await expect(page.getByRole('heading', { name: 'Optional agency connection' })).toBeVisible()
  await expect(page.getByLabel('Linking code')).toBeEmpty()
})
