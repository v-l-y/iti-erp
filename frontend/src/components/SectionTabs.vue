<script setup>
// The one way to switch between the sections of a page. Shorter lists stay visible and wrap;
// a long list uses a picker on smaller screens so it does not fill the viewport.
defineProps({
  tabs: { type: Array, required: true }, // [{ id, label }]
  // The accessible name of this tab list: every page gives its own, so no two tab lists share a name.
  label: { type: String, required: true },
})
const active = defineModel({ type: String, default: '' })
</script>

<template>
  <template v-if="tabs.length > 1">
    <!-- A long section list is hard to scan as wrapped tabs on smaller screens: use one picker there. -->
    <div v-if="tabs.length > 8" class="xl:hidden">
      <Select v-model="active" :options="tabs" option-label="label" option-value="id" :aria-label="label" fluid />
    </div>
    <Tabs v-model:value="active" :class="tabs.length > 8 ? 'hidden xl:block' : ''">
      <TabList :pt="{ tabList: { class: 'flex-wrap', 'aria-label': label }, activeBar: { class: 'hidden' } }">
        <Tab v-for="tab in tabs" :key="tab.id" :value="tab.id" class="section-button">{{ tab.label }}</Tab>
      </TabList>
    </Tabs>
  </template>
</template>
