import { defineStore } from 'pinia'
import { ref } from 'vue'

export const useNotificationStore = defineStore('notifications', () => {
  const items = ref([])

  function push(message, type = 'primary', duration = 5000) {
    const id = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`
    items.value.push({ id, message, type })

    if (duration > 0) {
      setTimeout(() => {
        dismiss(id)
      }, duration)
    }

    return id
  }

  function notifySuccess(message) {
    return push(message, 'primary', 4500)
  }

  function notifyDelete(message) {
    return push(message, 'danger', 5000)
  }

  function notifyAlert(message) {
    return push(message, 'danger', 6500)
  }

  function dismiss(id) {
    items.value = items.value.filter((item) => item.id !== id)
  }

  return {
    items,
    push,
    notifySuccess,
    notifyDelete,
    notifyAlert,
    dismiss,
  }
})
