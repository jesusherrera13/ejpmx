<!-- src/components/AdminShell.vue -->
<!-- Barra superior y menú lateral del panel de administración: los comparten todas sus páginas
     (dashboard, configuración del torneo, box score). Va dentro del <v-app> de cada vista. -->
<template>
  <!-- BARRA SUPERIOR DEL PANEL -->
  <v-app-bar flat color="brand-blue" class="px-2 px-md-4" height="64">
    <v-app-bar-nav-icon color="white" aria-label="Menú" @click="toggleDrawer" />
    <div class="font-weight-black text-white text-h6 d-flex align-center flex-shrink-0 ml-1">
      <v-icon icon="mdi-shield-crown" color="white" class="mr-2" size="26" />
      <span class="d-none d-sm-inline">Panel de Administración</span>
    </div>

    <!-- Secciones del sitio público, igual que en su barra -->
    <div class="d-none d-lg-flex ga-2 align-center ml-6">
      <v-btn v-for="link in mainLinks" :key="link.title" :to="link.to" variant="text" class="text-capitalize font-weight-bold text-body-2 text-white">
        {{ link.title }}
      </v-btn>
    </div>

    <v-spacer></v-spacer>

    <!-- Lo propio de cada página (estado del guardado, regresar, ...) -->
    <slot name="actions">
      <v-btn to="/" variant="text" size="small" class="text-capitalize font-weight-bold text-white mr-2" prepend-icon="mdi-arrow-left">
        Volver al Sitio
      </v-btn>
    </slot>

    <!-- Menú de Usuario -->
    <v-menu :close-on-content-click="false" location="bottom end" transition="scale-transition">
      <template v-slot:activator="{ props }">
        <v-avatar v-bind="props" color="secondary" class="cursor-pointer text-white font-weight-bold elevation-1 ml-2" size="36">
          {{ authStore.user?.initial || 'U' }}
        </v-avatar>
      </template>

      <v-card width="300" class="mt-2 rounded-xl pa-4 menu-container-mini" flat elevation="4">
        <div class="text-center pt-1">
          <div class="text-caption text-grey-darken-2 font-weight-medium">{{ authStore.user?.email }}</div>
          <h3 class="text-body-1 font-weight-bold text-grey-darken-4 my-2">¡Hola, {{ authStore.user?.name }}!</h3>
          <v-divider class="my-2"></v-divider>
          <v-btn block variant="flat" size="small" class="text-capitalize rounded-pill justify-start px-3 custom-menu-btn" @click="handleLogout">
            <v-icon icon="mdi-logout" size="18" class="mr-2 text-grey-darken-3" />
            <span class="text-caption font-weight-medium text-grey-darken-3">Cerrar sesión</span>
          </v-btn>
        </div>
      </v-card>
    </v-menu>
  </v-app-bar>

  <!-- MENÚ LATERAL DE MÓDULOS (fijo en escritorio, desplegable en pantallas chicas) -->
  <v-navigation-drawer
    v-model="drawer"
    :rail="rail && !mobile"
    :temporary="mobile"
    :permanent="!mobile"
    width="256"
    class="admin-drawer"
  >
    <v-list density="compact" nav class="py-3">
      <template v-for="group in menuGroups" :key="group.title">
        <v-list-subheader v-if="!rail || mobile" class="text-uppercase text-caption font-weight-bold">
          {{ group.title }}
        </v-list-subheader>
        <v-divider v-else class="my-2" />
        <v-list-item
          v-for="item in group.items"
          :key="item.id"
          :prepend-icon="item.icon"
          :title="item.title"
          :active="active === item.id"
          color="primary"
          rounded="lg"
          class="mb-1"
          @click="selectModule(item.id)"
        >
          <v-tooltip v-if="rail && !mobile" activator="parent" location="end">{{ item.title }}</v-tooltip>
        </v-list-item>
      </template>
    </v-list>
    <template v-if="!mobile" v-slot:append>
      <v-divider />
      <v-list density="compact" nav>
        <v-list-item
          :prepend-icon="rail ? 'mdi-chevron-double-right' : 'mdi-chevron-double-left'"
          :title="rail ? '' : 'Contraer menú'"
          rounded="lg"
          @click="rail = !rail"
        />
      </v-list>
    </template>
  </v-navigation-drawer>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { useDisplay } from 'vuetify'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { mainLinks } from '@/utils/siteLinks'
import { allowedAdminItems, groupAdminItems } from '@/utils/adminMenu'

const props = defineProps({
  // Módulo resaltado en el menú lateral
  active: { type: String, default: '' },
  // true: al elegir un módulo se va al dashboard (?tab=); false: sólo se emite "select" (el dashboard)
  routeModules: { type: Boolean, default: true }
})
const emit = defineEmits(['select'])

const authStore = useAuthStore()
const router = useRouter()

// Menú lateral: fijo (y contraíble) en escritorio, desplegable en pantallas chicas.
// Contraído o no se recuerda entre páginas del panel.
const { mobile } = useDisplay()
const drawer = ref(!mobile.value)
const rail = ref(sessionStorage.getItem('admin-rail') === '1')
watch(rail, (value) => sessionStorage.setItem('admin-rail', value ? '1' : '0'))
watch(mobile, (isMobile) => { drawer.value = !isMobile })
const toggleDrawer = () => {
  if (mobile.value) drawer.value = !drawer.value
  else rail.value = !rail.value
}

const menuGroups = computed(() => groupAdminItems(allowedAdminItems(authStore.user)))

const selectModule = (id) => {
  if (mobile.value) drawer.value = false
  emit('select', id)
  if (props.routeModules) router.push({ name: 'AdminDashboard', query: { tab: id } })
}

const handleLogout = async () => {
  await authStore.logout()
  router.push('/')
}
</script>

<style scoped>
.admin-drawer {
  border-right: 1px solid #e4e4ea !important;
}

.menu-container-mini {
  background-color: #f0f4f9 !important;
  border: 1px solid #e1e4e8;
}

.custom-menu-btn {
  background-color: #ffffff !important;
  border: 1px solid #e1e4e8 !important;
}

.cursor-pointer {
  cursor: pointer;
}
</style>
