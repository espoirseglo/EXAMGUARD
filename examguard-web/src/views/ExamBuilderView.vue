<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { extractErrorMessage } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useNotificationStore } from '@/stores/notifications'
import { useHistoryStore, createHistoryScope } from '@/stores/history'
import DashboardSidebar from '@/components/DashboardSidebar.vue'
import HistoryPanel from '@/components/HistoryPanel.vue'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const notifications = useNotificationStore()
const history = useHistoryStore()

const examId = computed(() => route.params.id)
const historyScope = computed(() =>
  createHistoryScope(auth.user, `exam-builder-${examId.value}`)
)
const activeSection = ref('pdf')
const sidebarSections = [
  { id: 'pdf', label: 'Épreuve PDF' },
  { id: 'questions', label: 'Questions QCM' },
  { id: 'results', label: 'Copies & Pénalités' },
  { id: 'history', label: 'Historique' },
]

const exam = ref(null)
const questions = ref([])
const attempts = ref([])
const loading = ref(false)
const uploadingPdf = ref(false)
const pdfPreviewUrl = ref('')
const pdfPreviewError = ref('')

const pdfForm = reactive({
  subject_pdf: null,
  answer_key_pdf: null,
})

const subjectPdfInput = ref(null)
const answerKeyPdfInput = ref(null)

const questionForm = reactive({
  id: null,
  content: '',
  type: 'single_choice',
  points: 2,
  choices: [
    { content: '', is_correct: true },
    { content: '', is_correct: false },
  ],
})

const scanSlots = computed(() => exam.value?.answer_slots_json || [])

const serverHistoryItems = computed(() => {
  const items = []
  if (exam.value?.subject_pdf_name) {
    items.push({
      id: `pdf-${exam.value.id}`,
      title: `PDF de l'épreuve : ${exam.value.subject_pdf_name}`,
      details: `${exam.value.subject_page_count ?? 0} page(s), ${exam.value.detected_questions_count ?? 0} champ(s) généré(s).`,
      category: 'Épreuve PDF',
      status: 'info',
      timestamp: exam.value.updated_at ? new Date(exam.value.updated_at).toLocaleString('fr-FR') : 'Récent',
    })
  }
  return [
    ...items,
    ...questions.value.map((q, index) => ({
      id: `q-${q.id}`,
      title: `Question #${index + 1} (${q.type})`,
      details: `${q.content} — ${q.points} pt(s), ${q.choices?.length || 0} choix.`,
      category: 'Question',
      status: 'info',
      timestamp: q.updated_at ? new Date(q.updated_at).toLocaleString('fr-FR') : 'Récent',
    })),
  ]
})

function handlePdfFileChange(event, field) {
  const file = event.target.files?.[0] || null
  if (!file) {
    pdfForm[field] = null
    return
  }
  if (!/^application\/pdf$/i.test(file.type) && !/\.pdf$/i.test(file.name)) {
    notifications.notifyAlert('Le fichier sélectionné doit être au format PDF.')
    pdfForm[field] = null
    event.target.value = ''
    return
  }
  if (file.size > 20 * 1024 * 1024) {
    notifications.notifyAlert('Le fichier PDF ne doit pas dépasser 20 Mo.')
    pdfForm[field] = null
    event.target.value = ''
    return
  }
  pdfForm[field] = file
}

function revokePdfPreview() {
  if (pdfPreviewUrl.value) {
    URL.revokeObjectURL(pdfPreviewUrl.value)
    pdfPreviewUrl.value = ''
  }
}

async function loadPdfPreview() {
  revokePdfPreview()
  pdfPreviewError.value = ''
  if (!exam.value?.subject_pdf_name) {
    return
  }
  try {
    const blob = await api.download(`/exams/${examId.value}/subject-pdf`)
    pdfPreviewUrl.value = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }))
  } catch (error) {
    pdfPreviewError.value = extractErrorMessage(error, "Impossible de charger le PDF de l'épreuve.")
  }
}

