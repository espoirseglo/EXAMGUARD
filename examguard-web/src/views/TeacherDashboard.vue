<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import api, { extractErrorMessage } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useNotificationStore } from '@/stores/notifications'
import { useHistoryStore, createHistoryScope } from '@/stores/history'
import DashboardSidebar from '@/components/DashboardSidebar.vue'
import HistoryPanel from '@/components/HistoryPanel.vue'

const router = useRouter()
const auth = useAuthStore()
const notifications = useNotificationStore()
const history = useHistoryStore()
const historyScope = createHistoryScope(auth.user, 'teacher-dashboard')

const activeSection = ref('overview')
const sidebarSections = [
  { id: 'overview', label: 'Vue Enseignant' },
  { id: 'subjects', label: 'Mes matières' },
  { id: 'exams', label: 'Mes examens' },
  { id: 'results', label: 'Résultats & Anti-triche' },
  { id: 'history', label: 'Historique' },
]

const loading = ref(false)
const subjects = ref([])
const exams = ref([])
const selectedExamResults = ref(null)

const subjectForm = reactive({
  name: '',
})

const examForm = reactive({
  subject_id: '',
  title: '',
  description: '',
  duration_minutes: 30,
  questions_per_student: '',
  passing_score: 10,
  max_tab_switches: 2,
  subject_pdf: null,
  answer_key_pdf: null,
})

const subjectPdfInput = ref(null)
const answerKeyPdfInput = ref(null)

function formatFileSize(bytes) {
  const size = Number(bytes) || 0
  if (size >= 1024 * 1024) {
    return `${(size / (1024 * 1024)).toFixed(2)} Mo`
  }
  return `${Math.max(1, Math.round(size / 1024))} Ko`
}

function handlePdfFileChange(event, field) {
  const file = event.target.files?.[0] || null
  if (!file) {
    examForm[field] = null
    return
  }
  if (!/^application\/pdf$/i.test(file.type) && !/\.pdf$/i.test(file.name)) {
    notifications.notifyAlert('Le fichier sélectionné doit être au format PDF.')
    examForm[field] = null
    event.target.value = ''
    return
  }
  if (file.size > 20 * 1024 * 1024) {
    notifications.notifyAlert('Le fichier PDF ne doit pas dépasser 20 Mo.')
    examForm[field] = null
    event.target.value = ''
    return
  }
  examForm[field] = file
}

const publishedExamsCount = computed(
  () => exams.value.filter((exam) => exam.status === 'published').length
)

const serverHistoryItems = computed(() =>
  exams.value.map((exam) => ({
    id: `exam-${exam.id}`,
    title: `${exam.title} (${exam.subject?.code || 'MAT'})`,
    details: `Statut : ${exam.status} — ${exam.mode === 'pdf' ? `PDF (${exam.subject_page_count ?? 0} page(s), ${exam.detected_questions_count ?? 0} champ(s))` : `${exam.questions_count ?? 0} question(s)`}, ${exam.attempts_count ?? 0} copie(s).`,
    category: 'Examen',
    status: exam.status === 'closed' ? 'danger' : 'info',
    timestamp: exam.created_at ? new Date(exam.created_at).toLocaleString('fr-FR') : 'Récent',
  }))
)

async function loadData() {
  loading.value = true
  try {
    const [subjectsRes, examsRes] = await Promise.all([
      api.get('/subjects'),
      api.get('/exams'),
    ])
    subjects.value = subjectsRes.data
    exams.value = examsRes.data
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de charger vos données enseignant.'))
  } finally {
    loading.value = false
  }
}

async function createSubject() {
  try {
    const { data } = await api.post('/subjects', {
      name: subjectForm.name,
    })
    notifications.notifySuccess(`Matière "${data.name}" créée avec le code ${data.code}.`)
    history.addEntry({
      title: `Matière créée : ${data.code}`,
      details: `${data.name} ajoutée à votre espace enseignant.`,
      category: 'Matières',
      status: 'info',
    }, historyScope)
    subjectForm.name = ''
    await loadData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Erreur lors de la création de la matière.'))
  }
}

