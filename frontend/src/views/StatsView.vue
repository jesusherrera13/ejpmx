<template>
  <v-app class="bg-background">
    <!-- Encabezado del portal, el mismo de la página principal -->
    <SiteHeader />

    <v-main>
      <v-container class="py-8 px-4 px-md-8" fluid style="max-width: 1440px;">
        <div class="d-flex flex-wrap align-center ga-3 mb-6">
          <h1 class="text-h5 font-weight-black mr-auto">Estadísticas</h1>

          <!-- Buscador de torneos: se escribe para filtrar o se elige de la lista -->
          <v-autocomplete
            :model-value="tournamentId"
            :items="store.tournaments"
            item-title="name"
            item-value="id"
            label="Buscar torneo"
            placeholder="Escribe el nombre del torneo"
            prepend-inner-icon="mdi-magnify"
            variant="outlined"
            density="compact"
            hide-details
            auto-select-first
            no-data-text="Sin torneos con ese nombre"
            class="search-field"
            :loading="store.loading"
            @update:model-value="selectTournament"
          />

          <!-- Estadísticas hasta esta fecha (vacía: hasta hoy) -->
          <v-text-field
            :model-value="date"
            type="date"
            label="Hasta el"
            variant="outlined"
            density="compact"
            hide-details
            clearable
            class="date-field"
            @update:model-value="selectDate"
          />
        </div>

        <v-card v-if="!tournamentId && !store.loading" flat class="pa-8 text-center rounded-lg text-grey-darken-1">
          {{ store.tournaments.length ? 'Selecciona un torneo para ver las estadísticas de sus jugadores.' : 'Aún no hay torneos publicados.' }}
        </v-card>

        <v-alert v-else-if="failed" type="error" variant="tonal" class="rounded-lg">
          No se pudieron cargar las estadísticas de este torneo.
        </v-alert>

        <template v-else-if="tournamentId">
          <div class="text-caption text-grey-darken-1 mb-4">
            <template v-if="data && data.games">
              {{ data.tournament.name }} · Bateo al {{ longDate(data.date) }}: {{ data.games }}
              {{ data.games === 1 ? 'partido' : 'partidos' }} con box score capturado
            </template>
            <template v-else-if="data">{{ data.tournament.name }}</template>
          </div>

          <!-- Líderes: top 5 de cada estadística; clic para ordenar la tabla por ella -->
          <h2 class="text-h6 font-weight-black mb-3 d-flex align-center">
            <v-icon icon="mdi-podium-gold" class="mr-2" color="primary" />
            Líderes
          </h2>

          <v-row v-if="loading && !data">
            <v-col v-for="n in 6" :key="n" cols="12" sm="6" lg="4">
              <v-skeleton-loader type="list-item-avatar-two-line, list-item, list-item" class="rounded-lg" />
            </v-col>
          </v-row>

          <v-card v-else-if="!data?.players.length" flat class="pa-8 text-center rounded-lg text-grey-darken-1 mb-6">
            No hay estadísticas a esta fecha: aún no se captura el bateo de ningún partido.
          </v-card>

          <v-row v-else dense class="mb-6">
            <v-col v-for="category in leaderCategories" :key="category.key" cols="12" sm="6" lg="4">
              <v-card
                flat
                class="pa-4 rounded-lg h-100 leader-card"
                :class="{ 'leader-card--active': sortKey === category.key }"
                :aria-label="`Ordenar la tabla por ${category.label}`"
                @click="sortTableBy(category.key)"
              >
                <div class="d-flex align-center mb-2">
                  <span class="text-subtitle-2 font-weight-bold text-grey-darken-3">{{ category.label }}</span>
                  <v-spacer />
                  <v-chip size="x-small" variant="outlined" color="primary" class="font-weight-bold">{{ category.abbr }}</v-chip>
                </div>

                <div v-if="!category.leaders.length" class="text-body-2 text-grey-darken-1 py-3">
                  {{ category.rate ? 'Aún no hay jugadores con los turnos suficientes.' : 'Aún no hay registros.' }}
                </div>

                <template v-else>
                  <!-- Líder -->
                  <div class="d-flex align-center ga-3 pa-2 rounded-lg leader-top mb-1">
                    <v-avatar size="48" :color="hasPhoto(category.leaders[0]) ? 'grey-lighten-3' : teamColor(category.leaders[0].team)">
                      <v-img
                        v-if="hasPhoto(category.leaders[0])"
                        :src="category.leaders[0].photo_url!"
                        :alt="category.leaders[0].name"
                        cover
                        @error="photoFailed(category.leaders[0])"
                      />
                      <span v-else class="text-white font-weight-bold">{{ initials(category.leaders[0].name) }}</span>
                    </v-avatar>
                    <div class="flex-grow-1 overflow-hidden">
                      <div class="text-body-2 font-weight-black text-truncate">{{ category.leaders[0].name }}</div>
                      <div class="text-caption text-grey-darken-1 text-truncate">
                        {{ teamName(category.leaders[0].team) }}<template v-if="category.leaders[0].position"> · {{ category.leaders[0].position }}</template>
                      </div>
                    </div>
                    <div class="text-h5 font-weight-black text-primary">{{ category.display(category.leaders[0]) }}</div>
                  </div>

                  <!-- Del 2 al 5 (los empates comparten lugar) -->
                  <div
                    v-for="(entry, index) in category.leaders.slice(1)"
                    :key="`${entry.player_id}-${entry.team.id}`"
                    class="d-flex align-center ga-2 py-1 px-2 border-bottom-dashed"
                  >
                    <span class="text-caption text-grey font-weight-bold rank">{{ category.ranks[index + 1] }}</span>
                    <div class="flex-grow-1 overflow-hidden text-body-2 text-truncate">
                      <span class="font-weight-bold">{{ entry.name }}</span>
                      <span class="text-grey-darken-1 text-caption ml-1">{{ teamName(entry.team) }}</span>
                    </div>
                    <span class="text-body-2 font-weight-black">{{ category.display(entry) }}</span>
                  </div>
                </template>
              </v-card>
            </v-col>
          </v-row>

          <div v-if="data?.players.length" class="text-xxs text-grey mb-6">
            PRO, OBP, SLG y OPS: sólo jugadores con al menos 2.3 apariciones al bat por partido de su equipo.
          </div>

          <!-- Tabla completa, la misma del panel de administración -->
          <h2 ref="tableTitle" class="text-h6 font-weight-black mb-3 d-flex align-center">
            <v-icon icon="mdi-table" class="mr-2" color="primary" />
            Todos los bateadores
          </h2>
          <v-card flat class="rounded-lg overflow-hidden">
            <BattingStatsTable
              v-model:team-id="teamId"
              v-model:sort-by="sortBy"
              :players="data?.players ?? []"
              :loading="loading"
            />
          </v-card>
        </template>
      </v-container>

      <SiteFooter />
    </v-main>
  </v-app>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  usePublicGamesStore, parseDay, teamColor,
  type BattingStatRow, type PublicBattingStats, type PublicTeam,
} from '@/stores/publicGames'
import BattingStatsTable from '@/components/BattingStatsTable.vue'
import SiteFooter from '@/components/SiteFooter.vue'
import SiteHeader from '@/components/SiteHeader.vue'

