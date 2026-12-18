<script setup>
import { computed } from 'vue'
import { useHistoryStore } from '@/stores/history'

const props = defineProps({
  title: {
    type: String,
    default: 'Historique des tâches et épreuves récentes',
  },
  serverItems: {
    type: Array,
    default: () => [],
  },
  scope: {
    type: String,
    required: true,
  },
  maxItems: {
    type: Number,
    default: 6,
  },
})

const historyStore = useHistoryStore()

const combinedItems = computed(() => {
  const merged = [...props.serverItems, ...historyStore.entriesFor(props.scope)]
  return merged.slice(0, props.maxItems)
})

const hasLocalEntries = computed(() => historyStore.entriesFor(props.scope).length > 0)
</script>

<template>
  <section class="eg-history-section">
    <div class="eg-history-header">
      <h2 class="eg-section-title">{{ props.title }}</h2>
      <button
        v-if="hasLocalEntries"
        type="button"
        class="eg-btn eg-btn-sm"
        @click="historyStore.clearHistory(props.scope)"
      >
        Vider l'historique local
      </button>
    </div>

    <div v-if="combinedItems.length" class="eg-grid">
      <article v-for="item in combinedItems" :key="item.id" class="eg-card">
        <div class="eg-card-header">
          <h3 class="eg-card-title">{{ item.title }}</h3>
          <span
            class="eg-badge"
            :class="item.status === 'danger' ? 'eg-badge-danger' : ''"
          >
            {{ item.category || 'Historique' }}
          </span>
        </div>
        <div class="eg-card-body">
          <p class="eg-card-subtitle">{{ item.details || 'Action enregistrée.' }}</p>
        </div>
        <div class="eg-card-actions">
          <span class="eg-badge eg-badge-white">{{ item.timestamp }}</span>
        </div>
      </article>
    </div>

    <div v-else class="eg-grid">
      <article class="eg-card">
        <div class="eg-card-header">
          <h3 class="eg-card-title">Aucune activité enregistrée</h3>
          <span class="eg-badge">Historique</span>
        </div>
        <div class="eg-card-body">
          <p class="eg-card-subtitle">
            Les épreuves passées, actions administratives et tâches effectuées apparaîtront ici.
          </p>
        </div>
      </article>
    </div>
  </section>
</template>

<style scoped>
.eg-history-section {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.eg-history-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
}

.eg-history-header .eg-section-title {
  margin-bottom: 0;
}
</style>
