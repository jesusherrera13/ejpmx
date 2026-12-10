<template>
  <!-- Líderes de un torneo al azar (como "Stat Leaders" de MLB): pestañas Bateo/Pitcheo, una categoría a la vez, top 5 -->
  <v-card flat class="pa-5 rounded-lg bg-white mb-6">
    <h2 class="text-h6 font-weight-black mb-1 text-grey-darken-4 d-flex align-center">
      <v-icon icon="mdi-podium-gold" class="mr-2" color="primary" />
      Líderes
      <v-spacer />
      <v-btn
        v-if="canShuffle"
        icon="mdi-shuffle-variant"
        variant="text"
        size="small"
        :loading="loading"
        title="Ver otro torneo"
        aria-label="Ver otro torneo"
        @click="load()"
      />
    </h2>
    <div class="text-caption text-grey-darken-1 mb-3 border-bottom pb-2 text-truncate">
      {{ data?.tournament?.name || (loading ? 'Cargando…' : '') }}
    </div>

    <div v-if="loading && !data" class="d-flex flex-column ga-2">
      <v-skeleton-loader v-for="n in 4" :key="n" type="list-item-avatar" />
    </div>

    <div v-else-if="!data?.tournament" class="text-body-2 text-grey-darken-1 py-2">
      Aún no hay torneos publicados.
    </div>

    <template v-else>
      <!-- Bateo / Pitcheo, como en MLB -->
      <v-tabs v-model="group" color="primary" density="compact" grow class="mb-3">
        <v-tab value="batting" class="text-none font-weight-bold">Bateo</v-tab>
        <v-tab value="pitching" class="text-none font-weight-bold">Pitcheo</v-tab>
      </v-tabs>

      <v-chip-group v-model="selectedKey" mandatory column selected-class="text-primary" class="mb-2">
        <v-chip
          v-for="category in groupCategories"
          :key="category.key"
          :value="category.key"
          size="small"
          variant="outlined"
          :title="category.label"
        >
          {{ category.abbr }}
        </v-chip>
      </v-chip-group>

      <div class="text-subtitle-2 font-weight-bold text-grey-darken-3 mb-2">{{ selected?.label }}</div>

      <div v-if="!selected?.leaders.length" class="text-body-2 text-grey-darken-1 py-3">
        Todavía no hay estadísticas capturadas en este torneo.
      </div>

      <template v-else>
        <!-- Líder -->
        <div class="d-flex align-center ga-3 pa-3 rounded-lg leader-top mb-2">
          <v-avatar size="64" :color="hasPhoto(leader!) ? 'grey-lighten-3' : teamColor(leader!.team)">
            <v-img v-if="hasPhoto(leader!)" :src="leader!.photo_url!" :alt="leader!.name" cover @error="photoFailed(leader!)" />
            <span v-else class="text-white font-weight-bold">{{ initials(leader!) }}</span>
          </v-avatar>
          <div class="flex-grow-1 overflow-hidden">
            <div class="text-subtitle-2 font-weight-black text-truncate">{{ leader!.name }}</div>
            <div class="text-caption text-grey-darken-1 text-truncate">
              {{ teamName(leader!.team) }}<template v-if="leader!.position"> · {{ leader!.position }}</template>
            </div>
          </div>
          <div class="text-h5 font-weight-black text-primary">{{ leader!.display }}</div>
        </div>

        <!-- Del 2 al 5 -->
        <div
          v-for="(entry, index) in others"
          :key="`${entry.name}-${entry.team.id}`"
          class="d-flex align-center ga-3 py-2 px-1 border-bottom-dashed"
        >
          <span class="text-caption text-grey font-weight-bold rank">{{ index + 2 }}</span>
          <v-avatar size="32" :color="hasPhoto(entry) ? 'grey-lighten-3' : teamColor(entry.team)">
            <v-img v-if="hasPhoto(entry)" :src="entry.photo_url!" :alt="entry.name" cover @error="photoFailed(entry)" />
            <span v-else class="text-white font-weight-bold text-xxs">{{ initials(entry) }}</span>
          </v-avatar>
          <div class="flex-grow-1 overflow-hidden">
            <div class="text-body-2 font-weight-bold text-truncate">{{ entry.name }}</div>
            <div class="text-xxs text-grey-darken-1 text-truncate">{{ teamName(entry.team) }}</div>
          </div>
          <span class="text-body-2 font-weight-black">{{ entry.display }}</span>
        </div>
      </template>
    </template>
  </v-card>
</template>

<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { usePublicGamesStore, teamColor, type LeaderEntry, type PublicLeaders } from '@/stores/publicGames'

const store = usePublicGamesStore()

const data = ref<PublicLeaders | null>(null)
const loading = ref(true)
const group = ref<'batting' | 'pitching'>('batting')
const selectedKey = ref<string>('avg')

const groupCategories = computed(() => data.value?.categories.filter(c => (c.group ?? 'batting') === group.value) ?? [])
const selected = computed(() => groupCategories.value.find(c => c.key === selectedKey.value) ?? groupCategories.value[0] ?? null)
const leader = computed(() => selected.value?.leaders[0] ?? null)
const others = computed(() => selected.value?.leaders.slice(1) ?? [])
const canShuffle = computed(() => store.tournaments.length > 1)

// Nombre corto del equipo; si no tiene, la abreviación
const teamName = (team: LeaderEntry['team']) => team.short_name || team.abbreviation || team.name

// Fotos que no cargaron: se muestran las iniciales
const brokenPhotos = ref(new Set<string>())
const hasPhoto = (entry: LeaderEntry) => !!entry.photo_url && !brokenPhotos.value.has(entry.photo_url)
const photoFailed = (entry: LeaderEntry) => {
  if (entry.photo_url) brokenPhotos.value = new Set(brokenPhotos.value).add(entry.photo_url)
}

const initials = (entry: LeaderEntry) => entry.name.split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase()

// Primera categoría con datos de la pestaña, para no abrir en una vacía
const pickCategory = () => {
  const categories = groupCategories.value
  if (categories.find(c => c.key === selectedKey.value)?.leaders.length) return
  const first = categories.find(c => c.leaders.length) ?? categories[0]
  if (first) selectedKey.value = first.key
}
watch([data, group], pickCategory)

const load = async () => {
  loading.value = true
  try {
    // Al barajar, evita repetir el torneo que ya se ve (si hay otro)
    const others = store.tournaments.filter(t => t.id !== data.value?.tournament?.id)
    const pick = data.value && others.length ? others[Math.floor(Math.random() * others.length)].id : null
    data.value = await store.fetchLeaders(pick)
  } catch (error) {
    console.error('Error al cargar los líderes:', error)
    data.value = { tournament: null, categories: [] }
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  store.fetchTournaments()
  load()
})
</script>

<style scoped>
.text-xxs {
  font-size: 0.65rem !important;
}
.border-bottom {
  border-bottom: 1px solid #e0e0e0;
}
.border-bottom-dashed {
  border-bottom: 1px dashed #e0e0e0;
}
.leader-top {
  background: #f5f8ff;
}
.rank {
  width: 16px;
  text-align: center;
}
</style>
