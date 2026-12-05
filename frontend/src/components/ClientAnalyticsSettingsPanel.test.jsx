import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { api } from '../api/client'
import ClientAnalyticsSettingsPanel from './ClientAnalyticsSettingsPanel'

vi.mock('../api/client', () => ({ api: { updateClient: vi.fn() } }))

const renderPanel = client => render(<QueryClientProvider client={new QueryClient()}><ClientAnalyticsSettingsPanel client={client}/></QueryClientProvider>)
const property = { id: 12, property_id: '1001', property_name: 'Main site' }

beforeEach(() => api.updateClient.mockReset().mockResolvedValue({ data: {} }))
afterEach(cleanup)

it('hides lead-event configuration for ecommerce clients', () => {
  renderPanel({ id: 7, objective: 'ecommerce', primary_analytics_connection_id: 12, analytics_connections: [property] })
  expect(screen.queryByText('Lead event')).not.toBeInTheDocument()
})

it('uses generate_lead by default and saves one client-wide override', async () => {
  renderPanel({ id: 7, objective: 'lead_gen', primary_analytics_connection_id: 12, analytics_lead_event: 'generate_lead', analytics_connections: [property] })
  fireEvent.change(screen.getByDisplayValue('generate_lead'), { target: { value: 'book_demo' } })
  fireEvent.click(screen.getByRole('button', { name: 'Save analytics settings' }))
  await waitFor(() => expect(api.updateClient).toHaveBeenCalledWith(7, { primary_analytics_connection_id: 12, analytics_lead_event: 'book_demo' }))
})
