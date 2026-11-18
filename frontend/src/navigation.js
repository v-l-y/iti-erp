export const navigationGroups = [
  {
    label: 'Workspace',
    items: [
      { path: '/app', label: 'Overview', icon: 'pi pi-home' },
    ],
  },
  {
    label: 'Institute setup',
    items: [
      { path: '/app/institute', label: 'Institute profile', icon: 'pi pi-building' },
      { path: '/app/cts-trades', label: 'CTS trade catalog', icon: 'pi pi-book' },
      { path: '/app/trade-units', label: 'Trade units', icon: 'pi pi-objects-column' },
      { path: '/app/itsu', label: 'ITSU register', icon: 'pi pi-sitemap' },
      { path: '/app/batches', label: 'Batches', icon: 'pi pi-calendar' },
    ],
  },
  {
    label: 'Academic operations',
    items: [
      { path: '/app/admissions', label: 'Admissions', icon: 'pi pi-user-plus' },
      { path: '/app/examinations', label: 'Exams & certificates', icon: 'pi pi-graduation-cap' },
    ],
  },
  {
    label: 'Finance & access',
    items: [
      { path: '/app/fees', label: 'Fee management', icon: 'pi pi-wallet' },
      { path: '/app/authentication', label: 'Users & permissions', icon: 'pi pi-shield' },
    ],
  },
]
export const navigation = navigationGroups.flatMap(group => group.items)
