<!-- src/components/PlayerHistoryModal.vue -->
<!-- Torneos y equipos donde ha participado un jugador -->
<template>
  <v-dialog v-model="dialog" max-width="900px">
    <v-card class="rounded-xl pa-2" theme="ejp">
      <v-card-title class="d-flex align-center justify-space-between pt-4 px-4">
        <div class="history-title">
          <div class="text-h6 font-weight-black text-grey-darken-4">Historial</div>
          <div class="text-body-2 text-grey-darken-1">{{ playerName }}</div>
        </div>
        <v-btn icon="mdi-close" variant="text" density="comfortable" aria-label="Cerrar" @click="dialog = false" />
      </v-card-title>

      <v-divider class="my-2" />

      <v-card-text class="pt-2">
        <v-alert v-if="errorMessage" type="error" variant="tonal" density="compact">{{ errorMessage }}</v-alert>
        <v-data-table
          v-else
          :headers="headers"
          :items="history"
          :loading="loading"
          loading-text="Cargando historial..."
          no-data-text="El jugador aún no ha participado en ningún torneo."
          items-per-page-text="Registros por página:"
          density="compact"
          class="border rounded-lg"
        >
          <template v-slot:item.tournament="{ item }">
            <span class="font-weight-bold text-black">{{ item.tournament }}</span>
          </template>
          <template v-slot:item.position="{ value }">{{ value || '-' }}</template>
          <template v-slot:item.joined_at="{ value }">{{ formatDay(value) }}</template>
          <template v-slot:item.left_at="{ value }">{{ formatDay(value) }}</template>
          <template v-slot:item.is_current="{ value }">
            <v-chip size="x-small" :color="value ? 'success' : 'grey'" variant="flat" class="font-weight-bold rounded-pill">
              {{ value ? 'En roster' : 'Baja' }}
            </v-chip>
          </template>
        </v-data-table>
      </v-card-text>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { usePlayersStore } from '@/stores/players'
import { parseDate } from '@/utils/dates'
import { getErrorMessage } from '@/utils/errors'

const props = defineProps({
  player: { type: Object, required: true }
})

const dialog = defineModel({ type: Boolean, default: false })

const playersStore = usePlayersStore()
const history = ref([])
const loading = ref(true)
const errorMessage = ref('')

const headers = [
  { title: 'Torneo', key: 'tournament' },
  { title: 'Equipo', key: 'team' },
  { title: 'Posición', key: 'position' },
  { title: 'Juegos', key: 'games', align: 'end' },
  { title: 'Alta', key: 'joined_at' },
  { title: 'Baja', key: 'left_at' },
  { title: 'Estado', key: 'is_current', align: 'center' }
]

const playerName = computed(() =>
  [props.player.first_name, props.player.last_name, props.player.second_last_name].filter(Boolean).join(' ')
)

const dayFormatter = new Intl.DateTimeFormat('es-MX', { day: '2-digit', month: 'short', year: 'numeric' })
const formatDay = value => (value ? dayFormatter.format(parseDate(value)) : '-')

onMounted(async () => {
  try {
    history.value = await playersStore.fetchHistory(props.player.id)
  } catch (error) {
    errorMessage.value = getErrorMessage(error, 'No se pudo cargar el historial del jugador.')
  } finally {
    loading.value = false
  }
})
</script>

<style scoped>
/* Un nombre largo pasa al siguiente renglón en lugar de cortarse */
.history-title {
  min-width: 0;
  white-space: normal;
}
</style>
