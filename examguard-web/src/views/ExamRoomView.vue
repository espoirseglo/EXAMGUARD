<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { extractErrorMessage } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useNotificationStore } from '@/stores/notifications'
import { useHistoryStore, createHistoryScope } from '@/stores/history'
import HistoryPanel from '@/components/HistoryPanel.vue'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const notifications = useNotificationStore()
const history = useHistoryStore()

const examId = computed(() => route.params.id)
const historyScope = computed(() =>
  createHistoryScope(auth.user, `exam-room-${examId.value}`)
)

const loading = ref(true)
const submitting = ref(false)
const historyVisible = ref(false)
const loadError = ref('')
const incidentAlert = ref('')

const exam = ref(null)
const attempt = ref(null)
const questions = ref([])
const answerSlots = ref([])
const remainingSeconds = ref(0)
const submittedResult = ref(null)
const roomEvents = ref([])
const pdfUrl = ref('')
const pdfError = ref('')
const savingAnswers = ref(false)

// { [questionId]: number[] }
const answersMap = reactive({})
// { [slotIndex]: string }
const pdfAnswers = reactive({})

let timerInterval = null
let saveTimer = null
let lastIncidentTime = 0

const isPdfMode = computed(
  () => exam.value?.mode === 'pdf' || (answerSlots.value.length > 0 && questions.value.length === 0)
)

const totalQuestions = computed(() =>
  isPdfMode.value ? answerSlots.value.length : questions.value.length
)

const answeredCount = computed(() => {
  if (isPdfMode.value) {
    return answerSlots.value.filter((slot) => String(pdfAnswers[slot.index] ?? '').trim() !== '').length
  }
  return questions.value.filter((q) => Array.isArray(answersMap[q.id]) && answersMap[q.id].length > 0).length
})

const progressPercent = computed(() => {
  if (totalQuestions.value === 0) return 0
  return Math.round((answeredCount.value / totalQuestions.value) * 100)
})

const formattedTime = computed(() => {
  const total = Math.max(0, remainingSeconds.value)
  const hrs = Math.floor(total / 3600)
  const mins = Math.floor((total % 3600) / 60)
  const secs = total % 60
  const pad = (n) => String(n).padStart(2, '0')
  return hrs > 0 ? `${pad(hrs)}:${pad(mins)}:${pad(secs)}` : `${pad(mins)}:${pad(secs)}`
})

