import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it } from 'vitest'
import PerformanceFunnel from './PerformanceFunnel'

const funnel = {
  objective: 'both', source: 'meta_ads', source_label: 'Meta attributed', cpm: 12.5, ctr: 2,
  warnings: [],
  modes: {
    ecommerce: { stages: [
      { key: 'impressions', label: 'Impressions', value: 1000, available: true, rate_from_previous: null, dropoff: null, cost_per: 0.1 },
      { key: 'clicks', label: 'Link clicks', value: 20, available: true, rate_from_previous: 2, dropoff: 980, cost_per: 5 },
      { key: 'page_visits', label: 'Page visits', value: null, available: false, rate_from_previous: null, dropoff: null, cost_per: null },
      { key: 'purchases', label: 'Purchases', value: 2, available: true, rate_from_previous: null, dropoff: null, cost_per: 50 },
    ] },
    leads: { stages: [
      { key: 'impressions', label: 'Impressions', value: 1000, available: true, rate_from_previous: null, dropoff: null, cost_per: 0.1 },
      { key: 'leads', label: 'Leads', value: 4, available: true, rate_from_previous: 0.4, dropoff: 996, cost_per: 25 },
    ] },
  },
}

describe('PerformanceFunnel', () => {
  it('shows source, rates and unavailable stages without converting them to zero', async () => {
    render(<PerformanceFunnel funnel={funnel} currency="USD"/>)
    expect(screen.getByText('Meta attributed')).toBeInTheDocument()
    expect(screen.getByText('Page visits').parentElement).toHaveTextContent('Unavailable')
    expect(screen.getByText('2%', { selector: '.funnel-connector span' })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('tab', { name: 'Leads' }))
    expect(screen.getByText('0.4%', { selector: '.funnel-connector span' })).toBeInTheDocument()
    expect(screen.getByText('Leads', { selector: '.funnel-stage-copy span' })).toBeInTheDocument()
  })
})
