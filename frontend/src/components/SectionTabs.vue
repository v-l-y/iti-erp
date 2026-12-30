<script setup>
// The one way to switch between the sections of a page. Every section stays visible: the tabs wrap instead of scrolling.
// On a phone more than five tabs fill half the screen before the page begins, so there they are one list to choose from.
defineProps({
  tabs: { type: Array, required: true }, // [{ id, label }]
  label: { type: String, default: undefined },
})
const active = defineModel({ type: String, default: '' })
const MOST_PHONE_TABS = 5
</script>

<template>
  <Select v-if="tabs.length > MOST_PHONE_TABS" v-model="active" :options="tabs" option-label="label" option-value="id" :aria-label="label || 'Section of this page'" class="w-full md:hidden" scroll-height="60vh" />
  <Tabs v-if="tabs.length > 1" v-model:value="active" :class="{ 'hidden md:block': tabs.length > MOST_PHONE_TABS }">
    <TabList :aria-label="label" :pt="{ tabList: { class: 'flex-wrap' }, activeBar: { class: 'hidden' } }">
      <Tab v-for="tab in tabs" :key="tab.id" :value="tab.id" class="section-button">{{ tab.label }}</Tab>
    </TabList>
  </Tabs>
</template>