async function deleteSubject(subject) {
  try {
    await api.delete(`/subjects/${subject.id}`)
    notifications.notifyDelete(`Matière "${subject.name}" (${subject.code}) supprimée.`)
    history.addEntry({
      title: `Matière supprimée : ${subject.code}`,
      details: `${subject.name} supprimée avec ses examens.`,
      category: 'Suppression',
      status: 'danger',
    }, historyScope)
    await loadData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de supprimer la matière.'))
  }
}

async function createExam() {
  try {
    for (const file of [examForm.subject_pdf, examForm.answer_key_pdf]) {
      if (file && file.size > 20 * 1024 * 1024) {
        notifications.notifyAlert('Le fichier PDF ne doit pas dépasser 20 Mo.')
        return
      }
    }

    const formData = new FormData()
    formData.append('subject_id', String(examForm.subject_id))
    formData.append('title', examForm.title)
    if (examForm.description) {
      formData.append('description', examForm.description)
    }
    formData.append('duration_minutes', String(examForm.duration_minutes))
    if (examForm.questions_per_student) {
      formData.append('questions_per_student', String(examForm.questions_per_student))
    }
    formData.append('passing_score', String(examForm.passing_score))
    formData.append('max_tab_switches', String(examForm.max_tab_switches))
    if (examForm.subject_pdf) {
      formData.append('mode', 'pdf')
      formData.append('subject_pdf', examForm.subject_pdf)
    }
    if (examForm.answer_key_pdf) {
      formData.append('answer_key_pdf', examForm.answer_key_pdf)
    }

    const { data } = await api.upload('/exams', formData)
    const pdfSummary = data.mode === 'pdf'
      ? `PDF analysé : ${data.subject_page_count ?? 0} page(s), ${data.detected_questions_count ?? 0} champ(s) de réponse généré(s).`
      : 'Épreuve QCM.'
    notifications.notifySuccess(`Examen "${data.title}" créé en brouillon. ${pdfSummary}`)
    history.addEntry({
      title: `Examen créé : ${data.title}`,
      details: `Durée ${data.duration_minutes} min, max ${data.max_tab_switches} sorties tolérées. ${pdfSummary}`,
      category: 'Examens',
      status: 'info',
    }, historyScope)

    examForm.title = ''
    examForm.description = ''
    examForm.questions_per_student = ''
    examForm.subject_pdf = null
    examForm.answer_key_pdf = null
    if (subjectPdfInput.value) {
      subjectPdfInput.value.value = ''
    }
    if (answerKeyPdfInput.value) {
      answerKeyPdfInput.value.value = ''
    }
    await loadData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de créer l\'examen.'))
  }
}

async function uploadExamPdf(exam, event) {
  const file = event.target.files?.[0]
  if (!file) {
    return
  }

  if (!/^application\/pdf$/i.test(file.type) && !/\.pdf$/i.test(file.name)) {
    notifications.notifyAlert('Le fichier sélectionné doit être au format PDF.')
    event.target.value = ''
    return
  }

  if (file.size > 20 * 1024 * 1024) {
    notifications.notifyAlert('Le fichier PDF ne doit pas dépasser 20 Mo.')
    event.target.value = ''
    return
  }

  try {
    const formData = new FormData()
    formData.append('subject_pdf', file)
    const { data } = await api.upload(`/exams/${exam.id}/pdf`, formData)
    notifications.notifySuccess(data.message || `PDF de l'épreuve importé pour "${exam.title}".`)
    history.addEntry({
      title: `PDF de l'épreuve importé : ${file.name}`,
      details: `Analyse : ${data.scan?.page_count ?? 0} page(s), ${data.scan?.detected_questions_count ?? 0} champ(s) généré(s).`,
      category: 'Examens',
      status: 'info',
    }, historyScope)
    event.target.value = ''
    await loadData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible d\'importer le PDF de l\'épreuve.'))
  }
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
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de télécharger ce document.'))
  }
}

