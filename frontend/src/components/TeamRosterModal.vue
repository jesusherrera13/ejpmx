<!-- src/components/TeamRosterModal.vue -->
<!-- Roster de un equipo en el torneo: a la izquierda sus jugadores, a la derecha los disponibles -->
<template>
  <v-dialog v-model="dialog" max-width="1200px" scrollable>
    <v-card class="rounded-xl pa-2" theme="ejp">
      <!-- Bloquea el modal mientras se agrega o quita un jugador -->
      <v-overlay
        :model-value="saving"
        contained
        persistent
        scrim="white"
        opacity="0.7"
        class="align-center justify-center"
      >
        <div class="d-flex flex-column align-center">
          <v-progress-circular indeterminate color="primary" size="48" width="4" />
          <div class="mt-3 font-weight-bold text-grey-darken-3">Actualizando roster...</div>
        </div>
      </v-overlay>

      <v-card-title class="d-flex align-center justify-space-between pt-4 px-4">
        <div class="d-flex align-center">
          <v-avatar v-if="team" color="brand-surface" size="32" class="mr-3 text-white team-abbr font-weight-bold">
            {{ team.abbreviation }}
          </v-avatar>
          <div>
            <div class="text-h6 font-weight-black text-grey-darken-4">Roster de {{ team?.name }}</div>
            <div class="text-body-2 text-grey-darken-1">Jugadores del equipo en esta temporada</div>
          </div>
          <v-chip
            v-if="seasonStarted"
            size="small"
            color="warning"
            variant="tonal"
            prepend-icon="mdi-calendar-check"
            class="ml-4"
            title="El torneo ya tiene partidos: quitar a un jugador del roster registra su baja o su transferencia"
          >
            Temporada iniciada
          </v-chip>
        </div>
        <v-btn icon="mdi-close" variant="text" density="comfortable" @click="dialog = false" />
      </v-card-title>

      <v-divider class="my-2" />

      <v-card-text>
        <v-row>
          <!-- Roster -->
          <v-col cols="12" md="6">
            <div class="d-flex align-center mb-2" style="min-height: 40px">
              <v-icon icon="mdi-account-group" size="18" class="mr-2 text-grey-darken-1" />
              <span class="font-weight-bold text-grey-darken-4">{{ roster.length }}</span>
              <span class="ml-1 text-grey-darken-2">{{ roster.length === 1 ? 'jugador en el roster' : 'jugadores en el roster' }}</span>
              <v-spacer />
              <v-btn
                variant="outlined"
                color="grey-darken-1"
                size="small"
                class="text-capitalize rounded-pill"
                prepend-icon="mdi-file-upload-outline"
                :disabled="loading || saving"
                @click="showImport = true"
              >
                Cargar desde Excel
              </v-btn>
            </div>
            <v-text-field
              v-model="rosterSearch"
              prepend-inner-icon="mdi-magnify"
              placeholder="Buscar jugador en el roster..."
              variant="outlined"
              density="compact"
              hide-details
              clearable
              class="mb-2"
            />
            <v-card variant="outlined" color="grey-lighten-2" class="rounded-lg bg-white overflow-hidden">
              <v-data-table
                :headers="rosterHeaders"
                :items="roster"
                :search="rosterSearch"
                :custom-filter="matchesSearch"
                :filter-keys="['name', 'curp']"
                :loading="loading"
                :items-per-page="10"
                item-value="id"
                class="admin-data-table roster-table bg-white"
                density="compact"
                :no-data-text="roster.length
                  ? 'Ningún jugador del roster coincide con la búsqueda.'
                  : 'Aún no hay jugadores en el roster. Agrégalos desde la tabla de disponibles.'"
              >
                <template v-slot:item.name="{ item }">
                  <span class="font-weight-bold text-black">{{ fullName(item) }}</span>
                </template>
                <template v-slot:item.fielding_position_id="{ item }">
                  <v-select
                    :model-value="item.fielding_position_id"
                    :items="positions"
                    item-title="code"
                    item-value="id"
                    placeholder="—"
                    variant="outlined"
                    density="compact"
                    hide-details
                    clearable
                    class="position-select"
                    :loading="savingPositionId === item.id"
                    :disabled="saving"
                    @update:model-value="value => updatePosition(item, value)"
                  >
                    <!-- Vuetify 4: item es el objeto del catálogo tal cual -->
                    <template v-slot:item="{ props: itemProps, item: option }">
                      <v-list-item v-bind="itemProps" :title="option.code" :subtitle="option.name" density="compact" />
                    </template>
                  </v-select>
                </template>
                <template v-slot:item.actions="{ item }">
                  <v-btn
                    icon="mdi-arrow-right"
                    size="x-small"
                    variant="text"
                    color="grey-darken-1"
                    :title="seasonStarted ? 'Dar de baja o transferir a otro equipo' : 'Quitar del roster'"
                    :disabled="saving"
                    @click="requestRemove(item)"
                  />
                </template>
              </v-data-table>
            </v-card>
          </v-col>

          <!-- Disponibles -->
          <v-col cols="12" md="6">
            <!-- Mismo encabezado que el roster, para que ambas tablas queden alineadas -->
            <div class="d-flex align-center mb-2" style="min-height: 40px">
              <v-icon icon="mdi-account-plus-outline" size="18" class="mr-2 text-grey-darken-1" />
              <span class="font-weight-bold text-grey-darken-4">{{ available.length }}</span>
              <span class="ml-1 text-grey-darken-2">{{ available.length === 1 ? 'jugador disponible' : 'jugadores disponibles' }}</span>
            </div>
            <v-text-field
              v-model="search"
              prepend-inner-icon="mdi-magnify"
              placeholder="Buscar jugador disponible..."
              variant="outlined"
              density="compact"
              hide-details
              clearable
              class="mb-2"
            />
            <v-card variant="outlined" color="grey-lighten-2" class="rounded-lg bg-white overflow-hidden">
              <v-data-table
                :headers="availableHeaders"
                :items="available"
                :search="search"
                :custom-filter="matchesSearch"
                :loading="loading"
                :items-per-page="10"
                item-value="id"
                class="admin-data-table roster-table bg-white"
                density="compact"
                no-data-text="No hay jugadores disponibles: todos están en algún roster de este torneo o inactivos."
              >
                <template v-slot:item.name="{ item }">
                  <span class="font-weight-bold text-black">{{ fullName(item) }}</span>
                </template>
                <template v-slot:item.actions="{ item }">
                  <v-btn
                    icon="mdi-arrow-left"
                    size="x-small"
                    variant="text"
                    color="success"
                    title="Agregar al roster"
                    :disabled="saving"
                    @click="addPlayer(item)"
                  />
                </template>
              </v-data-table>
            </v-card>
            <div class="text-caption text-grey-darken-1 mt-2">
              Se muestran tus jugadores activos que no están en el roster de ningún equipo de este torneo.
              Usa las flechas para agregar o quitar a un jugador del roster.
            </div>
          </v-col>
        </v-row>
      </v-card-text>

      <v-card-actions class="pa-4 pt-0 justify-end">
        <v-btn color="black" variant="flat" class="text-capitalize rounded-pill px-5 font-weight-bold" @click="dialog = false">
          Listo
        </v-btn>
      </v-card-actions>
    </v-card>

    <!-- Con la temporada iniciada, quitar a un jugador registra su baja o su transferencia a otro equipo -->
    <v-dialog v-model="showBajaDialog" max-width="460px" persistent>
      <v-card class="rounded-xl pa-2" theme="ejp">
        <v-card-title class="text-h6 font-weight-black text-grey-darken-4 pt-4 px-4 d-flex align-center">
          <v-icon
            :icon="isTransfer ? 'mdi-swap-horizontal' : 'mdi-account-arrow-right'"
            :color="isTransfer ? 'primary' : 'error'"
            class="mr-2"
          />
          {{ isTransfer ? 'Registrar transferencia' : 'Registrar baja' }}
        </v-card-title>
        <v-card-text class="text-body-2 text-grey-darken-2">
          <v-radio-group v-model="removeMode" density="compact" hide-details class="mb-3" :disabled="saving">
            <v-radio label="Dar de baja del roster" value="baja" />
            <v-radio
              :label="transferTeams.length ? 'Transferir a otro equipo del torneo' : 'Transferir (no hay otros equipos en el torneo)'"
              value="transfer"
              :disabled="!transferTeams.length"
            />
          </v-radio-group>
          <v-select
            v-if="isTransfer"
            v-model="transferTeamId"
            :items="transferTeams"
            item-title="name"
            item-value="id"
            label="Equipo destino"
            variant="outlined"
            density="compact"
            hide-details
            class="mb-4"
            :disabled="saving"
          />
          <p class="mb-3">
            La temporada ya empezó. Se registrará la <strong>{{ isTransfer ? 'transferencia' : 'baja' }}</strong> de
            <strong>{{ playerToRemove && fullName(playerToRemove) }}</strong> del equipo
            <strong>{{ team?.name }}</strong>
            <template v-if="isTransfer && transferTeam"> a <strong>{{ transferTeam.name }}</strong></template>
            con fecha y hora:
          </p>
          <div class="d-flex align-center pa-3 rounded-lg bg-grey-lighten-4 mb-3">
            <v-icon icon="mdi-clock-outline" size="18" class="mr-2 text-grey-darken-1" />
            <span class="font-weight-bold text-grey-darken-4">{{ formatDateTime(bajaAt) }}</span>
          </div>
          <p v-if="isTransfer" class="mb-0">
            Se dará de baja de este roster y de alta en el del nuevo equipo, con la misma posición.
            Sus estadísticas de los partidos ya jugados se conservan.
          </p>
          <p v-else class="mb-0">
            El jugador quedará libre para darse de alta en otro equipo de este torneo.
            Sus estadísticas de los partidos ya jugados se conservan.
          </p>
        </v-card-text>
        <v-card-actions class="pa-4 pt-0 justify-end ga-2">
          <v-btn
            variant="outlined"
            color="grey-darken-1"
            class="text-capitalize rounded-pill px-5"
            :disabled="saving"
            @click="showBajaDialog = false"
          >
            Cancelar
          </v-btn>
          <v-btn
            :color="isTransfer ? 'primary' : 'error'"
            variant="flat"
            class="text-capitalize rounded-pill px-5 font-weight-bold"
            :loading="saving"
            :disabled="isTransfer && !transferTeam"
            @click="isTransfer ? confirmTransfer() : confirmBaja()"
          >
            {{ isTransfer ? 'Transferir' : 'Registrar baja' }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Carga del roster por Excel: se identifica a cada jugador por su CURP (o por su nombre completo) -->
    <ImportTemplateModal
      v-if="showImport"
      v-model="showImport"
      :title="`Cargar roster de ${team?.name}`"
      hint="Es la misma plantilla de jugadores. El jugador se identifica por su CURP; las demás columnas son de referencia. Cada CURP debe pertenecer a uno de tus jugadores activos que no esté en el roster de otro equipo de este torneo. Antes de guardar verás una vista previa, donde puedes elegir identificarlos por su nombre completo (NOMBRE, APELLIDO1 y APELLIDO2)."
      :columns="['APELLIDO1', 'APELLIDO2', 'NOMBRE', 'CURP', 'FECHA_DE_NACIMIENTO', 'EQUIPO']"
      :example="['Pérez', 'López', 'Juan', 'PELJ100515HDFRPNA4', '15/05/2010', team?.name ?? '']"
      :importer="importFile"
      :previewer="previewFile"
      :preview-headers="importPreviewHeaders"
      :preview-subtitle="`Roster de ${team?.name}`"
      :action-labels="importActionLabels"
      :options="importOptions"
      :loading="importing"
      @imported="apply"
    />
  </v-dialog>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { useTournamentTeamsStore } from '@/stores/tournamentTeams'
import { useNotificationsStore } from '@/stores/notifications'
import { getErrorMessage } from '@/utils/errors'
import ImportTemplateModal from '@/components/ImportTemplateModal.vue'

const props = defineProps({
  modelValue: Boolean,
  tournamentId: { type: [String, Number], required: true },
  team: Object
})

const emit = defineEmits(['update:modelValue'])

const teamsStore = useTournamentTeamsStore()
const notify = useNotificationsStore()

const dialog = computed({
  get: () => props.modelValue,
  set: (val) => emit('update:modelValue', val)
})

const roster = ref([])
const available = ref([])
const search = ref('')
const rosterSearch = ref('')
const loading = ref(false)
const saving = ref(false)
const showImport = ref(false)
const importing = ref(false)

// La búsqueda de la tabla usa el nombre completo y la CURP
const rosterHeaders = [
  { title: 'Jugador', key: 'name', value: item => fullName(item) },
  { title: 'Posición', key: 'fielding_position_id', sortable: false, width: 120 },
  { title: 'CURP', key: 'curp' },
  { title: '', key: 'actions', align: 'end', sortable: false }
]

// El icono para agregar va a la izquierda, del lado del roster
const availableHeaders = [
  { title: '', key: 'actions', sortable: false, width: 40 },
  { title: 'Jugador', key: 'name', value: item => fullName(item) },
  { title: 'CURP', key: 'curp' }
]

// Búsqueda indistinta a acentos y mayúsculas ("martinez diaz" encuentra "Martínez Díaz")
const normalize = text => String(text ?? '').normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase()
const matchesSearch = (value, query) => normalize(value).includes(normalize(query).trim())

const fullName = player => [player.first_name, player.last_name, player.second_last_name].filter(Boolean).join(' ')

// La temporada empezó cuando el torneo ya tiene partidos: quitar a un jugador es una baja
const seasonStarted = ref(false)

const apply = (data) => {
  roster.value = data.roster
  available.value = data.available
  if (data.season_started !== undefined) seasonStarted.value = data.season_started
}

// Se carga cada vez que se abre para el equipo elegido
watch(() => [props.modelValue, props.team?.id], async ([open]) => {
  if (!open || !props.team) return
  roster.value = []
  available.value = []
  seasonStarted.value = false
  search.value = ''
  rosterSearch.value = ''
  loading.value = true
  try {
    const [data] = await Promise.all([
      teamsStore.fetchRoster(props.tournamentId, props.team.id),
      teamsStore.fetchFieldingPositions()
    ])
    apply(data)
  } catch (error) {
    notify.error(getErrorMessage(error, 'Ocurrió un error al cargar el roster'))
  } finally {
    loading.value = false
  }
}, { immediate: true })

const addPlayer = async (player) => {
  if (saving.value) return
  saving.value = true
  try {
    apply(await teamsStore.addRosterPlayers(props.tournamentId, props.team.id, [player.id]))
  } catch (error) {
    notify.error(getErrorMessage(error, 'Ocurrió un error al agregar al jugador'))
  } finally {
    saving.value = false
  }
}

const importPreviewHeaders = [
  { title: 'Jugador', key: 'name' },
  { title: 'CURP', key: 'curp' }
]

// En el roster no hay actualizaciones: "create" agrega y "unchanged" es que ya estaba
const importActionLabels = {
  create: { label: 'por agregar', short: 'Agregar' },
  update: { label: null },
  unchanged: { label: 'ya en el roster', short: 'Ya está' }
}

const withImporting = async (request) => {
  importing.value = true
  try {
    return await request()
  } finally {
    importing.value = false
  }
}

const importOptions = [
  {
    key: 'match_by_name',
    label: 'Omitir validación de CURP e identificar por nombre completo',
    hint: 'Busca a cada jugador por NOMBRE, APELLIDO1 y APELLIDO2, sin importar acentos ni mayúsculas. Si hay dos jugadores con el mismo nombre, la fila se omite.'
  }
]

const previewFile = (file, options) => withImporting(() => teamsStore.previewRosterFile(props.tournamentId, props.team.id, file, options))
const importFile = (file, options) => withImporting(() => teamsStore.importRosterFile(props.tournamentId, props.team.id, file, options))

// Catálogo de posiciones para el combo; se carga al abrir el modal
const positions = computed(() => teamsStore.fieldingPositions)
const savingPositionId = ref(null)

// Se guarda al elegir; si falla, el renglón conserva la posición anterior
const updatePosition = async (player, positionId) => {
  const previous = player.fielding_position_id
  player.fielding_position_id = positionId ?? null
  savingPositionId.value = player.id
  try {
    await teamsStore.updateRosterPosition(props.tournamentId, props.team.id, player.id, positionId ?? null)
  } catch (error) {
    player.fielding_position_id = previous
    notify.error(getErrorMessage(error, 'Ocurrió un error al guardar la posición'))
  } finally {
    savingPositionId.value = null
  }
}

const formatDateTime = (value) => {
  if (!value) return ''
  // Un Date se usa tal cual; un texto «YYYY-MM-DD HH:mm:ss» del backend se pasa a ISO.
  const date = value instanceof Date ? value : new Date(String(value).replace(' ', 'T'))
  return Number.isNaN(date.getTime())
    ? ''
    : date.toLocaleString('es-MX', { dateStyle: 'long', timeStyle: 'short' })
}

// Con la temporada iniciada se pide elegir entre baja y transferencia; antes, el jugador se quita directo
const showBajaDialog = ref(false)
const playerToRemove = ref(null)
const bajaAt = ref(null)
const removeMode = ref('baja') // baja | transfer
const transferTeamId = ref(null)
const isTransfer = computed(() => removeMode.value === 'transfer')

// Los demás equipos inscritos en el torneo
const transferTeams = computed(() => teamsStore.teams.filter(item => item.id !== props.team?.id))
const transferTeam = computed(() => transferTeams.value.find(item => item.id === transferTeamId.value))

const requestRemove = (player) => {
  if (saving.value) return
  if (!seasonStarted.value) {
    removePlayer(player)
    return
  }
  playerToRemove.value = player
  bajaAt.value = new Date()
  removeMode.value = 'baja'
  transferTeamId.value = null
  showBajaDialog.value = true
}

const confirmBaja = async () => {
  const player = playerToRemove.value
  const data = await removePlayer(player)
  if (!data) return
  showBajaDialog.value = false
  notify.success(`Baja de ${fullName(player)} registrada el ${formatDateTime(data.movement?.occurred_at ?? new Date())}`)
}

const confirmTransfer = async () => {
  const player = playerToRemove.value
  if (saving.value || !transferTeam.value) return
  saving.value = true
  try {
    const data = await teamsStore.transferRosterPlayer(props.tournamentId, props.team.id, player.id, transferTeamId.value)
    apply(data)
    showBajaDialog.value = false
    notify.success(`${fullName(player)} pasó de ${props.team.name} a ${data.to_team.name} el ${formatDateTime(data.movement.occurred_at)}`)
  } catch (error) {
    notify.error(getErrorMessage(error, 'Ocurrió un error al transferir al jugador'))
  } finally {
    saving.value = false
  }
}

// Devuelve la respuesta (con el movimiento registrado) o null si falló
const removePlayer = async (player) => {
  if (saving.value) return null
  saving.value = true
  try {
    const data = await teamsStore.removeRosterPlayer(props.tournamentId, props.team.id, player.id)
    apply(data)
    return data
  } catch (error) {
    notify.error(getErrorMessage(error, 'Ocurrió un error al quitar al jugador'))
    return null
  } finally {
    saving.value = false
  }
}
</script>

<style scoped>
.team-abbr {
  font-size: 0.6rem !important;
}

/* Combo de posición compacto dentro del renglón */
.position-select {
  min-width: 96px;
}

.position-select :deep(.v-field) {
  font-size: 0.8125rem;
  --v-input-control-height: 28px;
}

.position-select :deep(.v-field__input) {
  min-height: 28px;
  padding-top: 0;
  padding-bottom: 0;
}

/* Mismo estilo que las tablas de catálogos del panel */
.admin-data-table {
  font-size: 0.8125rem;
}

.admin-data-table :deep(.v-data-table__tr) {
  background-color: #ffffff !important;
  color: #212121 !important;
}

.admin-data-table :deep(tbody .v-data-table__tr:nth-child(even)) {
  background-color: #f4f7fb !important;
}

.admin-data-table :deep(th) {
  background-color: #f8fafc !important;
  font-size: 0.8125rem !important;
  font-weight: 700 !important;
  color: #475569 !important;
  border-bottom: 2px solid #e2e8f0 !important;
  height: 34px !important;
}

.admin-data-table :deep(td) {
  border-bottom: 1px solid #f1f5f9 !important;
  height: 30px !important;
}
</style>
