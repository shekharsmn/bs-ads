import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { AlertTriangle, ArrowLeft, DatabaseZap, ExternalLink, FileText, HeartPulse, LayoutDashboard, RefreshCw } from 'lucide-react'
import { api } from '../api/client'
import CampaignColumnConfigurator from '../components/CampaignColumnConfigurator'
import CreativePerformancePanel, { AdCreativePreview, CreativeVerdictBadge } from '../components/CreativePerformancePanel'
import PerformanceMetricsTable from '../components/PerformanceMetricsTable'
import PerformancePeriodControl from '../components/PerformancePeriodControl'
import PerformanceTrendChart from '../components/PerformanceTrendChart'
import PerformanceFunnel from '../components/PerformanceFunnel'
import AuditReadinessPanel from '../components/AuditReadinessPanel'
import { ScopedAlerts, ScopedConnections, ScopedDataHealth, ScopedReports } from '../components/ScopedOperations'
import { AsyncStateNotice } from '../components/ui/AsyncState'
import { useAuth } from '../context/AuthContext'
import useCampaignColumns from '../hooks/useCampaignColumns'
import { completedPeriodRange, formatMoney, metricColumnsFor, objectiveMetricKeys, reportingObjectiveLabel } from '../lib/performance'
import { adPlatformEntityUrl, adPlatformLabel } from '../lib/adPlatformDeepLinks'
import { accountPerformancePath, adGroupPerformancePath, adPerformancePath, campaignPerformancePath, commandCenterPath } from '../lib/performanceRoutes'

const accountSections = [
  ['details', 'Details', <LayoutDashboard key="details-icon" size={14}/>],
  ['alerts', 'Alerts', <AlertTriangle key="alerts-icon" size={14}/>],
  ['data-health', 'Data health', <HeartPulse key="health-icon" size={14}/>],
  ['reports', 'Reports', <FileText key="reports-icon" size={14}/>],
  ['connection', 'Connection', <DatabaseZap key="connection-icon" size={14}/>],
]

