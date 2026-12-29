import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import CommercePanel from './CommercePanel'

const { api, auth } = vi.hoisted(() => ({ api: { getShopifyConnection: vi.fn(), getShopifyReport: vi.fn(), connectShopify: vi.fn(), generateShopifyLink: vi.fn() }, auth: { user: { role: 'viewer' }, features: { shopify: true } } }))
vi.mock('../api/client', () => ({ api }))
vi.mock('../context/AuthContext', () => ({ useAuth: () => auth }))
function mount(ui) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return { ...render(ui, { wrapper: ({ children }) => <QueryClientProvider client={queryClient}><MemoryRouter>{children}</MemoryRouter></QueryClientProvider> }), queryClient }
}
beforeEach(() => { vi.clearAllMocks(); auth.features.shopify = true; auth.user.role = 'viewer' })
afterEach(() => { cleanup(); vi.restoreAllMocks() })
describe('Shopify reporting boundaries', () => {
  it('does not fetch Shopify data when disabled', () => {
    auth.features.shopify = false; mount(<CommercePanel clientId="2"/>); expect(api.getShopifyConnection).not.toHaveBeenCalled(); expect(api.getShopifyReport).not.toHaveBeenCalled()
  })
  it('shows disconnected state without exposing admin setup to viewers', async () => {
    api.getShopifyConnection.mockResolvedValue({ data: { store: null, registrations: [] } }); api.getShopifyReport.mockResolvedValue({ data: { store: null } })
    mount(<CommercePanel clientId="2"/>); expect(await screen.findByText('Not connected')).toBeInTheDocument(); expect(screen.queryByText('Generate linking code')).not.toBeInTheDocument()
  })
  it('offers only Connect Shopify to a disconnected administrator', async () => {
    auth.user.role = 'admin'
    api.getShopifyConnection.mockResolvedValue({ data: { store: null, registrations: [] } }); api.getShopifyReport.mockResolvedValue({ data: { store: null } })
    mount(<CommercePanel clientId="2"/>);
    expect(await screen.findByRole('button', { name: 'Connect Shopify' })).toBeInTheDocument()
    expect(screen.queryByText('App registration')).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Shopify client secret')).not.toBeInTheDocument()
    expect(screen.queryByText('No Shopify store is connected.')).not.toBeInTheDocument()
    expect(screen.queryByRole('combobox', { name: 'Period' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Generate linking code' })).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Replace connected store')).not.toBeInTheDocument()
  })
  it('shows a failed fetch as an error rather than zero sales', async () => {
    api.getShopifyConnection.mockRejectedValue(new Error('offline')); api.getShopifyReport.mockResolvedValue({ data: { store: null } }); mount(<CommercePanel clientId="2"/>); expect(await screen.findByRole('alert')).toHaveTextContent('could not be loaded')
  })
  it('keeps custom date controls visible and only requests valid ranges', async () => {
    const store = { id: 1, name: 'Fixture store', timezone: 'UTC' }
    api.getShopifyConnection.mockResolvedValue({ data: { store } })
    api.getShopifyReport.mockResolvedValue({ data: { store, orders: 1, revenue: [], trend: [], range: { from: '2026-11-01', to: '2026-11-07' }, warnings: [] } })
    mount(<CommercePanel clientId="2"/>)
    await screen.findByText('Orders')
    fireEvent.change(screen.getByRole('combobox', { name: 'Period' }), { target: { value: 'custom' } })
    fireEvent.change(screen.getByLabelText('From'), { target: { value: '2026-11-03' } })
    fireEvent.change(screen.getByLabelText('To'), { target: { value: '2026-11-02' } })
    expect(screen.getByRole('alert')).toHaveTextContent('end date must be on or after')
    expect(api.getShopifyReport).toHaveBeenCalledTimes(1)
    fireEvent.change(screen.getByLabelText('To'), { target: { value: '2026-11-04' } })
    await waitFor(() => expect(api.getShopifyReport).toHaveBeenLastCalledWith('2', { period: 'custom', from: '2026-11-03', to: '2026-11-04' }))
    expect(await screen.findByText('Orders')).toBeInTheDocument()
  })
  it('opens a new tab immediately and navigates it after connection setup', async () => {
    auth.user.role = 'admin'
    api.getShopifyConnection.mockResolvedValue({ data: { store: null } }); api.getShopifyReport.mockResolvedValue({ data: { store: null } })
    let resolve
    api.connectShopify.mockReturnValue(new Promise(done => { resolve = done }))
    const tab = { opener: window, location: { replace: vi.fn() }, close: vi.fn() }
    const open = vi.spyOn(window, 'open').mockReturnValue(tab)
    mount(<CommercePanel clientId="2"/>)
    await screen.findByText('Not connected')
    fireEvent.click(screen.getByRole('button', { name: 'Connect Shopify' }))
    expect(open).toHaveBeenCalledWith('about:blank', '_blank')
    expect(tab.opener).toBeNull()
    expect(tab.location.replace).not.toHaveBeenCalled()
    resolve({ data: { url: 'https://admin.shopify.com/store/test/apps/sharkads' } })
    await waitFor(() => expect(tab.location.replace).toHaveBeenCalledWith('https://admin.shopify.com/store/test/apps/sharkads'))
    expect(tab.close).not.toHaveBeenCalled()
  })
  it('closes the new tab and shows the existing error when setup fails', async () => {
    auth.user.role = 'admin'
    api.getShopifyConnection.mockResolvedValue({ data: { store: null } }); api.getShopifyReport.mockResolvedValue({ data: { store: null } })
    api.connectShopify.mockRejectedValue({ response: { data: { message: 'Shopify setup is incomplete.' } } })
    const tab = { opener: window, location: { replace: vi.fn() }, close: vi.fn() }
    vi.spyOn(window, 'open').mockReturnValue(tab)
    mount(<CommercePanel clientId="2"/>)
    await screen.findByText('Not connected')
    fireEvent.click(screen.getByRole('button', { name: 'Connect Shopify' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Shopify setup is incomplete.')
    expect(tab.close).toHaveBeenCalled()
    expect(tab.location.replace).not.toHaveBeenCalled()
  })

  it('displays and copies the public app code, and regenerates it without opening another tab', async () => {
    auth.user.role = 'admin'
    api.getShopifyConnection.mockResolvedValue({ data: { store: null } })
    const token = 'a'.repeat(48)
    api.connectShopify.mockResolvedValue({ data: { url: 'https://apps.shopify.com/sharkads', token, expires_in: 900 } })
    api.generateShopifyLink.mockResolvedValue({ data: { token: 'b'.repeat(48), expires_in: 900 } })
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
    const tab = { opener: window, location: { replace: vi.fn() }, close: vi.fn() }
    const open = vi.spyOn(window, 'open').mockReturnValue(tab)
    mount(<CommercePanel clientId="15"/>)
    await screen.findByText('Not connected')
    fireEvent.click(screen.getByRole('button', { name: 'Connect Shopify' }))
    expect(await screen.findByLabelText('Linking code')).toHaveValue(token)
    fireEvent.click(screen.getByRole('button', { name: 'Copy code' }))
    await waitFor(() => expect(writeText).toHaveBeenCalledWith(token))
    expect(await screen.findByText('Linking code copied.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Generate new code' }))
    await waitFor(() => expect(screen.getByLabelText('Linking code')).toHaveValue('b'.repeat(48)))
    expect(api.generateShopifyLink).toHaveBeenCalledWith('15')
    expect(open).toHaveBeenCalledTimes(1)
    expect(tab.location.replace).toHaveBeenCalledWith('https://apps.shopify.com/sharkads')
  })

  it('clears an expired code and disables copying while allowing regeneration', async () => {
    auth.user.role = 'admin'
    api.getShopifyConnection.mockResolvedValue({ data: { store: null } })
    api.connectShopify.mockResolvedValue({ data: { url: 'https://apps.shopify.com/sharkads', token: 'a'.repeat(48), expires_in: 1 } })
    vi.spyOn(window, 'open').mockReturnValue({ location: { replace: vi.fn() }, close: vi.fn() })
    mount(<CommercePanel clientId="15"/>)
    await screen.findByText('Not connected')
    fireEvent.click(screen.getByRole('button', { name: 'Connect Shopify' }))
    await screen.findByLabelText('Linking code')
    expect(await screen.findByText('Code expired.', {}, { timeout: 2000 })).toBeInTheDocument()
    expect(screen.getByLabelText('Linking code')).toHaveValue('')
    expect(screen.getByRole('button', { name: 'Copy code' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Generate new code' })).toBeEnabled()
  })

  it('discards the code when navigating to a different client', async () => {
    auth.user.role = 'admin'
    api.getShopifyConnection.mockResolvedValue({ data: { store: null } })
    api.connectShopify.mockResolvedValue({ data: { url: 'https://apps.shopify.com/sharkads', token: 'a'.repeat(48), expires_in: 900 } })
    vi.spyOn(window, 'open').mockReturnValue({ location: { replace: vi.fn() }, close: vi.fn() })
    const { rerender } = mount(<CommercePanel clientId="15"/>)
    await screen.findByText('Not connected')
    fireEvent.click(screen.getByRole('button', { name: 'Connect Shopify' }))
    await screen.findByLabelText('Linking code')
    rerender(<CommercePanel clientId="16"/>)
    expect(screen.queryByLabelText('Linking code')).not.toBeInTheDocument()
  })

  it('hides the code when the connection refresh finds the linked store', async () => {
    auth.user.role = 'admin'
    api.getShopifyConnection.mockResolvedValue({ data: { store: null } })
    api.connectShopify.mockResolvedValue({ data: { url: 'https://apps.shopify.com/sharkads', token: 'a'.repeat(48), expires_in: 900 } })
    vi.spyOn(window, 'open').mockReturnValue({ location: { replace: vi.fn() }, close: vi.fn() })
    const { queryClient } = mount(<CommercePanel clientId="15"/>)
    await screen.findByText('Not connected')
    fireEvent.click(screen.getByRole('button', { name: 'Connect Shopify' }))
    await screen.findByLabelText('Linking code')
    const store = { id: 1, name: 'Fixture store', timezone: 'UTC' }
    api.getShopifyConnection.mockResolvedValue({ data: { store } })
    api.getShopifyReport.mockResolvedValue({ data: { store, orders: 1, revenue: [], trend: [], warnings: [], range: { from: '2026-11-01', to: '2026-11-07' } } })
    await act(async () => { await queryClient.invalidateQueries({ queryKey: ['shopify-connection', '15'] }) })
    expect(await screen.findByText('Fixture store')).toBeInTheDocument()
    expect(screen.queryByLabelText('Linking code')).not.toBeInTheDocument()
  })
})
