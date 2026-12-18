<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import api, { extractErrorMessage } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useNotificationStore } from '@/stores/notifications'
import { createHistoryScope } from '@/stores/history'
import DashboardSidebar from '@/components/DashboardSidebar.vue'
import HistoryPanel from '@/components/HistoryPanel.vue'

const router = useRouter()
const auth = useAuthStore()
const notifications = useNotificationStore()
const historyScope = createHistoryScope(auth.user, 'student-dashboard')

const activeSection = ref('exams')
const sidebarSections = [
  { id: 'exams', label: 'Épreuves disponibles' },
  { id: 'history', label: 'Historique des épreuves' },
]

const exams = ref([])
const searchQuery = ref('')
const loading = ref(false)

const filteredExams = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  if (!q) return exams.value
  return exams.value.filter(
    (exam) =>
      exam.title.toLowerCase().includes(q) ||
      (exam.subject?.name || '').toLowerCase().includes(q) ||
      (exam.subject?.code || '').toLowerCase().includes(q)
  )
})

const completedHistoryItems = computed(() =>
  exams.value
    .filter((exam) => exam.attempt && ['submitted', 'flagged'].includes(exam.attempt.status))
    .map((exam) => ({
      id: `attempt-${exam.attempt.id}`,
      title: `${exam.title} (${exam.subject?.code || 'EXAM'})`,
      details: `Score : ${exam.attempt.score ?? 0} | Incidents : ${exam.attempt.tab_switch_count} | Pénalité : -${exam.attempt.penalty_points} pt(s).`,
      category: exam.attempt.status === 'flagged' ? 'Signalée' : 'Terminée',
      status: exam.attempt.status === 'flagged' ? 'danger' : 'info',
      timestamp: exam.attempt.submitted_at
        ? new Date(exam.attempt.submitted_at).toLocaleString('fr-FR')
        : 'Récemment',
    }))
)

async function loadExams() {
  loading.value = true
  try {
    const { data } = await api.get('/student/exams')
    exams.value = data
  } catch (error) {
    notifications.notifyAlert(
      extractErrorMessage(error, 'Impossible de charger la liste des examens.')
    )
  } finally {
    loading.value = false
  }
}

function openExamRoom(exam) {
  router.push({ name: 'student-exam-room', params: { id: exam.id } })
}

async function downloadExamDocument(doc) {
  try {
    const blob = await api.download(`/exam-documents/${doc.id}/download`)
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = doc.original_name || 'document.pdf'
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  } catch (error) {
    notifications.notifyAlert(
      extractErrorMessage(error, 'Impossible de télécharger ce document.')
    )
  }
}

function getAttemptLabel(exam) {
  if (!exam.attempt) return 'Non démarré'
  if (exam.attempt.status === 'in_progress') return 'En cours'
  if (exam.attempt.status === 'flagged') return 'Signalée (Flagged)'
  return 'Soumise'
}

onMounted(() => {
  loadExams()
})
</script>

