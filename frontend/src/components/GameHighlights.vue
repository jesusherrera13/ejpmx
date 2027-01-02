<template>
  <section v-if="stars.length || notes.away.length || notes.home.length || scoring.length" class="highlights mt-6">
    <template v-if="stars.length">
      <h3 class="section-title">Jugadores destacados</h3>
      <div class="stars">
        <div v-for="star in stars" :key="`${star.side}-${star.index}`" class="star">
          <v-avatar size="44" :color="teamColor(game[star.side])">
            <v-img v-if="star.player.photo_url" :src="star.player.photo_url" :alt="star.player.name" cover />
            <span v-else class="avatar-text">{{ initials(star.player.name) }}</span>
          </v-avatar>
          <div class="overflow-hidden">
            <div class="font-weight-bold text-truncate" :title="star.player.name">{{ star.player.name }}</div>
            <div class="text-xxs text-grey-darken-1 text-truncate">{{ teamName(game[star.side]) }}</div>
            <div class="star-line">{{ summary(star.player) }}</div>
          </div>
        </div>
      </div>
    </template>

    <template v-if="scoring.length">
      <h3 class="section-title">Jugadas de anotación</h3>
      <div v-for="half in scoring" :key="`${half.inning}-${half.half}`" class="half">
        <div class="half-head">
          <v-icon :icon="half.half === 'top' ? 'mdi-menu-up' : 'mdi-menu-down'" size="18" color="error" />
          <span>{{ half.half === 'top' ? 'Alta' : 'Baja' }} de la {{ half.inning }}ª</span>
          <span class="half-score">{{ teamLabel(game.away) }} {{ half.away }} – {{ half.home }} {{ teamLabel(game.home) }}</span>
        </div>
        <ul class="plays">
          <li v-for="(play, index) in half.plays" :key="index">
            <div>
              <strong>{{ play.batter }}</strong> · {{ RESULT_LABELS[play.result] ?? play.result }}<template v-if="play.notation"> ({{ play.notation }})</template>
              <span class="rbi">{{ play.rbi }} {{ play.rbi === 1 ? 'impulsada' : 'impulsadas' }}</span>
            </div>
            <div v-if="scorersText(play)" class="text-grey-darken-1">{{ scorersText(play) }}</div>
          </li>
          <li v-if="half.unbatted.runs">
            <template v-if="half.unbatted.names.length">
              <strong>{{ half.unbatted.names.join(', ') }}</strong> · {{ half.unbatted.names.length === 1 ? 'Anotó' : 'Anotaron' }} sin impulsada
            </template>
            <template v-else>
              {{ half.unbatted.runs }} {{ half.unbatted.runs === 1 ? 'carrera' : 'carreras' }} sin impulsada
            </template>
          </li>
        </ul>
      </div>
    </template>

    <template v-if="notes.away.length || notes.home.length">
      <h3 class="section-title">Lo más relevante por equipo</h3>
      <div class="teams">
        <div v-for="side in sides" :key="side">
          <div class="font-weight-bold mb-1">{{ teamName(game[side]) }}</div>
          <dl v-if="notes[side].length" class="notes">
            <template v-for="note in notes[side]" :key="note.label">
              <dt>{{ note.label }}</dt>
              <dd>{{ note.text }}</dd>
            </template>
          </dl>
          <div v-else class="text-grey-darken-1">Sin jugadas relevantes todavía.</div>
        </div>
      </div>
    </template>
  </section>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { initials, teamColor, teamLabel, type GameLineups, type LineupPlayer, type PublicGame, type ScoringPlay } from '@/stores/publicGames'
import { useTeamName } from '@/utils/teamName'

// Resumen del partido debajo de los lineups, como el box score de MLB: destacados, carreras y notas por equipo
const props = defineProps<{ game: PublicGame, lineups: GameLineups }>()

const teamName = useTeamName()

const sides = ['away', 'home'] as const

// El servidor puede ser de una versión anterior que aún no manda las jugadas
const scoring = computed(() => props.lineups.scoring ?? [])

const RESULT_LABELS: Record<string, string> = {
  '1B': 'Sencillo',
  IH: 'Hit de cuadro',
  '2B': 'Doble',
  '3B': 'Triple',
  HR: 'Jonrón',
  BB: 'Base por bolas',
  IBB: 'Base intencional',
  HBP: 'Golpeado',
  KS: 'Ponche',
  KC: 'Ponche',
  KDS: 'Ponche, se embasó',
  KDC: 'Ponche, se embasó',
  GO: 'Rodado de out',
  FO: 'Elevado de out',
  LO: 'Línea de out',
  DP: 'Doble play',
  FC: 'Bola ocupada',
  ROE: 'Se embasó por error',
  SF: 'Elevado de sacrificio',
  SH: 'Toque de sacrificio',
}

