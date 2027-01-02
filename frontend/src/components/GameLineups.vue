<template>
  <div class="lineups px-4 pb-4">
    <!-- En juego: entrada, outs y los tres bateadores que siguen, como el Gameday de MLB -->
    <div v-if="live" class="live-panel mb-4">
      <div class="d-flex align-center ga-3 mb-3 text-caption font-weight-bold">
        <span class="text-no-wrap">
          <v-icon :icon="live.half === 'top' ? 'mdi-menu-up' : 'mdi-menu-down'" size="18" color="error" />
          {{ live.half === 'top' ? 'Alta' : 'Baja' }} de la {{ live.inning }}ª
        </span>
        <span class="d-flex align-center ga-1 text-no-wrap" :aria-label="`${live.outs} ${live.outs === 1 ? 'out' : 'outs'}`">
          <v-icon v-for="out in 3" :key="out" :icon="out <= live.outs ? 'mdi-circle' : 'mdi-circle-outline'" size="10" />
          <span class="ml-1">{{ live.outs }} {{ live.outs === 1 ? 'out' : 'outs' }}</span>
        </span>
        <span class="ml-auto text-grey-darken-1 text-truncate">Batea {{ teamName(game[live.batting]) }}</span>
      </div>

      <div class="turns">
        <div v-for="turn in turns" :key="turn.key" class="turn" :class="{ 'at-bat': turn.key === 'at_bat' }">
          <v-avatar :size="turn.key === 'at_bat' ? 52 : 36" :color="teamColor(game[live.batting])">
            <v-img v-if="turn.player.photo_url" :src="turn.player.photo_url" :alt="turn.player.name" cover />
            <span v-else class="avatar-text">{{ initials(turn.player.name) }}</span>
          </v-avatar>
          <div class="overflow-hidden">
            <div class="turn-label">{{ turn.label }}</div>
            <div class="font-weight-bold text-truncate" :title="turn.player.name">{{ turn.player.name }}</div>
            <div class="text-xxs text-grey-darken-1">
              {{ turn.player.order }}º al bat<template v-if="turn.player.position"> · {{ turn.player.position }}</template>
              · {{ turn.player.h }} de {{ turn.player.ab }} · AVG {{ formatAvg(turn.player.avg) }}
            </div>
          </div>
        </div>
      </div>
      <div v-if="!turns.length" class="text-caption text-grey-darken-1">Aún no se captura el lineup de este equipo.</div>

      <div v-if="live.pitcher" class="pitcher d-flex align-center ga-2 mt-3 pt-3">
        <v-avatar size="36" :color="teamColor(game[fielding])">
          <v-img v-if="live.pitcher.photo_url" :src="live.pitcher.photo_url" :alt="live.pitcher.name" cover />
          <span v-else class="avatar-text">{{ initials(live.pitcher.name) }}</span>
        </v-avatar>
        <div class="overflow-hidden">
          <div class="turn-label">Lanzando</div>
          <div class="font-weight-bold text-truncate" :title="live.pitcher.name">{{ live.pitcher.name }}</div>
          <div class="text-xxs text-grey-darken-1 text-truncate">{{ teamName(game[fielding]) }}</div>
        </div>
      </div>
    </div>

    <div class="teams">
      <div v-for="side in sides" :key="side" class="overflow-hidden">
        <table v-if="lineups[side].length" class="lineup-table">
          <!-- El ancho va aquí: el encabezado del equipo abarca dos columnas -->
          <colgroup>
            <col style="width: 24px">
            <col>
            <col v-for="n in 4" :key="n" style="width: 32px">
            <col style="width: 44px">
          </colgroup>
          <thead>
            <tr>
              <th class="text-left" colspan="2">{{ teamName(game[side]) }}</th>
              <th title="Turnos al bat">AB</th>
              <th title="Carreras">C</th>
              <th title="Hits">H</th>
              <th title="Carreras impulsadas">RBI</th>
              <th title="Promedio de bateo en la temporada">AVG</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="(player, index) in lineups[side]"
              :key="index"
              :class="[player.turn && `turn-${player.turn}`, { replaced: player.replaced }]"
            >
              <td class="order">{{ player.is_substitute ? '' : player.order }}</td>
              <td class="name">
                <div class="d-flex align-center ga-1" :class="{ 'pl-3': player.is_substitute }">
                  <span class="text-truncate" :title="player.name">{{ player.name }}</span>
                  <span v-if="player.position" class="text-xxs text-grey-darken-1">{{ player.position }}</span>
                  <span v-if="player.turn" class="turn-chip ml-auto">{{ TURN_LABELS[player.turn] }}</span>
                </div>
              </td>
              <td>{{ player.ab }}</td>
              <td>{{ player.r }}</td>
              <td>{{ player.h }}</td>
              <td>{{ player.rbi }}</td>
              <td>{{ formatAvg(player.avg) }}</td>
            </tr>
          </tbody>
          <tfoot>
            <tr>
              <td class="name" colspan="2">Equipo</td>
              <td v-for="key in TOTALS" :key="key">{{ total(side, key) }}</td>
              <td title="Promedio de bateo del equipo en la temporada">{{ formatAvg(lineups.team_avg?.[side] ?? null) }}</td>
            </tr>
          </tfoot>
        </table>
        <div v-else class="text-caption text-grey-darken-1">
          <div class="font-weight-bold">{{ teamName(game[side]) }}</div>
          Lineup por confirmar.
        </div>
      </div>
    </div>

    <GameHighlights :game="game" :lineups="lineups" />
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import GameHighlights from '@/components/GameHighlights.vue'
import { initials, teamColor, type GameLineups, type LineupTurn, type PublicGame } from '@/stores/publicGames'
import { useTeamName } from '@/utils/teamName'