async function deleteExamDocument(doc) {
  try {
    await api.delete(`/exam-documents/${doc.id}`)
    notifications.notifyDelete(`Document "${doc.original_name}" supprimé.`)
    history.addEntry({
      title: `Document PDF supprimé : ${doc.original_name}`,
      details: 'Document retiré de l\'examen.',
      category: 'Suppression',
      status: 'danger',
    }, historyScope)
    await loadData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de supprimer ce document.'))
  }
}

async function publishExam(exam) {
  try {
    await api.post(`/exams/${exam.id}/publish`)
    notifications.notifySuccess(`Examen "${exam.title}" publié pour les étudiants.`)
    history.addEntry({
      title: `Examen publié : ${exam.title}`,
      details: 'Visible et accessible aux étudiants.',
      category: 'Validation',
      status: 'info',
    }, historyScope)
    await loadData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de publier cet examen.'))
  }
}

async function closeExam(exam) {
  try {
    await api.post(`/exams/${exam.id}/close`)
    notifications.notifySuccess(`Examen "${exam.title}" clôturé.`)
    history.addEntry({
      title: `Examen clôturé : ${exam.title}`,
      details: 'Aucune nouvelle participation possible.',
      category: 'Modification',
      status: 'info',
    }, historyScope)
    await loadData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de clôturer cet examen.'))
  }
}

async function deleteExam(exam) {
  try {
    await api.delete(`/exams/${exam.id}`)
    notifications.notifyDelete(`Examen "${exam.title}" supprimé.`)
    history.addEntry({
      title: `Examen supprimé : ${exam.title}`,
      details: 'Épreuve supprimée définitivement.',
      category: 'Suppression',
      status: 'danger',
    }, historyScope)
    if (selectedExamResults.value?.exam?.id === exam.id) {
      selectedExamResults.value = null
    }
    await loadData()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de supprimer cet examen.'))
  }
}

async function viewResults(exam) {
  try {
    const { data } = await api.get(`/exams/${exam.id}/results`)
    selectedExamResults.value = data
    activeSection.value = 'results'
    notifications.notifySuccess(`Résultats chargés pour "${exam.title}".`)
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de charger les résultats.'))
  }
}

function openBuilder(exam) {
  router.push({ name: 'teacher-exam-builder', params: { id: exam.id } })
}

