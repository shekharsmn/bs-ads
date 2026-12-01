export function discoveryErrorMessage(requestError) {
  if (requestError.response?.data?.message) return requestError.response.data.message
  if (requestError.response?.data?.error) return requestError.response.data.error
  if (requestError.code === 'ECONNABORTED') return 'Account discovery took too long. Please try again.'
  if (!requestError.response) return 'Could not reach the server during account discovery. Please try again.'
  return 'Account discovery failed.'
}

const accessErrorMarkers = [
  'access_denied',
  'authentication',
  'authorization',
  'customer_not_enabled',
  'expired token',
  'invalid_grant',
  'no refresh token',
  'permission_denied',
  'refresh token',
  'unauthenticated',
  'user_permission_denied',
]

const reportingQueryErrorMarkers = [
  'prohibited_metric_in_select_or_where_clause',
  'queryerror',
]

export function connectionErrorGuidance(connection) {
  const error = String(connection?.last_error || '').toLowerCase()

  if (reportingQueryErrorMarkers.some(marker => error.includes(marker))) {
    return 'Data refresh failed after authorization. Re-authorizing will not fix this reporting-query error.'
  }
  if (!error || accessErrorMarkers.some(marker => error.includes(marker))) {
    return 'Access needs attention. Re-authorize if account discovery continues to fail.'
  }

  return 'Connection sync failed. Review the latest error before reconnecting.'
}
