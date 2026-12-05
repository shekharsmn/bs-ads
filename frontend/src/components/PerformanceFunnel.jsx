import { useState } from 'react'
import { AlertTriangle, ArrowRight, BadgeInfo } from 'lucide-react'
import { formatMoney, formatNumber, formatPercent } from '../lib/performance'
import './performance-funnel-layout.css'

export default function PerformanceFunnel({ funnel, currency = 'USD' }) {
  const modeKeys = Object.keys(funnel?.modes || {})
  const [mode, setMode] = useState(modeKeys[0])
  if (!funnel || funnel.objective === 'app_installs') return null
  const activeMode = modeKeys.includes(mode) ? mode : modeKeys[0]
  const stages = funnel.modes?.[activeMode]?.stages || []
  if (!stages.length) return null
  const maximum = Math.max(1, ...stages.filter(stage => stage.value != null).map(stage => Number(stage.value)))

  return <section className="performance-funnel" aria-label="Attributed performance funnel">
    <header className="performance-funnel-head">
      <div><span>Attributed journey</span><h2>Performance waterfall</h2><p>Counts are attributed events or sessions, not deduplicated people.</p></div>
      <div className="performance-funnel-meta">
        <div className="performance-funnel-inline-metrics"><span><small>CPM</small><b>{formatMoney(funnel.cpm, currency)}</b></span><span><small>CTR</small><b>{formatPercent(funnel.ctr)}</b></span></div>
        {modeKeys.length > 1 && <div className="performance-funnel-tabs" role="tablist">{modeKeys.map(key => <button key={key} role="tab" aria-selected={activeMode === key} className={activeMode === key ? 'active' : ''} onClick={() => setMode(key)}>{key === 'leads' ? 'Leads' : 'Ecommerce'}</button>)}</div>}
        <span className={`funnel-source ${funnel.source}`}><BadgeInfo size={12}/>{funnel.source_label}</span>
      </div>
    </header>
    <div className="performance-funnel-stages">{stages.map((stage, index) => <div className="performance-funnel-step" key={stage.key}>
      {index > 0 && <div className="funnel-connector"><ArrowRight size={14}/><span>{stage.rate_from_previous == null ? 'Unavailable' : formatPercent(stage.rate_from_previous)}</span></div>}
      <article className={!stage.available ? 'unavailable' : stage.over_attributed ? 'over-attributed' : ''} style={{ '--funnel-width': `${Math.max(stage.available ? 18 : 100, stage.available ? (Number(stage.value) / maximum) * 100 : 100)}%` }}>
        <div className="funnel-stage-bar"/><div className="funnel-stage-copy"><span>{stage.label}</span><strong>{stage.available ? formatNumber(stage.value) : 'Unavailable'}</strong></div>
        <dl><div><dt>Cost / stage</dt><dd>{formatMoney(stage.cost_per, currency)}</dd></div>{index > 0 && <div><dt>Drop-off</dt><dd>{stage.dropoff == null ? '—' : formatNumber(stage.dropoff)}</dd></div>}</dl>
        {stage.over_attributed && <small><AlertTriangle size={11}/> Attribution exceeds the preceding stage</small>}
      </article>
    </div>)}</div>
    {funnel.warnings?.length > 0 && <div className="performance-funnel-warnings">{funnel.warnings.map(warning => <p key={warning}><AlertTriangle size={13}/>{warning}</p>)}</div>}
  </section>
}
