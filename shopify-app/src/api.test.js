import { afterEach, describe, expect, it, vi } from 'vitest'
import { merchantApi } from './api'
afterEach(() => { vi.unstubAllGlobals(); document.head.innerHTML = ''; delete window.shopify })
describe('Shopify-only authentication', () => {
  it('explains a provider access denial without exposing provider responses', async () => {
    document.head.innerHTML = '<meta name="shopify-registration" content="public">'
    window.shopify = { idToken: async () => 'jwt' }
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 401, json: async () => ({ message: 'access_denied' }) }))
    await expect(merchantApi('session')).rejects.toThrow('Check this app’s permissions and protected customer data access in Shopify.')
  })
  it('requires Shopify identity, never redirects to agency login', async () => {
    await expect(merchantApi('report')).rejects.toThrow('Shopify admin')
  })
  it('requests a current token and does not send agency cookies', async () => {
    document.head.innerHTML = '<meta name="shopify-registration" content="pilot">'
    window.shopify = { idToken: vi.fn().mockResolvedValue('short-lived-token') }
    const fetch = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ orders: 2 }) }); vi.stubGlobal('fetch', fetch)
    expect(await merchantApi('report')).toEqual({ orders: 2 })
    expect(fetch.mock.calls[0][1]).toMatchObject({ credentials: 'omit', headers: { Authorization: 'Bearer short-lived-token', 'X-Shopify-Registration': 'pilot', 'ngrok-skip-browser-warning': '1' } })
  })
  it('surfaces reconnect errors rather than treating them as empty data', async () => {
    document.head.innerHTML = '<meta name="shopify-registration" content="pilot">'
    window.shopify = { idToken: async () => 'jwt' }
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 401, json: async () => ({ message: 'reconnect_required' }) }))
    await expect(merchantApi('report')).rejects.toThrow('reconnect_required')
  })
  it('handles tunnel warning responses without leaking raw parser errors', async () => {
    document.head.innerHTML = '<meta name="shopify-registration" content="pilot">'
    window.shopify = { idToken: async () => 'jwt' }
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('You are about to visit a free tunnel', { status: 200 })))
    await expect(merchantApi('session', { method: 'POST' })).rejects.toThrow('The store connection returned an unexpected response. Please retry.')
  })
  it('recovers a confirmed expired-token read once with a fresh token', async () => {
    document.head.innerHTML = '<meta name="shopify-registration" content="pilot">'
    window.shopify = { idToken: vi.fn().mockResolvedValueOnce('expired').mockResolvedValueOnce('fresh') }
    const fetch = vi.fn()
      .mockResolvedValueOnce(new Response(JSON.stringify({ message: 'invalid_identity' }), { status: 401, headers: { 'X-Shopify-Token-Expired': '1' } }))
      .mockResolvedValueOnce(new Response(JSON.stringify({ orders: 3 })))
    vi.stubGlobal('fetch', fetch)
    expect(await merchantApi('report')).toEqual({ orders: 3 })
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(fetch.mock.calls.map(call => call[1].headers.Authorization)).toEqual(['Bearer expired', 'Bearer fresh'])
  })
  it('bounds expired-token recovery and includes a safe request identifier in the error', async () => {
    document.head.innerHTML = '<meta name="shopify-registration" content="pilot">'
    window.shopify = { idToken: vi.fn().mockResolvedValue('jwt') }
    const fetch = vi.fn().mockImplementation(async () => new Response(JSON.stringify({ message: 'invalid_identity' }), { status: 401, headers: { 'X-Shopify-Token-Expired': '1', 'X-Request-ID': 'safe-request-id' } }))
    vi.stubGlobal('fetch', fetch)
    await expect(merchantApi('report')).rejects.toMatchObject({ message: expect.stringContaining('Shopify session'), requestId: 'safe-request-id' })
    expect(fetch).toHaveBeenCalledTimes(2)
  })
  it('never replays a write or retries an unclassified identity rejection', async () => {
    document.head.innerHTML = '<meta name="shopify-registration" content="pilot">'
    window.shopify = { idToken: vi.fn().mockResolvedValue('jwt') }
    for (const [options, headers] of [[{ method: 'POST' }, { 'X-Shopify-Token-Expired': '1' }], [{}, {}]]) {
      const fetch = vi.fn().mockResolvedValue(new Response(JSON.stringify({ message: 'invalid_identity' }), { status: 401, headers }))
      vi.stubGlobal('fetch', fetch)
      await expect(merchantApi(options.method ? 'refresh' : 'report', options)).rejects.toThrow('Shopify session')
      expect(fetch).toHaveBeenCalledTimes(1)
    }
  })
  it('does not reacquire a token or retry a cancelled report request', async () => {
    document.head.innerHTML = '<meta name="shopify-registration" content="pilot">'
    window.shopify = { idToken: vi.fn().mockResolvedValue('jwt') }
    const controller = new AbortController()
    const fetch = vi.fn().mockImplementation(async () => {
      controller.abort()
      return new Response('{}', { status: 401, headers: { 'X-Shopify-Token-Expired': '1' } })
    })
    vi.stubGlobal('fetch', fetch)
    await expect(merchantApi('report', { signal: controller.signal })).rejects.toMatchObject({ name: 'AbortError' })
    expect(fetch).toHaveBeenCalledTimes(1)
    expect(window.shopify.idToken).toHaveBeenCalledTimes(1)
  })
})