async function uploadExamPdf() {
  if (!pdfForm.subject_pdf) {
    notifications.notifyAlert("Veuillez sélectionner le PDF de l'épreuve.")
    return
  }

  for (const file of [pdfForm.subject_pdf, pdfForm.answer_key_pdf]) {
    if (file && file.size > 20 * 1024 * 1024) {
      notifications.notifyAlert('Le fichier PDF ne doit pas dépasser 20 Mo.')
      return
    }
  }

  uploadingPdf.value = true
  try {
    const formData = new FormData()
    formData.append('subject_pdf', pdfForm.subject_pdf)
    if (pdfForm.answer_key_pdf) {
      formData.append('answer_key_pdf', pdfForm.answer_key_pdf)
    }

    const { data } = await api.upload(`/exams/${examId.value}/pdf`, formData)
    exam.value = data.exam
    questions.value = data.exam.questions || questions.value

    notifications.notifySuccess(
      data.message || "PDF de l'épreuve analysé et importé avec succès."
    )
    history.addEntry({
      title: `PDF de l'épreuve importé : ${pdfForm.subject_pdf.name}`,
      details: `Analyse : ${data.scan?.page_count ?? 0} page(s), ${data.scan?.detected_questions_count ?? 0} champ(s) de réponse généré(s).`,
      category: 'Épreuve PDF',
      status: 'info',
    }, historyScope.value)

    pdfForm.subject_pdf = null
    pdfForm.answer_key_pdf = null
    if (subjectPdfInput.value) {
      subjectPdfInput.value.value = ''
    }
    if (answerKeyPdfInput.value) {
      answerKeyPdfInput.value.value = ''
    }

    await loadPdfPreview()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, "Impossible d'importer le PDF de l'épreuve."))
  } finally {
    uploadingPdf.value = false
  }
}

async function publishExam() {
  try {
    await api.post(`/exams/${examId.value}/publish`)
    notifications.notifySuccess(`Épreuve "${exam.value?.title || 'Examen'}" publiée pour les étudiants.`)
    history.addEntry({
      title: `Épreuve publiée : ${exam.value?.title || 'Examen'}`,
      details: 'Visible et accessible aux étudiants.',
      category: 'Validation',
      status: 'info',
    }, historyScope.value)
    await loadExamData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, "Impossible de publier cette épreuve."))
  }
}

async function loadExamData() {
  loading.value = true
  try {
    const [examRes, resultsRes] = await Promise.all([
      api.get(`/exams/${examId.value}`),
      api.get(`/exams/${examId.value}/results`),
    ])
    exam.value = examRes.data
    questions.value = examRes.data.questions || []
    attempts.value = resultsRes.data.attempts || []
    await loadPdfPreview()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de charger cet examen.'))
  } finally {
    loading.value = false
  }
}

function handleTypeChange() {
  if (questionForm.type === 'boolean') {
    questionForm.choices = [
      { content: 'Vrai', is_correct: true },
      { content: 'Faux', is_correct: false },
    ]
  } else if (questionForm.type === 'single_choice') {
    let foundCorrect = false
    questionForm.choices = questionForm.choices.map((c) => {
      if (c.is_correct && !foundCorrect) {
        foundCorrect = true
        return c
      }
      return { ...c, is_correct: false }
    })
  }
}

function addChoice() {
  questionForm.choices.push({ content: '', is_correct: false })
}

function removeChoice(index) {
  if (questionForm.choices.length <= 2) {
    notifications.notifyAlert('Une question doit comporter au moins 2 choix.')
    return
  }
  questionForm.choices.splice(index, 1)
}

function toggleCorrectChoice(index) {
  if (questionForm.type === 'single_choice' || questionForm.type === 'boolean') {
    questionForm.choices = questionForm.choices.map((choice, i) => ({
      ...choice,
      is_correct: i === index,
    }))
  } else {
    questionForm.choices[index].is_correct = !questionForm.choices[index].is_correct
  }
}

function resetQuestionForm() {
  questionForm.id = null
  questionForm.content = ''
  questionForm.type = 'single_choice'
  questionForm.points = 2
  questionForm.choices = [
    { content: '', is_correct: true },
    { content: '', is_correct: false },
  ]
}

function editQuestion(question) {
  questionForm.id = question.id
  questionForm.content = question.content
  questionForm.type = question.type
  questionForm.points = Number(question.points)
  questionForm.choices = (question.choices || []).map((c) => ({
    content: c.content,
    is_correct: Boolean(c.is_correct),
  }))
  activeSection.value = 'questions'
}

