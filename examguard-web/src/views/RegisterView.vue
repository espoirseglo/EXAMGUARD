<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import api, { extractErrorMessage } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useNotificationStore } from '@/stores/notifications'
import { useHistoryStore, createHistoryScope } from '@/stores/history'

const router = useRouter()
const auth = useAuthStore()
const notifications = useNotificationStore()
const history = useHistoryStore()

const adminAvailable = ref(false)
const loading = ref(false)
const errorMessage = ref('')

const form = reactive({
  name: '',
  email: '',
  password: '',
  role: '',
  matricule: '',
})

const availableRoles = computed(() => {
  const roles = [
    { value: 'student', label: 'Étudiant' },
    { value: 'teacher', label: 'Enseignant' },
  ]
  if (adminAvailable.value) {
    roles.unshift({ value: 'admin', label: 'Administrateur' })
  }
  return roles
})

async function checkAdminAvailability() {
  try {
    const { data } = await api.get('/auth/admin-available')
    adminAvailable.value = Boolean(data.admin_available)
    if (!adminAvailable.value && form.role === 'admin') {
      form.role = 'student'
    }
  } catch (error) {
    adminAvailable.value = false
    notifications.notifyAlert(
      extractErrorMessage(error, 'Impossible de vérifier la disponibilité du rôle administrateur.')
    )
  }
}

async function handleRegister() {
  errorMessage.value = ''
  loading.value = true

  try {
    const payload = {
      name: form.name,
      email: form.email,
      password: form.password,
      role: form.role,
    }
    if (form.role === 'student') {
      payload.matricule = form.matricule
    }

    const data = await auth.register(payload)
    history.addEntry(
      {
        title: 'Inscription effectuée',
        details: `Compte créé pour ${data.user.name} avec le rôle ${data.user.role}.`,
        category: 'Inscription',
        status: 'info',
      },
      createHistoryScope(data.user, 'register')
    )
    notifications.notifySuccess('Inscription validée. Bienvenue sur ExamGuard !')
    router.push(auth.getHomePathForRole(data.user.role))
  } catch (error) {
    errorMessage.value = extractErrorMessage(error, 'Erreur lors de l\'inscription.')
    notifications.notifyAlert(errorMessage.value)
    await checkAdminAvailability()
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  checkAdminAvailability()
})
</script>

<template>
  <main class="eg-auth-page">
    <div class="eg-auth-container">
      <header class="eg-page-header">
        <div>
          <h1 class="eg-page-title">
            <span class="eg-auth-brand">ExamGuard</span>
          </h1>
          <p class="eg-page-subtitle">
            Créez votre compte sécurisé sur la plateforme ExamGuard
          </p>
        </div>
        <RouterLink to="/login" class="eg-auth-text-link">
          Déjà inscrit ? Connexion
        </RouterLink>
      </header>

      <div v-if="errorMessage" class="eg-alert-danger">
        <span>{{ errorMessage }}</span>
      </div>

      <section class="eg-auth-card-grid">
        <article class="eg-card">
          <div class="eg-card-header">
            <h2 class="eg-card-title">Créer un compte</h2>
          </div>

          <form class="eg-form" @submit.prevent="handleRegister">
            <div class="eg-field">
              <label class="eg-label" for="reg-name">Nom complet</label>
              <input
                id="reg-name"
                v-model="form.name"
                type="text"
                class="eg-input"
                placeholder="Entrez votre nom complet"
                required
              />
            </div>

            <div class="eg-field">
              <label class="eg-label" for="reg-email">Adresse e-mail</label>
              <input
                id="reg-email"
                v-model="form.email"
                type="email"
                class="eg-input"
                placeholder="Entrez votre adresse e-mail institutionnelle"
                required
              />
            </div>

            <div class="eg-field">
              <label class="eg-label" for="reg-password">Mot de passe</label>
              <input
                id="reg-password"
                v-model="form.password"
                type="password"
                class="eg-input"
                placeholder="Choisissez un mot de passe (8 caractères minimum)"
                minlength="8"
                required
              />
            </div>

            <div class="eg-field">
              <label class="eg-label" for="reg-role">Rôle</label>
              <select
                id="reg-role"
                v-model="form.role"
                class="eg-select"
                required
              >
                <option value="" disabled>Sélectionnez votre rôle sur ExamGuard</option>
                <option v-for="option in availableRoles" :key="option.value" :value="option.value">
                  {{ option.label }}
                </option>
              </select>
            </div>

            <div v-if="form.role === 'student'" class="eg-field">
              <label class="eg-label" for="reg-matricule">Matricule étudiant</label>
              <input
                id="reg-matricule"
                v-model="form.matricule"
                type="text"
                class="eg-input"
                placeholder="Saisissez votre numéro matricule"
                required
              />
            </div>

            <div class="eg-card-actions">
              <button type="submit" class="eg-btn eg-btn-block" :disabled="loading">
                {{ loading ? 'Création en cours...' : 'Créer le compte' }}
              </button>
            </div>
          </form>
        </article>
      </section>
    </div>
  </main>
</template>

<style scoped>
.eg-auth-page {
  min-height: 100vh;
  background-color: #ffffff;
  padding: 2rem 1.25rem;
}

.eg-auth-container {
  max-width: 1080px;
  min-height: calc(100vh - 4rem);
  margin: 0 auto;
  display: flex;
  flex-direction: column;
  gap: 1.75rem;
}

.eg-page-header {
  border-bottom: 0;
  padding-bottom: 0;
}

.eg-auth-brand {
  color: #1a73e1;
}

.eg-auth-card-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  width: 100%;
  max-width: 540px;
  margin: 0 auto;
  flex: 1;
  align-items: center;
}

.eg-auth-card-grid > .eg-card {
  height: auto;
}

.eg-auth-text-link {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: #1a73e1;
  background: transparent;
  background-color: transparent;
  border: none;
  padding: 0.25rem 0;
  font-weight: 600;
  text-decoration: none;
}

.eg-auth-text-link:hover {
  text-decoration: underline;
}
</style>
