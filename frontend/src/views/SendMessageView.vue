<script setup>
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import MessageHistory from '../components/MessageHistory.vue'
import MessageSettings from '../components/MessageSettings.vue'
import SendMessage from '../components/SendMessage.vue'
import { can } from '../lib/session'

// Sending, for the Principal the college's message settings, and the record of what was sent, on one page.
const route = useRoute()
const router = useRouter()
const tabs = computed(() => [
  ...(can('admission.manage') ? [{ id: 'send', label: 'Send', icon: 'pi pi-send' }] : []),
  ...(can('users.manage') ? [{ id: 'settings', label: 'Settings', icon: 'pi pi-cog' }] : []),
  { id: 'history', label: 'History', icon: 'pi pi-history' },
])
const activeTab = computed(() => (tabs.value.find(tab => tab.id === route.query.tab) || tabs.value[0])?.id)
function pick(id) { router.replace({ query: { ...route.query, tab: id } }) }
</script>

<template>
  <div class="flex flex-column gap-3">
    <div>
      <h1 class="m-0 text-3xl font-bold">Send message</h1>
      <p class="mt-1 mb-0 text-color-secondary">Notices, invitations and other messages to current trainees, by email, WhatsApp or SMS. Fee reminders are under Fees → Fee reminder.</p>
    </div>
    <Tabs v-if="tabs.length > 1" :value="activeTab" @update:value="pick">
      <TabList>
        <Tab v-for="tab in tabs" :key="tab.id" :value="tab.id"><i :class="tab.icon" class="mr-2" aria-hidden="true"></i>{{ tab.label }}</Tab>
      </TabList>
    </Tabs>
    <SendMessage v-if="activeTab === 'send'" />
    <MessageSettings v-else-if="activeTab === 'settings'" />
    <Card v-else><template #content><MessageHistory /></template></Card>
  </div>
</template>
