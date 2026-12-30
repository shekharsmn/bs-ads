import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import App from './App'
import { merchantApi } from './api'
vi.mock('./api', () => ({ merchantApi: vi.fn() }))
beforeEach(() => vi.clearAllMocks())
afterEach(() => vi.useRealTimers())
it('shows incomplete coverage alongside captured figures', async () => {
  merchantApi.mockImplementation(path => Promise.resolve(path === 'session' ? {} : {
    store: { name: 'Merchant store', timezone: 'Asia/Kolkata' }, orders: 3, revenue: [{ net_sales: '75.000000', currency: 'INR' }],
    connection: { status: 'active', run: { stage: 'import', records: 3 } }, coverage: { last_synced_at: null },
    warnings: ['Historical import is incomplete.'], range: { from: '2026-10-01', to: '2026-10-31' }, trend: [], definitions: { revenue: 'Net sales definition', orders: 'Placed orders definition' },
  }))
  render(<App/>); expect(await screen.findByText('Merchant store')).toBeInTheDocument(); expect(screen.getByText('Historical import is incomplete.')).toBeInTheDocument(); expect(screen.getByText('75.00')).toBeInTheDocument()
})
it('surfaces authentication failure without redirecting to agency SSO', async () => {
  merchantApi.mockRejectedValue(new Error('reconnect_required')); render(<App/>); expect(await screen.findByRole('alert')).toHaveTextContent('reconnect_required')
})

function report(included = false, overrides = {}) {
  return {
    store: { id: 1, name: 'Merchant store', timezone: 'Asia/Kolkata' }, orders: included ? 3 : 2,
    filters: { include_test_orders: included }, order_counts: { regular: 2, test: 1, excluded_test: included ? 0 : 1 },
    revenue: [{ net_sales: included ? '100.000000' : '75.000000', currency: 'INR' }],
    connection: { status: 'active', run: { status: 'completed', stage: 'done', records: 159 } },
    coverage: { complete: true, test_orders_included: included, last_synced_at: '2026-12-09T06:41:29Z' },
    warnings: [], range: { from: '2026-12-01', to: '2026-12-09' }, trend: [],
    definitions: { revenue: 'Net merchandise sales exclude shipping and taxes.', orders: 'Non-cancelled placed orders include unpaid/COD.' }, ...overrides,
  }
}
function mockReports(handler = path => report(new URLSearchParams(path.split('?')[1]).get('include_test_orders') === '1')) {
  merchantApi.mockImplementation(path => {
    if (path === 'session') return Promise.resolve({ registration: { distribution: 'public' } })
    if (path === 'privacy') return Promise.resolve([])
    if (path === 'refresh') return Promise.resolve({})
    return Promise.resolve().then(() => handler(path))
  })
}
it('uses the server default and preserves an explicit selection when dates change', async () => {
  mockReports(path => report(new URLSearchParams(path.split('?')[1]).get('include_test_orders') !== '0'))
  render(<App/>); await screen.findByText('100.00')
  expect(screen.getByRole('checkbox', { name: 'Include test orders' })).toBeChecked()
  expect(screen.queryByText('Records processed this sync')).not.toBeInTheDocument()
  expect(screen.getByText('About these figures').closest('details')).not.toHaveAttribute('open')
  fireEvent.click(screen.getByRole('checkbox', { name: 'Include test orders' }))
  await screen.findByText('75.00')
  fireEvent.change(screen.getByLabelText('Reporting period'), { target: { value: 'yesterday' } })
  await waitFor(() => expect(merchantApi).toHaveBeenCalledWith('report?period=yesterday&include_test_orders=0', expect.anything()))
  expect(screen.getByRole('checkbox', { name: 'Include test orders' })).not.toBeChecked()
})
it('ignores a late response for the previous mode and aborts its request', async () => {
  let finishOld, oldSignal
  mockReports(); render(<App/>); await screen.findByText('75.00')
  merchantApi.mockImplementation((path, options) => {
    if (path.includes('include_test_orders=1')) {
      oldSignal = options.signal
      return new Promise(resolve => { finishOld = resolve })
    }
    return Promise.resolve(report(false))
  })
  fireEvent.click(screen.getByRole('checkbox', { name: 'Include test orders' }))
  await waitFor(() => expect(finishOld).toBeDefined())
  expect(screen.getByText('Updating figures…')).toBeInTheDocument()
  expect(screen.getByText('1 test order excluded from count')).toBeInTheDocument()
  fireEvent.click(screen.getByRole('checkbox', { name: 'Include test orders' }))
  await waitFor(() => expect(oldSignal.aborted).toBe(true))
  await act(async () => finishOld(report(true)))
  expect(screen.getByText('75.00')).toBeInTheDocument()
  expect(screen.queryByText('100.00')).not.toBeInTheDocument()
})
it('keeps the last successful figures labelled correctly on error and allows retry', async () => {
  let fail = true
  mockReports(path => {
    if (!path.includes('include_test_orders=1')) return report(false)
    if (fail) throw new Error('Temporary store error')
    return report(true)
  })
  render(<App/>); await screen.findByText('75.00')
  fireEvent.click(screen.getByRole('checkbox', { name: 'Include test orders' }))
  expect(await screen.findByRole('alert')).toHaveTextContent('Temporary store error')
  expect(screen.getByText('1 test order excluded from count')).toBeInTheDocument()
  expect(screen.queryByText('Test orders included')).not.toBeInTheDocument()
  fail = false; fireEvent.click(screen.getByRole('button', { name: 'Retry report' }))
  await screen.findByText('100.00')
  expect(screen.getByText('Test orders included')).toBeInTheDocument()
})
it('sorts currency rows and applies display-only rounding to zero and negative values', async () => {
  mockReports(() => report(false, { revenue: [
    { currency: 'USD', net_sales: '12345678.125000' }, { currency: 'JPY', net_sales: '0.000000' }, { currency: 'KWD', net_sales: '-1.235000' },
  ] }))
  render(<App/>); await screen.findByText('1,23,45,678.13')
  const metrics = screen.getByRole('region', { name: 'Store metrics' })
  expect(within(metrics).getAllByRole('term').map(node => node.textContent)).toEqual(['JPY', 'KWD', 'USD'])
  expect(within(metrics).getByText('0.00')).toBeInTheDocument()
  expect(within(metrics).getByText('-1.24')).toBeInTheDocument()
})
it('keeps mode visible for empty data and resets a choice when the app instance changes', async () => {
  mockReports(() => report(false, { orders: 0, revenue: [], order_counts: { regular: 0, test: 0, excluded_test: 0 } }))
  const first = render(<App/>); await screen.findByText('Test orders excluded')
  expect(screen.getByText('No captured sales in this range.')).toBeInTheDocument()
  fireEvent.click(screen.getByRole('checkbox', { name: 'Include test orders' }))
  first.unmount(); render(<App/>); await screen.findByText('Test orders excluded')
  expect(screen.getByRole('checkbox', { name: 'Include test orders' })).not.toBeChecked()
})
it('refreshes on resume using the chosen mode', async () => {
  mockReports(); render(<App/>); await screen.findByText('75.00')
  fireEvent.click(screen.getByRole('checkbox', { name: 'Include test orders' })); await screen.findByText('100.00')
  await act(async () => document.dispatchEvent(new Event('visibilitychange')))
  expect(merchantApi).toHaveBeenLastCalledWith('report?period=last_30_days&include_test_orders=1', expect.anything())
})