function recordRoomEvent(title, details, status = 'info') {
  roomEvents.value.unshift({
    id: `${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
    title,
    details,
    category: status === 'danger' ? 'Incident' : 'Épreuve',
    status,
    timestamp: new Date().toLocaleString('fr-FR'),
  })
}

function revokePdfUrl() {
  if (pdfUrl.value) {
    URL.revokeObjectURL(pdfUrl.value)
    pdfUrl.value = ''
  }
}

async function loadSubjectPdf() {
  pdfError.value = ''
  try {
    const blob = await api.download(`/exams/${examId.value}/subject-pdf`)
    revokePdfUrl()
    pdfUrl.value = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }))
  } catch (error) {
    pdfError.value = extractErrorMessage(error, "Impossible de charger le PDF de l'épreuve.")
  }
}

async function startExam() {
  loading.value = true
  loadError.value = ''

  try {
    const { data } = await api.post(`/exams/${examId.value}/start`)
    exam.value = data.exam
    attempt.value = data.attempt
    questions.value = data.questions || []
    answerSlots.value = Array.isArray(data.answer_slots)
      ? data.answer_slots
      : (data.exam.answer_slots_json || [])
    remainingSeconds.value = Number(data.remaining_seconds || 0)

    for (const q of questions.value) {
      if (!answersMap[q.id]) {
        answersMap[q.id] = []
      }
    }

    const savedPdfAnswers = data.attempt?.pdf_answers_json || {}
    for (const slot of answerSlots.value) {
      if (!(slot.index in pdfAnswers)) {
        pdfAnswers[slot.index] =
          savedPdfAnswers[String(slot.index)] ?? savedPdfAnswers[slot.index] ?? ''
      }
    }

    if (isPdfMode.value) {
      await loadSubjectPdf()
    }

    recordRoomEvent(
      `Épreuve démarrée : ${data.exam.title}`,
      isPdfMode.value
        ? `Épreuve PDF chargée : ${answerSlots.value.length} champ(s) de réponse. Tolérance : ${data.exam.max_tab_switches} sortie(s).`
        : `${questions.value.length} question(s) tirée(s). Tolérance : ${data.exam.max_tab_switches} sortie(s).`
    )
    startCountdown()
  } catch (error) {
    loadError.value = extractErrorMessage(error, 'Impossible de démarrer cet examen.')
    notifications.notifyAlert(loadError.value)
  } finally {
    loading.value = false
  }
}

function startCountdown() {
  stopCountdown()
  timerInterval = setInterval(() => {
    if (submittedResult.value || !attempt.value) {
      stopCountdown()
      return
    }
    if (remainingSeconds.value <= 1) {
      remainingSeconds.value = 0
      stopCountdown()
      submitExam(true)
    } else {
      remainingSeconds.value -= 1
    }
  }, 1000)
}

function stopCountdown() {
  if (timerInterval) {
    clearInterval(timerInterval)
    timerInterval = null
  }
}

function selectSingleChoice(questionId, choiceId) {
  answersMap[questionId] = [choiceId]
}

function toggleMultipleChoice(questionId, choiceId) {
  const current = answersMap[questionId] || []
  if (current.includes(choiceId)) {
    answersMap[questionId] = current.filter((id) => id !== choiceId)
  } else {
    answersMap[questionId] = [...current, choiceId]
  }
}

function isChoiceSelected(questionId, choiceId) {
  return (answersMap[questionId] || []).includes(choiceId)
}

function scheduleSavePdfAnswers() {
  if (!isPdfMode.value || !attempt.value || submittedResult.value) return
  if (saveTimer) clearTimeout(saveTimer)
  saveTimer = setTimeout(() => {
    savePdfAnswers()
  }, 900)
}

async function savePdfAnswers() {
  if (!isPdfMode.value || !attempt.value || submittedResult.value) return
  if (saveTimer) {
    clearTimeout(saveTimer)
    saveTimer = null
  }
  savingAnswers.value = true
  try {
    await api.post(`/attempts/${attempt.value.id}/save-pdf-answers`, {
      pdf_answers_json: { ...pdfAnswers },
    })
  } catch (error) {
    notifications.notifyAlert(
      extractErrorMessage(error, "Impossible d'enregistrer vos réponses PDF.")
    )
  } finally {
    savingAnswers.value = false
  }
}

async function triggerAntiCheatIncident(sourceLabel) {
  if (
    !attempt.value ||
    attempt.value.status !== 'in_progress' ||
    submittedResult.value ||
    submitting.value
  ) {
    return
  }

  const now = Date.now()
  if (now - lastIncidentTime < 1500) {
    return
  }
  lastIncidentTime = now

  try {
    const { data } = await api.post(`/attempts/${attempt.value.id}/log-incident`)
    attempt.value.tab_switch_count = data.tab_switch_count
    attempt.value.penalty_points = data.penalty_points
    attempt.value.status = data.status

    const msg = `ALERTE ANTI-TRICHE (${sourceLabel}) : Pénalité immédiate de -1 point appliquée ! Incidents : ${data.tab_switch_count}/${data.max_tab_switches} | Total pénalité : -${data.penalty_points} pt(s).`
    incidentAlert.value = msg
    notifications.notifyAlert(msg)

    recordRoomEvent('Incident anti-triche (-1 pt)', msg, 'danger')
    history.addEntry({
      title: `Incident anti-triche : ${exam.value?.title || 'Examen'}`,
      details: msg,
      category: 'Anti-triche',
      status: 'danger',
    }, historyScope.value)
  } catch (error) {
    notifications.notifyAlert(
      extractErrorMessage(error, "Erreur lors de l'enregistrement de l'incident.")
    )
  }
}

function handleVisibilityChange() {
  if (document.visibilityState === 'hidden') {
    triggerAntiCheatIncident("Changement d'onglet / mise en veille")
  }
}

function handleWindowBlur() {
  triggerAntiCheatIncident('Perte de focus / réduction de fenêtre')
}

async function submitExam(autoTriggered = false) {
  if (!attempt.value || submitting.value || submittedResult.value) return
  submitting.value = true

  try {
    if (saveTimer) {
      clearTimeout(saveTimer)
      saveTimer = null
    }

    const answers = isPdfMode.value
      ? []
      : questions.value.map((q) => ({
          question_id: q.id,
          choice_ids: answersMap[q.id] || [],
        }))

    const payload = isPdfMode.value
      ? { answers, pdf_answers_json: { ...pdfAnswers } }
      : { answers }

    const { data } = await api.post(`/attempts/${attempt.value.id}/submit`, payload)
    submittedResult.value = data
    stopCountdown()

    const summary = isPdfMode.value
      ? `Copie PDF transmise (${answeredCount.value} sur ${totalQuestions.value}). Pénalité anti-triche : -${data.penalty_points} pt(s). Score : ${data.final_score} pts.`
      : `Score final : ${data.final_score} (Brut : ${data.raw_score}, Pénalités : -${data.penalty_points} pts).`
    notifications.notifySuccess(
      autoTriggered ? `Temps écoulé — copie soumise automatiquement. ${summary}` : `Copie soumise avec succès. ${summary}`
    )
    recordRoomEvent('Copie soumise', summary, data.attempt?.status === 'flagged' ? 'danger' : 'info')
    history.addEntry({
      title: `Épreuve terminée : ${exam.value?.title || 'Examen'}`,
      details: summary,
      category: 'Épreuve',
      status: data.attempt?.status === 'flagged' ? 'danger' : 'info',
    }, historyScope.value)
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Erreur lors de la soumission de la copie.'))
  } finally {
    submitting.value = false
  }
}

onMounted(() => {
  startExam()
  document.addEventListener('visibilitychange', handleVisibilityChange)
  window.addEventListener('blur', handleWindowBlur)
})

onBeforeUnmount(() => {
  stopCountdown()
  if (saveTimer) {
    clearTimeout(saveTimer)
    saveTimer = null
  }
  revokePdfUrl()
  document.removeEventListener('visibilitychange', handleVisibilityChange)
  window.removeEventListener('blur', handleWindowBlur)
})
</script>

<template>
  <main class="eg-room-page">
    <div class="eg-room-container">
      <header class="eg-page-header">
        <div>
          <h1 class="eg-page-title">
            Salle d'examen sécurisée {{ exam ? `— ${exam.title}` : '' }}
          </h1>
          <p v-if="exam" class="eg-page-subtitle">
            Matière : {{ exam.subject?.code }} — {{ exam.subject?.name }} | Ne quittez pas cet onglet (-1 point par infraction)
          </p>
        </div>
        <div class="eg-room-header-actions">
          <button type="button" class="eg-btn" @click="historyVisible = !historyVisible">
            {{ historyVisible ? 'Masquer l’historique' : 'Historique' }}
          </button>
          <button type="button" class="eg-btn" @click="router.push({ name: 'student' })">
            Retour à l'espace Étudiant
          </button>
        </div>
      </header>

      <div v-if="loadError" class="eg-alert-danger">
        <span>{{ loadError }}</span>
      </div>

      <div v-if="incidentAlert" class="eg-alert-danger">
        <span>{{ incidentAlert }}</span>
      </div>

      <section v-if="loading" class="eg-grid">
        <article class="eg-card">
          <div class="eg-card-header">
            <h2 class="eg-card-title">Préparation de votre copie sécurisée...</h2>
            <span class="eg-badge">Chargement</span>
          </div>
          <div class="eg-card-body">
            <p class="eg-card-subtitle">
              Tirage isolé des questions, chargement du sujet PDF et initialisation du chronomètre serveur en cours.
            </p>
          </div>
        </article>
      </section>

      <!-- Résultat après soumission -->
      <section v-else-if="submittedResult" class="eg-grid-2">
        <article class="eg-card">
          <div class="eg-card-header">
            <h2 class="eg-card-title">Copie corrigée</h2>
            <span
              class="eg-badge"
              :class="submittedResult.attempt?.status === 'flagged' ? 'eg-badge-danger' : ''"
            >
              {{ submittedResult.attempt?.status }}
            </span>
          </div>
          <div class="eg-card-body">
            <p class="eg-stat-value">{{ submittedResult.final_score }} pts</p>
            <p class="eg-card-subtitle">
              Score brut : {{ submittedResult.raw_score }} pts | Pénalités anti-triche : -{{
                submittedResult.penalty_points
              }} pts
            </p>
            <p v-if="isPdfMode" class="eg-card-subtitle">
              Épreuve PDF : {{ answeredCount }} sur {{ totalQuestions }} champ(s) transmis à l'enseignant.
            </p>
            <p v-else class="eg-card-subtitle">
              Résultat : {{ submittedResult.passed ? 'Admis (seuil atteint)' : 'Ajourné (sous le seuil)' }}
            </p>
          </div>
          <div class="eg-card-actions">
            <button type="button" class="eg-btn eg-btn-block" @click="router.push({ name: 'student' })">
              Revenir au tableau de bord
            </button>
          </div>
        </article>

        <article v-if="!isPdfMode" class="eg-card">
          <div class="eg-card-header">
            <h2 class="eg-card-title">Bilan par question</h2>
            <span class="eg-badge">{{ submittedResult.questions?.length || 0 }} questions</span>
          </div>
          <div class="eg-card-body">
            <div
              v-for="(item, idx) in submittedResult.questions"
              :key="item.question_id"
              class="eg-result-row"
            >
              <span>Q{{ idx + 1 }} : {{ item.content }}</span>
              <span
                class="eg-badge"
                :class="item.is_correct ? '' : 'eg-badge-danger'"
              >
                {{ item.points_earned }} / {{ item.points }} pts
              </span>
            </div>
          </div>
        </article>

        <article v-else class="eg-card">
          <div class="eg-card-header">
            <h2 class="eg-card-title">Réponses PDF transmises</h2>
            <span class="eg-badge">{{ answerSlots.length }} champ(s)</span>
          </div>
          <div class="eg-card-body">
            <div
              v-for="slot in answerSlots"
              :key="slot.index"
              class="eg-result-row"
            >
              <span>
                {{ slot.label }} :
                {{ String(pdfAnswers[slot.index] || '').trim() || 'Sans réponse' }}
              </span>
            </div>
          </div>
        </article>
      </section>

      <!-- Épreuve active -->
      <template v-else-if="exam && attempt">
        <!-- Bandeau Chronomètre + Barre de progression + Anti-triche -->
        <section class="eg-grid-stats">
          <article class="eg-card">
            <div class="eg-card-header">
              <h2 class="eg-card-title">Chronomètre</h2>
              <span
                class="eg-badge"
                :class="remainingSeconds <= 60 ? 'eg-badge-danger' : ''"
              >
                {{ remainingSeconds <= 60 ? 'Urgent' : 'En cours' }}
              </span>
            </div>
            <div class="eg-card-body">
              <p class="eg-stat-value">{{ formattedTime }}</p>
              <p class="eg-card-subtitle">Soumission automatique à 00:00</p>
            </div>
          </article>

          <article class="eg-card">
            <div class="eg-card-header">
              <h2 class="eg-card-title">Progression des réponses</h2>
              <span class="eg-badge">{{ answeredCount }} sur {{ totalQuestions }}</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-stat-value">{{ progressPercent }}%</p>
              <div
                class="eg-progress-track"
                role="progressbar"
                :aria-valuenow="answeredCount"
                aria-valuemin="0"
                :aria-valuemax="totalQuestions"
              >
                <div class="eg-progress-fill" :style="{ width: `${progressPercent}%` }"></div>
              </div>
              <p class="eg-card-subtitle">
                {{ answeredCount }} sur {{ totalQuestions }}
                {{ isPdfMode ? 'champ(s) de réponse rempli(s)' : 'question(s) effectuée(s)' }}
              </p>
            </div>
          </article>

          <article class="eg-card">
            <div class="eg-card-header">
              <h2 class="eg-card-title">Surveillance Anti-triche</h2>
              <span
                class="eg-badge"
                :class="attempt.tab_switch_count > 0 ? 'eg-badge-danger' : ''"
              >
                {{ attempt.status }}
              </span>
            </div>
            <div class="eg-card-body">
              <p class="eg-stat-value">-{{ attempt.penalty_points }} pt(s)</p>
              <p class="eg-card-subtitle">
                Sorties détectées : {{ attempt.tab_switch_count }} / {{ exam.max_tab_switches }} max
              </p>
            </div>
          </article>
        </section>

        <!-- Épreuve PDF : lecteur intégré + champs de réponse dynamiques -->
        <section v-if="isPdfMode" class="eg-questions-section">
          <h2 class="eg-section-title">
            Épreuve PDF — {{ answeredCount }} sur {{ totalQuestions }} champ(s) rempli(s)
          </h2>

          <div class="eg-pdf-workspace">
            <article class="eg-card eg-pdf-pane">
              <div class="eg-card-header">
                <h3 class="eg-card-title">Sujet de l'épreuve (PDF)</h3>
                <span class="eg-badge">{{ exam.subject_page_count ?? 0 }} page(s)</span>
              </div>
              <div class="eg-card-body">
                <div v-if="pdfUrl" class="eg-pdf-preview">
                  <iframe
                    :src="pdfUrl"
                    class="eg-pdf-frame"
                    title="PDF de l'épreuve"
                  ></iframe>
                </div>
                <p v-else-if="pdfError" class="eg-card-subtitle">{{ pdfError }}</p>
                <p v-else class="eg-card-subtitle">Chargement du PDF de l'épreuve...</p>
              </div>
            </article>

            <article class="eg-card eg-pdf-pane">
              <div class="eg-card-header">
                <h3 class="eg-card-title">Vos réponses</h3>
                <span class="eg-badge">{{ answeredCount }} sur {{ totalQuestions }}</span>
              </div>
              <div class="eg-card-body">
                <div
                  v-for="slot in answerSlots"
                  :key="slot.index"
                  class="eg-field"
                >
                  <label class="eg-label" :for="`pdf-slot-${slot.index}`">
                    {{ slot.label }} ({{ slot.suggested_lines }} ligne(s) suggérée(s))
                  </label>
                  <textarea
                    :id="`pdf-slot-${slot.index}`"
                    v-model="pdfAnswers[slot.index]"
                    class="eg-textarea"
                    :rows="Math.max(2, Math.min(20, Number(slot.suggested_lines) || 4))"
                    :placeholder="slot.prompt_hint || `Saisissez votre réponse pour ${slot.label}...`"
                    @input="scheduleSavePdfAnswers"
                    @blur="savePdfAnswers"
                  ></textarea>
                </div>
                <p class="eg-card-subtitle">
                  {{
                    savingAnswers
                      ? 'Enregistrement automatique en cours...'
                      : 'Vos réponses sont enregistrées automatiquement.'
                  }}
                </p>
              </div>
            </article>
          </div>

          <div class="eg-submit-bar">
            <button
              type="button"
              class="eg-btn eg-btn-block"
              :disabled="submitting"
              @click="submitExam(false)"
            >
              {{
                submitting
                  ? 'Soumission en cours...'
                  : `Terminer et soumettre ma copie (${answeredCount} sur ${totalQuestions})`
              }}
            </button>
          </div>
        </section>

        <!-- Questions QCM -->
        <section v-else class="eg-questions-section">
          <h2 class="eg-section-title">
            Questions de l'épreuve ({{ answeredCount }} sur {{ totalQuestions }} effectuées)
          </h2>

          <div class="eg-grid-2">
            <article
              v-for="(question, idx) in questions"
              :key="question.id"
              class="eg-card"
            >
              <div class="eg-card-header">
                <h3 class="eg-card-title">
                  Question {{ idx + 1 }} / {{ totalQuestions }}
                </h3>
                <span class="eg-badge">{{ question.points }} pt(s)</span>
              </div>

              <div class="eg-card-body">
                <p class="eg-question-text">{{ question.content }}</p>
                <p class="eg-card-subtitle">
                  {{
                    question.type === 'multiple_choice'
                      ? 'Plusieurs réponses possibles'
                      : 'Une seule réponse attendue'
                  }}
                </p>

                <div class="eg-choices-list">
                  <button
                    v-for="choice in question.choices"
                    :key="choice.id"
                    type="button"
                    class="eg-choice-btn"
                    :class="{ 'eg-choice-btn-selected': isChoiceSelected(question.id, choice.id) }"
                    @click="
                      question.type === 'multiple_choice'
                        ? toggleMultipleChoice(question.id, choice.id)
                        : selectSingleChoice(question.id, choice.id)
                    "
                  >
                    <span>{{ choice.content }}</span>
                    <span class="eg-badge">
                      {{ isChoiceSelected(question.id, choice.id) ? 'Sélectionné' : 'Choisir' }}
                    </span>
                  </button>
                </div>
              </div>
            </article>
          </div>

          <div class="eg-submit-bar">
            <button
              type="button"
              class="eg-btn eg-btn-block"
              :disabled="submitting"
              @click="submitExam(false)"
            >
              {{
                submitting
                  ? 'Soumission et correction en cours...'
                  : `Terminer et soumettre ma copie (${answeredCount} sur ${totalQuestions})`
              }}
            </button>
          </div>
        </section>
      </template>

      <HistoryPanel
        v-if="historyVisible"
        title="Historique de la session et des événements"
        :server-items="roomEvents"
        :scope="historyScope"
      />
    </div>
  </main>
</template>

<style scoped>
.eg-room-page {
  min-height: 100vh;
  background-color: #ffffff;
  padding: 2rem 1.25rem;
}

.eg-room-container {
  max-width: 1180px;
  margin: 0 auto;
  display: flex;
  flex-direction: column;
  gap: 1.75rem;
}

.eg-stat-value {
  font-size: 1.9rem;
  font-weight: 700;
  color: #1a73e1;
}

.eg-progress-track {
  width: 100%;
  height: 14px;
  background-color: #ffffff;
  border-radius: 999px;
  overflow: hidden;
  border: 2px solid #1a73e1;
}

.eg-progress-fill {
  height: 100%;
  background-color: #1a73e1;
  transition: width 0.2s ease;
}

.eg-questions-section {
  display: flex;
  flex-direction: column;
  gap: 1.25rem;
}

.eg-question-text {
  font-size: 1rem;
  font-weight: 600;
  color: #333333;
}

.eg-choices-list {
  display: flex;
  flex-direction: column;
  gap: 0.6rem;
  margin-top: 0.4rem;
}

.eg-choice-btn {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  text-align: left;
  background-color: #1a73e1;
  color: #ffffff;
  border: 2px solid #1a73e1;
  border-radius: 10px;
  padding: 0.65rem 0.9rem;
  font-size: 0.9rem;
  font-weight: 500;
  cursor: pointer;
}

.eg-choice-btn-selected {
  border: 2px solid #333333;
}

.eg-submit-bar {
  margin-top: 0.5rem;
}

.eg-result-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.65rem;
  padding: 0.4rem 0;
  border-bottom: 1px solid #1a73e1;
  font-size: 0.85rem;
}

.eg-room-header-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
}

.eg-pdf-workspace {
  display: grid;
  grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
  gap: 1.25rem;
  align-items: start;
}

.eg-pdf-pane {
  height: auto;
  justify-content: flex-start;
}

.eg-pdf-preview {
  width: 100%;
  border: 1px solid #ccc;
  border-radius: 10px;
  overflow: hidden;
  background-color: #ffffff;
}

.eg-pdf-frame {
  display: block;
  width: 100%;
  min-height: 560px;
  border: 0;
  background-color: #ffffff;
}

@media (max-width: 900px) {
  .eg-pdf-workspace {
    grid-template-columns: 1fr;
  }
}
</style>