const scorersText = (play: ScoringPlay) => {
  const homer = play.result === 'HR'
  if (!play.scorers?.length) return homer && play.rbi === 1 ? 'Jonrón solitario' : ''
  const verb = homer ? (play.scorers.length === 1 ? 'También anotó' : 'También anotaron') : (play.scorers.length === 1 ? 'Anotó' : 'Anotaron')
  return `${verb}: ${play.scorers.join(', ')}`
}

// Bases totales + impulsadas + anotadas, y media por base por bolas o robo
const points = (p: LineupPlayer) => p.h + p.doubles + 2 * p.triples + 3 * p.hr + p.rbi + p.r + (p.bb + p.sb) / 2

const stars = computed(() => sides
  .flatMap(side => props.lineups[side].map((player, index) => ({ side, index, player })))
  .filter(({ player }) => player.name && (player.h || player.rbi || player.r))
  .sort((a, b) => points(b.player) - points(a.player) || b.player.h - a.player.h || a.player.ab - b.player.ab)
  .slice(0, 3))

// "2 de 3, 2B, 2 RBI, 1 C"
const summary = (p: LineupPlayer) => {
  const extras: Array<[number, string]> = [[p.hr, 'HR'], [p.triples, '3B'], [p.doubles, '2B'], [p.rbi, 'RBI'], [p.r, 'C'], [p.bb, 'BB'], [p.sb, 'BR']]
  return [`${p.h} de ${p.ab}`, ...extras.filter(([n]) => n > 0).map(([n, label]) =>
    n === 1 && !['RBI', 'C'].includes(label) ? label : `${n} ${label}`)].join(', ')
}

const STATS = [
  ['hr', 'Jonrones'], ['triples', 'Triples'], ['doubles', 'Dobles'],
  ['rbi', 'Impulsaron'], ['r', 'Anotaron'], ['sb', 'Bases robadas'],
] as const

const teamNotes = (side: 'away' | 'home') => {
  const notes: Array<{ label: string, text: string }> = STATS.map(([key, label]) => ({
    label,
    text: props.lineups[side]
      .filter(player => player[key] > 0)
      .sort((a, b) => b[key] - a[key])
      .map(player => player[key] > 1 ? `${player.name} (${player[key]})` : player.name)
      .join(', '),
  }))
  // 11 outs = 3.2 entradas
  notes.push({
    label: 'Lanzaron',
    text: (props.lineups.pitching?.[side] ?? [])
      .map(p => `${p.name} (${Math.floor(p.outs / 3)}.${p.outs % 3} IN, ${p.h} H, ${p.r} C, ${p.bb} BB, ${p.so} K)`)
      .join('; '),
  })
  return notes.filter(note => note.text)
}
const notes = computed(() => ({ away: teamNotes('away'), home: teamNotes('home') }))
</script>

<style scoped>
.highlights {
  font-size: 0.8125rem;
}
.text-xxs {
  font-size: 0.65rem;
}
.section-title {
  margin: 20px 0 8px;
  font-size: 0.9375rem;
  font-weight: 700;
}
.stars {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 8px;
}
.star {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
  padding: 10px;
  border-radius: 8px;
  background: #f6f8fc;
}
.star-line {
  margin-top: 2px;
  font-weight: 700;
  color: #1e56b8;
}
.avatar-text {
  color: #fff;
  font-size: 0.75rem;
  font-weight: 700;
}
.half {
  border-top: 1px solid #eee;
  padding: 8px 0;
}
.half-head {
  display: flex;
  align-items: center;
  gap: 4px;
  font-weight: 700;
}
.half-score {
  margin-left: auto;
  color: #616161;
}
.plays {
  list-style: none;
  margin: 0;
  padding: 0 0 0 22px;
}
.plays li {
  padding: 4px 0;
}
.rbi {
  margin-left: 6px;
  padding: 1px 6px;
  border-radius: 4px;
  background: #e8effb;
  color: #1e56b8;
  font-size: 0.6875rem;
  font-weight: 700;
  white-space: nowrap;
}
.teams {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 24px;
}
.notes {
  display: grid;
  grid-template-columns: 96px 1fr;
  gap: 4px 8px;
}
.notes dd {
  margin: 0;
}
.notes dt {
  color: #616161;
  font-weight: 700;
}
@media (max-width: 700px) {
  .stars,
  .teams {
    grid-template-columns: 1fr;
  }
}
</style>
