// src/stores/players.js
import { defineStore } from 'pinia'
import axiosClient from '@/axios'
import { downloadFile } from '@/utils/download'
import { appendImportOptions } from '@/utils/importOptions'

export const usePlayersStore = defineStore('players', {
  state: () => ({
    players: [],
    loading: false,
    error: null
  }),

  actions: {
    async deleteItem(id) {
      this.loading = true
      try {
        await axiosClient.delete(`/players/${id}`)
        this.players = this.players.filter(item => item.id !== id)
        return true
      } catch (err) {
        console.error('Error deleting player:', err)
        throw err
      } finally {
        this.loading = false
      }
    },

    async fetchPlayers() {
      this.loading = true
      this.error = null
      try {
        const response = await axiosClient.get('/players/')
        this.players = Array.isArray(response.data) ? response.data : (response.data.results || [])
      } catch (err) {
        console.error('Error fetching players:', err)
        this.error = 'Could not load players data.'
      } finally {
        this.loading = false
      }
    },

    // Torneos y equipos donde ha participado: [{ id, tournament, team, position, games, joined_at, left_at, is_current }]
    async fetchHistory(id) {
      const response = await axiosClient.get(`/players/${id}/history`)
      return response.data
    },

    async createPlayer(playerData) {
      this.loading = true
      try {
        const response = await axiosClient.post('/players/', playerData)
        this.players.unshift(response.data)
        return response.data
      } catch (err) {
        console.error('Error creating player:', err)
        throw err
      } finally {
        this.loading = false
      }
    },

    async updatePlayer(id, playerData) {
      this.loading = true
      try {
        const response = await axiosClient.put(`/players/${id}/`, playerData)
        const index = this.players.findIndex(p => p.id === id)
        if (index !== -1) {
          this.players[index] = response.data
        }
        return true
      } catch (err) {
        console.error('Error updating player:', err)
        throw err
      } finally {
        this.loading = false
      }
    },

    // Foto de perfil (se guarda recortada a vertical en WebP); regresa el jugador con su photo_url
    async uploadPhoto(id, file) {
      const form = new FormData()
      form.append('photo', file)
      const response = await axiosClient.post(`/players/${id}/photo`, form)
      this.replacePlayer(response.data)
      return response.data
    },

    async deletePhoto(id) {
      const response = await axiosClient.delete(`/players/${id}/photo`)
      this.replacePlayer(response.data)
      return response.data
    },

    // Foto de la tarjeta de temporada (Game Stats, vista Temporada); regresa el jugador con su card_photo_url
    async uploadCardPhoto(id, file) {
      const form = new FormData()
      form.append('photo', file)
      const response = await axiosClient.post(`/players/${id}/card-photo`, form)
      this.replacePlayer(response.data)
      return response.data
    },

    async deleteCardPhoto(id) {
      const response = await axiosClient.delete(`/players/${id}/card-photo`)
      this.replacePlayer(response.data)
      return response.data
    },

    replacePlayer(player) {
      const index = this.players.findIndex(p => p.id === player.id)
      if (index !== -1) this.players[index] = player
    },

    // Descarga la plantilla de Excel para la carga masiva
    async downloadTemplate() {
      await downloadFile('/players/template', 'ejpmx_plantilla_jugadores.xlsx')
    },

    // Vista previa del Excel sin guardar: { rows: [{ row, data, player_id, action, errors }] }
    // options: { skip_identity_validation } para aceptar filas sin CURP o fecha de nacimiento
    async previewFile(file, options = {}) {
      this.loading = true
      try {
        const formData = new FormData()
        formData.append('file', file)
        appendImportOptions(formData, options)
        const response = await axiosClient.post('/players/import/preview', formData)
        return response.data
      } catch (err) {
        console.error('Error previewing players import:', err)
        throw err
      } finally {
        this.loading = false
      }
    },

    // Sube un Excel (APELLIDO1 | APELLIDO2 | NOMBRE | CURP | FECHA_DE_NACIMIENTO | EQUIPO, todas las hojas); crea o actualiza por CURP
    async importFile(file, options = {}) {
      this.loading = true
      try {
        const formData = new FormData()
        formData.append('file', file)
        appendImportOptions(formData, options)
        const response = await axiosClient.post('/players/import', formData)
        await this.fetchPlayers()
        return response.data
      } catch (err) {
        console.error('Error importing players:', err)
        throw err
      } finally {
        this.loading = false
      }
    }
  }
})