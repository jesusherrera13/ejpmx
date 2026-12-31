import { formatRate, type PlayerStats } from '@/stores/publicGames'

// Columnas de las estadísticas del perfil de un jugador, con las abreviaturas de la página Estadísticas
export interface StatColumn {
  key: string
  title: string
  description: string
  // rate: .333; decimal: 4.50; innings: outs como entradas (16 = 5.1)
  format?: 'rate' | 'decimal' | 'innings'
}

export const BATTING_COLUMNS: StatColumn[] = [
  { key: 'g', title: 'J', description: 'Juegos' },
  { key: 'ab', title: 'TB', description: 'Turnos al bat' },
  { key: 'r', title: 'C', description: 'Carreras' },
  { key: 'h', title: 'H', description: 'Hits' },
  { key: 'doubles', title: '2B', description: 'Dobles' },
  { key: 'triples', title: '3B', description: 'Triples' },
  { key: 'hr', title: 'HR', description: 'Home runs' },
  { key: 'rbi', title: 'CI', description: 'Carreras impulsadas' },
  { key: 'bb', title: 'BB', description: 'Bases por bolas' },
  { key: 'so', title: 'P', description: 'Ponches' },
  { key: 'sb', title: 'BR', description: 'Bases robadas' },
  { key: 'avg', title: 'PRO', description: 'Promedio de bateo (H / TB)', format: 'rate' },
  { key: 'obp', title: 'OBP', description: 'Porcentaje de embase', format: 'rate' },
  { key: 'slg', title: 'SLG', description: 'Slugging: bases totales / TB', format: 'rate' },
  { key: 'ops', title: 'OPS', description: 'OBP + SLG', format: 'rate' },
]

export const PITCHING_COLUMNS: StatColumn[] = [
  { key: 'w', title: 'JG', description: 'Juegos ganados' },
  { key: 'era', title: 'EFE', description: 'Efectividad: carreras limpias por 9 entradas', format: 'decimal' },
  { key: 'g', title: 'J', description: 'Juegos' },
  { key: 'gs', title: 'JI', description: 'Juegos iniciados' },
  { key: 'outs', title: 'IP', description: 'Entradas lanzadas', format: 'innings' },
  { key: 'h', title: 'H', description: 'Hits permitidos' },
  { key: 'r', title: 'C', description: 'Carreras permitidas' },
  { key: 'er', title: 'CL', description: 'Carreras limpias' },
  { key: 'hr', title: 'HR', description: 'Home runs permitidos' },
  { key: 'bb', title: 'BB', description: 'Bases por bolas' },
  { key: 'so', title: 'P', description: 'Ponches' },
  { key: 'whip', title: 'WHIP', description: 'Bases por bolas y hits por entrada', format: 'decimal' },
]

export const pickColumns = (columns: StatColumn[], keys: string[]) =>
  keys.flatMap(key => columns.find(column => column.key === key) ?? [])

export const formatStat = ({ key, format }: StatColumn, stats: PlayerStats) => {
  const value = stats[key]
  if (value === null || value === undefined) return '-'
  if (format === 'rate') return formatRate(value)
  if (format === 'decimal') return value.toFixed(2)
  if (format === 'innings') return `${Math.floor(value / 3)}.${value % 3}`
  return String(value)
}
