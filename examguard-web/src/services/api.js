const BASE_URL = 'http://127.0.0.1:8000/api'
const TOKEN_KEY = 'examguard_token'
const USER_KEY = 'examguard_user'

let unauthorizedHandler = null

export function setUnauthorizedHandler(handler) {
  unauthorizedHandler = handler
}

export function extractErrorMessage(error, fallback = 'Une erreur est survenue.') {
  const data = error?.response?.data
  if (data?.errors && typeof data.errors === 'object') {
    const firstKey = Object.keys(data.errors)[0]
    if (firstKey && Array.isArray(data.errors[firstKey]) && data.errors[firstKey][0]) {
      return data.errors[firstKey][0]
    }
  }
  if (data?.message) {
    return data.message
  }
  return error?.message || fallback
}

async function request(method, url, body = undefined, config = {}) {
  const token = localStorage.getItem(TOKEN_KEY)
  const isFormData = typeof FormData !== 'undefined' && body instanceof FormData
  const headers = {
    Accept: 'application/json',
    ...(body !== undefined && !isFormData ? { 'Content-Type': 'application/json' } : {}),
    ...config.headers,
  }

  if (token) {
    headers.Authorization = `Bearer ${token}`
  }

  let fullUrl = `${BASE_URL}${url.startsWith('/') ? url : `/${url}`}`
  if (config.params && typeof config.params === 'object') {
    const search = new URLSearchParams()
    for (const [key, value] of Object.entries(config.params)) {
      if (value !== undefined && value !== null && value !== '') {
        search.append(key, String(value))
      }
    }
    const qs = search.toString()
    if (qs) {
      fullUrl += `?${qs}`
    }
  }

  const response = await fetch(fullUrl, {
    method,
    headers,
    credentials: 'include',
    body: body === undefined ? undefined : isFormData ? body : JSON.stringify(body),
  })

  let data = null
  const text = await response.text()
  if (text) {
    try {
      data = JSON.parse(text)
    } catch {
      data = { message: text }
    }
  }

  if (!response.ok) {
    const error = new Error(data?.message || `Erreur HTTP ${response.status}`)
    error.response = {
      status: response.status,
      data,
    }
    error.userMessage = extractErrorMessage(error)

    if (response.status === 401 && !url.includes('/auth/login')) {
      localStorage.removeItem(TOKEN_KEY)
      localStorage.removeItem(USER_KEY)
      if (typeof unauthorizedHandler === 'function') {
        unauthorizedHandler(error.userMessage)
      }
    }

    throw error
  }

  return {
    data,
    status: response.status,
  }
}

const api = {
  defaults: {
    baseURL: BASE_URL,
  },
  get(url, config = {}) {
    return request('GET', url, undefined, config)
  },
  post(url, data = {}, config = {}) {
    return request('POST', url, data, config)
  },
  put(url, data = {}, config = {}) {
    return request('PUT', url, data, config)
  },
  patch(url, data = {}, config = {}) {
    return request('PATCH', url, data, config)
  },
  delete(url, config = {}) {
    return request('DELETE', url, undefined, config)
  },
  upload(url, formData, config = {}) {
    return request('POST', url, formData, config)
  },
  async download(url) {
    const token = localStorage.getItem(TOKEN_KEY)
    const headers = token ? { Authorization: `Bearer ${token}` } : {}
    const fullUrl = `${BASE_URL}${url.startsWith('/') ? url : `/${url}`}`
    const response = await fetch(fullUrl, { headers, credentials: 'include' })

    if (!response.ok) {
      let message = `Erreur HTTP ${response.status}`
      try {
        const data = await response.json()
        message = extractErrorMessage({ response: { data } }, message)
      } catch {
        // réponse non JSON
      }
      const error = new Error(message)
      error.response = { status: response.status, data: { message } }
      throw error
    }

    return response.blob()
  },
}

export default api
