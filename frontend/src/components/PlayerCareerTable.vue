<template>
  <v-card flat class="rounded-lg overflow-x-auto">
    <table class="career-table">
      <thead>
        <tr>
          <th class="text-left">Temporada</th>
          <th class="text-left">Equipo</th>
          <th v-for="column in columns" :key="column.key" :title="column.description">{{ column.title }}</th>
        </tr>
      </thead>
      <tbody>
        <template v-for="season in career.seasons" :key="season.tournament.id">
          <tr v-for="row in season.teams" :key="row.team.id">
            <td class="text-left">{{ season.tournament.name }}</td>
            <td class="text-left" :title="row.team.name">{{ row.team.short_name || row.team.name }}</td>
            <td v-for="column in columns" :key="column.key">{{ formatStat(column, row.stats) }}</td>
          </tr>
          <!-- Jugó con más de un equipo en la temporada -->
          <tr v-if="season.teams.length > 1" class="season-total">
            <td class="text-left">{{ season.tournament.name }}</td>
            <td class="text-left">Total ({{ season.teams.length }} equipos)</td>
            <td v-for="column in columns" :key="column.key">{{ formatStat(column, season.total) }}</td>
          </tr>
        </template>
      </tbody>
      <tfoot>
        <tr>
          <td class="text-left" colspan="2">Carrera</td>
          <td v-for="column in columns" :key="column.key">{{ formatStat(column, career.career) }}</td>
        </tr>
      </tfoot>
    </table>
  </v-card>
</template>

<script setup lang="ts">
import type { PlayerCareer } from '@/stores/publicGames'
import { formatStat, type StatColumn } from '@/utils/playerStats'

defineProps<{ career: PlayerCareer, columns: StatColumn[] }>()
</script>

<style scoped>
.career-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.8125rem;
  white-space: nowrap;
}
.career-table th,
.career-table td {
  padding: 8px 10px;
  text-align: right;
}
.career-table th {
  background: #f8fafc;
  color: #475569;
  border-bottom: 2px solid #e2e8f0;
}
.career-table .text-left {
  text-align: left !important;
}
.career-table tbody td {
  border-bottom: 1px solid #f1f5f9;
}
.season-total td {
  background: #f4f7fb;
  font-weight: 700;
}
.career-table tfoot td {
  border-top: 2px solid #cfd8dc;
  font-weight: 700;
}
</style>