type StatKey = 'avg' | 'hr' | 'rbi' | 'h' | 'r' | 'ops' | 'obp' | 'slg' | 'doubles' | 'triples' | 'bb'

const route = useRoute()
const router = useRouter()
const store = usePublicGamesStore()

const LEADERS = 5

// Las mismas abreviaturas que la tabla
const CATEGORIES: Array<{ key: StatKey, label: string, abbr: string, rate?: boolean }> = [
  { key: 'avg', label: 'Promedio de bateo', abbr: 'PRO', rate: true },
  { key: 'hr', label: 'Home runs', abbr: 'HR' },
  { key: 'rbi', label: 'Carreras impulsadas', abbr: 'CI' },
  { key: 'h', label: 'Hits', abbr: 'H' },
  { key: 'r', label: 'Carreras anotadas', abbr: 'C' },
  { key: 'ops', label: 'OBP + SLG', abbr: 'OPS', rate: true },
  { key: 'obp', label: 'Porcentaje de embase', abbr: 'OBP', rate: true },
  { key: 'slg', label: 'Slugging', abbr: 'SLG', rate: true },
  { key: 'doubles', label: 'Dobles', abbr: '2B' },
  { key: 'triples', label: 'Triples', abbr: '3B' },
  { key: 'bb', label: 'Bases por bolas', abbr: 'BB' },
]

