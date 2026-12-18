<script setup>
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useNotificationStore } from '@/stores/notifications'
import { useHistoryStore } from '@/stores/history'

const props = defineProps({
  activeSection: {
    type: String,
    default: 'overview',
  },
  sections: {
    type: Array,
    default: () => [],
  },
  historyScope: {
    type: String,
    required: true,
  },
})

const emit = defineEmits(['select-section'])

const router = useRouter()
const auth = useAuthStore()
const notifications = useNotificationStore()
const history = useHistoryStore()

const roleLabel = computed(() => {
  if (auth.role === 'admin') return 'Administrateur'
  if (auth.role === 'teacher') return 'Enseignant'
  if (auth.role === 'student') return 'Étudiant'
  return 'Invité'
})

async function handleLogout() {
  history.addEntry({
    title: 'Déconnexion',
    details: `${auth.user?.name || 'Utilisateur'} a quitté sa session.`,
    category: 'auth',
    status: 'info',
  }, props.historyScope)
  await auth.logout()
  notifications.notifySuccess('Déconnexion effectuée avec succès.')
  router.push({ name: 'login' })
}
</script>

<template>
  <aside class="eg-sidebar">
    <div class="eg-sidebar-top">
      <div class="eg-brand">
        <span class="eg-brand-title">ExamGuard</span>
        <span class="eg-brand-sub">{{ roleLabel }}</span>
      </div>

      <div v-if="auth.user" class="eg-user-box">
        <div class="eg-user-name">{{ auth.user.name }}</div>
        <div class="eg-user-meta">{{ auth.user.email }}</div>
        <div v-if="auth.user.matricule" class="eg-user-meta">
          Matricule : {{ auth.user.matricule }}
        </div>
      </div>

      <nav class="eg-nav">
        <button
          v-for="section in props.sections"
          :key="section.id"
          type="button"
          class="eg-nav-btn"
          :class="{ 'eg-nav-btn-active': props.activeSection === section.id }"
          @click="emit('select-section', section.id)"
        >
          {{ section.label }}
        </button>

      </nav>
    </div>

    <div class="eg-sidebar-bottom">
      <button type="button" class="eg-btn eg-btn-block eg-logout-btn" @click="handleLogout">
        Déconnexion
      </button>
    </div>
  </aside>
</template>

<style scoped>
.eg-sidebar {
  width: 270px;
  flex-shrink: 0;
  background-color: #1a73e1;
  color: #ffffff;
  padding: 1.5rem 1.25rem;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 1.5rem;
}

.eg-sidebar-top {
  display: flex;
  flex-direction: column;
  gap: 1.35rem;
}

.eg-brand {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  padding-bottom: 1rem;
  border-bottom: 2px solid #ffffff;
}

.eg-brand-title {
  font-size: 1.4rem;
  font-weight: 700;
  color: #ffffff;
}

.eg-brand-sub {
  font-size: 0.85rem;
  font-weight: 500;
  color: #ffffff;
}

.eg-user-box {
  background-color: var(--eg-card);
  color: #333333;
  border-radius: 12px;
  padding: 0.9rem;
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
}

.eg-user-name {
  font-weight: 600;
  font-size: 0.95rem;
}

.eg-user-meta {
  font-size: 0.78rem;
  word-break: break-word;
}

.eg-nav {
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
}

.eg-nav-btn,
.eg-nav-link {
  width: 100%;
  text-align: left;
  background-color: #1a73e1;
  color: #ffffff;
  border: none;
  border-radius: 10px;
  padding: 0.65rem 0.9rem;
  font-size: 0.9rem;
  font-weight: 600;
  cursor: pointer;
  text-decoration: none;
  display: block;
}

.eg-nav-btn-active {
  background-color: #f4f4f4;
  color: #1a73e1;
  border: none;
}

.eg-nav-btn:hover,
.eg-nav-link:hover,
.eg-nav-btn-active:hover {
  border: none;
}

.eg-logout-btn {
  border: 2px solid #ffffff;
}

@media (max-width: 900px) {
  .eg-sidebar {
    width: 100%;
  }
}
</style>
