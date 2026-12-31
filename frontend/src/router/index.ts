import { createRouter, createWebHistory } from 'vue-router'
// import Home from './views/Home.vue'
import Home from '@/views/Home.vue'
import Login from '@/views/Login.vue'
import AdminDashboardView from '@/views/AdminDashboardView.vue'
import TournamentConfigurationView from '@/views/TournamentConfigurationView.vue'
import GameBoxscoreView from '@/views/GameBoxscoreView.vue'
import BlogPostView from '@/views/BlogPostView.vue'
import ResultsView from '@/views/ResultsView.vue'
import StandingsView from '@/views/StandingsView.vue'
import StatsView from '@/views/StatsView.vue'
import PlayersView from '@/views/PlayersView.vue'
import PlayerProfileView from '@/views/PlayerProfileView.vue'

const routes = [
  {
    path: '/',
    name: 'Home',
    component: Home
  },
  {
    path: '/noticias/:id/:slug?',
    name: 'BlogPost',
    component: BlogPostView,
    props: true
  },
  {
    // Calendario y resultados públicos (?torneo=&fecha=&equipo=)
    path: '/resultados',
    name: 'Results',
    component: ResultsView
  },
  {
    // Posiciones públicas: varios torneos al azar o la tabla completa de uno (?torneo=)
    path: '/posiciones',
    name: 'Standings',
    component: StandingsView
  },
  {
    // Estadísticas públicas: líderes por estadística y bateo de todos los jugadores (?torneo=&fecha=)
    path: '/estadisticas',
    name: 'Stats',
    component: StatsView
  },
  {
    // Listado público de los jugadores dados de alta
    path: '/jugadores',
    name: 'Players',
    component: PlayersView
  },
  {
    // Perfil: carrera por temporada y equipo, y últimos partidos
    path: '/jugadores/:id(\\d+)/:slug?',
    name: 'PlayerProfile',
    component: PlayerProfileView,
    props: true
  },
  {
    path: '/login',
    name: 'Login',
    component: Login
  },
  {
    path: '/admin/dashboard',
    name: 'AdminDashboard',
    component: AdminDashboardView
  },
  {
    path: '/tournament/:id/configuration',
    name: 'TournamentConfiguration',
    component: TournamentConfigurationView,
    props: true
  },
  {
    // Box score de un partido del torneo (misma protección que la configuración: la da la API)
    path: '/tournament/:id/games/:gameId/boxscore',
    name: 'GameBoxscore',
    component: GameBoxscoreView,
    props: true
  }
]

export const router = createRouter({
  history: createWebHistory(),
  routes
})
