<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import api, { extractErrorMessage } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useNotificationStore } from '@/stores/notifications'
import { useHistoryStore, createHistoryScope } from '@/stores/history'
import DashboardSidebar from '@/components/DashboardSidebar.vue'
import HistoryPanel from '@/components/HistoryPanel.vue'

const auth = useAuthStore()
const notifications = useNotificationStore()
const history = useHistoryStore()

const historyScope = createHistoryScope(auth.user, 'admin-dashboard')
const activeSection = ref('overview')
const sidebarSections = [
  { id: 'overview', label: 'Vue globale & Alertes' },
  { id: 'subjects', label: 'Matières & enseignants' },
  { id: 'students', label: 'Liste des étudiants inscrits' },
  { id: 'teachers', label: 'Liste des enseignants' },
  { id: 'history', label: 'Historique' },
]

const loading = ref(false)
const saving = ref(false)
const studentFilter = ref('all')
const dashboard = reactive({
  stats: {
    users_by_role: { admin: 0, teacher: 0, student: 0, total: 0 },
    subjects_count: 0,
    exams_count: 0,
    flagged_attempts_count: 0,
  },
  teachers: [],
  students: [],
  subjects: [],
  flagged_attempts: [],
})

const subjectForm = reactive({
  name: '',
  description: '',
  teacher_id: '',
})

const subjectEditForm = reactive({
  open: false,
  id: null,
  code: '',
  name: '',
  description: '',
  teacher_id: '',
})

const teacherForm = reactive({
  name: '',
  email: '',
  password: '',
})

const teacherEditForm = reactive({
  open: false,
  id: null,
  name: '',
  email: '',
  password: '',
})

const pendingDelete = reactive({
  open: false,
  type: null,
  item: null,
})

const teacherList = computed(() =>
  dashboard.teachers.filter(
    (teacher) => teacher.role === 'teacher' && teacher.id !== auth.user?.id
  )
)

const deleteModalText = computed(() => {
  if (!pendingDelete.item) return ''
  if (pendingDelete.type === 'subject') {
    return `Supprimer définitivement la matière "${pendingDelete.item.name}" (${pendingDelete.item.code}) ? Les examens associés seront aussi supprimés.`
  }
  return `Supprimer définitivement le compte enseignant de ${pendingDelete.item.name} (${pendingDelete.item.email}) ?`
})

const filteredStudents = computed(() => {
  if (studentFilter.value === 'composing') {
    return dashboard.students.filter((student) => student.is_composing)
  }
  if (studentFilter.value === 'absent') {
    return dashboard.students.filter((student) => !student.is_composing)
  }
  return dashboard.students
})

const serverHistoryItems = computed(() =>
  dashboard.flagged_attempts.map((attempt) => ({
    id: `flagged-${attempt.id}`,
    title: `Copie suspecte : ${attempt.student?.name || 'Étudiant'}`,
    details: `${attempt.exam?.title || 'Examen'} — ${attempt.tab_switch_count} incident(s), pénalité -${attempt.penalty_points} pt(s).`,
    category: 'Anti-triche',
    status: 'danger',
    timestamp: attempt.started_at ? new Date(attempt.started_at).toLocaleString('fr-FR') : 'Récent',
  }))
)

async function loadDashboard() {
  loading.value = true
  try {
    const { data } = await api.get('/admin/dashboard')
    dashboard.stats = data.stats
    dashboard.teachers = data.teachers
    dashboard.students = data.students
    dashboard.subjects = data.subjects
    dashboard.flagged_attempts = data.flagged_attempts
  } catch (error) {
    notifications.notifyAlert(
      extractErrorMessage(error, 'Impossible de charger le tableau de bord administrateur.')
    )
  } finally {
    loading.value = false
  }
}

function resetSubjectForm() {
  subjectForm.name = ''
  subjectForm.description = ''
  subjectForm.teacher_id = ''
}

async function createSubject() {
  saving.value = true
  try {
    const { data } = await api.post('/admin/subjects', {
      name: subjectForm.name,
      description: subjectForm.description || null,
      teacher_id: Number(subjectForm.teacher_id),
    })
    notifications.notifySuccess(`Matière "${data.name}" créée (Code : ${data.code}).`)
    history.addEntry(
      {
        title: `Matière créée : ${data.code}`,
        details: `${data.name} assignée à ${data.teacher?.name || 'l’enseignant'}.`,
        category: 'Matières',
        status: 'info',
      },
      historyScope
    )
    resetSubjectForm()
    await loadDashboard()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible d’enregistrer la matière.'))
  } finally {
    saving.value = false
  }
}