export default function PerformanceDrilldownPage() {
  const { clientId, accountId, campaignId, groupId, adId } = useParams()
  const [search, setSearch] = useSearchParams()
  const navigate = useNavigate()
  const { user } = useAuth()
  const queryClient = useQueryClient()
  const [refreshPolling, setRefreshPolling] = useState(false)
  const [refreshOverrideAvailableAt, setRefreshOverrideAvailableAt] = useState(null)
  const [countdownClock, setCountdownClock] = useState(() => Date.now())
  const accountQuery = useQuery({ queryKey: ['performance-account', accountId], queryFn: () => api.getPerformanceAccount(accountId).then(response => response.data), enabled: Boolean(accountId), refetchInterval: refreshPolling ? 5_000 : false })
  const account = accountQuery.data
  const effectiveObjective = account?.effective_reporting_objective || account?.client?.objective
  const campaignColumns = useCampaignColumns({ userId: user?.id, accountId: account?.id, objective: effectiveObjective })
  const campaignMetricColumns = metricColumnsFor(campaignColumns.keys)
  const objectiveMetricColumns = metricColumnsFor(objectiveMetricKeys(effectiveObjective))
  const range = search.get('range') || '30d'
  const preset = completedPeriodRange(range, account?.timezone)
  const dates = { start_date: search.get('start_date') || preset.start_date, end_date: search.get('end_date') || preset.end_date }
  const queryString = new URLSearchParams({ range, ...dates }).toString()
  const section = search.get('section') || 'details'
  const updatePeriod = next => setSearch(current => { const merged = new URLSearchParams(current); Object.entries(next).forEach(([key, value]) => value ? merged.set(key, value) : merged.delete(key)); return merged }, { replace: true })
  const selectSection = value => setSearch(current => { const next = new URLSearchParams(current); next.set('section', value); return next }, { replace: true })
  const enabled = Boolean(account)
  const overview = useQuery({ queryKey: ['account-overview', accountId, dates], queryFn: () => api.getAccountPerformance(accountId, dates).then(response => response.data), enabled: enabled && !campaignId, refetchInterval: refreshPolling ? 5_000 : false })
  const campaigns = useQuery({ queryKey: ['account-campaigns', accountId, dates], queryFn: () => api.getAccountCampaigns(accountId, dates).then(response => response.data), enabled: enabled && !campaignId, refetchInterval: refreshPolling ? 5_000 : false })
  const groups = useQuery({ queryKey: ['campaign-ad-groups', accountId, campaignId, dates], queryFn: () => api.getCampaignAdGroups(accountId, campaignId, dates).then(response => response.data), enabled: enabled && Boolean(campaignId) && !groupId })
  const ads = useQuery({ queryKey: ['ad-group-ads', accountId, campaignId, groupId, dates], queryFn: () => api.getAdGroupAds(accountId, campaignId, groupId, dates).then(response => response.data), enabled: enabled && Boolean(groupId) && !adId })
  const ad = useQuery({ queryKey: ['ad-performance', accountId, campaignId, groupId, adId, dates], queryFn: () => api.getAdPerformance(accountId, campaignId, groupId, adId, dates).then(response => response.data), enabled: enabled && Boolean(adId) })
  const activeQueries = [accountQuery, ...(adId ? [ad] : groupId ? [ads] : campaignId ? [groups] : [overview, campaigns])]
  const forceRefresh = useMutation({
    mutationFn: () => api.refreshPerformanceAccount(accountId),
    onSuccess: response => {
      setRefreshOverrideAvailableAt(response.data.refresh?.available_at || null)
      setCountdownClock(Date.now())
      setRefreshPolling({ joined: response.data.joined_existing })
      accountQuery.refetch()
      overview.refetch()
      campaigns.refetch()
    },
    onError: error => {
      setRefreshOverrideAvailableAt(error.response?.data?.refresh?.available_at || null)
      setCountdownClock(Date.now())
    },
  })
  const updateAccountSettings = useMutation({
    mutationFn: settings => api.updateAdAccount(accountId, settings),
    onSuccess: response => {
      queryClient.setQueryData(['performance-account', accountId], current => ({ ...response.data.account, refresh: current?.refresh, meta_collection_policy_defaults: current?.meta_collection_policy_defaults }))
      queryClient.invalidateQueries({ queryKey: ['performance-accounts'] })
      queryClient.invalidateQueries({ queryKey: ['client-performance', clientId] })
      queryClient.invalidateQueries({ queryKey: ['account-overview', accountId] })
      queryClient.invalidateQueries({ queryKey: ['ad-group-ads', accountId] })
      queryClient.invalidateQueries({ queryKey: ['ad-performance', accountId] })
    },
  })
  const refreshAvailableAt = latestCooldown(account?.refresh?.available_at, refreshOverrideAvailableAt)
  const cooldownSeconds = secondsUntil(refreshAvailableAt, countdownClock)
  useEffect(() => {
    if (!refreshAvailableAt || cooldownSeconds === 0) return undefined
    const interval = window.setInterval(() => setCountdownClock(Date.now()), 1_000)
    return () => window.clearInterval(interval)
  }, [cooldownSeconds, refreshAvailableAt])
  useEffect(() => {
    if (!refreshPolling) return undefined
    const timeout = window.setTimeout(() => setRefreshPolling(false), 2 * 60_000)
    return () => window.clearTimeout(timeout)
  }, [refreshPolling])

  const level = adId ? 'ad' : groupId ? 'group' : campaignId ? 'campaign' : 'account'
  const payload = adId ? ad.data : groupId ? ads.data : level === 'campaign' ? groups.data : overview.data
  const selectedAd = adId && payload?.ad ? { ad: payload.ad, metrics: payload.metrics } : null
  const title = level === 'ad' ? selectedAd?.ad?.name : level === 'group' ? payload?.ad_group?.name : level === 'campaign' ? payload?.campaign?.name : account?.name
  const metrics = level === 'account' ? overview.data?.metrics : payload?.metrics
  const funnel = level === 'account' ? overview.data?.funnel : payload?.funnel
  const trendColumns = objectiveMetricColumns
  const series = level === 'account' ? overview.data?.series : payload?.series
  const childLabel = level === 'account' ? 'Campaigns' : level === 'campaign' ? (account?.platform === 'meta' ? 'Ad sets' : 'Ad groups') : level === 'group' ? 'Ads' : null
  const childNoun = level === 'account' ? 'campaign' : account?.platform === 'meta' ? 'ad set' : 'ad group'
  const groupLabel = account?.platform === 'meta' ? 'Ad set' : 'Ad group'
  const platformLabel = adPlatformLabel(account?.platform)
  const saveTargetCost = (key, rawValue) => {
    const current = account?.target_costs?.[key]
    if ((rawValue === '' && current == null) || (rawValue !== '' && Number(rawValue) === Number(current))) return
    const next = { ...(account?.target_costs || {}) }
    if (rawValue === '') delete next[key]
    else next[key] = Number(rawValue)
    updateAccountSettings.mutate({ target_costs: Object.keys(next).length ? next : null })
  }
  const platformUrlFor = ({ campaign, adGroup, ad } = {}) => adPlatformEntityUrl({
    platform: account?.platform,
    accountId: account?.external_id,
    campaignId: campaign?.external_id,
    adGroupId: adGroup?.external_id,
    adId: ad?.external_id,
  })
  const rows = level === 'account'
    ? (campaigns.data?.campaigns || []).map(row => ({ entity: row.campaign, metrics: row.metrics, platformUrl: platformUrlFor({ campaign: row.campaign }) }))
    : level === 'campaign'
      ? (groups.data?.ad_groups || []).map(row => ({ entity: row.ad_group, metrics: row.metrics, platformUrl: platformUrlFor({ campaign: groups.data?.campaign, adGroup: row.ad_group }) }))
      : level === 'group' ? (ads.data?.ads || []).map(row => ({ entity: row.ad, metrics: row.metrics, creative: row.ad.creative, verdict: row.verdict, platformUrl: platformUrlFor({ campaign: ads.data?.campaign, adGroup: ads.data?.ad_group, ad: row.ad }) })) : []

  const selectedPlatformUrl = level === 'campaign'
    ? platformUrlFor({ campaign: payload?.campaign })
    : level === 'group'
      ? platformUrlFor({ campaign: payload?.campaign, adGroup: payload?.ad_group })
      : level === 'ad'
        ? platformUrlFor({ campaign: payload?.campaign, adGroup: payload?.ad_group, ad: selectedAd?.ad })
        : null

  const openChild = level === 'account'
    ? entity => navigate(campaignPerformancePath(clientId, accountId, entity.id, queryString))
    : level === 'campaign'
      ? entity => navigate(adGroupPerformancePath(clientId, accountId, campaignId, entity.id, queryString))
      : level === 'group' ? entity => navigate(adPerformancePath(clientId, accountId, campaignId, groupId, entity.id, queryString)) : null

  const accountPath = accountPerformancePath(clientId, accountId, queryString)
  const campaignPath = campaignId ? campaignPerformancePath(clientId, accountId, campaignId, queryString) : null
  const groupPath = groupId ? adGroupPerformancePath(clientId, accountId, campaignId, groupId, queryString) : null
  const coolingDown = cooldownSeconds > 0
  const refreshLabel = forceRefresh.isPending ? 'Starting…' : coolingDown ? `Refresh in ${formatCountdown(cooldownSeconds)}` : 'Refresh data'
  const refreshFailed = forceRefresh.isError && forceRefresh.error?.response?.status !== 429

  return <main className="performance-page drilldown-page">
    <nav className="performance-breadcrumbs" aria-label="Breadcrumb"><Link to={commandCenterPath}>Command Center</Link>{account && <><span>/</span><Link to={`/clients/${clientId}`}>{account.client?.name}</Link><span>/</span><Link to={accountPath}>{account.name}</Link></>}{payload?.campaign && level !== 'account' && <><span>/</span>{level === 'campaign' ? <strong>{payload.campaign.name}</strong> : <Link to={campaignPath}>{payload.campaign.name}</Link>}</>}{payload?.ad_group && <><span>/</span>{level === 'group' ? <strong>{payload.ad_group.name}</strong> : <Link to={groupPath}>{payload.ad_group.name}</Link>}</>}{selectedAd?.ad && <><span>/</span><strong>{selectedAd.ad.name}</strong></>}</nav>
    <header className="performance-page-head"><div><p className="ops-eyebrow">{level === 'account' ? `${account?.platform === 'google' ? 'Google Ads' : 'Meta'} account` : level === 'campaign' ? 'Campaign performance' : level === 'ad' ? 'Ad performance' : account?.platform === 'meta' ? 'Ad set performance' : 'Ad group performance'}</p><h1>{title || 'Loading performance…'}</h1><p>{dates.start_date} — {dates.end_date} · {account?.timezone}</p></div><div className="performance-page-actions">{level === 'account' && <button className="performance-refresh" disabled={!account || forceRefresh.isPending || coolingDown} onClick={() => forceRefresh.mutate()}><RefreshCw className={forceRefresh.isPending ? 'spin' : ''} size={14}/>{refreshLabel}</button>}{selectedPlatformUrl && <a className="platform-open-link" href={selectedPlatformUrl} target="_blank" rel="noreferrer">Open in {platformLabel}<ExternalLink size={14}/></a>}<PerformancePeriodControl range={range} startDate={dates.start_date} endDate={dates.end_date} timezone={account?.timezone} onChange={updatePeriod}/></div></header>
    {level === 'account' && (refreshPolling || refreshFailed) && <div className="performance-status-line" aria-live="polite">{refreshPolling && <span className="performance-refresh-state">{refreshPolling.joined ? 'Refresh already queued or running.' : 'Refresh queued; updating automatically.'}</span>}{refreshFailed && <span className="performance-refresh-state error">Refresh could not be started.</span>}</div>}
    {level === 'account' && account && <div className="performance-context-links" role="tablist" aria-label="Account sections">{accountSections.map(([value, label, icon]) => <button key={value} role="tab" aria-selected={section === value} aria-controls="account-section-panel" className={section === value ? 'active' : ''} onClick={() => selectSection(value)}>{icon} {label}</button>)}</div>}
    {level === 'account' && account ? <div id="account-section-panel" className="account-section-panel" role="tabpanel">
      {section === 'details' && <>
        <AsyncStateNotice queries={activeQueries}/>
        <AuditReadinessPanel readiness={overview.data?.audit_readiness} policy={account.meta_collection_policy} defaults={account.meta_collection_policy_defaults} saving={updateAccountSettings.isPending} onSave={['admin', 'marketer'].includes(user?.role) ? policy => updateAccountSettings.mutate({ meta_collection_policy: policy }) : undefined}/>
        <section className="performance-objective-control"><div><strong>Reporting objective</strong><small>Controls result classification and the default performance metrics for this account.</small></div>{['admin', 'marketer'].includes(user?.role) ? <select aria-label="Reporting objective" value={account.reporting_objective || ''} disabled={updateAccountSettings.isPending} onChange={event => updateAccountSettings.mutate({ reporting_objective: event.target.value || null })}><option value="">Inherit client ({reportingObjectiveLabel(account.client?.objective)})</option><option value="lead_gen">Lead generation</option><option value="ecommerce">Ecommerce</option><option value="both">Lead + ecommerce</option><option value="app_installs">App installs</option></select> : <span>{reportingObjectiveLabel(effectiveObjective)}</span>}{updateAccountSettings.isPending && <em>Saving account settings…</em>}{updateAccountSettings.isError && <em className="error">{updateAccountSettings.error?.response?.data?.message || 'Could not update the account settings.'}</em>}</section>
        <section className="performance-target-control"><div><strong>Winning cost targets</strong><small>Verdicts use these business targets first; blank targets use a leave-one-out 90-day peer median.</small></div><div className="performance-target-inputs">{[['leads', 'Target CPL'], ['purchases', 'Target purchase CPA'], ['installs', 'Target CPI']].map(([key, label]) => { const peerMedian = overview.data?.creative_performance?.fallback_targets?.[key]; const configured = account.target_costs?.[key]; return <label key={`${key}-${configured ?? ''}`}><span>{label}</span>{['admin', 'marketer'].includes(user?.role) ? <div><b>{account.currency}</b><input aria-label={label} type="number" min="0.01" step="0.01" placeholder={peerMedian ? String(Number(peerMedian).toFixed(2)) : 'Set target'} defaultValue={configured ?? ''} disabled={updateAccountSettings.isPending} onBlur={event => saveTargetCost(key, event.target.value)}/></div> : <strong>{configured ? formatMoney(configured, account.currency) : 'Using historical fallback'}</strong>}<small className="performance-target-fallback">90-day peer median: {peerMedian ? formatMoney(peerMedian, account.currency) : 'not enough peer history'}</small></label> })}</div></section>
        <section className="performance-kpis">{objectiveMetricColumns.map(column => <div key={column.key}><span>{column.label}</span><strong>{column.format(metrics?.[column.key], account?.currency)}</strong></div>)}</section>
        <PerformanceFunnel funnel={funnel} currency={account?.currency}/>
        <PerformanceTrendChart series={series} currency={account?.currency} columns={trendColumns} ariaLabel="Account daily performance trend"/>
        <section className="performance-children"><div className="performance-section-head"><div><h2>{childLabel}</h2><p>{`Select ${childNoun === 'ad set' ? 'an' : 'a'} ${childNoun} to inspect the next level.`}</p></div><CampaignColumnConfigurator columnKeys={campaignColumns.keys} onChange={campaignColumns.setKeys} onReset={campaignColumns.reset}/></div><PerformanceMetricsTable label={childLabel.slice(0, -1)} rows={rows} currency={account?.currency} onOpen={openChild} platformLabel={platformLabel} metricColumns={campaignMetricColumns}/></section>
        <CreativePerformancePanel data={overview.data?.creative_performance} clientId={clientId} accountId={account.id} query={queryString}/>
      </>}
      {section === 'alerts' && <ScopedAlerts clientId={clientId} accountId={account.id} limit={25}/>} 
      {section === 'data-health' && <ScopedDataHealth clientId={clientId} accountId={account.id} limit={25}/>} 
      {section === 'reports' && <ScopedReports clientId={clientId} accountId={account.id} limit={25}/>} 
      {section === 'connection' && <ScopedConnections clientId={clientId} accountId={account.id}/>} 
    </div> : <>
      <AsyncStateNotice queries={activeQueries}/>
      {level !== 'account' && <section className="performance-kpis">{objectiveMetricColumns.map(column => <div key={column.key}><span>{column.label}</span><strong>{column.format(metrics?.[column.key], account?.currency)}</strong></div>)}</section>}
      {level !== 'account' && <PerformanceFunnel funnel={funnel} currency={account?.currency}/>}
      {level !== 'account' && <PerformanceTrendChart series={series} currency={account?.currency} columns={trendColumns} ariaLabel={`${level === 'campaign' ? 'Campaign' : level === 'group' ? groupLabel : 'Ad'} daily performance trend`}/>}
      {level !== 'account' && level !== 'ad' && <section className="performance-children"><div className="performance-section-head"><div><h2>{childLabel}</h2><p>{level === 'group' ? 'Select an ad to inspect its performance.' : `Select ${childNoun === 'ad set' ? 'an' : 'a'} ${childNoun} to inspect the next level.`}</p></div><button onClick={() => navigate(-1)}><ArrowLeft size={14}/> Back</button></div><PerformanceMetricsTable label={childLabel.slice(0, -1)} rows={rows} currency={account?.currency} onOpen={openChild} platformLabel={platformLabel} metricColumns={campaignMetricColumns}/></section>}
    </>}
    {level === 'ad' && <section className="performance-children ad-detail-section"><div className="performance-section-head"><div><h2>Ad details</h2><p>Creative media and copy are loaded from platform metadata; media files stay on the platform CDN.</p></div><div className="ad-detail-verdict"><CreativeVerdictBadge verdict={payload?.verdict}/><button onClick={() => navigate(-1)}><ArrowLeft size={14}/> Back to ads</button></div></div><div className="ad-creative-detail"><AdCreativePreview creative={selectedAd?.ad?.creative} name={selectedAd?.ad?.name} large/><div><strong className="ad-creative-name">{selectedAd?.ad?.name}</strong><p>{payload?.verdict?.reason}</p>{selectedAd?.ad?.creative?.destination_urls?.[0] && <a href={selectedAd.ad.creative.destination_urls[0]} target="_blank" rel="noreferrer">Open landing page <ExternalLink size={13}/></a>}</div></div><dl className="ad-detail-grid"><div><dt>Status</dt><dd><span className="entity-status">{selectedAd?.ad?.status || 'Unknown'}</span></dd></div><div><dt>Format</dt><dd>{selectedAd?.ad?.type || 'Not reported'}</dd></div><div><dt>Platform</dt><dd>{platformLabel}</dd></div><div><dt>Ad ID</dt><dd className="mono">{selectedAd?.ad?.external_id || 'Not reported'}</dd></div><div><dt>Client</dt><dd>{account?.client?.name || 'Not reported'}</dd></div><div><dt>Ad account</dt><dd><Link to={accountPath}>{account?.name || 'Not reported'}</Link><small className="mono">{account?.external_id}</small></dd></div><div><dt>Campaign</dt><dd><Link to={campaignPath}>{payload?.campaign?.name || 'Not reported'}</Link><small className="mono">{payload?.campaign?.external_id}</small></dd></div><div><dt>{groupLabel}</dt><dd><Link to={groupPath}>{payload?.ad_group?.name || 'Not reported'}</Link><small className="mono">{payload?.ad_group?.external_id}</small></dd></div><div><dt>Currency</dt><dd>{account?.currency || 'Not reported'}</dd></div><div><dt>Reporting timezone</dt><dd>{account?.timezone || 'Not reported'}</dd></div></dl></section>}
  </main>
}

function latestCooldown(...values) {
  return values.filter(Boolean).sort((left, right) => Date.parse(right) - Date.parse(left))[0] || null
}

function secondsUntil(availableAt, currentTime = Date.now()) {
  const timestamp = Date.parse(availableAt)
  return Number.isFinite(timestamp) ? Math.max(0, Math.ceil((timestamp - currentTime) / 1_000)) : 0
}

function formatCountdown(seconds) {
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`
}
