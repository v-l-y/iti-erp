<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import MessageSettings from '../components/MessageSettings.vue'
import SendSms from '../components/SendSms.vue'
import { can } from '../lib/session'

// Sending, and for the Principal the college's message settings, on one page.
const route = useRoute()
const tabs = computed(() => [
  ...(can('admission.manage') ? [{ id: 'send', label: 'Send', icon: 'pi pi-send' }] : []),
  ...(can('users.manage') ? [{ id: 'settings', label: 'Settings', icon: 'pi pi-cog' }] : []),
])
const activeTab = ref('send')
watch([() => route.query.tab, tabs], ([asked]) => {
  activeTab.value = (tabs.value.find(tab => tab.id === asked) || tabs.value[0])?.id
}, { immediate: true })
</script>

<template>
  <div class="flex flex-column gap-3">
    <div>
      <h1 class="m-0 text-3xl font-bold">Send message</h1>
      <p class="mt-1 mb-0 text-color-secondary">Notices, invitations and other messages to current trainees. Fee reminders are under Fees → Fee reminder.</p>
    </div>
    <Tabs v-if="tabs.length > 1" v-model:value="activeTab">
      <TabList>
        <Tab v-for="tab in tabs" :key="tab.id" :value="tab.id"><i :class="tab.icon" class="mr-2" aria-hidden="true"></i>{{ tab.label }}</Tab>
      </TabList>
    </Tabs>
    <SendSms v-if="activeTab === 'send'" />
    <MessageSettings v-else-if="activeTab === 'settings'" />
  </div>
</template>
