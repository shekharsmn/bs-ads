import { useEffect, useState } from 'react'
import { merchantApi } from './api'
import './style.css'

const formatAmount = value => new Intl.NumberFormat('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value)

export default function App() {
  const [report, setReport] = useState(null)
  const [reportQuery, setReportQuery] = useState(null)
  const [includeTest, setIncludeTest] = useState(null)
  const [reportError, setReportError] = useState('')
  const [reportLoading, setReportLoading] = useState(false)
  const [retry, setRetry] = useState(0)
  const [period, setPeriod] = useState('last_30_days')
  const [dates, setDates] = useState({ from: '', to: '' })
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [ready, setReady] = useState(false)
  const [busy, setBusy] = useState(false)
  const [linkToken, setLinkToken] = useState('')
  const [confirm, setConfirm] = useState(false)
  const [privacy, setPrivacy] = useState([])
  const [registration, setRegistration] = useState(null)
  const [linked, setLinked] = useState(false)
  const query = new URLSearchParams({ period, ...(period === 'custom' ? dates : {}), ...(includeTest === null ? {} : { include_test_orders: includeTest ? '1' : '0' }) }).toString()
  const datesReady = period !== 'custom' || Boolean(dates.from && dates.to)
  useEffect(() => {
    let active = true
    merchantApi('session', { method: 'POST' }).then(result => {
      if (active) { setReady(true); setRegistration(result.registration); if (result.warning) setMessage(result.warning.replaceAll('_', ' ')) }
    }).catch(e => { if (active) setError(e.message) })
    return () => { active = false }
  }, [])
  useEffect(() => {
    if (!ready || !datesReady) return undefined
    let active = true
    let fetching = false
    const controller = new AbortController()
    const load = async () => {
      if (fetching) return
      fetching = true
      try {
        const data = await merchantApi(`report?${query}`, { signal: controller.signal })
        if (active) { setReport(data); setLinked(Boolean(data.store.client_id)); setReportQuery(query); setReportError('') }
      } catch (e) {
        if (active && e.name !== 'AbortError') setReportError(e.message)
      } finally {
        fetching = false
        if (active) setReportLoading(false)
      }
    }
    setReportLoading(true)
    setReportError('')
    load()
    const timer = setInterval(load, 15000)
    const resume = () => { if (document.visibilityState === 'visible') load() }
    document.addEventListener('visibilitychange', resume)
    return () => { active = false; controller.abort(); clearInterval(timer); document.removeEventListener('visibilitychange', resume) }
  }, [ready, datesReady, query, retry])
  useEffect(() => {
    if (!ready) return undefined
    const controller = new AbortController()
    merchantApi('privacy', { signal: controller.signal }).then(data => { if (!controller.signal.aborted && Array.isArray(data)) setPrivacy(data) }).catch(() => {})
    return () => controller.abort()
  }, [ready])
  const action = async (path, body) => {
    setBusy(true); setError('')
    try {
      await merchantApi(path, { method: 'POST', body: JSON.stringify(body || {}) })
      setMessage(path === 'disconnect' ? 'Synchronization stopped. You can uninstall SharkAds in Shopify settings.' : path === 'link' ? 'Your store is connected to your agency.' : 'Refresh requested. Progress will appear below.')
      if (path === 'disconnect') setReady(false)
      else {
        if (path === 'link') { setLinked(true); setLinkToken(''); setConfirm(false) }
        setRetry(value => value + 1)
      }
    }
    catch (e) { setError(e.message) }
    finally { setBusy(false) }
  }
  const status = !ready ? report ? 'disconnected' : 'connecting' : report?.connection?.status || 'connecting'
  const statusLabel = ({ active: 'Connected', connecting: 'Connecting…', disconnected: 'Disconnected', reconnect: 'Reconnect required', revoked: 'Disconnected' })[status] || status
  const lastSync = report?.coverage?.last_synced_at ? new Date(report.coverage.last_synced_at) : null
  const lastSyncLabel = lastSync && !Number.isNaN(lastSync.getTime()) ? new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: report.store.timezone }).format(lastSync) : 'Pending'
  const reportIncludesTest = report?.filters?.include_test_orders ?? report?.coverage?.test_orders_included ?? false
  const selectionChanged = Boolean(report && reportQuery !== query)
  const run = report?.connection?.run
  const syncActive = run && ['pending', 'running'].includes(run.status)
  const syncLabel = run?.status === 'failed' ? 'Sync failed' : run?.status === 'cancelled' ? 'Sync stopped' : syncActive ? 'Syncing…' : run?.stage === 'done' ? 'Up to date' : 'Waiting for import'
  const syncDetail = ({ start: 'Preparing your import', poll: 'Shopify is preparing your export', download: 'Downloading your export', catchup: 'Checking for recent changes', complete: 'Finishing your import' })[run?.stage] || 'Importing orders and sales'
  return <s-page heading="Store performance">
    <main className="shop-page">
      <header className="shop-header">
        <div className="shop-identity"><span className="shop-brand-icon"><BagIcon/></span><div><span className="shop-brand">SharkAds</span><h1>{report?.store?.name || 'Store performance'}</h1>{report?.store?.domain && <span className="shop-domain">{report.store.domain}</span>}</div></div>
        <div className="shop-header-badges"><span className="shop-status" data-status={status}>{statusLabel}</span>{report?.store?.is_development && <span className="shop-dev-badge">Development store</span>}</div>
      </header>
      {error && <div className="shop-error"><p role="alert">{error}</p><button className="shop-button shop-secondary" onClick={() => window.location.reload()}>Reconnect / retry through Shopify</button></div>}
      {message && <p role="status" className="shop-notice">{message}</p>}
      <div className="shop-toolbar"><div className="shop-period-controls"><label><span>Reporting period</span><select value={period} onChange={e => setPeriod(e.target.value)}>
        <option value="yesterday">Yesterday</option><option value="last_7_days">Last 7 days</option><option value="month_to_date">Month to date</option><option value="last_30_days">Last 30 days</option><option value="all">All imported history</option><option value="custom">Custom dates</option>
      </select></label>{period === 'custom' && <><label><span>From</span><input type="date" value={dates.from} onChange={e => setDates({ ...dates, from: e.target.value })}/></label><label><span>To</span><input type="date" value={dates.to} onChange={e => setDates({ ...dates, to: e.target.value })}/></label></>}<label className="shop-test-control"><input type="checkbox" checked={includeTest ?? reportIncludesTest} disabled={!report || !ready} onChange={e => setIncludeTest(e.target.checked)}/><span>Include test orders</span></label></div>
        <button className="shop-button shop-secondary" disabled={!ready || busy} aria-busy={busy} onClick={() => action('refresh')}><RefreshIcon/>Refresh data</button>
      </div>
      {reportError && <div className="shop-error"><p role="alert">{reportError}</p>{selectionChanged && <p>Showing previous figures until the selected filters load.</p>}<button className="shop-button shop-secondary" onClick={() => setRetry(value => value + 1)}>Retry report</button></div>}
      {!report && !error && !reportError && <div className="shop-loading" role="status"><span/>Connecting to your store…</div>}
      {selectionChanged && !reportError && <p className="shop-report-status" role="status">{datesReady ? 'Updating figures…' : 'Choose both dates to update the figures.'}</p>}
      {report && <>
        {syncActive && <section className="shop-sync-banner" role="status" aria-live="polite"><span className="shop-sync-indicator" aria-hidden="true"/><div><h2>{syncDetail}</h2><p>{new Intl.NumberFormat('en-IN').format(run.records || 0)} orders processed in this sync. Figures update automatically as orders are imported.</p></div></section>}
        <section className="shop-metrics" aria-label="Store metrics" aria-busy={selectionChanged && reportLoading} data-updating={selectionChanged}>
          <article className="shop-metric"><span className="shop-metric-label">Orders</span><strong>{report.orders}</strong><span className="shop-order-mode" data-included={reportIncludesTest}>{reportIncludesTest ? 'Test orders included' : report.order_counts?.excluded_test > 0 ? `${report.order_counts.excluded_test} test ${report.order_counts.excluded_test === 1 ? 'order' : 'orders'} excluded from count` : 'Test orders excluded'}</span><span className="shop-metric-range">{report.range.from} – {report.range.to}</span></article>
          <article className="shop-metric shop-revenue"><span className="shop-metric-label">Net sales</span>{report.revenue.length ? <CurrencyRows entries={report.revenue.map(block => [block.currency, block.net_sales])}/> : <span className="shop-no-sales">No captured sales in this range.</span>}<span className="shop-metric-range">{report.store.timezone}</span></article>
        </section>
        <details className="shop-definitions"><summary>About these figures</summary><p>{report.definitions.orders}</p><p>{report.definitions.revenue} Adjustments can relate to orders placed before this period. Order counts use the placed date; sales use the activity date, in {report.store.timezone}.</p></details>
        {report.warnings.length > 0 && <div className="shop-warnings">{report.warnings.map(w => <p key={w}>{w}</p>)}</div>}
        <div className="shop-detail-grid">
          <section className="shop-card shop-sales"><header className="shop-card-head"><h2>Daily net sales</h2><span>{report.trend.length} {report.trend.length === 1 ? 'day' : 'days'}</span></header>
            {report.trend.length ? <div className="shop-table-wrap" aria-busy={selectionChanged && reportLoading} data-updating={selectionChanged}><table><thead><tr><th scope="col">Date</th><th scope="col">Net sales</th></tr></thead><tbody>{report.trend.map(day => <tr key={day.date}><td><time dateTime={day.date}>{new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${day.date}T00:00:00Z`))}</time></td><td><CurrencyRows entries={Object.entries(day.revenue)}/></td></tr>)}</tbody></table></div> : <div className="shop-empty"><BagIcon/><span>No sales in this range</span></div>}
          </section>
          <section className="shop-card shop-sync"><header className="shop-card-head"><h2>Data coverage</h2><span className="shop-sync-dot" data-complete={report.coverage.complete}/></header><dl>
            <div><dt>Import</dt><dd>{syncLabel}</dd></div>
            {syncActive && <div><dt>Records processed this sync</dt><dd>{run.records || 0}</dd></div>}
            <div><dt>Coverage</dt><dd>{report.coverage.complete ? 'Imported' : 'Incomplete'}</dd></div>
            <div><dt>Last successful sync</dt><dd>{lastSyncLabel}</dd></div>
            <div><dt>Timezone</dt><dd>{report.store.timezone}</dd></div>
          </dl></section>
        </div>
        {privacy.length > 0 && <section className="shop-card"><header className="shop-card-head"><h2>Data requests</h2></header><div className="shop-requests">{privacy.map(request => <div key={request.id}><span>{request.topic}</span><span>{request.status}</span>{request.status === 'export_ready' && <button className="shop-button shop-secondary" onClick={async () => {
          try {
            const data = await merchantApi(`privacy/${request.id}/export`)
            const url = URL.createObjectURL(new Blob([JSON.stringify(data)], { type: 'application/json' }))
            const link = document.createElement('a'); link.href = url; link.download = 'shopify-data.json'; link.click(); URL.revokeObjectURL(url)
          } catch (e) { setError(e.message) }
        }}>Download data export</button>}</div>)}</div></section>}
        {registration?.distribution === 'public' && !linked && <section className="shop-card"><header className="shop-card-head"><h2>Optional agency connection</h2></header><div className="shop-link-form"><p className="shop-link-description">Already working with Brandshark? Enter the code your agency provided to share this store’s reporting. Your store dashboard works without this connection.</p><label><span>Linking code</span><input value={linkToken} onChange={e => setLinkToken(e.target.value.trim())} autoComplete="off"/></label><label className="shop-check"><input type="checkbox" checked={confirm} onChange={e => setConfirm(e.target.checked)}/>I authorize this store to be linked using this code.</label><button className="shop-button shop-primary" disabled={!confirm || linkToken.length !== 48 || busy} onClick={() => action('link', { token: linkToken, confirm })}>Confirm connection</button></div></section>}
      </>}
      <footer className="shop-footer"><div><a href="/privacy-policy" target="_blank" rel="noreferrer">Privacy policy</a><a href="mailto:design@brandshark.com">Get help</a></div><button className="shop-stop" disabled={!ready || busy} onClick={() => { if (window.confirm('Stop synchronization for this store?')) action('disconnect') }}>Stop synchronization</button></footer>
    </main>
  </s-page>
}

function CurrencyRows({ entries }) {
  return <dl className="shop-currencies">{[...entries].sort(([a], [b]) => a.localeCompare(b)).map(([currency, amount]) => <div key={currency}><dt>{currency}</dt><dd>{formatAmount(amount)}</dd></div>)}</dl>
}

function BagIcon() {
  return <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M6 7h12l2 14H4L6 7Z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/></svg>
}
function RefreshIcon() {
  return <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M20 7v5h-5"/><path d="M4 17v-5h5"/><path d="M6.1 7a7 7 0 0 1 11.6-2L20 8M4 16l2.3 3A7 7 0 0 0 18 17"/></svg>
}
