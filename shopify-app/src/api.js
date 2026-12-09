export async function merchantApi(path, options = {}) {
  const registration = document.querySelector('meta[name="shopify-registration"]')?.content
  if (!registration || !window.shopify?.idToken) throw new Error('Open SharkAds from Shopify admin to authenticate.')
  const request = async () => {
    options.signal?.throwIfAborted()
    const token = await window.shopify.idToken()
    options.signal?.throwIfAborted()
    return fetch(`/api/shopify/embedded/${path}`, {
      ...options, credentials: 'omit',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'ngrok-skip-browser-warning': '1', ...options.headers, Authorization: `Bearer ${token}`, 'X-Shopify-Registration': registration },
    })
  }
  let response = await request()
  // Only the server can identify a signed, otherwise valid expired identity.
  // Never replay a write, revoked installation or invalid signature.
  if ((options.method || 'GET').toUpperCase() === 'GET' && response.status === 401 && response.headers?.get('X-Shopify-Token-Expired') === '1') {
    response = await request()
  }
  if (response.status === 204) return null
  let result
  try { result = await response.json() }
  catch { throw new Error('The store connection returned an unexpected response. Please retry.') }
  if (!response.ok) {
    const messages = {
      access_denied: 'Shopify denied access to store data. Check this app’s permissions and protected customer data access in Shopify.',
      invalid_identity: 'Your Shopify session could not be verified. Retry or reopen SharkAds from Shopify admin.',
    }
    const error = new Error(messages[result?.message] || result?.message || 'The store request failed. Please retry.')
    error.requestId = response.headers?.get('X-Request-ID') || null
    throw error
  }
  return result
}
