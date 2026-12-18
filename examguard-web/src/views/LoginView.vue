<script setup>
import { reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useNotificationStore } from '@/stores/notifications'
import { useHistoryStore, createHistoryScope } from '@/stores/history'
import { extractErrorMessage } from '@/services/api'

const router = useRouter()
const auth = useAuthStore()
const notifications = useNotificationStore()
const history = useHistoryStore()

const form = reactive({
  email: '',
  password: '',
})

const loading = ref(false)
const errorMessage = ref('')

async function handleLogin() {
  errorMessage.value = ''
  loading.value = true

  try {
    const data = await auth.login({
      email: form.email,
      password: form.password,
    })
    history.addEntry(
      {
        title: 'Connexion réussie',
        details: `${data.user.name} (${data.user.role}) s'est connecté.`,
        category: 'Authentification',
        status: 'info',
      },
      createHistoryScope(data.user, 'login')
    )
    notifications.notifySuccess(`Bienvenue, ${data.user.name}.`)
    router.push(auth.getHomePathForRole(data.user.role))
  } catch (error) {
    errorMessage.value = extractErrorMessage(error, 'Identifiants incorrects.')
    notifications.notifyAlert(errorMessage.value)
  } finally {
    loading.value = false
  }
}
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
            Plateforme sécurisée d'examens en ligne chronométrés et anti-triche
          </p>
        </div>
      </header>

      <div v-if="errorMessage" class="eg-alert-danger">
        <span>{{ errorMessage }}</span>
      </div>

      <section class="eg-auth-card-grid">
        <article class="eg-card">
          <form class="eg-form" @submit.prevent="handleLogin">
            <div class="eg-field">
              <label class="eg-label" for="login-email">Adresse e-mail</label>
              <input
                id="login-email"
                v-model="form.email"
                type="email"
                class="eg-input"
                placeholder="Adresse mail (ex: asta@gmail.com)"
                required
              />
            </div>

            <div class="eg-field">
              <label class="eg-label" for="login-password">Mot de passe</label>
              <input
                id="login-password"
                v-model="form.password"
                type="password"
                class="eg-input"
                placeholder="Entrez votre mot de passe"
                required
              />
            </div>

            <div class="eg-card-actions">
              <button type="submit" class="eg-btn eg-btn-block" :disabled="loading">
                {{ loading ? 'Connexion en cours...' : 'Se connecter' }}
              </button>
            </div>
            <RouterLink to="/register" class="eg-auth-text-link eg-auth-form-link">
              Pas de compte ? Créer un compte
            </RouterLink>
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

.eg-auth-form-link {
  align-self: center;
}
</style>
