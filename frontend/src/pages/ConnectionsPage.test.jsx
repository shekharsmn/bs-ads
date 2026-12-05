import { fireEvent, render, within } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { buildAccountAssignmentPayload, hasCompleteAccountAssignments } from '../lib/accountAssignments'
import { connectionErrorGuidance, discoveryErrorMessage } from '../lib/connectionErrors'
import { groupAnalyticsConnections, hasAnalyticsConnection } from '../lib/analyticsConnections'
import { ConnectionSetupGuide } from './ConnectionsPage'

describe('connection setup guidance', () => {
  it('explains the Google authorization and account assignment flow', () => {
    const view = render(<ConnectionSetupGuide platform="google" />)
    const guide = within(view.container)

    expect(guide.getByText('Use a Google login with Ads access')).toBeInTheDocument()
    expect(guide.getByText(/Admin → Access and security/)).toBeInTheDocument()
    expect(guide.getByText(/Manager accounts appear only to show the hierarchy/)).toBeInTheDocument()
    expect(guide.getByRole('link', { name: /Google Ads access guide/ })).toHaveAttribute('href', expect.stringContaining('developers.google.com'))
  })

  it('shows the minimum Meta system-user setup and keeps it collapsible', () => {
    const view = render(<ConnectionSetupGuide platform="meta" />)
    const guide = within(view.container)

    expect(guide.getByText('Prepare a dedicated Meta System User token')).toBeInTheDocument()
    expect(guide.getByText('ads_read')).toBeInTheDocument()
    expect(guide.getByText(/view account performance/)).toBeInTheDocument()
    expect(guide.getByText(/Copy it immediately/)).toBeInTheDocument()

    const summary = guide.getByText('Setup steps')
    const disclosure = summary.closest('details')
    expect(disclosure).toHaveAttribute('open')
    fireEvent.click(summary)
    expect(disclosure).not.toHaveAttribute('open')
  })

  it('provides a confirmable Meta readiness checklist', () => {
    const onChecklistChange = vi.fn()
    const view = render(<ConnectionSetupGuide platform="meta" checklist={{ systemUser: false, assets: true, permission: false }} onChecklistChange={onChecklistChange} />)
    const guide = within(view.container)

    expect(guide.getByText('Confirm before entering the token')).toBeInTheDocument()
    expect(guide.getByLabelText(/assigned every ad account/)).toBeChecked()
    fireEvent.click(guide.getByLabelText(/generated token includes/))
    expect(onChecklistChange).toHaveBeenCalledWith('permission', true)
  })
})

describe('account discovery errors', () => {
  it('distinguishes timeouts and unreachable servers from provider errors', () => {
    expect(discoveryErrorMessage({ code: 'ECONNABORTED' })).toBe('Account discovery took too long. Please try again.')
    expect(discoveryErrorMessage({ request: {} })).toBe('Could not reach the server during account discovery. Please try again.')
    expect(discoveryErrorMessage({ response: { data: { message: 'Google Ads rejected the account.' } } })).toBe('Google Ads rejected the account.')
  })

  it('distinguishes reporting-query failures from access failures', () => {
    expect(connectionErrorGuidance({
      last_error: 'queryError: PROHIBITED_METRIC_IN_SELECT_OR_WHERE_CLAUSE',
    })).toBe('Data refresh failed after authorization. Re-authorizing will not fix this reporting-query error.')
    expect(connectionErrorGuidance({
      last_error: 'authorizationError: USER_PERMISSION_DENIED',
    })).toBe('Access needs attention. Re-authorize if account discovery continues to fail.')
    expect(connectionErrorGuidance({
      last_error: 'SQLSTATE[42S22]: Column not found',
    })).toBe('Connection sync failed. Review the latest error before reconnecting.')
  })
})

describe('discovered account assignments', () => {
  const accounts = [{ external_id: '123', name: 'Acme Search', manager_external_id: '999', currency: null, timezone: null }]
  const clients = [{ id: 17, name: 'Acme', currency: 'AED', timezone: 'Asia/Dubai' }]

  it('does not treat an empty agency client selection as the first client', () => {
    const selection = { 123: { selected: true, client_id: '' } }

    expect(hasCompleteAccountAssignments(selection, clients)).toBe(false)
    expect(() => buildAccountAssignmentPayload(accounts, selection, clients)).toThrow('Choose a client for Acme Search')
  })

  it('resolves the selected client before building the API payload', () => {
    const selection = { 123: { selected: true, client_id: '17' } }

    expect(hasCompleteAccountAssignments(selection, clients)).toBe(true)
    expect(buildAccountAssignmentPayload(accounts, selection, clients)).toEqual([{
      client_id: 17,
      external_id: '123',
      manager_external_id: '999',
      name: 'Acme Search',
      currency: 'AED',
      timezone: 'Asia/Dubai',
      reporting_objective: null,
    }])
  })
})

describe('Google Analytics connection hierarchy', () => {
  const properties = [
    { id: 1, client_id: 7, property_id: '1001', client: { id: 7, name: 'Acme' } },
    { id: 2, client_id: 7, property_id: '1002', client: { id: 7, name: 'Acme' } },
    { id: 3, client_id: 8, property_id: '2001', client: { id: 8, name: 'Other' } },
  ]

  it('treats an existing property as a reusable client authorization', () => {
    expect(hasAnalyticsConnection(properties, '7')).toBe(true)
    expect(hasAnalyticsConnection(properties, '9')).toBe(false)
  })

  it('groups connected properties beneath one client connection', () => {
    const groups = groupAnalyticsConnections(properties)

    expect(groups).toHaveLength(2)
    expect(groups[0].client.name).toBe('Acme')
    expect(groups[0].properties.map(property => property.property_id)).toEqual(['1001', '1002'])
  })
})
