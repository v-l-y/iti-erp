<script setup>
// A date box that reads DD/MM/YYYY for everyone; the browser's own date box follows the browser's language.
import { computed } from 'vue'
import { isoDate, pickerDate } from '../lib/datetime'

const value = defineModel({ type: String, default: '' }) // YYYY-MM-DD, or empty
const picked = computed({ get: () => pickerDate(value.value), set: date => { value.value = isoDate(date) } })
</script>

<template>
  <DatePicker v-model="picked" date-format="dd/mm/yy" placeholder="DD/MM/YYYY" show-icon />
</template>
