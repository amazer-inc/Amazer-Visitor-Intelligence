/**
 * Resolve an API endpoint path against the configured base URL without duplicating /api/.
 * Preserves /api/v1/... for local dev (e.g. http://localhost:4000/api/v1/...)
 * and strips leading /api/ when base URL already ends with /amazer-api or /api.
 */
export function buildAmazerApiUrl(baseUrl, endpointPath) {
  const cleanBase = String(baseUrl || '').replace(/\/+$/, '');
  let cleanPath = String(endpointPath || '').replace(/^\/+/, '');
  if (/\/(amazer-api|api)$/i.test(cleanBase)) {
    cleanPath = cleanPath.replace(/^api\//i, '');
  }
  return `${cleanBase}/${cleanPath}`;
}
