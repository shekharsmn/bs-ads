import { useState } from 'react'
import { AlertTriangle, ArrowRight, BadgeInfo } from 'lucide-react'
import { formatNumber, formatPercent } from '../lib/performance'
import './client-analytics-funnel.css'

export default function ClientAnalyticsFunnel({ funnel }) {
  const modeKeys = Object.keys(funnel?.modes || {})
  const [mode, setMode] = useState(modeKeys[0])
  const activeMode = modeKeys.includes(mode) ? mode : modeKeys[0]
  const stages = funnel?.modes?.[activeMode]?.stages || []
  if (!funnel) return null

  return <section className="client-analytics-funnel" aria-label="Client website journey">
    <header><div><span>All website traffic</span><h2>Website journey</h2><p>{funnel.property ? `${funnel.property.property_name} · GA4 property ${funnel.property.property_id}` : 'Choose a primary GA4 property in Client Settings.'}</p></div><div className="performance-funnel-meta">{modeKeys.length > 1 && <div className="performance-funnel-tabs" role="tablist">{modeKeys.map(key => <button key={key} role="tab" aria-selected={activeMode === key} className={activeMode === key ? 'active' : ''} onClick={() => setMode(key)}>{key === 'leads' ? 'Leads' : 'Ecommerce'}</button>)}</div>}<span className="funnel-source ga4"><BadgeInfo size={12}/>GA4 · paid + organic</span></div></header>
    {stages.length > 0 && <div className="client-analytics-stages">{stages.map((stage, index) => <div className={`client-analytics-stage ${stage.over_attributed ? 'over-attributed' : ''}`} key={stage.key}>{index > 0 && <div className="client-analytics-connector"><ArrowRight size={14}/><span>{formatPercent(stage.rate_from_previous)}</span></div>}<article><span>{stage.label}</span><strong>{formatNumber(stage.value)}</strong>{index > 0 && <small>{formatNumber(stage.dropoff)} drop-off</small>}</article></div>)}</div>}
    {funnel.channels?.length > 0 && <div className="client-channel-breakdown">{funnel.channels.map(channel => <div key={channel.label}><span>{channel.label}</span><strong>{formatNumber(channel.sessions)} sessions</strong><small>{activeMode === 'leads' ? `${formatNumber(channel.leads)} leads` : `${formatNumber(channel.purchases)} purchases`}</small></div>)}</div>}
    {funnel.warnings?.length > 0 && <div className="performance-funnel-warnings">{funnel.warnings.map(warning => <p key={warning}><AlertTriangle size={13}/>{warning}</p>)}</div>}
  </section>
}
