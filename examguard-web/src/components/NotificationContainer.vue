<script setup>
import { useNotificationStore } from '@/stores/notifications'

const notifications = useNotificationStore()
</script>

<template>
  <div v-if="notifications.items.length" class="eg-toast-stack" role="status" aria-live="polite">
    <div
      v-for="item in notifications.items"
      :key="item.id"
      :class="item.type === 'danger' ? 'eg-alert-danger' : 'eg-alert-primary'"
      class="eg-toast-item"
    >
      <span>{{ item.message }}</span>
      <button
        type="button"
        class="eg-toast-close"
        @click="notifications.dismiss(item.id)"
      >
        Fermer
      </button>
    </div>
  </div>
</template>

<style scoped>
.eg-toast-stack {
  position: fixed;
  top: 1rem;
  right: 1rem;
  z-index: 9999;
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
  max-width: 440px;
  width: calc(100vw - 2rem);
}

.eg-toast-item {
  border: 2px solid #ffffff;
}

.eg-toast-close {
  background-color: #1a73e1;
  color: #ffffff;
  border: 1px solid #ffffff;
  border-radius: 8px;
  padding: 0.25rem 0.65rem;
  font-size: 0.78rem;
  font-weight: 600;
  cursor: pointer;
  flex-shrink: 0;
}
</style>
