import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import AuditReadinessPanel from './AuditReadinessPanel'

describe('AuditReadinessPanel', () => {
  it('distinguishes verified performance coverage from pending creative analysis', () => {
    const readiness = {
      quick: { ready: true },
      comprehensive: { ready: true, coverage: { ad: { verified_days: 60, requested_days: 60, missing_ranges: [] } } },
      deep_creative: { quantitative_ready: true, video_coverage: { verified_days: 60, requested_days: 60, missing_ranges: [] } },
      historical: { ready: false },
      windows: { blocked: 1 },
    }

    render(<AuditReadinessPanel readiness={readiness}/>)

    expect(screen.getAllByText('Ready')).toHaveLength(2)
    expect(screen.getByText('Media analysis on demand')).toBeInTheDocument()
    expect(screen.getByText('Not ready')).toBeInTheDocument()
    expect(screen.getByLabelText('Ad coverage')).toHaveAttribute('value', '60')
  })
})