<template>
  <div class="eg-dashboard-layout">
    <DashboardSidebar
      :active-section="activeSection"
      :sections="sidebarSections"
      :history-scope="historyScope"
      @select-section="activeSection = $event"
    />

    <main class="eg-main">
      <header class="eg-page-header">
        <div>
          <h1 class="eg-page-title">Espace Étudiant</h1>
          <p class="eg-page-subtitle">
            Consultez vos examens chronométrés et accédez à la salle sécurisée
          </p>
        </div>
        <button type="button" class="eg-btn" :disabled="loading" @click="loadExams">
          {{ loading ? 'Actualisation...' : 'Actualiser' }}
        </button>
      </header>

      <section v-show="activeSection === 'exams'">
        <div class="eg-search-bar">
          <input
            v-model="searchQuery"
            type="text"
            class="eg-input"
            placeholder="Rechercher un examen par titre ou code matière (ex: INF-001)"
          />
        </div>

        <h2 class="eg-section-title">Examens publiés</h2>
        <div v-if="filteredExams.length" class="eg-grid">
          <article v-for="exam in filteredExams" :key="exam.id" class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">{{ exam.title }}</h3>
              <span
                class="eg-badge"
                :class="exam.attempt?.status === 'flagged' ? 'eg-badge-danger' : ''"
              >
                {{ getAttemptLabel(exam) }}
              </span>
            </div>

            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Matière : {{ exam.subject?.code }} — {{ exam.subject?.name }}
              </p>
              <p v-if="exam.description" class="eg-card-subtitle">
                {{ exam.description }}
              </p>
              <p class="eg-card-subtitle">
                Durée : {{ exam.duration_minutes }} min |
                <template v-if="exam.mode === 'pdf'">
                  Épreuve PDF : {{ exam.subject_page_count ?? 0 }} page(s),
                  {{ exam.detected_questions_count ?? (exam.answer_slots_json || []).length }} champ(s) de réponse
                </template>
                <template v-else>
                  Questions : {{ exam.questions_per_student || exam.questions_count }}
                </template>
              </p>
              <p v-if="exam.mode === 'pdf' && exam.subject_pdf_name" class="eg-card-subtitle">
                PDF du professeur : {{ exam.subject_pdf_name }}
              </p>
              <p class="eg-card-subtitle">
                Max sorties d'onglet autorisées : {{ exam.max_tab_switches }} (-1 pt / incident)
              </p>
              <p v-if="exam.attempt?.score !== null && exam.attempt?.score !== undefined" class="eg-card-subtitle">
                Note obtenue : {{ exam.attempt.score }} (Pénalité : -{{ exam.attempt.penalty_points }} pts)
              </p>
              <div
                v-if="exam.attempt && ['submitted', 'flagged'].includes(exam.attempt.status) && (exam.documents || []).length"
                class="eg-doc-list"
              >
                <div v-for="doc in exam.documents" :key="doc.id" class="eg-doc-item">
                  <span class="eg-doc-name">
                    {{ doc.original_name }} ({{ Math.round((doc.file_size || 0) / 1024) }} Ko)
                  </span>
                  <button
                    type="button"
                    class="eg-btn eg-btn-sm"
                    @click="downloadExamDocument(doc)"
                  >
                    Télécharger
                  </button>
                </div>
              </div>
            </div>

            <div class="eg-card-actions">
              <button
                v-if="!exam.attempt || exam.attempt.status === 'in_progress'"
                type="button"
                class="eg-btn eg-btn-block"
                @click="openExamRoom(exam)"
              >
                {{
                  exam.mode === 'pdf'
                    ? (exam.attempt?.status === 'in_progress'
                      ? 'Ouvrir le PDF — reprendre l\'épreuve'
                      : 'Ouvrir le PDF et démarrer l\'épreuve')
                    : (exam.attempt?.status === 'in_progress' ? 'Reprendre l\'épreuve' : 'Démarrer l\'épreuve')
                }}
              </button>
              <span
                v-else
                class="eg-badge"
                :class="exam.attempt.status === 'flagged' ? 'eg-badge-danger' : ''"
              >
                Épreuve clôturée pour votre compte
              </span>
            </div>
          </article>
        </div>

        <div v-else class="eg-grid">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Aucun examen disponible</h3>
              <span class="eg-badge">En attente</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Aucun examen publié ne correspond à votre recherche pour le moment.
              </p>
            </div>
          </article>
        </div>
      </section>

      <section v-show="activeSection === 'history'">
        <HistoryPanel
          title="Historique des anciennes épreuves effectuées"
          :server-items="completedHistoryItems"
          :scope="historyScope"
        />
      </section>
    </main>
  </div>
</template>

<style scoped>
.eg-search-bar {
  margin-bottom: 1.25rem;
}

.eg-doc-list {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin-top: 0.75rem;
}

.eg-doc-item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.5rem;
  background: #ffffff;
  border: 1px solid #ccc;
  border-radius: 8px;
}

.eg-doc-name {
  font-size: 0.85rem;
  word-break: break-word;
}
</style>
