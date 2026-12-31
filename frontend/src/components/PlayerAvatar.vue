<template>
  <!-- Foto del jugador; sin foto (o si no carga), sus iniciales con el color de su equipo -->
  <v-avatar :size="size" :color="showPhoto ? 'grey-lighten-3' : teamColor(player.team ?? { name: player.name })">
    <v-img v-if="showPhoto" :src="player.photo_url!" :alt="player.name" cover @error="failedUrl = player.photo_url" />
    <span v-else class="text-white font-weight-bold" :style="{ fontSize: `${size * 0.36}px` }">{{ initials(player.name) }}</span>
  </v-avatar>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { initials, teamColor, type PublicPlayer } from '@/stores/publicGames'

const props = defineProps<{ player: PublicPlayer, size: number }>()

const failedUrl = ref<string | null>(null)
const showPhoto = computed(() => !!props.player.photo_url && props.player.photo_url !== failedUrl.value)
</script>
