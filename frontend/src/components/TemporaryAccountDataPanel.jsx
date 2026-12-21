import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { api } from '../api/client'
import AuditReadinessPanel from './AuditReadinessPanel'

const metricColumns = [['spend', 'Spend', true], ['impressions', 'Impressions'], ['clicks', 'Clicks'], ['conversions', 'Conversions'], ['conversion_value', 'Conversion value', true], ['cpa', 'CPA', true], ['roas', 'ROAS']]

function metricValue(value, currency) {
  if (value == null) return '—'
  return new Intl.NumberFormat(undefined, currency ? { style: 'currency', currency, maximumFractionDigits: 2 } : { maximumFractionDigits: 2 }).format(value)
}

export default function TemporaryAccountDataPanel({ account }) {
  const [days, setDays] = useState(30)
  const [level, setLevel] = useState('account')
  const [cursor, setCursor] = useState(0)
  const query = useQuery({ queryKey: ['temporary-audit-data', account.id, days, level, cursor], queryFn: () => api.getTemporaryAuditData(account.id, { days, level, cursor }).then(response => response.data), refetchInterval: 15000 })
  const coverage = query.data?.coverage?.[0]
  const failed = account.windows?.filter(window => window.status === 'failed') || []

  return <section className="temporary-account-data">
    <AuditReadinessPanel readiness={account.audit_readiness}/>
    {failed.length > 0 && <details className="audit-readiness-errors"><summary>{failed.length} failed collection windows</summary><ul>{failed.slice(0, 20).map((window, index) => <li key={index}>{window.scope ? `${window.scope} · ` : ''}{window.start_date} – {window.end_date} · {window.error_code || 'Collection failed'}</li>)}</ul></details>}
    <div className="performance-section-head"><div><h2>Collected account data</h2><p>Metrics available so far from completed account-local dates.</p></div></div>
    <div className="temporary-data-filters">
      <label>Period <select value={days} onChange={event => {setDays(Number(event.target.value)); setCursor(0)}}>{[7, 30, 60, 90, 180, 365].map(day => <option key={day} value={day}>Last {day} days</option>)}</select></label>
      <label>Level <select value={level} onChange={event => {setLevel(event.target.value); setCursor(0)}}><option value="account">Account</option><option value="campaign">Campaigns</option><option value="ad_group">{account.platform === 'meta' ? 'Ad sets' : 'Ad groups'}</option><option value="ad">Ads</option></select></label>
    </div>
    {query.isPending && <p>Loading collected data…</p>}
    {query.isError && <p role="alert">Could not load collected data.</p>}
    {coverage && <p className="audit-readiness-note">{query.data.period.start} – {query.data.period.end} · {coverage.verified_days != null ? `${coverage.verified_days} verified` : `${coverage.observed_days} observed`} of {coverage.requested_days} days{coverage.status !== 'complete_dates' ? ' · Partial or unavailable coverage' : ''}</p>}
    {query.data && (query.data.rows?.some(row => row.metrics) ? <div className="temporary-data-table"><table><thead><tr><th>Name</th>{metricColumns.map(([key, label]) => <th key={key}>{label}</th>)}</tr></thead><tbody>{query.data.rows.map((row, index) => <tr key={row.entity.id ?? index}><td>{row.entity.name}</td>{metricColumns.map(([key, , money]) => <td key={key}>{metricValue(row.metrics?.[key], money ? row.currency : null)}</td>)}</tr>)}</tbody></table></div> : <p>No collected metrics for this period and level yet.</p>)}
    {query.data && (cursor > 0 || query.data.next_cursor != null) && <div className="temporary-data-filters"><button className="connection-manage" disabled={cursor === 0} onClick={() => setCursor(Math.max(0, cursor - 25))}>Previous</button><button className="connection-manage" disabled={query.data.next_cursor == null} onClick={() => setCursor(query.data.next_cursor)}>Next</button></div>}
  </section>
}
