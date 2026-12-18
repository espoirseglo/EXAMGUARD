import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useNotificationStore } from '@/stores/notifications'
import { setUnauthorizedHandler } from '@/services/api'

import LoginView from '@/views/LoginView.vue'
import RegisterView from '@/views/RegisterView.vue'
import AdminDashboard from '@/views/AdminDashboard.vue'
import TeacherDashboard from '@/views/TeacherDashboard.vue'
import ExamBuilderView from '@/views/ExamBuilderView.vue'
import StudentDashboard from '@/views/StudentDashboard.vue'
import ExamRoomView from '@/views/ExamRoomView.vue'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/',
      name: 'root',
      redirect: () => {
        const auth = useAuthStore()
        return auth.isAuthenticated ? auth.getHomePathForRole() : '/login'
      },
    },
    {
      path: '/login',
      name: 'login',
      component: LoginView,
      meta: { guestOnly: true },
    },
    {
      path: '/register',
      name: 'register',
      component: RegisterView,
      meta: { guestOnly: true },
    },
    {
      path: '/admin',
      name: 'admin',
      component: AdminDashboard,
      meta: { requiresAuth: true, role: 'admin' },
    },
    {
      path: '/teacher',
      name: 'teacher',
      component: TeacherDashboard,
      meta: { requiresAuth: true, role: 'teacher' },
    },
    {
      path: '/teacher/exams/:id',
      name: 'teacher-exam-builder',
      component: ExamBuilderView,
      meta: { requiresAuth: true, role: 'teacher' },
    },
    {
      path: '/student',
      name: 'student',
      component: StudentDashboard,
      meta: { requiresAuth: true, role: 'student' },
    },
    {
      path: '/student/exam/:id',
      name: 'student-exam-room',
      component: ExamRoomView,
      meta: { requiresAuth: true, role: 'student' },
    },
    {
      path: '/:pathMatch(.*)*',
      redirect: () => {
        const auth = useAuthStore()
        return auth.isAuthenticated ? auth.getHomePathForRole() : '/login'
      },
    },
  ],
})

setUnauthorizedHandler((message) => {
  const auth = useAuthStore()
  const notifications = useNotificationStore()
  auth.clearSession()
  notifications.notifyAlert(message || 'Session expirée (401). Veuillez vous reconnecter.')
  if (router.currentRoute.value.name !== 'login') {
    router.push({ name: 'login' })
  }
})

router.beforeEach((to) => {
  const auth = useAuthStore()
  const notifications = useNotificationStore()

  if (to.meta.requiresAuth) {
    if (!auth.isAuthenticated) {
      notifications.notifyAlert(
        `Accès refusé à "${to.fullPath}" : authentification requise.`
      )
      return { name: 'login' }
    }

    if (to.meta.role && auth.role !== to.meta.role) {
      notifications.notifyAlert(
        `Avertissement de sécurité : votre rôle (${auth.role}) n'est pas autorisé à accéder à "${to.fullPath}".`
      )
      return auth.getHomePathForRole()
    }
  }

  if (to.meta.guestOnly && auth.isAuthenticated) {
    return auth.getHomePathForRole()
  }

  return true
})

export default router
