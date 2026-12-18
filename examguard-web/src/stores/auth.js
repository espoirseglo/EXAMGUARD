import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import api from '@/services/api'

const TOKEN_KEY = 'examguard_token'
const USER_KEY = 'examguard_user'

export const useAuthStore = defineStore('auth', () => {
  const token = ref(localStorage.getItem(TOKEN_KEY) || '')
  const user = ref(loadStoredUser())

  function loadStoredUser() {
    try {
      const raw = localStorage.getItem(USER_KEY)
      return raw ? JSON.parse(raw) : null
    } catch {
      return null
    }
  }

  const isAuthenticated = computed(() => Boolean(token.value && user.value))
  const role = computed(() => user.value?.role || null)

  function setSession(newToken, newUser) {
    token.value = newToken
    user.value = newUser
    localStorage.setItem(TOKEN_KEY, newToken)
    localStorage.setItem(USER_KEY, JSON.stringify(newUser))
  }

  function clearSession() {
    token.value = ''
    user.value = null
    localStorage.removeItem(TOKEN_KEY)
    localStorage.removeItem(USER_KEY)
  }

  function getHomePathForRole(userRole = role.value) {
    if (userRole === 'admin') return '/admin'
    if (userRole === 'teacher') return '/teacher'
    if (userRole === 'student') return '/student'
    return '/login'
  }

  async function fetchCurrentUser() {
    if (!token.value) return null
    const { data } = await api.get('/user')
    user.value = data
    localStorage.setItem(USER_KEY, JSON.stringify(data))
    return data
  }

  async function login(credentials) {
    const { data } = await api.post('/auth/login', credentials)
    setSession(data.token, data.user)
    return data
  }

  async function register(payload) {
    const { data } = await api.post('/auth/register', payload)
    setSession(data.token, data.user)
    return data
  }

  async function logout() {
    try {
      if (token.value) {
        await api.post('/auth/logout')
      }
    } catch {
      // Clear local session even if token already expired
    } finally {
      clearSession()
    }
  }

  return {
    token,
    user,
    isAuthenticated,
    role,
    setSession,
    clearSession,
    getHomePathForRole,
    fetchCurrentUser,
    login,
    register,
    logout,
  }
})
