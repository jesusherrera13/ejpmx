// Módulos del panel de administración (menú lateral) y cuáles ve cada rol
export const adminMenuItems = [
  { id: 'usuarios', title: 'Usuarios', icon: 'mdi-account-group', group: 'Administración' },
  { id: 'roles', title: 'Roles', icon: 'mdi-card-account-details', group: 'Administración' },
  { id: 'equipos', title: 'Equipos', icon: 'mdi-shield-home', group: 'Liga' },
  { id: 'jugadores', title: 'Jugadores', icon: 'mdi-account-badge', group: 'Liga' },
  { id: 'torneos', title: 'Torneos', icon: 'mdi-trophy', group: 'Liga' },
  { id: 'calendario', title: 'Calendario', icon: 'mdi-calendar-month', group: 'Liga' },
  { id: 'posiciones', title: 'Posiciones', icon: 'mdi-format-list-numbered', group: 'Liga' },
  { id: 'estadisticas', title: 'Estadísticas', icon: 'mdi-chart-box-outline', group: 'Liga' },
  { id: 'blog', title: 'Blog de Noticias', icon: 'mdi-newspaper-variant-outline', group: 'Contenido' },
  { id: 'publicidad', title: 'Publicidad', icon: 'mdi-bullhorn-outline', group: 'Contenido' },
  { id: 'patrocinadores', title: 'Patrocinadores', icon: 'mdi-handshake-outline', group: 'Contenido' }
]

// Módulos que puede ver el usuario según su rol (1 admin: todos; 2 liga; 3 blog)
export const allowedAdminItems = (user) => {
  const roleId = user?.roles?.[0]?.id
  if (!roleId) return []
  if (roleId == 1) return adminMenuItems
  const allowed = roleId == 2
    ? ['equipos', 'jugadores', 'torneos', 'calendario', 'posiciones', 'estadisticas', 'blog', 'publicidad', 'patrocinadores']
    : roleId == 3 ? ['blog'] : []
  return adminMenuItems.filter(item => allowed.includes(item.id))
}

// Módulos agrupados para el menú lateral (en el orden de los módulos)
export const groupAdminItems = (items) => {
  const groups = []
  for (const item of items) {
    let group = groups.find(g => g.title === item.group)
    if (!group) {
      group = { title: item.group, items: [] }
      groups.push(group)
    }
    group.items.push(item)
  }
  return groups
}
