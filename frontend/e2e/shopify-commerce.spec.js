import { expect, test } from '@playwright/test'

const report = {
  store: { id: 1, client_id: 7, name: 'Acme Shopify', timezone: 'Asia/Kolkata', currency: 'INR' },
  orders: 8, revenue: [{ net_sales: '900.000000', currency: 'INR' }], trend: [],
  connection: { status: 'active' }, coverage: { complete: false, last_synced_at: null },
  range: { from: '2026-10-01', to: '2026-10-31' }, warnings: ['Historical import is incomplete.'],
  definitions: { revenue: 'Net merchandise sales exclude shipping and taxes.', orders: 'Placed orders include unpaid/COD.' },
}

test('Shopify reporting is available in client Connections only', async ({ page }) => {
  await page.route('**/api/**', route => {
    const path = new URL(route.request().url()).pathname
    const json = path === '/api/me' ? { user: { id: 1, name: 'Operator', role: 'viewer' }, features: { shopify: true } }
      : path === '/api/performance/accounts' ? { accounts: [] }
      : path === '/api/connections' ? []
      : path === '/api/clients/7' ? { id: 7, name: 'Acme', objective: 'ecommerce', ad_accounts: [] }
      : path === '/api/clients/7/shopify/report' ? report
      : path === '/api/clients/7/shopify' ? { store: report.store, registrations: [] } : {}
    return route.fulfill({ json })
  })
  await page.goto('/command-center')
  await expect(page.getByRole('heading', { name: 'No connected ad accounts yet.' })).toBeVisible()
  await expect(page.getByRole('region', { name: 'Shopify store performance' })).toHaveCount(0)
  await page.goto('/clients/7?tab=connections')
  await expect(page.getByRole('heading', { name: 'Shopify', exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Connections', exact: true })).toHaveClass('active')
  await expect(page.getByRole('button', { name: 'Commerce', exact: true })).toHaveCount(0)
  await expect(page.getByText('Historical import is incomplete.')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Generate linking code' })).toHaveCount(0)
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(page.getByRole('heading', { name: 'Shopify', exact: true })).toBeVisible()
})

test('public Shopify connection displays a compact copyable code at desktop and mobile widths', async ({ page, context }) => {
  const token = 'a'.repeat(48)
  await page.route('**/sanctum/csrf-cookie', route => route.fulfill({ status: 204 }))
  await context.route('**/shopify-install-fixture', route => route.fulfill({ body: '<h1>Shopify installation</h1>', contentType: 'text/html' }))
  await page.route('**/api/**', route => {
    const path = new URL(route.request().url()).pathname
    const json = path === '/api/me' ? { user: { id: 1, name: 'Operator', role: 'admin' }, features: { shopify: true } }
      : path === '/api/performance/accounts' ? { accounts: [] }
      : path === '/api/connections' ? []
      : path === '/api/clients/15' ? { id: 15, name: 'Shopify test client', objective: 'ecommerce', ad_accounts: [] }
      : path === '/api/clients/15/shopify' ? { store: null, registrations: [] }
      : path === '/api/clients/15/shopify/connect' ? { url: 'http://127.0.0.1:4173/shopify-install-fixture', token, expires_in: 900 }
      : path === '/api/clients/15/shopify/link' ? { token: 'b'.repeat(48), expires_in: 900 } : {}
    return route.fulfill({ json })
  })
  await page.setViewportSize({ width: 1280, height: 900 })
  await page.goto('/clients/15?tab=connections')
  await expect(page.getByRole('button', { name: 'Connect Shopify' })).toBeEnabled()
  const newTab = context.waitForEvent('page')
  await page.getByRole('button', { name: 'Connect Shopify' }).click()
  const shopify = await newTab
  await expect(shopify.getByRole('heading', { name: 'Shopify installation' })).toBeVisible()
  await expect(page.getByLabel('Linking code')).toHaveValue(token)
  await expect(page.getByRole('button', { name: 'Copy code' })).toBeVisible()
  await page.getByRole('button', { name: 'Generate new code' }).click()
  await expect(page.getByLabel('Linking code')).toHaveValue('b'.repeat(48))
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(page.getByRole('button', { name: 'Copy code' })).toBeVisible()
  const panel = await page.getByRole('region', { name: 'Shopify connection' }).boundingBox()
  expect(panel.x).toBeGreaterThanOrEqual(0)
  expect(panel.x + panel.width).toBeLessThanOrEqual(391)
  await expect(page.getByRole('button', { name: 'Generate new code' })).toBeVisible()
  await shopify.close()
})
