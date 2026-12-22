import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '../api/client'

const metricColumns = [['spend', 'Spend', true], ['impressions', 'Impressions'], ['clicks', 'Clicks'], ['conversions', 'Conversions'], ['conversion_value', 'Conversion value', true], ['cpa', 'CPA', true], ['roas', 'ROAS']]

function metricValue(value, currency) {
  if (value == null) return '—'
  return new Intl.NumberFormat(undefined, currency ? { style: 'currency', currency, maximumFractionDigits: 2 } : { maximumFractionDigits: 2 }).format(value)
}

export default function TemporaryAccountDataPanel({ account }) {
  const [days, setDays] = useState(30)
  const [level, setLevel] = useState('account')
  const [cursor, setCursor] = useState(0)
  const [parent, setParent] = useState(null)
  const qc = useQueryClient()
  const params = { days, level, cursor, ...(parent ? { parent_id: parent.id } : {}) }
  const key = ['temporary-audit-data', account.id, days, level, cursor, parent?.id]
  const query = useQuery({ queryKey: key, queryFn: () => api.getTemporaryAuditData(account.id, params).then(response => response.data), refetchInterval: query => query.state.data?.status === 'collecting' ? 10000 : false })
  const request = useMutation({ mutationFn: retry => api.requestTemporaryAuditData(account.id, { ...params, retry }).then(response => response.data), onSuccess: data => {qc.setQueryData(key, data); qc.invalidateQueries({queryKey: ['temporary-audit-accounts']})} })
  const retry = useMutation({ mutationFn: id => api.retryTemporaryAuditRequest(account.id, id), onSuccess: () => {qc.invalidateQueries({queryKey: ['temporary-audit-accounts']}); qc.invalidateQueries({queryKey: ['temporary-audit-data', account.id]})} })
  const coverage = query.data?.coverage?.[0]
  const failed = account.windows?.filter(window => window.status === 'failed') || []

  return <section className="temporary-account-data">
    <div className="temporary-data-head"><h3>Account data</h3><span className="connection-health">{account.initial_complete || 0}/2 initial datasets</span></div>
    <div className="temporary-data-filters">
      <label>Period <select value={days} onChange={event => {setDays(Number(event.target.value)); setCursor(0)}}>{[7, 30, 60, 90, 180, 365].map(day => <option key={day} value={day}>Last {day} days</option>)}</select></label>
      <label>Level <select value={level} onChange={event => {setLevel(event.target.value); setCursor(0); setParent(null)}}><option value="account">Account</option><option value="campaign">Campaigns</option><option value="ad_group">{account.platform === 'meta' ? 'Ad sets' : 'Ad groups'}</option><option value="ad">Ads</option></select></label>
      {parent && <button className="connection-manage" onClick={() => {setParent(null); setCursor(0)}}>{parent.name} ×</button>}
      <button className="connection-manage temporary-primary" disabled={request.isPending} onClick={() => request.mutate(true)}>{request.isPending ? 'Requesting…' : query.data?.status === 'complete' ? 'Check for updates' : 'Request data'}</button>
    </div>
    {query.isPending && <p>Loading collected data…</p>}
    {(query.isError || request.isError) && <p role="alert">Could not load collected data.</p>}
    {query.data?.status === 'collecting' && <div role="status" className="temporary-request-progress">{query.data.collection_requests?.filter(item => item.status !== 'complete').map(item => <span key={item.id}>{item.scope} · {item.status}{item.processed_rows > 0 ? ` · ${item.processed_rows.toLocaleString()} rows` : ''}</span>)}</div>}
    {query.data?.status === 'failed' && <p role="alert">Collection failed. {query.data.collection_requests?.find(item => item.status === 'failed')?.error_code}</p>}
    {coverage && <p className="audit-readiness-note">{query.data.period.start} – {query.data.period.end} · {coverage.verified_days != null ? `${coverage.verified_days} verified` : `${coverage.observed_days} observed`} of {coverage.requested_days} days{coverage.status !== 'complete_dates' ? ' · Partial or unavailable coverage' : ''}</p>}
    {query.data && (query.data.rows?.some(row => row.metrics) ? <div className="temporary-data-table"><table><thead><tr><th>Name</th>{metricColumns.map(([key, label]) => <th key={key}>{label}</th>)}</tr></thead><tbody>{query.data.rows.map((row, index) => <tr key={row.entity.id ?? index}><td>{['campaign', 'ad_group'].includes(level) ? <button className="temporary-drilldown" onClick={() => {setParent(row.entity); setLevel(level === 'campaign' ? 'ad_group' : 'ad'); setCursor(0)}}>{row.entity.name} →</button> : row.entity.name}</td>{metricColumns.map(([key, , money]) => <td key={key}>{metricValue(row.metrics?.[key], money ? row.currency : null)}</td>)}</tr>)}</tbody></table></div> : <p>No collected data.</p>)}
    {query.data && (cursor > 0 || query.data.next_cursor != null) && <div className="temporary-data-filters"><button className="connection-manage" disabled={cursor === 0} onClick={() => setCursor(Math.max(0, cursor - 25))}>Previous</button><button className="connection-manage" disabled={query.data.next_cursor == null} onClick={() => setCursor(query.data.next_cursor)}>Next</button></div>}
    {failed.length > 0 && <details className="audit-readiness-errors"><summary>{failed.length} failed requests</summary><ul>{failed.map(window => <li key={window.id}>{window.scope} · {window.start_date} – {window.end_date} · {window.error_code || 'Collection failed'} <button className="temporary-drilldown" disabled={retry.isPending} onClick={() => retry.mutate(window.id)}>Retry</button></li>)}</ul>{retry.isError && <p role="alert">Retry failed.</p>}</details>}
  </section>
}