const data = ref<PublicBattingStats | null>(null)
const loading = ref(false)
const failed = ref(false)
const teamId = ref<number | null>(null)
const sortBy = ref<Array<{ key: string, order: 'asc' | 'desc' }>>([{ key: 'hr', order: 'desc' }])
const tableTitle = ref<HTMLElement | null>(null)

const tournamentId = computed(() => Number(route.query.torneo) || null)
const date = computed(() => (typeof route.query.fecha === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(route.query.fecha) ? route.query.fecha : null))
const sortKey = computed(() => sortBy.value[0]?.key ?? null)

const formatRate = (value: number) => value.toFixed(3).replace(/^0/, '')

// Top 5 de cada estadística: de mayor a menor (empates por nombre); los promedios solo con turnos suficientes
const leaderCategories = computed(() => {
  const players = data.value?.players ?? []
  return CATEGORIES.map(category => {
    const value = (p: BattingStatRow) => p[category.key] as number | null
    const leaders = players
      .filter(p => value(p) !== null && (category.rate ? p.qualified : (value(p) as number) > 0))
      .sort((a, b) => (value(b) as number) - (value(a) as number) || a.name.localeCompare(b.name))
      .slice(0, LEADERS)
    // Lugar de cada uno: los empatados comparten el del primero
    const ranks = leaders.map((p, i) => (leaders.findIndex(q => value(q) === value(p)) + 1 || i + 1))
    return {
      ...category,
      leaders,
      ranks,
      display: (p: BattingStatRow) => (category.rate ? formatRate(value(p) as number) : String(value(p))),
    }
  })
})

const longDate = (day: string) => parseDay(day).toLocaleDateString('es-MX', { day: 'numeric', month: 'long', year: 'numeric' })

// Nombre corto del equipo; si no tiene, la abreviación
const teamName = (team: PublicTeam) => team.short_name || team.abbreviation || team.name

const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase()

// Fotos que no cargaron: se muestran las iniciales
const brokenPhotos = ref(new Set<string>())
const hasPhoto = (entry: BattingStatRow) => !!entry.photo_url && !brokenPhotos.value.has(entry.photo_url)
const photoFailed = (entry: BattingStatRow) => {
  if (entry.photo_url) brokenPhotos.value = new Set(brokenPhotos.value).add(entry.photo_url)
}

const sortTableBy = (key: string) => {
  sortBy.value = [{ key, order: 'desc' }]
  tableTitle.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

const navigate = (query: { torneo?: number | null, fecha?: string | null }) => {
  const next = { torneo: tournamentId.value, fecha: date.value, ...query }
  router.replace({
    name: 'Stats',
    query: Object.fromEntries(Object.entries(next).filter(([, v]) => v).map(([k, v]) => [k, String(v)])),
  })
}

const selectTournament = (id: number | null) => {
  if (!id) return
  store.rememberTournament(id)
  teamId.value = null
  navigate({ torneo: id })
}

const selectDate = (value: string | null) => navigate({ fecha: value || null })

const load = async (id: number, day: string | null) => {
  loading.value = true
  failed.value = false
  try {
    data.value = await store.fetchBattingStats(id, day)
  } catch (error) {
    console.error('Error al cargar las estadísticas del torneo:', error)
    data.value = null
    failed.value = true
  } finally {
    loading.value = false
  }
}

watch([tournamentId, date], ([id, day]) => {
  if (id) load(id, day)
}, { immediate: true })

onMounted(async () => {
  await store.fetchTournaments()
  // Sin torneo en la dirección: el último que eligió el visitante o el que juega hoy
  if (!tournamentId.value) {
    const id = store.defaultTournamentId()
    if (id) navigate({ torneo: id })
  }
})
</script>

<style scoped>
.search-field {
  min-width: 260px;
  max-width: 360px;
}
.date-field {
  min-width: 170px;
  max-width: 190px;
}
.text-xxs {
  font-size: 0.65rem !important;
}
.leader-card {
  cursor: pointer;
  border: 1px solid transparent;
  transition: border-color 0.15s;
}
.leader-card:hover,
.leader-card--active {
  border-color: rgb(var(--v-theme-primary));
}
.leader-top {
  background: #f5f8ff;
}
.border-bottom-dashed {
  border-bottom: 1px dashed #e0e0e0;
}
.border-bottom-dashed:last-child {
  border-bottom: none;
}
.rank {
  width: 16px;
  text-align: center;
}
</style>