function openSubjectEdit(subject) {
  subjectEditForm.open = true
  subjectEditForm.id = subject.id
  subjectEditForm.code = subject.code || ''
  subjectEditForm.name = subject.name || ''
  subjectEditForm.description = subject.description || ''
  subjectEditForm.teacher_id = String(subject.teacher_id ?? '')
}

function closeSubjectEdit() {
  subjectEditForm.open = false
  subjectEditForm.id = null
  subjectEditForm.code = ''
  subjectEditForm.name = ''
  subjectEditForm.description = ''
  subjectEditForm.teacher_id = ''
}

async function saveSubjectEdit() {
  saving.value = true
  try {
    await api.put(`/admin/subjects/${subjectEditForm.id}`, {
      name: subjectEditForm.name,
      description: subjectEditForm.description || null,
      teacher_id: Number(subjectEditForm.teacher_id),
    })
    notifications.notifySuccess(`Matière "${subjectEditForm.name}" mise à jour.`)
    history.addEntry(
      {
        title: `Matière modifiée : ${subjectEditForm.code || subjectEditForm.name}`,
        details: `Le libellé, la description ou l’enseignant chargé de cours de ${subjectEditForm.name} a été mis à jour.`,
        category: 'Matières',
        status: 'info',
      },
      historyScope
    )
    closeSubjectEdit()
    await loadDashboard()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de modifier la matière.'))
  } finally {
    saving.value = false
  }
}

function resetTeacherForm() {
  teacherForm.name = ''
  teacherForm.email = ''
  teacherForm.password = ''
}

async function createTeacher() {
  saving.value = true
  try {
    const { data } = await api.post('/admin/users', {
      name: teacherForm.name,
      email: teacherForm.email,
      password: teacherForm.password,
      role: 'teacher',
    })
    notifications.notifySuccess(`Compte enseignant "${data.name}" créé.`)
    history.addEntry(
      {
        title: `Enseignant ajouté : ${data.name}`,
        details: `Compte enseignant créé pour ${data.email}.`,
        category: 'Enseignants',
        status: 'info',
      },
      historyScope
    )
    resetTeacherForm()
    await loadDashboard()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de créer le compte enseignant.'))
  } finally {
    saving.value = false
  }
}

function openTeacherEdit(teacher) {
  teacherEditForm.open = true
  teacherEditForm.id = teacher.id
  teacherEditForm.name = teacher.name || ''
  teacherEditForm.email = teacher.email || ''
  teacherEditForm.password = ''
}

function closeTeacherEdit() {
  teacherEditForm.open = false
  teacherEditForm.id = null
  teacherEditForm.name = ''
  teacherEditForm.email = ''
  teacherEditForm.password = ''
}

async function saveTeacherEdit() {
  saving.value = true
  try {
    const payload = {
      name: teacherEditForm.name,
      email: teacherEditForm.email,
      role: 'teacher',
    }
    if (teacherEditForm.password) {
      payload.password = teacherEditForm.password
    }
    await api.put(`/admin/users/${teacherEditForm.id}`, payload)
    notifications.notifySuccess(`Compte enseignant "${teacherEditForm.name}" mis à jour.`)
    history.addEntry(
      {
        title: `Enseignant modifié : ${teacherEditForm.name}`,
        details: `Les informations du compte ${teacherEditForm.email} ont été mises à jour.`,
        category: 'Enseignants',
        status: 'info',
      },
      historyScope
    )
    closeTeacherEdit()
    await loadDashboard()
  } catch (error) {
    notifications.notifyAlert(
      extractErrorMessage(error, 'Impossible de modifier le compte enseignant.')
    )
  } finally {
    saving.value = false
  }
}

function askDelete(type, item) {
  pendingDelete.open = true
  pendingDelete.type = type
  pendingDelete.item = item
}

function cancelDelete() {
  pendingDelete.open = false
  pendingDelete.type = null
  pendingDelete.item = null
}