it('hides agency linking for a connected store and restores it after unlink on poll', async () => {
  let clientId = 15
  mockReports(() => report(false, { store: { name: 'Merchant store', timezone: 'Asia/Kolkata', client_id: clientId } }))
  render(<App/>); await screen.findByText('75.00')
  expect(screen.queryByText('Optional agency connection')).not.toBeInTheDocument()
  clientId = null
  await act(async () => document.dispatchEvent(new Event('visibilitychange')))
  expect(await screen.findByText('Optional agency connection')).toBeInTheDocument()
})

it('clears the linking code and hides the form only after a successful link', async () => {
  let clientId = null, fail = true
  mockReports(() => report(false, { store: { name: 'Merchant store', timezone: 'Asia/Kolkata', client_id: clientId } }))
  const handler = merchantApi.getMockImplementation()
  merchantApi.mockImplementation((path, options) => {
    if (path !== 'link') return handler(path, options)
    if (fail) return Promise.reject(new Error('Linking code expired'))
    clientId = 15
    return Promise.resolve()
  })
  render(<App/>); await screen.findByText('Optional agency connection')
  fireEvent.change(screen.getByLabelText('Linking code'), { target: { value: 'a'.repeat(48) } })
  fireEvent.click(screen.getByLabelText('I authorize this store to be linked using this code.'))
  fireEvent.click(screen.getByRole('button', { name: 'Confirm connection' }))
  expect(await screen.findByRole('alert')).toHaveTextContent('Linking code expired')
  expect(screen.getByLabelText('Linking code')).toHaveValue('a'.repeat(48))
  fail = false
  fireEvent.click(screen.getByRole('button', { name: 'Confirm connection' }))
  await screen.findByText('Your store is connected to your agency.')
  expect(screen.queryByText('Optional agency connection')).not.toBeInTheDocument()
})

it('shows the actual import stage and count without estimating a completion percentage', async () => {
  mockReports(() => report(false, { connection: { status: 'active', run: { status: 'running', stage: 'poll', records: 0 } } }))
  render(<App/>); await screen.findByText('Shopify is preparing your export')
  expect(screen.getByRole('status')).toHaveTextContent('0 orders processed in this sync')
  expect(screen.queryByRole('progressbar')).not.toBeInTheDocument()
})