const props = defineProps<{ game: PublicGame, lineups: GameLineups }>()

const teamName = useTeamName()

const sides = ['away', 'home'] as const
const TURN_LABELS: Record<LineupTurn, string> = { at_bat: 'Al bat', on_deck: 'En espera', in_hole: 'Le sigue' }

const live = computed(() => props.lineups.live)
const fielding = computed(() => live.value?.batting === 'away' ? 'home' : 'away')

const turns = computed(() => {
  const side = live.value?.batting
  if (!side) return []
  return (Object.keys(TURN_LABELS) as LineupTurn[]).flatMap((key) => {
    const player = props.lineups[side].find(p => p.turn === key)
    return player ? [{ key, label: TURN_LABELS[key], player }] : []
  })
})

// Totales del equipo en el partido
const TOTALS = ['ab', 'r', 'h', 'rbi'] as const
const total = (side: 'away' | 'home', key: typeof TOTALS[number]) => props.lineups[side].reduce((sum, player) => sum + player[key], 0)

// .333, como se escribe en beisbol
const formatAvg = (avg: number | null) => avg === null ? '—' : avg.toFixed(3).replace(/^0/, '')
</script>

<style scoped>
.text-xxs {
  font-size: 0.65rem;
}
.live-panel {
  background: #f6f8fc;
  border-radius: 8px;
  padding: 12px;
}
.turns {
  display: grid;
  grid-template-columns: 1.4fr 1fr 1fr;
  gap: 8px;
}
.turn {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
  padding: 8px 10px;
  border-radius: 8px;
  font-size: 0.8125rem;
}
.turn.at-bat {
  background: #fff;
  box-shadow: inset 3px 0 0 #1e56b8;
  font-size: 0.9375rem;
}
.turn-label {
  font-size: 0.65rem;
  font-weight: 700;
  text-transform: uppercase;
  color: #616161;
}
.at-bat .turn-label {
  color: #1e56b8;
}
.pitcher {
  border-top: 1px solid #e3e8f2;
  padding-left: 10px;
  font-size: 0.8125rem;
}
.avatar-text {
  color: #fff;
  font-size: 0.75rem;
  font-weight: 700;
}
.teams {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 24px;
}
.lineup-table {
  width: 100%;
  table-layout: fixed;
  border-collapse: collapse;
  font-size: 0.8125rem;
}
.lineup-table th,
.lineup-table td {
  padding: 6px 2px;
  text-align: center;
}
.lineup-table th {
  font-size: 0.7rem;
  color: #616161;
}
.lineup-table th.text-left {
  text-align: left;
  font-size: 0.8125rem;
  color: inherit;
}
.lineup-table td {
  border-top: 1px solid #eee;
}
.lineup-table tfoot td {
  border-top: 2px solid #cfd8dc;
  font-weight: 700;
}
.lineup-table .order {
  color: #757575;
}
.lineup-table .name {
  text-align: left;
}
.replaced {
  color: #757575;
}
.turn-at_bat {
  background: #e8effb;
  font-weight: 700;
}
.turn-chip {
  flex-shrink: 0;
  padding: 1px 6px;
  border-radius: 4px;
  background: #eceff1;
  color: #455a64;
  font-size: 0.625rem;
  font-weight: 700;
}
.turn-at_bat .turn-chip {
  background: #1e56b8;
  color: #fff;
}
@media (max-width: 700px) {
  .teams,
  .turns {
    grid-template-columns: 1fr;
  }
  /* Deja espacio al nombre: el panel de arriba ya dice quiénes siguen */
  .turn-on_deck .turn-chip,
  .turn-in_hole .turn-chip {
    display: none;
  }
}
</style>
