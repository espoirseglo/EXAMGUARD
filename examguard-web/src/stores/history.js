import { defineStore } from 'pinia'
import { ref } from 'vue'

const HISTORY_STORAGE_PREFIX = 'examguard_activity_history:'

export function createHistoryScope(user, page) {
  if (!user?.id || !user?.role || !page) {
    throw new Error('Un utilisateur connecté et une page sont requis pour définir la portée de l’historique.')
  }

  return `${user.role}:${user.id}:${page}`
}

export const useHistoryStore = defineStore('history', () => {
  const entriesByScope = ref({})

  function getStorageKey(scope) {
    if (!scope) {
      throw new Error('Une portée est requise pour accéder à l’historique.')
    }

    return `${HISTORY_STORAGE_PREFIX}${encodeURIComponent(scope)}`
  }

  function entriesFor(scope) {
    const key = getStorageKey(scope)
    if (!Object.hasOwn(entriesByScope.value, scope)) {
      const raw = localStorage.getItem(key)
      entriesByScope.value[scope] = raw ? JSON.parse(raw) : []
    }

    return entriesByScope.value[scope]
  }

  function persist(scope) {
    localStorage.setItem(
      getStorageKey(scope),
      JSON.stringify(entriesByScope.value[scope].slice(0, 40))
    )
  }

  function addEntry({ title, details = '', category = 'action', status = 'info' }, scope) {
    const entries = entriesFor(scope)
    entries.unshift({
      id: `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
      title,
      details,
      category,
      status,
      timestamp: new Date().toLocaleString('fr-FR'),
    })
    entriesByScope.value[scope] = entries.slice(0, 40)
    persist(scope)
  }

  function clearHistory(scope) {
    entriesByScope.value[scope] = []
    persist(scope)
  }

  return {
    entriesFor,
    addEntry,
    clearHistory,
  }
})