async function saveQuestion() {
  try {
    const payload = {
      content: questionForm.content,
      type: questionForm.type,
      points: Number(questionForm.points),
      choices: questionForm.choices.map((c) => ({
        content: c.content,
        is_correct: Boolean(c.is_correct),
      })),
    }

    if (questionForm.id) {
      await api.put(`/questions/${questionForm.id}`, payload)
      notifications.notifySuccess('Question modifiée avec succès.')
      history.addEntry({
        title: 'Question modifiée',
        details: `Mise à jour dans "${exam.value?.title || 'Examen'}".`,
        category: 'Éditeur',
        status: 'info',
      }, historyScope.value)
    } else {
      await api.post(`/exams/${examId.value}/questions`, payload)
      notifications.notifySuccess('Question ajoutée avec succès.')
      history.addEntry({
        title: 'Question ajoutée',
        details: `Nouvelle question (${payload.type}) dans "${exam.value?.title || 'Examen'}".`,
        category: 'Éditeur',
        status: 'info',
      }, historyScope.value)
    }

    resetQuestionForm()
    await loadExamData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, "Impossible d'enregistrer la question."))
  }
}

async function deleteQuestion(question) {
  try {
    await api.delete(`/questions/${question.id}`)
    notifications.notifyDelete('Question supprimée.')
    history.addEntry({
      title: 'Question supprimée',
      details: question.content,
      category: 'Suppression',
      status: 'danger',
    }, historyScope.value)
    await loadExamData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de supprimer la question.'))
  }
}

onMounted(() => {
  loadExamData()
})

