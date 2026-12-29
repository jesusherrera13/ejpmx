<!-- src/components/PlayerFormModal.vue -->
<template>
  <v-dialog v-model="dialog" max-width="650px" persistent>
    <v-card class="rounded-xl pa-2" theme="ejp">
      <!-- Header -->
      <v-card-title class="d-flex align-center justify-space-between pt-4 px-4">
        <span class="text-h6 font-weight-black text-grey-darken-4">
          {{ isEditing ? 'Editar Jugador' : 'Nuevo Jugador' }}
        </span>
        <v-btn icon="mdi-close" variant="text" density="comfortable" @click="closeModal" />
      </v-card-title>

      <v-divider class="my-2" />

      <!-- Form -->
      <v-card-text class="pt-2">
        <v-form ref="formRef" v-model="isFormValid" @submit.prevent="handleSubmit">
          <v-container class="pa-0">
            <v-row density="comfortable">
              
              <!-- Foto de perfil (también la sube The Perfect Boxscore desde Game Stats) -->
              <v-col cols="12" class="d-flex align-center ga-4 pb-4">
                <v-img
                  v-if="photoPreview"
                  :src="photoPreview"
                  width="90"
                  height="110"
                  cover
                  class="rounded-lg flex-grow-0 player-photo"
                />
                <v-avatar v-else size="90" color="grey-lighten-2" class="text-h5 font-weight-black text-grey-darken-2">
                  {{ initials || '?' }}
                </v-avatar>
                <div>
                  <div class="text-subtitle-2 font-weight-bold text-grey-darken-3 mb-2">Foto de perfil</div>
                  <div class="d-flex flex-wrap ga-2">
                    <v-btn
                      variant="outlined"
                      size="small"
                      class="text-capitalize rounded-pill"
                      prepend-icon="mdi-camera-outline"
                      :disabled="loading"
                      @click="photoInput?.click()"
                    >
                      {{ photoPreview ? 'Cambiar foto' : 'Subir foto' }}
                    </v-btn>
                    <v-btn
                      v-if="photoPreview"
                      variant="text"
                      size="small"
                      color="error"
                      class="text-capitalize rounded-pill"
                      prepend-icon="mdi-delete-outline"
                      :disabled="loading"
                      @click="clearPhoto"
                    >
                      Quitar foto
                    </v-btn>
                  </div>
                  <div class="text-caption text-grey-darken-1 mt-1">JPG, PNG o WebP de hasta 15 MB. Se recorta vertical.</div>
                  <div v-if="photoError" class="text-caption text-error mt-1">{{ photoError }}</div>
                  <input
                    ref="photoInput"
                    type="file"
                    accept="image/jpeg,image/png,image/webp,image/bmp,image/gif"
                    class="d-none"
                    @change="pickPhoto"
                  />
                </div>
              </v-col>

              <!-- First Name -->
              <v-col cols="12" sm="12">
                <v-text-field
                  v-model="formData.first_name"
                  clearable
                  label="Nombre(s)"
                  variant="outlined"
                  density="comfortable"
                  class="rounded-lg"
                  maxlength="100"
                  :rules="[v => !!v || 'El nombre es requerido']"
                />
              </v-col>

              <!-- Last Name -->
              <v-col cols="12" sm="12">
                <v-text-field
                  v-model="formData.last_name"
                  clearable
                  label="Primer Apellido"
                  variant="outlined"
                  density="comfortable"
                  class="rounded-lg"
                  maxlength="100"
                  :rules="[v => !!v || 'El primer apellido es requerido']"
                />
              </v-col>

              <!-- Second Last Name -->
              <v-col cols="12" sm="12">
                <v-text-field
                  v-model="formData.second_last_name"
                  clearable
                  label="Segundo Apellido (Opcional)"
                  variant="outlined"
                  density="comfortable"
                  class="rounded-lg"
                  maxlength="100"
                />
              </v-col>

              <!-- Birthdate -->
              <v-col cols="12">
                <v-text-field
                  v-model="formData.birthdate"
                  label="Fecha de Nacimiento"
                  type="date"
                  variant="outlined"
                  density="comfortable"
                  class="rounded-lg"
                />
              </v-col>

              <!-- CURP -->
              <v-col cols="12">
                <v-text-field
                  v-model="formData.curp"
                  clearable
                  label="CURP"
                  variant="outlined"
                  density="comfortable"
                  class="rounded-lg text-uppercase"
                  maxlength="18"
                  counter
                />
              </v-col>

              <!-- Is Active -->
              <v-col cols="12">
                <v-switch
                  v-model="formData.is_active"
                  label="Jugador Activo"
                  color="success"
                  hide-details
                  density="compact"
                />
              </v-col>

            </v-row>
          </v-container>
        </v-form>
      </v-card-text>

      <!-- Actions -->
      <v-card-actions class="pa-4 pt-0 justify-end ga-2">
        <v-btn
          variant="outlined"
          color="grey-darken-1"
          class="text-capitalize rounded-pill px-5"
          @click="closeModal"
          :disabled="loading"
        >
          Cancelar
        </v-btn>
        
        <v-btn
          color="black"
          variant="flat"
          class="text-capitalize rounded-pill px-5 font-weight-bold"
          :loading="loading"
          @click="handleSubmit"
        >
          {{ isEditing ? 'Guardar Cambios' : 'Crear Jugador' }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'

const props = defineProps({
  modelValue: Boolean,
  playerData: Object,
  loading: Boolean
})

const emit = defineEmits(['update:modelValue', 'save'])

const formRef = ref(null)
const isFormValid = ref(false)

const defaultForm = {
  id: null,
  first_name: '',
  last_name: '',
  second_last_name: '',
  birthdate: '',
  curp: '',
  is_active: true
}

const formData = ref({ ...defaultForm })

const isEditing = computed(() => !!formData.value.id)

// ---------- FOTO DE PERFIL ----------
// La foto elegida se sube al guardar (después de los datos del jugador); "Quitar foto" la borra al guardar
const MAX_PHOTO_MB = 15
const photoInput = ref(null)
const photoFile = ref(null)
const photoObjectUrl = ref('')
const removePhoto = ref(false)
const photoError = ref('')
const savedPhotoUrl = ref(null)

const photoPreview = computed(() => photoObjectUrl.value || (removePhoto.value ? null : savedPhotoUrl.value))
const initials = computed(() => [formData.value.first_name, formData.value.last_name]
  .map(word => String(word || '').trim()[0] || '').join('').toUpperCase())

const releasePreview = () => {
  if (photoObjectUrl.value) URL.revokeObjectURL(photoObjectUrl.value)
  photoObjectUrl.value = ''
}

const resetPhoto = (url = null) => {
  releasePreview()
  photoFile.value = null
  removePhoto.value = false
  photoError.value = ''
  savedPhotoUrl.value = url
}

const pickPhoto = (event) => {
  const file = event.target.files?.[0]
  event.target.value = '' // permite volver a elegir el mismo archivo
  if (!file) return
  if (!file.type.startsWith('image/')) {
    photoError.value = 'El archivo no es una imagen.'
    return
  }
  if (file.size > MAX_PHOTO_MB * 1024 * 1024) {
    photoError.value = `La foto pesa más de ${MAX_PHOTO_MB} MB.`
    return
  }
  releasePreview()
  photoError.value = ''
  photoFile.value = file
  removePhoto.value = false
  photoObjectUrl.value = URL.createObjectURL(file)
}

const clearPhoto = () => {
  releasePreview()
  photoFile.value = null
  removePhoto.value = !!savedPhotoUrl.value
}

onBeforeUnmount(releasePreview)

const dialog = computed({
  get: () => props.modelValue,
  set: (val) => emit('update:modelValue', val)
})

watch(
  () => props.playerData,
  (newPlayer) => {
    if (newPlayer && Object.keys(newPlayer).length > 0) {
      formData.value = { 
        id: newPlayer.id ?? null,
        first_name: newPlayer.first_name ?? '',
        last_name: newPlayer.last_name ?? '',
        second_last_name: newPlayer.second_last_name ?? '',
        birthdate: newPlayer.birthdate ?? '',
        // Forzamos la CURP a mayúsculas para cumplir con el estándar
        curp: newPlayer.curp ? newPlayer.curp.toUpperCase() : '',
        is_active: newPlayer.is_active ?? true
      }
      resetPhoto(newPlayer.photo_url ?? null)
    } else {
      formData.value = { ...defaultForm }
      resetPhoto()
    }
  },
  { immediate: true, deep: true }
)

const closeModal = () => {
  dialog.value = false
  formData.value = { ...defaultForm }
  resetPhoto()
  if (formRef.value) formRef.value.resetValidation()
}

const handleSubmit = async () => {
  // Nos aseguramos que la curp se envíe siempre en mayúsculas
  if (formData.value.curp) {
    formData.value.curp = formData.value.curp.toUpperCase();
  }

  const { valid } = await formRef.value.validate()
  if (!valid) return

  // Creamos una copia del payload
  const payload = { ...formData.value }

  // LIMPIEZA DE CAMPOS OPCIONALES
  // Si la fecha de nacimiento viene vacía, la mandamos como null
  if (payload.birthdate === "") {
    payload.birthdate = null;
  }
  
  // Como buena práctica, hacemos lo mismo para curp y second_last_name 
  // si también son opcionales y los dejas vacíos
  if (payload.curp === "") {
    payload.curp = null;
  }
  if (payload.second_last_name === "") {
    payload.second_last_name = null;
  }

  emit('save', {
    data: payload,
    isEditing: isEditing.value,
    closeModal,
    photoFile: photoFile.value,
    removePhoto: removePhoto.value
  })
}
</script>

<style scoped>
.player-photo {
  border: 3px solid #fff;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.25);
}
</style>
