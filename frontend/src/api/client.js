export class ApiError extends Error {
  constructor(status, errors = [], fields = {}) {
    const messages = {
      401: 'Неверные данные входа или срок сессии истёк. Войдите снова.',
      403: 'Недостаточно прав для этого действия.',
      404: 'Запрошенные данные не найдены. Обновите список.',
      409: 'Действие недоступно в текущем состоянии. Обновите данные.',
      419: 'Срок действия формы истёк. Повторите запрос.',
      422: 'Проверьте введённые данные и ограничения заказа.',
      429: 'Слишком много запросов. Подождите минуту и повторите попытку.',
    }
    super(messages[status] || 'Сервис недоступен. Проверьте соединение и повторите попытку.')
    this.status = status
    this.errors = errors
    this.fields = fields
  }
}

// A token lives only in this instance's memory; never in URLs or browser storage.
export function createApi(onUnauthorized = () => {}, { browserSession = false } = {}) {
  let token = null
  let generation = 0
  const base = (import.meta.env.VITE_API_BASE_URL || '/api').replace(/\/+$/, '')
  const csrfCookie = () => document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='))?.slice(11)
  const api = {
    reset() { token = null; generation++ },
    setToken(value) { token = value; generation++ },
    async request(path, { method = 'GET', body, authenticated = true, importOwner, checkoutKey, checkoutCart } = {}) {
      const session = generation
      const controller = new AbortController()
      const timer = setTimeout(() => controller.abort(), 15000)
      const headers = { Accept: 'application/json', 'Accept-Language': 'ru' }
      if (browserSession) headers['X-Pizza-Client'] = 'spa'
      if (importOwner !== undefined) headers['X-Pizza-Import-Account'] = String(importOwner)
      if (checkoutKey) headers['Idempotency-Key'] = checkoutKey
      if (checkoutCart) headers['X-Pizza-Checkout-Cart'] = checkoutCart
      if (body !== undefined) headers['Content-Type'] = 'application/json'
      if (authenticated && token) headers.Authorization = `Bearer ${token}`
      try {
        if (browserSession && new URL(base, location.href).origin !== location.origin) throw new ApiError(0)
        if (browserSession && !['GET', 'HEAD', 'OPTIONS'].includes(method)) {
          if (!authenticated || !csrfCookie()) {
            await api.request('/csrf-cookie', { authenticated: false })
          }
          const csrf = csrfCookie()
          if (!csrf) throw new ApiError(419)
          headers['X-XSRF-TOKEN'] = decodeURIComponent(csrf)
        }
        if (authenticated && session !== generation) throw new ApiError(401)
        const response = await fetch(`${base}${path}`, {
          method, headers, body: body === undefined ? undefined : JSON.stringify(body),
          signal: controller.signal, cache: 'no-store', redirect: browserSession ? 'error' : 'follow',
          credentials: browserSession ? 'same-origin' : 'omit',
        })
        if (authenticated && session !== generation) throw new ApiError(401)
        if (!response.ok) {
          if (response.status === 401 && authenticated) onUnauthorized()
          if (response.status === 419 && browserSession) {
            await api.request('/csrf-cookie', { authenticated: false })
          }
          let errors = []
          let fields = {}
          if (response.status === 422) {
            const data = await response.json().catch(() => null)
            fields = Object.fromEntries(Object.entries(data?.errors || {}).slice(0, 30).map(([key, messages]) => [key, [messages].flat().filter(value => typeof value === 'string').slice(0, 4).map(value => value.slice(0, 300))]))
            errors = Object.values(fields).flat()
              .filter(value => typeof value === 'string').slice(0, 12).map(value => value.slice(0, 300))
          } else if (response.status === 409 && checkoutKey) {
            const data = await response.json().catch(() => null)
            if (typeof data?.message === 'string') errors = [data.message.slice(0, 300)]
          }
          throw new ApiError(response.status, errors, fields)
        }
        if (response.status === 204) return null
        const data = await response.json()
        if (authenticated && session !== generation) throw new ApiError(401)
        return data
      } catch (error) {
        throw error instanceof ApiError ? error : new ApiError(0)
      } finally { clearTimeout(timer) }
    },
  }
  return api
}

export function resource(document) {
  if (!document?.data || typeof document.data !== 'object') throw new ApiError(0)
  return document.data
}