onBeforeUnmount(() => {
  revokePdfPreview()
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
          <h1 class="eg-page-title">
            Épreuve : {{ exam?.title || 'Chargement...' }}
          </h1>
          <p v-if="exam" class="eg-page-subtitle">
            Matière {{ exam.subject?.code }} — {{ exam.subject?.name }} | Mode :
            {{ exam.mode === 'pdf' ? 'Épreuve PDF' : 'QCM' }} | Statut : {{ exam.status }} | Durée : {{ exam.duration_minutes }} min
          </p>
        </div>
        <button type="button" class="eg-btn" @click="router.push({ name: 'teacher' })">
          Retour à l'espace Enseignant
        </button>
      </header>

      <!-- Épreuve PDF -->
      <section v-show="activeSection === 'pdf'">
        <h2 class="eg-section-title">Épreuve PDF et analyse automatique</h2>

        <div class="eg-grid-2">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Importer les PDF de l'épreuve</h3>
              <span class="eg-badge">{{ exam?.mode === 'pdf' ? 'Mode PDF' : 'Mode QCM' }}</span>
            </div>

            <form class="eg-form" @submit.prevent="uploadExamPdf">
              <div class="eg-field">
                <label class="eg-label" for="builder-subject-pdf">PDF de l'épreuve</label>
                <input
                  id="builder-subject-pdf"
                  ref="subjectPdfInput"
                  type="file"
                  accept="application/pdf,.pdf"
                  class="eg-input"
                  placeholder="Sélectionnez le PDF de l'épreuve (max 20 Mo)"
                  @change="handlePdfFileChange($event, 'subject_pdf')"
                />
                <p class="eg-file-hint">
                  {{ pdfForm.subject_pdf
                    ? `Fichier sélectionné : ${pdfForm.subject_pdf.name}`
                    : 'PDF requis (max 20 Mo). Le scan détecte les questions et génère les champs de réponse.' }}
                </p>
              </div>

              <div class="eg-field">
                <label class="eg-label" for="builder-answer-key-pdf">
                  Importer le PDF des réponses (corrigé)
                </label>
                <input
                  id="builder-answer-key-pdf"
                  ref="answerKeyPdfInput"
                  type="file"
                  accept="application/pdf,.pdf"
                  class="eg-input"
                  placeholder="Sélectionnez le PDF des réponses (optionnel)"
                  @change="handlePdfFileChange($event, 'answer_key_pdf')"
                />
                <p class="eg-file-hint">
                  {{ pdfForm.answer_key_pdf
                    ? `Fichier sélectionné : ${pdfForm.answer_key_pdf.name}`
                    : 'Optionnel — réservé à l\'enseignant, jamais exposé aux étudiants.' }}
                </p>
              </div>

              <div class="eg-card-actions">
                <button type="submit" class="eg-btn eg-btn-block" :disabled="uploadingPdf">
                  {{ uploadingPdf ? 'Analyse du PDF en cours...' : 'Analyser et importer le PDF' }}
                </button>
              </div>
            </form>
          </article>

          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Aperçu du scan</h3>
              <span class="eg-badge">{{ scanSlots.length }} champ(s)</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                PDF de l'épreuve : {{ exam?.subject_pdf_name || 'Aucun PDF importé' }}
              </p>
              <p class="eg-card-subtitle">
                Pages : {{ exam?.subject_page_count ?? 0 }} | Questions détectées :
                {{ exam?.detected_questions_count ?? 0 }} | Champs générés :
                {{ scanSlots.length }}
              </p>
              <p class="eg-card-subtitle">
                PDF des réponses : {{ exam?.answer_key_pdf_name || 'Non importé' }}
              </p>
              <div v-if="scanSlots.length" class="eg-slot-list">
                <div v-for="slot in scanSlots" :key="slot.index" class="eg-slot-item">
                  <span class="eg-slot-label">{{ slot.label }}</span>
                  <span class="eg-slot-meta">
                    {{ slot.suggested_lines }} ligne(s) — {{ slot.prompt_hint }}
                  </span>
                </div>
              </div>
              <p v-else class="eg-card-subtitle">
                Aucun champ généré pour le moment. Importez le PDF de l'épreuve pour lancer le scan.
              </p>
            </div>
            <div class="eg-card-actions">
              <button
                v-if="exam && exam.status !== 'published'"
                type="button"
                class="eg-btn eg-btn-block"
                @click="publishExam"
              >
                Publier l'épreuve
              </button>
              <span v-else class="eg-badge">Épreuve publiée</span>
            </div>
          </article>
        </div>

        <div class="eg-spacer"></div>

        <article class="eg-card">
          <div class="eg-card-header">
            <h3 class="eg-card-title">Lecteur du PDF de l'épreuve</h3>
            <span class="eg-badge">Aperçu intégré</span>
          </div>
          <div class="eg-card-body">
            <div v-if="pdfPreviewUrl" class="eg-pdf-preview">
              <iframe
                :src="pdfPreviewUrl"
                class="eg-pdf-frame"
                title="PDF de l'épreuve"
              ></iframe>
            </div>
            <p v-else-if="pdfPreviewError" class="eg-card-subtitle">{{ pdfPreviewError }}</p>
            <p v-else class="eg-card-subtitle">
              Le PDF de l'épreuve apparaîtra ici après import.
            </p>
          </div>
        </article>
      </section>

      <!-- Éditeur de questions QCM -->
      <section v-show="activeSection === 'questions'">
        <h2 class="eg-section-title">
          {{ questionForm.id ? 'Modifier une question' : 'Ajouter une question et ses choix' }}
        </h2>

        <div class="eg-grid-2">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Paramètres de la question</h3>
            </div>

            <form class="eg-form" @submit.prevent="saveQuestion">
              <div class="eg-field">
                <label class="eg-label" for="q-content">Énoncé de la question</label>
                <textarea
                  id="q-content"
                  v-model="questionForm.content"
                  class="eg-textarea"
                  placeholder="Rédigez l'énoncé complet de la question"
                  required
                ></textarea>
              </div>

              <div class="eg-field">
                <label class="eg-label" for="q-type">Type de question</label>
                <select
                  id="q-type"
                  v-model="questionForm.type"
                  class="eg-select"
                  placeholder="Sélectionnez le type de question"
                  required
                  @change="handleTypeChange"
                >
                  <option value="" disabled>Sélectionnez le type de question</option>
                  <option value="single_choice">Choix unique (single_choice)</option>
                  <option value="multiple_choice">Choix multiples (multiple_choice)</option>
                  <option value="boolean">Vrai / Faux (boolean)</option>
                </select>
              </div>

              <div class="eg-field">
                <label class="eg-label" for="q-points">Points attribués</label>
                <input
                  id="q-points"
                  v-model="questionForm.points"
                  type="number"
                  step="0.25"
                  min="0.25"
                  class="eg-input"
                  placeholder="Barème de la question (ex: 2.00)"
                  required
                />
              </div>

              <div class="eg-field">
                <span class="eg-label">Choix de réponses (cochez la ou les bonnes réponses)</span>
                <div
                  v-for="(choice, idx) in questionForm.choices"
                  :key="idx"
                  class="eg-choice-row"
                >
                  <input
                    v-model="choice.content"
                    type="text"
                    class="eg-input"
                    :placeholder="`Saisissez le texte du choix #${idx + 1}`"
                    required
                  />
                  <button
                    type="button"
                    class="eg-btn eg-btn-sm"
                    @click="toggleCorrectChoice(idx)"
                  >
                    {{ choice.is_correct ? 'Correct' : 'Marquer correct' }}
                  </button>
                  <button
                    v-if="questionForm.type !== 'boolean'"
                    type="button"
                    class="eg-btn eg-btn-sm"
                    @click="removeChoice(idx)"
                  >
                    Retirer
                  </button>
                </div>
              </div>

              <div class="eg-card-actions">
                <button
                  v-if="questionForm.type !== 'boolean'"
                  type="button"
                  class="eg-btn eg-btn-sm"
                  @click="addChoice"
                >
                  + Ajouter un choix
                </button>
                <button type="submit" class="eg-btn">
                  {{ questionForm.id ? 'Enregistrer la question' : 'Ajouter la question' }}
                </button>
                <button
                  v-if="questionForm.id"
                  type="button"
                  class="eg-btn"
                  @click="resetQuestionForm"
                >
                  Annuler
                </button>
              </div>
            </form>
          </article>

          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Règles de notation</h3>
              <span class="eg-badge">{{ questions.length }} question(s)</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Single choice & Boolean : une seule bonne réponse autorisée.
              </p>
              <p class="eg-card-subtitle">
                Multiple choice : l'étudiant obtient les points uniquement si l'ensemble exact des choix corrects est sélectionné.
              </p>
              <p class="eg-card-subtitle">
                Les bonnes réponses (`is_correct`) restent masquées dans les endpoints étudiants.
              </p>
            </div>
          </article>
        </div>

        <div class="eg-spacer"></div>
        <h2 class="eg-section-title">Questions de l'examen ({{ questions.length }})</h2>
        <div v-if="questions.length" class="eg-grid">
          <article v-for="(question, idx) in questions" :key="question.id" class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Question #{{ idx + 1 }}</h3>
              <span class="eg-badge">{{ question.points }} pts</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">{{ question.content }}</p>
              <div
                v-for="choice in question.choices"
                :key="choice.id"
                class="eg-choice-preview"
              >
                <span>{{ choice.content }}</span>
                <span v-if="choice.is_correct" class="eg-badge">Bonne réponse</span>
              </div>
            </div>
            <div class="eg-card-actions">
              <button type="button" class="eg-btn eg-btn-sm" @click="editQuestion(question)">
                Modifier
              </button>
              <button type="button" class="eg-btn eg-btn-sm" @click="deleteQuestion(question)">
                Supprimer
              </button>
            </div>
          </article>
        </div>
      </section>

      <!-- Copies et Pénalités -->
      <section v-show="activeSection === 'results'">
        <h2 class="eg-section-title">Copies et pénalités des étudiants</h2>
        <div v-if="attempts.length" class="eg-grid">
          <article v-for="attempt in attempts" :key="attempt.id" class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">{{ attempt.student?.name }}</h3>
              <span
                class="eg-badge"
                :class="attempt.status === 'flagged' ? 'eg-badge-danger' : ''"
              >
                {{ attempt.status }}
              </span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">Matricule : {{ attempt.student?.matricule }}</p>
              <p class="eg-card-subtitle">
                Note : {{ attempt.score !== null ? attempt.score : 'En cours' }}
              </p>
              <p class="eg-card-subtitle">
                Sorties d'onglet : {{ attempt.tab_switch_count }} | Pénalité : -{{
                  attempt.penalty_points
                }} pt(s)
              </p>
            </div>
          </article>
        </div>
        <div v-else class="eg-grid">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Aucune copie pour cet examen</h3>
              <span class="eg-badge">En attente</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Les copies des étudiants apparaîtront ici dès le démarrage de l'épreuve.
              </p>
            </div>
          </article>
        </div>
      </section>

      <!-- Historique -->
      <section v-show="activeSection === 'history'">
        <HistoryPanel
          title="Historique de conception de l'examen"
          :server-items="serverHistoryItems"
          :scope="historyScope"
        />
      </section>
    </main>
  </div>
</template>

<style scoped>
.eg-choice-row {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  align-items: center;
  margin-top: 0.35rem;
}

.eg-choice-row .eg-input {
  flex: 1;
  min-width: 180px;
}

.eg-choice-preview {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.35rem 0;
  border-bottom: 1px solid #1a73e1;
  font-size: 0.85rem;
}

.eg-spacer {
  height: 1.25rem;
}

.eg-file-hint {
  margin: 0.35rem 0 0;
  font-size: 0.8rem;
  color: #555;
}

.eg-slot-list {
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
  max-height: 260px;
  overflow-y: auto;
}

.eg-slot-item {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
  padding: 0.5rem;
  background-color: #ffffff;
  border: 1px solid #ccc;
  border-radius: 8px;
}

.eg-slot-label {
  font-size: 0.85rem;
  font-weight: 600;
  color: #333333;
}

.eg-slot-meta {
  font-size: 0.78rem;
  color: #555;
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
</style>
