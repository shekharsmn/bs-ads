const scopeLabels = { account: 'Account', campaign: 'Campaign', ad_group: 'Ad set', ad: 'Ad', video: 'Video engagement' }

export default function AuditReadinessPanel({ readiness, compact = false, policy, defaults, onSave, saving = false }) {
  if (!readiness) return null
  const statuses = [
    ['Quick audit', readiness.quick?.ready],
    ['60-day audit', readiness.comprehensive?.ready],
    ['Deep creative audit', false, readiness.deep_creative?.quantitative_ready || readiness.deep_creative?.status === 'on_demand' ? 'Media analysis on demand' : null],
    ['Historical analysis', readiness.historical?.ready],
  ]
  const collecting = ['pending', 'queued', 'running', 'retry'].some(state => Number(readiness.windows?.[state] || 0) > 0)
  const statusLabel = ready => ready ? 'Ready' : (collecting ? 'Collecting' : 'Not ready')
  const statusText = statuses.map(([label, ready, custom]) => `${label}: ${custom || statusLabel(ready)}`)
  if (compact) return <small>{statusText.join(' · ')}</small>
  const coverage = { ...readiness.comprehensive?.coverage, video: readiness.deep_creative?.video_coverage }
  const windowCounts = Object.entries(readiness.windows || {}).filter(([, count]) => Number(count) > 0)
  return <section className="audit-readiness-panel" aria-label="Audit readiness">
    <div className="performance-section-head"><div><h2>Audit readiness</h2><p>Verified coverage of completed account-local dates.</p></div></div>
    <div className="audit-readiness-statuses">{statuses.map(([label, ready, custom]) => <div key={label}><span>{label}</span><strong className={ready ? 'is-ready' : ''}>{custom || statusLabel(ready)}</strong></div>)}</div>
    <div className="audit-readiness-coverages">{Object.entries(coverage).filter(([, value]) => value).map(([scope, value]) => <div key={scope}>
      <div><strong>{scopeLabels[scope] || scope}</strong><span>{value.verified_days} / {value.requested_days} days</span></div>
      <progress aria-label={`${scopeLabels[scope] || scope} coverage`} max={value.requested_days || 1} value={value.verified_days || 0}/>
      {!!value.missing_ranges?.length && <details><summary>{value.missing_ranges.length} missing date {value.missing_ranges.length === 1 ? 'range' : 'ranges'}</summary><ul>{value.missing_ranges.map(({ start, end }) => <li key={start}>{start === end ? start : `${start} – ${end}`}</li>)}</ul></details>}
    </div>)}</div>
    <p className="audit-readiness-note">Deep creative analysis also requires available media and approved Gemini analysis.</p>
    {readiness.estimated_active_seconds_remaining != null && <p className="audit-readiness-note">Estimated active collection time remaining: {Math.ceil(readiness.estimated_active_seconds_remaining / 60)} min, excluding queue wait and provider delays.</p>}
    {!!windowCounts.length && <p className="audit-readiness-note">Collection windows {windowCounts.map(([state, count]) => `${state}: ${count}`).join(' · ')}</p>}
    {!!readiness.recent_errors?.length && <details className="audit-readiness-errors"><summary>Recent collection issues</summary><ul>{readiness.recent_errors.map((error, index) => <li key={`${error.scope}-${error.start_date}-${index}`}>{scopeLabels[error.scope] || error.scope} · {error.start_date} – {error.end_date} · {error.error_code}{error.retry_at ? ` · Retry ${error.retry_at}` : ''}</li>)}</ul></details>}
    {onSave && defaults && <details className="audit-readiness-policy"><summary>Collection and creative budget settings</summary><form key={JSON.stringify(policy || {})} onSubmit={event => {
      event.preventDefault()
      const data = new FormData(event.currentTarget)
      const next = Object.fromEntries([...data.entries()].filter(([, value]) => value !== '').map(([key, value]) => [key, Number(value)]))
      onSave(Object.keys(next).length ? next : null)
    }}>
      {[['daily_refresh_days', 'Daily refresh days', 1, 28, 1], ['weekly_refresh_days', 'Weekly refresh through day', 7, 90, 1], ['creative_monthly_budget', 'Monthly Gemini limit (USD)', 0, undefined, 0.01]].map(([key, label, min, max, step]) => <label key={key}><span>{label}</span><input name={key} type="number" min={min} max={max} step={step} placeholder={String(defaults[key] ?? '')} defaultValue={policy?.[key] ?? ''}/></label>)}
      <button type="submit" disabled={saving}>{saving ? 'Saving…' : 'Save settings'}</button>
    </form><p className="audit-readiness-note">Blank values inherit the system defaults. A budget of 0 uses no account spending ceiling; paid quotes still require approval.</p></details>}
  </section>
}