async function confirmDelete() {
  if (!pendingDelete.item) return
  const { type, item } = pendingDelete
  saving.value = true
  try {
    if (type === 'subject') {
      await api.delete(`/admin/subjects/${item.id}`)
      notifications.notifyDelete(`Matière "${item.name}" (${item.code}) supprimée.`)
      history.addEntry(
        {
          title: `Matière supprimée : ${item.code}`,
          details: `${item.name} a été supprimée.`,
          category: 'Suppression',
          status: 'danger',
        },
        historyScope
      )
      if (subjectEditForm.id === item.id) {
        closeSubjectEdit()
      }
    } else if (type === 'teacher') {
      await api.delete(`/admin/users/${item.id}`)
      notifications.notifyDelete(`Enseignant "${item.name}" supprimé.`)
      history.addEntry(
        {
          title: `Enseignant supprimé : ${item.name}`,
          details: `Le compte enseignant ${item.email} a été supprimé.`,
          category: 'Suppression',
          status: 'danger',
        },
        historyScope
      )
      if (teacherEditForm.id === item.id) {
        closeTeacherEdit()
      }
    }
    cancelDelete()
    await loadDashboard()
  } catch (error) {
    notifications.notifyAlert(extractErrorMessage(error, 'Impossible de supprimer cet élément.'))
  } finally {
    saving.value = false
  }
}

