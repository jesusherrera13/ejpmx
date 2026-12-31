<template>
  <v-app class="bg-background">
    <SiteHeader />

    <v-main>
      <v-container class="py-8 px-4 px-md-8" fluid style="max-width: 1440px;">
        <div class="d-flex flex-wrap align-center ga-3 mb-6">
          <h1 class="text-h5 font-weight-black mr-auto">Jugadores</h1>

          <v-select
            v-model="teamId"
            :items="teams"
            item-title="name"
            item-value="id"
            label="Equipo"
            placeholder="Todos los equipos"
            persistent-placeholder
            variant="outlined"
            density="compact"
            hide-details
            clearable
            class="filter-field"
          />
          <v-text-field
            v-model="search"
            label="Buscar jugador"
            prepend-inner-icon="mdi-magnify"
            variant="outlined"
            density="compact"
            hide-details
            clearable
            class="filter-field"
          />
        </div>

        <v-alert v-if="failed" type="error" variant="tonal" class="rounded-lg">
          No se pudieron cargar los jugadores.
          <template #append>
            <v-btn variant="text" size="small" @click="load">Reintentar</v-btn>
          </template>
        </v-alert>

        <v-card v-else flat class="rounded-lg overflow-hidden">
          <v-data-table
            v-model:sort-by="sortBy"
            :headers="HEADERS"
            :items="filteredPlayers"
            :search="search ?? ''"
            :custom-filter="matchesSearch"
            :loading="loading"
            :items-per-page="25"
            item-value="id"
            hover
            class="players-table"
            no-data-text="No hay jugadores que mostrar."
            items-per-page-text="Por página:"
            page-text="{0}-{1} de {2}"
            @click:row="openPlayer"
          >
            <template #[`item.name`]="{ item }">
              <div class="d-flex align-center ga-3 py-1">
                <PlayerAvatar :player="item" :size="36" />
                <router-link :to="profileRoute(item)" class="player-link font-weight-bold" @click.stop>{{ item.name }}</router-link>
              </div>
            </template>
            <template #[`item.position`]="{ item }">{{ item.position ?? '—' }}</template>
            <template #[`item.team`]="{ item }">{{ item.team?.name ?? 'Sin equipo' }}</template>
            <template #[`item.avg`]="{ item }">{{ formatRate(item.avg) }}</template>
          </v-data-table>
        </v-card>
      </v-container>

      <SiteFooter />
    </v-main>
  </v-app>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import PlayerAvatar from '@/components/PlayerAvatar.vue'
import SiteFooter from '@/components/SiteFooter.vue'
import SiteHeader from '@/components/SiteHeader.vue'
import { formatRate, profileRoute, usePublicGamesStore, type PublicPlayerRow, type PublicTeam } from '@/stores/publicGames'

const router = useRouter()
const store = usePublicGamesStore()

const HEADERS = [
  { title: 'Jugador', key: 'name' },
  { title: 'Posición', key: 'position' },
  { title: 'Equipo', key: 'team', value: (item: PublicPlayerRow) => item.team?.name ?? '' },
  { title: 'J', key: 'g', align: 'end' as const, headerProps: { title: 'Juegos en su carrera' } },
  { title: 'PRO', key: 'avg', align: 'end' as const, headerProps: { title: 'Promedio de bateo en su carrera' } },
  { title: 'HR', key: 'hr', align: 'end' as const, headerProps: { title: 'Home runs en su carrera' } },
  { title: 'CI', key: 'rbi', align: 'end' as const, headerProps: { title: 'Carreras impulsadas en su carrera' } },
]

const players = ref<PublicPlayerRow[]>([])
const loading = ref(true)
const failed = ref(false)
const search = ref<string | null>('')
const teamId = ref<number | null>(null)
const sortBy = ref<Array<{ key: string, order: 'asc' | 'desc' }>>([{ key: 'name', order: 'asc' }])

const teams = computed(() => {
  const unique = new Map<number, PublicTeam>()
  for (const player of players.value) if (player.team) unique.set(player.team.id, player.team)
  return [...unique.values()].sort((a, b) => a.name.localeCompare(b.name))
})
const filteredPlayers = computed(() => players.value.filter(player => !teamId.value || player.team?.id === teamId.value))

// Búsqueda por nombre, indistinta a acentos y mayúsculas
const normalize = (text: string) => text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase()
const matchesSearch = (_value: unknown, query: string, item?: { raw: PublicPlayerRow }) =>
  !!item && normalize(item.raw.name).includes(normalize(query).trim())

const openPlayer = (_event: Event, { item }: { item: PublicPlayerRow }) => router.push(profileRoute(item))

const load = async () => {
  loading.value = true
  failed.value = false
  try {
    players.value = await store.fetchPlayers()
  } catch (error) {
    console.error('Error al cargar los jugadores:', error)
    failed.value = true
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<style scoped>
.filter-field {
  min-width: 220px;
  max-width: 280px;
}
.players-table {
  white-space: nowrap;
}
.players-table :deep(tbody tr) {
  cursor: pointer;
}
.players-table :deep(th) {
  font-weight: 700 !important;
}
.player-link {
  color: inherit;
  text-decoration: none;
}
.player-link:hover {
  text-decoration: underline;
}
</style>
