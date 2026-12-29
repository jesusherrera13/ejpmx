<!-- src/components/NotationInput.vue -->
<!-- Anotación libre de una jugada, con X para limpiarla. El input conserva la clase notation-input:
     BoxscoreEditor la usa para no guardar en cada tecla -->
<template>
  <span class="notation-field">
    <input v-model="model" v-bind="$attrs" type="text" maxlength="20" class="notation-input" />
    <!-- mousedown.prevent: no le quita el foco al input -->
    <button
      v-if="model"
      type="button"
      class="notation-clear"
      tabindex="-1"
      title="Limpiar"
      aria-label="Limpiar anotación"
      @mousedown.prevent
      @click="model = ''"
    >
      <v-icon icon="mdi-close-circle" size="14" />
    </button>
  </span>
</template>

<script setup>
defineOptions({ inheritAttrs: false })

const model = defineModel({ type: String, default: '' })
</script>

<style scoped>
.notation-field {
  position: relative;
  display: inline-flex;
}

.notation-input {
  width: 90px;
  padding: 3px 22px 3px 6px;
  border: 1px solid #d0d7de;
  border-radius: 4px;
  background: #ffffff;
  color: #212121;
  font: inherit;
  font-size: 0.8125rem;
}

.notation-input:focus {
  outline: 2px solid #1976d2;
  outline-offset: -1px;
}

.notation-clear {
  position: absolute;
  inset: 0 4px 0 auto;
  display: flex;
  align-items: center;
  color: #757575;
}
</style>
