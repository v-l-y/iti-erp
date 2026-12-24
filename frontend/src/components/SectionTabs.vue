<script setup>
// The one way to switch between the sections of a page. Every section stays visible: the tabs wrap instead of scrolling.
defineProps({
  tabs: { type: Array, required: true }, // [{ id, label }]
  label: { type: String, default: undefined },
})
const active = defineModel({ type: String, default: '' })
</script>

<template>
  <Tabs v-if="tabs.length > 1" v-model:value="active">
    <TabList :aria-label="label" :pt="{ tabList: { class: 'flex-wrap' }, activeBar: { class: 'hidden' } }">
      <Tab v-for="tab in tabs" :key="tab.id" :value="tab.id" class="section-button">{{ tab.label }}</Tab>
    </TabList>
  </Tabs>
</template>