onMounted(loadDashboard)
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
          <h1 class="eg-page-title">Tableau de bord Administrateur</h1>
          <p class="eg-page-subtitle">
            Gestion des matières, affectations et suivi des inscriptions
          </p>
        </div>
        <button type="button" class="eg-btn" :disabled="loading" @click="loadDashboard">
          {{ loading ? 'Actualisation...' : 'Actualiser les données' }}
        </button>
      </header>

      <section v-if="activeSection === 'overview'">
        <h2 class="eg-section-title">Indicateurs de la plateforme</h2>
        <div class="eg-grid-stats">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Étudiants inscrits</h3>
            </div>
            <div class="eg-card-body">
              <p class="eg-stat-value">{{ dashboard.stats.users_by_role.student }}</p>
            </div>
          </article>
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Enseignants</h3>
            </div>
            <div class="eg-card-body">
              <p class="eg-stat-value">{{ dashboard.stats.users_by_role.teacher }}</p>
            </div>
          </article>
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Matières</h3>
            </div>
            <div class="eg-card-body">
              <p class="eg-stat-value">{{ dashboard.stats.subjects_count }}</p>
            </div>
          </article>
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Examens</h3>
            </div>
            <div class="eg-card-body">
              <p class="eg-stat-value">{{ dashboard.stats.exams_count }}</p>
            </div>
          </article>
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Copies suspectes</h3>
              <span class="eg-badge eg-badge-danger">Alerte</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-stat-value">{{ dashboard.stats.flagged_attempts_count }}</p>
            </div>
          </article>
        </div>

        <div class="eg-spacer"></div>
        <h2 class="eg-section-title">Alertes anti-triche récentes</h2>
        <div v-if="dashboard.flagged_attempts.length" class="eg-grid">
          <article
            v-for="attempt in dashboard.flagged_attempts"
            :key="attempt.id"
            class="eg-card"
          >
            <div class="eg-card-header">
              <h3 class="eg-card-title">{{ attempt.student?.name }}</h3>
              <span class="eg-badge eg-badge-danger">FLAGGED</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Matricule : {{ attempt.student?.matricule || 'N/A' }}
              </p>
              <p class="eg-card-subtitle">
                Examen : {{ attempt.exam?.title }} ({{ attempt.exam?.subject?.code }})
              </p>
              <p class="eg-card-subtitle">
                Incidents : {{ attempt.tab_switch_count }} / Max autorisé :
                {{ attempt.exam?.max_tab_switches }} | Pénalité : -{{ attempt.penalty_points }} pts
              </p>
            </div>
          </article>
        </div>
        <div v-else class="eg-grid">
          <article class="eg-card">
            <div class="eg-card-body">
              <p class="eg-card-subtitle">Aucune copie suspecte détectée.</p>
            </div>
          </article>
        </div>
      </section>

      <section v-else-if="activeSection === 'subjects'">
        <h2 class="eg-section-title">Gestion des matières et des enseignants chargés de cours</h2>
        <div class="eg-grid-2">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Ajouter une matière</h3>
              <span class="eg-badge">Création</span>
            </div>
            <form class="eg-form" @submit.prevent="createSubject">
              <div class="eg-field">
                <label class="eg-label" for="admin-subject-name">Nom de la matière</label>
                <input
                  id="admin-subject-name"
                  v-model="subjectForm.name"
                  type="text"
                  class="eg-input"
                  placeholder="Saisissez le nom de la matière (ex. Informatique)"
                  required
                />
              </div>
              <div class="eg-field">
                <label class="eg-label" for="admin-subject-description">Description</label>
                <textarea
                  id="admin-subject-description"
                  v-model="subjectForm.description"
                  class="eg-textarea"
                  placeholder="Saisissez une description de la matière (ex. Bases de l’algorithmique)"
                ></textarea>
              </div>
              <div class="eg-field">
                <label class="eg-label" for="admin-subject-teacher">Enseignant chargé de cours</label>
                <select
                  id="admin-subject-teacher"
                  v-model="subjectForm.teacher_id"
                  class="eg-select"
                  required
                >
                  <option value="" disabled>Choisissez un enseignant</option>
                  <option v-for="teacher in teacherList" :key="teacher.id" :value="teacher.id">
                    {{ teacher.name }} ({{ teacher.email }})
                  </option>
                </select>
              </div>
              <div class="eg-card-actions">
                <button type="submit" class="eg-btn" :disabled="saving">
                  {{ saving ? 'Enregistrement...' : 'Ajouter la matière' }}
                </button>
              </div>
            </form>
          </article>
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Code matière automatique</h3>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Un code unique est généré automatiquement lors de la création de chaque matière.
              </p>
              <p class="eg-card-subtitle">
                Enseignants inscrits : {{ teacherList.length }}
              </p>
              <p class="eg-card-subtitle">
                Matières enregistrées : {{ dashboard.subjects.length }}
              </p>
            </div>
          </article>
        </div>

        <div class="eg-spacer"></div>
        <h2 class="eg-section-title">Matières enregistrées</h2>
        <div v-if="dashboard.subjects.length" class="eg-grid">
          <article v-for="subject in dashboard.subjects" :key="subject.id" class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">{{ subject.name }}</h3>
              <span class="eg-badge">{{ subject.code }}</span>
            </div>
            <div class="eg-card-body">
              <p v-if="subject.description" class="eg-card-subtitle">
                {{ subject.description }}
              </p>
              <p class="eg-card-subtitle">
                Enseignant : {{ subject.teacher?.name || 'Non assigné' }}
              </p>
              <p class="eg-card-subtitle">
                Examens associés : {{ subject.exams_count ?? 0 }}
              </p>
            </div>
            <div class="eg-card-actions">
              <button
                type="button"
                class="eg-btn eg-btn-sm"
                @click="openSubjectEdit(subject)"
              >
                Modifier
              </button>
              <button
                type="button"
                class="eg-btn eg-btn-sm eg-btn-danger"
                @click="askDelete('subject', subject)"
              >
                Supprimer
              </button>
            </div>
          </article>
        </div>
        <div v-else class="eg-grid">
          <article class="eg-card">
            <div class="eg-card-body">
              <p class="eg-card-subtitle">Aucune matière enregistrée.</p>
            </div>
          </article>
        </div>
      </section>

      <section v-else-if="activeSection === 'students'">
        <div class="eg-section-heading">
          <h2 class="eg-section-title">Liste des étudiants inscrits</h2>
          <label class="eg-filter-field" for="student-status-filter">
            <span class="eg-label">Statut</span>
            <select id="student-status-filter" v-model="studentFilter" class="eg-select">
              <option value="all">Tous les étudiants</option>
              <option value="composing">En train de composer</option>
              <option value="absent">Absent</option>
            </select>
          </label>
        </div>
        <div v-if="filteredStudents.length" class="eg-grid">
          <article v-for="student in filteredStudents" :key="student.id" class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">{{ student.name }}</h3>
              <span class="eg-badge" :class="student.is_composing ? '' : 'eg-badge-danger'">
                {{ student.is_composing ? 'En train de composer' : 'Absent' }}
              </span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">{{ student.email }}</p>
              <p class="eg-card-subtitle">Matricule : {{ student.matricule || 'N/A' }}</p>
            </div>
          </article>
        </div>
        <div v-else class="eg-grid">
          <article class="eg-card">
            <div class="eg-card-body">
              <p class="eg-card-subtitle">Aucun étudiant ne correspond à ce filtre.</p>
            </div>
          </article>
        </div>
      </section>

      <section v-else-if="activeSection === 'teachers'">
        <h2 class="eg-section-title">Gestion des enseignants</h2>
        <div class="eg-grid-2">
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Ajouter un enseignant</h3>
              <span class="eg-badge">Création</span>
            </div>
            <form class="eg-form" @submit.prevent="createTeacher">
              <div class="eg-field">
                <label class="eg-label" for="admin-teacher-name">Nom complet</label>
                <input
                  id="admin-teacher-name"
                  v-model="teacherForm.name"
                  type="text"
                  class="eg-input"
                  placeholder="Saisissez le nom de l’enseignant (ex. Prof Dupont)"
                  required
                />
              </div>
              <div class="eg-field">
                <label class="eg-label" for="admin-teacher-email">Adresse e-mail</label>
                <input
                  id="admin-teacher-email"
                  v-model="teacherForm.email"
                  type="email"
                  class="eg-input"
                  placeholder="Saisissez l’e-mail de l’enseignant (ex. prof@examguard.fr)"
                  required
                />
              </div>
              <div class="eg-field">
                <label class="eg-label" for="admin-teacher-password">Mot de passe</label>
                <input
                  id="admin-teacher-password"
                  v-model="teacherForm.password"
                  type="password"
                  class="eg-input"
                  placeholder="Saisissez un mot de passe (8 caractères minimum)"
                  minlength="8"
                  required
                />
              </div>
              <div class="eg-card-actions">
                <button type="submit" class="eg-btn" :disabled="saving">
                  {{ saving ? 'Enregistrement...' : 'Ajouter l’enseignant' }}
                </button>
              </div>
            </form>
          </article>
          <article class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">Comptes enseignants</h3>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">
                Les comptes créés ici ont le rôle « enseignant » et peuvent être modifiés ou supprimés.
              </p>
              <p class="eg-card-subtitle">
                Enseignants inscrits : {{ teacherList.length }}
              </p>
            </div>
          </article>
        </div>

        <div class="eg-spacer"></div>
        <h2 class="eg-section-title">Liste des enseignants inscrits</h2>
        <div v-if="teacherList.length" class="eg-grid">
          <article v-for="teacher in teacherList" :key="teacher.id" class="eg-card">
            <div class="eg-card-header">
              <h3 class="eg-card-title">{{ teacher.name }}</h3>
              <span class="eg-badge">Enseignant</span>
            </div>
            <div class="eg-card-body">
              <p class="eg-card-subtitle">{{ teacher.email }}</p>
              <p class="eg-card-subtitle">
                Matières attribuées :
                {{ dashboard.subjects.filter((subject) => subject.teacher_id === teacher.id).length }}
              </p>
            </div>
            <div class="eg-card-actions">
              <button
                type="button"
                class="eg-btn eg-btn-sm"
                @click="openTeacherEdit(teacher)"
              >
                Modifier
              </button>
              <button
                type="button"
                class="eg-btn eg-btn-sm eg-btn-danger"
                @click="askDelete('teacher', teacher)"
              >
                Supprimer
              </button>
            </div>
          </article>
        </div>
        <div v-else class="eg-grid">
          <article class="eg-card">
            <div class="eg-card-body">
              <p class="eg-card-subtitle">Aucun enseignant inscrit.</p>
            </div>
          </article>
        </div>
      </section>

      <section v-else-if="activeSection === 'history'">
        <HistoryPanel
          title="Historique du Dashboard Administrateur"
          :server-items="serverHistoryItems"
          :scope="historyScope"
        />
      </section>
    </main>

    <div
      v-if="subjectEditForm.open"
      class="eg-modal-overlay"
      role="dialog"
      aria-modal="true"
      aria-labelledby="subject-edit-title"
    >
      <div class="eg-modal eg-card">
        <div class="eg-card-header">
          <h3 id="subject-edit-title" class="eg-card-title">Modifier la matière</h3>
          <span class="eg-badge">{{ subjectEditForm.code }}</span>
        </div>
        <form class="eg-form" @submit.prevent="saveSubjectEdit">
          <div class="eg-field">
            <label class="eg-label" for="edit-subject-name">Nom de la matière</label>
            <input
              id="edit-subject-name"
              v-model="subjectEditForm.name"
              type="text"
              class="eg-input"
              placeholder="Saisissez le nom de la matière (ex. Informatique)"
              required
            />
          </div>
          <div class="eg-field">
            <label class="eg-label" for="edit-subject-description">Description</label>
            <textarea
              id="edit-subject-description"
              v-model="subjectEditForm.description"
              class="eg-textarea"
              placeholder="Saisissez une description de la matière"
            ></textarea>
          </div>
          <div class="eg-field">
            <label class="eg-label" for="edit-subject-teacher">Enseignant chargé de cours</label>
            <select
              id="edit-subject-teacher"
              v-model="subjectEditForm.teacher_id"
              class="eg-select"
              required
            >
              <option value="" disabled>Choisissez un enseignant</option>
              <option v-for="teacher in teacherList" :key="teacher.id" :value="teacher.id">
                {{ teacher.name }} ({{ teacher.email }})
              </option>
            </select>
          </div>
          <div class="eg-card-actions">
            <button type="submit" class="eg-btn" :disabled="saving">
              {{ saving ? 'Enregistrement...' : 'Enregistrer les modifications' }}
            </button>
            <button type="button" class="eg-btn" :disabled="saving" @click="closeSubjectEdit">
              Annuler
            </button>
          </div>
        </form>
      </div>
    </div>

    <div
      v-if="teacherEditForm.open"
      class="eg-modal-overlay"
      role="dialog"
      aria-modal="true"
      aria-labelledby="teacher-edit-title"
    >
      <div class="eg-modal eg-card">
        <div class="eg-card-header">
          <h3 id="teacher-edit-title" class="eg-card-title">Modifier l’enseignant</h3>
          <span class="eg-badge">Enseignant</span>
        </div>
        <form class="eg-form" @submit.prevent="saveTeacherEdit">
          <div class="eg-field">
            <label class="eg-label" for="edit-teacher-name">Nom complet</label>
            <input
              id="edit-teacher-name"
              v-model="teacherEditForm.name"
              type="text"
              class="eg-input"
              placeholder="Saisissez le nom de l’enseignant (ex. Prof Dupont)"
              required
            />
          </div>
          <div class="eg-field">
            <label class="eg-label" for="edit-teacher-email">Adresse e-mail</label>
            <input
              id="edit-teacher-email"
              v-model="teacherEditForm.email"
              type="email"
              class="eg-input"
              placeholder="Saisissez l’e-mail de l’enseignant (ex. prof@examguard.fr)"
              required
            />
          </div>
          <div class="eg-field">
            <label class="eg-label" for="edit-teacher-password">Nouveau mot de passe</label>
            <input
              id="edit-teacher-password"
              v-model="teacherEditForm.password"
              type="password"
              class="eg-input"
              placeholder="Laissez vide pour conserver le mot de passe actuel"
              minlength="8"
            />
          </div>
          <div class="eg-card-actions">
            <button type="submit" class="eg-btn" :disabled="saving">
              {{ saving ? 'Enregistrement...' : 'Enregistrer les modifications' }}
            </button>
            <button type="button" class="eg-btn" :disabled="saving" @click="closeTeacherEdit">
              Annuler
            </button>
          </div>
        </form>
      </div>
    </div>

    <div
      v-if="pendingDelete.open"
      class="eg-modal-overlay"
      role="dialog"
      aria-modal="true"
      aria-labelledby="delete-confirm-title"
    >
      <div class="eg-modal eg-card">
        <div class="eg-card-header">
          <h3 id="delete-confirm-title" class="eg-card-title">Confirmer la suppression</h3>
          <span class="eg-badge eg-badge-danger">Suppression</span>
        </div>
        <div class="eg-card-body">
          <p class="eg-card-subtitle">{{ deleteModalText }}</p>
        </div>
        <div class="eg-card-actions">
          <button
            type="button"
            class="eg-btn eg-btn-sm eg-btn-danger"
            :disabled="saving"
            @click="confirmDelete"
          >
            {{ saving ? 'Suppression...' : 'Supprimer définitivement' }}
          </button>
          <button type="button" class="eg-btn eg-btn-sm" :disabled="saving" @click="cancelDelete">
            Annuler
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.eg-stat-value {
  font-size: 2rem;
  font-weight: 700;
  color: #1a73e1;
}

.eg-spacer {
  height: 1.25rem;
}

.eg-section-heading {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 1rem;
}

.eg-filter-field {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  min-width: min(100%, 260px);
}

.eg-btn-danger {
  background-color: #ff0000;
  border-color: #ff0000;
  color: #ffffff;
}

.eg-modal-overlay {
  position: fixed;
  inset: 0;
  z-index: 1000;
  background-color: rgba(0, 0, 0, 0.45);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1rem;
}

.eg-modal {
  width: 100%;
  max-width: 520px;
  height: auto;
  justify-content: flex-start;
  background-color: #f4f4f4;
}
</style>
