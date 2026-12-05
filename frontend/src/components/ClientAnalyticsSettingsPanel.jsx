import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { api } from '../api/client'

export default function ClientAnalyticsSettingsPanel({ client }) {
  const qc = useQueryClient()
  const [primary, setPrimary] = useState(client.primary_analytics_connection_id || '')
  const [leadEvent, setLeadEvent] = useState(client.analytics_lead_event || 'generate_lead')
  const usesLeads = ['lead_gen', 'both'].includes(client.objective)
  const save = useMutation({
    mutationFn: () => api.updateClient(client.id, { primary_analytics_connection_id: primary ? Number(primary) : null, ...(usesLeads ? { analytics_lead_event: leadEvent || 'generate_lead' } : {}) }),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['client', String(client.id)] }),
  })

  return <section className="client-hub-section client-analytics-settings"><header className="client-section-head"><div><h2>Analytics reporting</h2><p>Choose the GA4 property used for the client-wide paid and organic website journey.</p></div></header><div className="connection-fields two"><label><span>Primary GA4 property</span><select value={primary} onChange={event => setPrimary(event.target.value)}><option value="">Disable client analytics report</option>{(client.analytics_connections || []).map(property => <option key={property.id} value={property.id}>{property.property_name || property.name} · {property.property_id}</option>)}</select><small>Only this property contributes to the combined client total.</small></label>{usesLeads && <label><span>Lead event</span><input value={leadEvent} onChange={event => setLeadEvent(event.target.value)} placeholder="generate_lead"/><small>Defaults to generate_lead. Use the exact GA4 event name.</small></label>}</div><div className="connection-actions"><button className="ops-primary" disabled={save.isPending || (usesLeads && !/^[A-Za-z0-9_]+$/.test(leadEvent))} onClick={() => save.mutate()}>{save.isPending ? 'Saving and queueing backfill…' : 'Save analytics settings'}</button></div>{save.isSuccess && <p className="scoped-success">Settings saved. A 30-day GA4 refresh was queued.</p>}{save.isError && <p className="connection-error">{save.error?.response?.data?.message || 'Analytics settings could not be saved.'}</p>}</section>
}
