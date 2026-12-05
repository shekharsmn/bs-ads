export const hasAnalyticsConnection = (connections, clientId) => connections.some(connection => String(connection.client_id) === String(clientId))

export const groupAnalyticsConnections = connections => Object.values(connections.reduce((groups, connection) => {
  const key = String(connection.client_id)
  groups[key] ||= { client: connection.client, properties: [] }
  groups[key].properties.push(connection)
  return groups
}, {}))