onMounted(() => {
  loadData()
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
          <h1 class="eg-page-title">Espace Enseignant</h1>
          <p class="eg-page-subtitle">
            Gestion des matières, conception d'examens sécurisés et suivi anti-triche
          </p>
        </div>
        <button type="button" class="eg-btn" :disabled="loading" @click="loadData">
          {{ loading ? 'Actualisation...' : 'Actualiser' }}
        </button>
      </header>

      <!-- Vue d'ensemble -->
      <section v-show="activeSection === 'overview'">
        <h2 class="eg-section-title">Vue d'ensemble enseignant</h2>
        <div class="eg-grid">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Mes matières</h3>
              <span class="eg-badge">{{ subjects.length }}</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Consultez et gérez vos matières dans l'onglet « Mes matières ».
              </p>
            </div>
          </article>
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Mes examens</h3>
              <span class="eg-badge">{{ exams.length }}</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Créez et gérez vos épreuves dans l'onglet « Mes examens ».
              </p>
            </div>
          </article>
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Examens publiés</h3>
              <span class="eg-badge">{{ publishedExamsCount }}</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Épreuves actuellement visibles et accessibles aux étudiants.
              </p>
            </div>
          </article>
        </div>
      </section>

      <!-- Matières -->
      <section v-show="activeSection === 'subjects'">
        <h2 class="eg-section-title">Mes matières</h2>
        <div class="eg-grid-2">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Créer une matière</h3>
            </div>

            <form class="eg-form" @submit.prevent="createSubject">
              <div class="eg-field">
                <label class="eg-label" for="teacher-subject-name">Nom de la matière</label>
                <input
                  id="teacher-subject-name"
                  v-model="subjectForm.name"
                  type="text"
                  class="eg-input"
                  placeholder="Entrez l'intitulé de la matière (ex: Mathématiques)"
                  required
                />
              </div>

              <div class="eg-card-actions">
                <button type="submit" class="eg-btn eg-btn-block">
                  Créer la matière
                </button>
              </div>
            </form>
          </article>

          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Synthèse de vos matières</h3>
              <span class="eg-badge">{{ subjects.length }} matière(s)</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Chaque nouvelle matière reçoit automatiquement un code unique généré par le système (ex : INF-001).
              </p>
              <p class="eg-card-subtitle">
                Vous pouvez créer autant d'examens chronométrés que nécessaire par matière.
              </p>
            </div>
          </article>
        </div>

        <div class="eg-spacer"></div>
        <div v-if="subjects.length" class="eg-grid">
          <article v-for="subject in subjects" :key="subject.id" class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">{{ subject.name }}</h3>
              <span class="eg-badge">{{ subject.code }}</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Examens associés : {{ subject.exams_count ?? 0 }}
              </p>
            </div>
            <div class="eg-card-actions">
              <button
                type="button"
                class="eg-btn eg-btn-sm"
                @click="deleteSubject(subject)"
              >
                Supprimer
              </button>
            </div>
          </article>
        </div>
      </section>

      <!-- Examens -->
      <section v-show="activeSection === 'exams'">
        <h2 class="eg-section-title">Créer et gérer les examens</h2>
        <div class="eg-grid-2">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Nouvel examen</h3>
            </div>

            <form class="eg-form" @submit.prevent="createExam">
              <div class="eg-field">
                <label class="eg-label" for="exam-subject">Matière</label>
                <select
                  id="exam-subject"
                  v-model="examForm.subject_id"
                  class="eg-select"
                  placeholder="Sélectionnez la matière de l'examen"
                  required
                >
                  <option value="" disabled>Sélectionnez la matière de l'examen</option>
                  <option v-for="subject in subjects" :key="subject.id" :value="subject.id">
                    {{ subject.code }} — {{ subject.name }}
                  </option>
                </select>
              </div>

              <div class="eg-field">
                <label class="eg-label" for="exam-title">Titre de l'examen</label>
                <input
                  id="exam-title"
                  v-model="examForm.title"
                  type="text"
                  class="eg-input"
                  placeholder="Saisissez le titre de l'examen (ex: Partiel S1)"
                  required
                />
              </div>

              <div class="eg-field">
                <label class="eg-label" for="exam-desc">Consignes / Description</label>
                <textarea
                  id="exam-desc"
                  v-model="examForm.description"
                  class="eg-textarea"
                  placeholder="Précisez les consignes et modalités de l'épreuve"
                ></textarea>
              </div>

              <div class="eg-field">
                <label class="eg-label" for="exam-duration">Durée (minutes)</label>
                <input
                  id="exam-duration"
                  v-model="examForm.duration_minutes"
                  type="number"
                  min="1"
                  class="eg-input"
                  placeholder="Durée en minutes (ex: 45)"
                  required
                />
              </div>

              <div class="eg-field">
                <label class="eg-label" for="exam-qps">
                  Questions aléatoires par étudiant (optionnel)
                </label>
                <input
                  id="exam-qps"
                  v-model="examForm.questions_per_student"
                  type="number"
                  min="1"
                  class="eg-input"
                  placeholder="Laissez vide pour utiliser toutes les questions"
                />
              </div>

              <div class="eg-field">
                <label class="eg-label" for="exam-passing">Note de passage</label>
                <input
                  id="exam-passing"
                  v-model="examForm.passing_score"
                  type="number"
                  step="0.5"
                  min="0"
                  class="eg-input"
                  placeholder="Score minimum requis pour réussir (ex: 10)"
                  required
                />
              </div>

              <div class="eg-field">
                <label class="eg-label" for="exam-max-switches">
                  Tolérance de changements d'onglet
                </label>
                <input
                  id="exam-max-switches"
                  v-model="examForm.max_tab_switches"
                  type="number"
                  min="0"
                  class="eg-input"
                  placeholder="Nombre maximal de sorties d'onglet tolérées (ex: 2)"
                  required
                />
              </div>

              <div class="eg-field">
                <label class="eg-label" for="exam-subject-pdf">
                  PDF de l'épreuve
                </label>
                <input
                  id="exam-subject-pdf"
                  ref="subjectPdfInput"
                  type="file"
                  accept="application/pdf,.pdf"
                  class="eg-input"
                  placeholder="Sélectionnez le PDF de l'épreuve (max 20 Mo)"
                  @change="handlePdfFileChange($event, 'subject_pdf')"
                />
                <p class="eg-file-hint">
                  {{ examForm.subject_pdf
                    ? `Fichier sélectionné : ${examForm.subject_pdf.name}`
                    : 'Importez le sujet en PDF (max 20 Mo). Le scan détecte les questions et génère les champs de réponse.' }}
                </p>
              </div>

              <div class="eg-field">
                <label class="eg-label" for="exam-answer-key-pdf">
                  Importer le PDF des réponses (corrigé, optionnel)
                </label>
                <input
                  id="exam-answer-key-pdf"
                  ref="answerKeyPdfInput"
                  type="file"
                  accept="application/pdf,.pdf"
                  class="eg-input"
                  placeholder="Sélectionnez le PDF des réponses (max 20 Mo)"
                  @change="handlePdfFileChange($event, 'answer_key_pdf')"
                />
                <p class="eg-file-hint">
                  {{ examForm.answer_key_pdf
                    ? `Fichier sélectionné : ${examForm.answer_key_pdf.name}`
                    : 'Corrigé réservé à l\'enseignant — jamais communiqué aux étudiants.' }}
                </p>
              </div>

              <div class="eg-card-actions">
                <button type="submit" class="eg-btn eg-btn-block">
                  Créer l'examen
                </button>
              </div>
            </form>
          </article>

          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Workflow anti-triche</h3>
              <span class="eg-badge">ExamGuard</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                1. Importez le PDF de l'épreuve (et le PDF des réponses). ExamGuard scanne le document et génère les champs de saisie adaptés.
              </p>
              <p class="eg-card-subtitle">
                2. Publiez l'épreuve pour la rendre visible aux étudiants.
              </p>
              <p class="eg-card-subtitle">
                3. Chaque sortie d'onglet ou réduction de fenêtre applique -1 point de pénalité et marque la copie en rouge si le seuil est dépassé.
              </p>
            </div>
          </article>
        </div>

        <div class="eg-spacer"></div>
        <div v-if="exams.length" class="eg-grid">
          <article v-for="exam in exams" :key="exam.id" class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">{{ exam.title }}</h3>
              <span
                class="eg-badge"
                :class="exam.status === 'closed' ? 'eg-badge-danger' : ''"
              >
                {{ exam.status }}
              </span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Matière : {{ exam.subject?.code }} — {{ exam.subject?.name }}
              </p>
              <p class="eg-card-subtitle">
                Durée : {{ exam.duration_minutes }} min | Seuil passage : {{ exam.passing_score }}
              </p>
              <p class="eg-card-subtitle">
                Mode : {{ exam.mode === 'pdf' ? 'Épreuve PDF' : 'QCM' }} | Max sorties :
                {{ exam.max_tab_switches }}
              </p>
              <template v-if="exam.mode === 'pdf'">
                <p class="eg-card-subtitle">
                  PDF de l'épreuve : {{ exam.subject_pdf_name || 'Non importé' }}
                </p>
                <p class="eg-card-subtitle">
                  Pages : {{ exam.subject_page_count ?? 0 }} | Questions détectées :
                  {{ exam.detected_questions_count ?? 0 }} | Champs générés :
                  {{ (exam.answer_slots_json || []).length }}
                </p>
                <p class="eg-card-subtitle">
                  PDF des réponses : {{ exam.answer_key_pdf_name || 'Non importé' }}
                </p>
              </template>
              <p v-else class="eg-card-subtitle">
                Questions : {{ exam.questions_count ?? 0 }} (Tirage :
                {{ exam.questions_per_student || 'Toutes' }})
              </p>
              <p class="eg-card-subtitle">
                Copies rendues/en cours : {{ exam.attempts_count ?? 0 }}
              </p>
              <div v-if="(exam.documents || []).length" class="eg-doc-list">
                <div v-for="doc in exam.documents" :key="doc.id" class="eg-doc-item">
                  <span class="eg-doc-name">
                    {{ doc.original_name }} ({{ formatFileSize(doc.file_size) }})
                  </span>
                  <div class="eg-doc-actions">
                    <button
                      type="button"
                      class="eg-btn eg-btn-sm"
                      @click="downloadExamDocument(doc)"
                    >
                      Télécharger
                    </button>
                    <button
                      type="button"
                      class="eg-btn eg-btn-sm"
                      @click="deleteExamDocument(doc)"
                    >
                      Supprimer
                    </button>
                  </div>
                </div>
              </div>
              <p v-else class="eg-card-subtitle">Aucun document PDF importé.</p>
            </div>
            <div class="eg-card-actions">
              <button type="button" class="eg-btn eg-btn-sm" @click="openBuilder(exam)">
                Gérer l'épreuve
              </button>
              <label class="eg-btn eg-btn-sm eg-file-label">
                Importer PDF épreuve
                <input
                  type="file"
                  accept="application/pdf,.pdf"
                  class="eg-file-hidden"
                  @change="uploadExamPdf(exam, $event)"
                />
              </label>
              <button
                v-if="exam.status !== 'published'"
                type="button"
                class="eg-btn eg-btn-sm"
                @click="publishExam(exam)"
              >
                Publier l'épreuve
              </button>
              <button
                v-if="exam.status === 'published'"
                type="button"
                class="eg-btn eg-btn-sm"
                @click="closeExam(exam)"
              >
                Clôturer
              </button>
              <button type="button" class="eg-btn eg-btn-sm" @click="viewResults(exam)">
                Résultats
              </button>
              <button type="button" class="eg-btn eg-btn-sm" @click="deleteExam(exam)">
                Supprimer
              </button>
            </div>
          </article>
        </div>
      </section>

      <!-- Résultats & Incidents -->
      <section v-show="activeSection === 'results'">
        <h2 class="eg-section-title">
          Suivi des copies et incidents anti-triche
          <span v-if="selectedExamResults?.exam">
            — {{ selectedExamResults.exam.title }}
          </span>
        </h2>

        <div v-if="selectedExamResults && selectedExamResults.attempts.length" class="eg-grid">
          <article
            v-for="attempt in selectedExamResults.attempts"
            :key="attempt.id"
            class="eg-card"
          >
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
              <p class="eg-card-subtitle">
                Matricule : {{ attempt.student?.matricule || 'N/A' }}
              </p>
              <p class="eg-card-subtitle">
                Score final : {{ attempt.score !== null ? attempt.score : 'En cours' }}
              </p>
              <p class="eg-card-subtitle">
                Incidents : {{ attempt.tab_switch_count }} | Pénalité : -{{
                  attempt.penalty_points
                }} pt(s)
              </p>
            </div>
          </article>
        </div>

        <div v-else class="eg-grid">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Aucun résultat affiché</h3>
              <span class="eg-badge">Suivi</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Cliquez sur « Résultats » sur l'une de vos cartes d'examen pour consulter les notes et pénalités des étudiants.
              </p>
            </div>
          </article>
        </div>
      </section>

      <!-- Historique -->
      <section v-show="activeSection === 'history'">
        <HistoryPanel
          title="Historique des examens et tâches enseignant"
          :server-items="serverHistoryItems"
          :scope="historyScope"
        />
      </section>
    </main>
  </div>
</template>

<style scoped>
.eg-spacer {
  height: 1.25rem;
}

.eg-file-hint {
  margin: 0.35rem 0 0;
  font-size: 0.8rem;
  color: #555;
}

.eg-file-label {
  position: relative;
  display: inline-flex;
  align-items: center;
  cursor: pointer;
  overflow: hidden;
}

.eg-file-hidden {
  position: absolute;
  inset: 0;
  opacity: 0;
  cursor: pointer;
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

.eg-doc-actions {
  display: flex;
  gap: 0.35rem;
}
</style>
