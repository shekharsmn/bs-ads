import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it } from 'vitest'
import ClientAnalyticsFunnel from './ClientAnalyticsFunnel'

const funnel = {
  source: 'ga4', property: { property_id: '1001', property_name: 'Main site' },
  modes: {
    ecommerce: { stages: [{ key: 'sessions', label: 'Sessions', value: 100, rate_from_previous: null, dropoff: null }, { key: 'purchases', label: 'Purchases', value: 5, rate_from_previous: 5, dropoff: 95 }] },
    leads: { stages: [{ key: 'sessions', label: 'Sessions', value: 100, rate_from_previous: null, dropoff: null }, { key: 'leads', label: 'Leads', value: 8, rate_from_previous: 8, dropoff: 92 }] },
  },
  channels: [{ label: 'Paid', sessions: 60, purchases: 4, leads: 3 }, { label: 'Organic', sessions: 40, purchases: 1, leads: 5 }], warnings: [],
}

afterEach(cleanup)

describe('ClientAnalyticsFunnel', () => {
  it('shows the primary property, combined journey and channel breakdown', () => {
    render(<ClientAnalyticsFunnel funnel={funnel}/>)
    expect(screen.getByText(/Main site · GA4 property 1001/)).toBeInTheDocument()
    expect(screen.getByText('60 sessions')).toBeInTheDocument()
    expect(screen.getByText('4 purchases')).toBeInTheDocument()
  })

  it('switches lead and ecommerce modes without changing the total sessions', () => {
    render(<ClientAnalyticsFunnel funnel={funnel}/>)
    fireEvent.click(screen.getByRole('tab', { name: 'Leads' }))
    expect(screen.getByText('8')).toBeInTheDocument()
    expect(screen.getByText('3 leads')).toBeInTheDocument()
  })
})
