<template>
  <v-app class="bg-background">
    <SiteHeader />

    <v-main>
      <v-container class="py-8 px-4 px-md-8" fluid style="max-width: 1440px;">
        <v-btn variant="text" size="small" class="text-none mb-4" prepend-icon="mdi-chevron-left" :to="{ name: 'Players' }">Jugadores</v-btn>

        <v-skeleton-loader v-if="loading" type="list-item-avatar-two-line, table" class="rounded-lg" />

        <v-card v-else-if="missing" flat class="pa-8 text-center rounded-lg text-grey-darken-1">Este jugador no está disponible.</v-card>

        <v-alert v-else-if="failed || !player" type="error" variant="tonal" class="rounded-lg">
          No se pudo cargar el perfil del jugador.
          <template #append>
            <v-btn variant="text" size="small" @click="load">Reintentar</v-btn>
          </template>
        </v-alert>

        <template v-else>
          <!-- Encabezado: foto, equipo y resumen de la temporada y la carrera -->
          <v-card flat class="rounded-lg overflow-hidden mb-6">
            <div class="team-stripe" :style="{ background: teamColor(player.team ?? { name: player.name }) }" />
            <div class="d-flex flex-wrap align-center ga-6 pa-6">
              <PlayerAvatar :player="player" :size="120" />
              <div class="flex-grow-1">
                <h1 class="text-h4 font-weight-black">{{ player.name }}</h1>
                <div class="text-subtitle-1 text-grey-darken-2">
                  <template v-if="player.position">{{ player.position }} · </template>{{ player.team?.name ?? 'Sin equipo' }}
                </div>
                <div v-if="player.tournament" class="text-body-2 text-grey-darken-1">{{ player.tournament.name }}</div>
              </div>

              <div v-if="summary" class="overflow-x-auto summary">
                <table>
                  <thead>
                    <tr>
                      <th />
                      <th v-for="column in summary.columns" :key="column.key" :title="column.description">{{ column.title }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="row in summary.rows" :key="row.label">
                      <td class="summary-label">{{ row.label }}</td>
                      <td v-for="column in summary.columns" :key="column.key">{{ formatStat(column, row.stats) }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </v-card>

          <v-card v-if="!sections.length" flat class="pa-8 text-center rounded-lg text-grey-darken-1">
            Aún no hay estadísticas de este jugador.
          </v-card>

          <template v-for="section in sections" :key="section.title">
            <h2 class="text-h6 font-weight-black mb-3">{{ section.title }}: carrera por temporada</h2>
            <PlayerCareerTable :career="section.career" :columns="section.columns" class="mb-6" />
          </template>

          <template v-for="section in recentSections" :key="section.title">
            <h2 class="text-h6 font-weight-black mb-3">{{ section.title }}: últimos partidos</h2>
            <v-card flat class="rounded-lg overflow-x-auto mb-6">
              <table class="recent-table">
                <thead>
                  <tr>
                    <th class="text-left">Fecha</th>
                    <th class="text-left">Rival</th>
                    <th v-for="column in section.columns" :key="column.key" :title="column.description">{{ column.title }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="{ game, stats } in section.games" :key="game.game_id">
                    <td class="text-left">
                      <router-link :to="{ name: 'Results', query: { torneo: game.tournament_id, fecha: game.date } }">{{ shortDate(game.date) }}</router-link>
                    </td>
                    <td class="text-left">{{ game.is_home ? 'vs' : 'en' }} {{ game.opponent }}</td>
                    <td v-for="column in section.columns" :key="column.key">{{ formatStat(column, stats) }}</td>
                  </tr>
                </tbody>
              </table>
            </v-card>
          </template>
        </template>
      </v-container>

      <SiteFooter />
    </v-main>
  </v-app>
</template>

<script setup lang="ts">
import { isAxiosError } from 'axios'
import { computed, ref, watch } from 'vue'
import PlayerAvatar from '@/components/PlayerAvatar.vue'
import PlayerCareerTable from '@/components/PlayerCareerTable.vue'
import SiteFooter from '@/components/SiteFooter.vue'
import SiteHeader from '@/components/SiteHeader.vue'
import { parseDay, teamColor, usePublicGamesStore, type PublicPlayerProfile } from '@/stores/publicGames'
import { BATTING_COLUMNS, formatStat, pickColumns, PITCHING_COLUMNS } from '@/utils/playerStats'

const props = defineProps<{ id: string }>()
const store = usePublicGamesStore()

const player = ref<PublicPlayerProfile | null>(null)
const loading = ref(true)
const failed = ref(false)
const missing = ref(false)

const GROUPS = {
  batting: {
    title: 'Bateo',
    columns: BATTING_COLUMNS,
    summary: pickColumns(BATTING_COLUMNS, ['ab', 'avg', 'hr', 'rbi', 'r', 'sb', 'ops']),
    recent: pickColumns(BATTING_COLUMNS, ['ab', 'r', 'h', 'doubles', 'triples', 'hr', 'rbi', 'bb', 'so', 'sb']),
  },
  pitching: {
    title: 'Pitcheo',
    columns: PITCHING_COLUMNS,
    summary: pickColumns(PITCHING_COLUMNS, ['g', 'w', 'era', 'outs', 'so', 'whip']),
    recent: pickColumns(PITCHING_COLUMNS, ['w', 'outs', 'h', 'r', 'er', 'bb', 'so']),
  },
}

// Los lanzadores ven primero su pitcheo
const groups = computed(() => player.value?.position === 'P' ? ['pitching', 'batting'] as const : ['batting', 'pitching'] as const)

const sections = computed(() => groups.value.flatMap(key => {
  const career = player.value?.[key]
  return career ? [{ ...GROUPS[key], career }] : []
}))

const recentSections = computed(() => groups.value.flatMap(key => {
  const games = (player.value?.last_games ?? []).flatMap(game => {
    const stats = game[key]
    return stats ? [{ game, stats }] : []
  })
  return games.length ? [{ title: GROUPS[key].title, columns: GROUPS[key].recent, games }] : []
}))

// Última temporada y carrera, como la franja del perfil de MLB
const summary = computed(() => {
  const main = sections.value[0]
  if (!main) return null
  const last = main.career.seasons[main.career.seasons.length - 1]
  return {
    columns: main.summary,
    rows: [{ label: last.tournament.name, stats: last.total }, { label: 'Carrera', stats: main.career.career }],
  }
})

const shortDate = (day: string) => parseDay(day).toLocaleDateString('es-MX', { day: 'numeric', month: 'short', year: 'numeric' })

// Una respuesta atrasada no pisa al jugador que se está viendo
let request = 0

const load = async () => {
  const current = ++request
  loading.value = true
  failed.value = missing.value = false
  player.value = null
  try {
    const data = await store.fetchPlayer(props.id)
    if (current === request) player.value = data
  } catch (error) {
    if (current !== request) return
    if (isAxiosError(error) && error.response?.status === 404) {
      missing.value = true
    } else {
      console.error('Error al cargar el jugador:', error)
      failed.value = true
    }
  } finally {
    if (current === request) loading.value = false
  }
}

watch(() => props.id, load, { immediate: true })
</script>

<style scoped>
.team-stripe {
  height: 8px;
}
.summary {
  max-width: 100%;
}
.summary table,
.recent-table {
  border-collapse: collapse;
  white-space: nowrap;
}
.summary th,
.summary td {
  padding: 6px 12px;
  text-align: center;
}
.summary th {
  font-size: 0.75rem;
  color: #616161;
}
.summary td {
  border-top: 1px solid #eee;
  font-size: 1rem;
  font-weight: 700;
}
.summary .summary-label {
  max-width: 200px;
  overflow: hidden;
  text-align: left;
  text-overflow: ellipsis;
  font-size: 0.75rem;
}
.recent-table {
  width: 100%;
  font-size: 0.8125rem;
}
.recent-table th,
.recent-table td {
  padding: 8px 10px;
  text-align: right;
}
.recent-table th {
  background: #f8fafc;
  color: #475569;
  border-bottom: 2px solid #e2e8f0;
}
.recent-table td {
  border-bottom: 1px solid #f1f5f9;
}
.recent-table .text-left {
  text-align: left !important;
}
</style>
