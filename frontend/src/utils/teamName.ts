import { useDisplay } from 'vuetify'
import type { PublicTeam } from '@/stores/publicGames'

// Nombre del equipo según la pantalla: completo en escritorio y tablet, corto en celular
export function useTeamName () {
  const { xs } = useDisplay()
  return (team: Partial<PublicTeam>) => (xs.value && team.short_name) || team.name || ''
}
