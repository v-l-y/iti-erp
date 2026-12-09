# ITI ERP — UI/UX Audit Report

**Date:** 2026-12-09  
**Version:** 1.0  
**Auditor:** Senior UI/UX Designer & Vue 3/PrimeVue 4 Engineer

---

## Executive Summary

The ITI ERP application has a functional foundation with PrimeVue 4 Aura theme, but suffers from significant UI/UX inconsistencies due to accumulated CSS definitions, mixed design patterns, and lack of a unified design system. All automated tests pass (26/26), but visual and interaction quality varies across modules.

**Overall UI/UX Grade: C+** — Functional but inconsistent; needs systematic design system implementation.

---

## Critical Issues Found

### 1. Design System Chaos (Severity: HIGH)
**File:** `styles.css` (559 lines with 4+ conflicting theme definitions)

- **4 separate theme blocks** overriding each other:
  - Lines 1-133: Original custom theme (dark sidebar, light content)
  - Lines 134-215: "Desktop ERP frame" theme 
  - Lines 216-323: "Windows 11 inspired" theme with radial gradient
  - Lines 324-452: Additional Windows 11 overrides
- **Duplicate CSS custom properties** for same tokens
- **Conflicting font families**: Inter, "Segoe UI", system-ui all competing
- **Inconsistent spacing scales**: 8px, 10px, 12px, 14px, 16px, 18px all used randomly
- **Border radius chaos**: 4px, 5px, 6px, 7px, 8px, 9px, 12px, 13px all used
- **Shadow inconsistencies**: 4 different shadow systems

### 2. Sidebar & Navigation Inconsistencies (Severity: HIGH)
- **Width varies**: 252px, 238px, 248px, 218px across breakpoints
- **Background colors**: #10233d, #18324f, #f7f8fa (light/dark confusion)
- **Active state**: 3 different implementations (background, border-left, box-shadow)
- **Icon colors**: #afc0d5, #9eb5d1, #555, var(--win-accent)
- **Section headers**: Different padding, margins, colors
- **Mobile behavior**: Multiple conflicting fixed/floating implementations

### 3. Form Field Inconsistencies (Severity: HIGH)
- **Input heights**: 31px, 34px, 39px, 43px (4 different standards)
- **Label styles**: Font weights 650, 670, 700; sizes .72rem, .75rem, .79rem, .82rem
- **Focus rings**: 2px, 3px outline; different colors (#82b9ff, #0067c0, rgb(0 120 212 / .28))
- **Field grouping**: Some use `.form-grid`, others `.details-form`, others custom grids
- **Required indicators**: Sometimes `.required` class, sometimes inline asterisk
- **Validation states**: Border colors vary (#c84545, var(--red-500), etc.)

### 4. Table/Data Grid Inconsistencies (Severity: MEDIUM)
- **Header heights**: 34px, different padding
- **Row heights**: No consistent standard
- **Column counts**: Some tables show 7 columns, others auto-detect
- **Action buttons**: Some inline, some in menus, some in dedicated columns
- **Empty states**: 3 different implementations
- **Sorting/filtering**: Inconsistent UI patterns

### 5. Modal/Dialog Issues (Severity: MEDIUM)
- **Sizes**: min(720px, 95vw), min(100%,410px), various fixed widths
- **Action placement**: Some sticky bottom, some inline, some in footer
- **No consistent error summary** at top of forms
- **Backdrop styles**: Some blur, some solid, some none

### 6. Color & Token Misuse (Severity: MEDIUM)
- **Hardcoded colors** throughout instead of semantic tokens
- **Status colors** defined in multiple places (Vue components + CSS)
- **Mixed approaches**: Some use `var(--primary-color)`, others `#1556a6`, others `#0078d4`
- **Windows 11 accent** (#0067c0) conflicts with PrimeVue primary (#1556a6)

### 7. Responsive Breakpoint Conflicts (Severity: MEDIUM)
- **Breakpoints**: 1100px, 850px, 760px, 768px, 700px, 650px, 560px, 480px, 320px
- **9 different breakpoints** with overlapping media queries
- **Sidebar behavior**: Different implementations at different breakpoints

### 8. Typography Chaos (Severity: MEDIUM)
- **Font families**: Inter, "Segoe UI", "Segoe UI Variable", Arial, system-ui
- **Font sizes**: 14+ different sizes used inconsistently
- **Font weights**: 400, 500, 600, 650, 670, 700, 750, 800
- **Line heights**: Rarely specified, inconsistent

---

## Module-Specific Issues

### Dashboard (HomeView.vue)
- ✅ Good metric card design with hover effects
- ⚠️ Custom CSS instead of PrimeVue components
- ⚠️ Hardcoded color classes (metric-primary, metric-success, etc.)
- ⚠️ Funnel chart uses inline styles for bar width
- ⚠️ Portal status dots use inline CSS variables

### Institute Profile (InstituteView.vue)
- ✅ Clean read-only view with edit dialog
- ⚠️ Custom form instead of RecordDraft for main view
- ⚠️ MIS code field readonly but not visually distinct

### Trade Units / ITSU
- ✅ Good use of RecordDraft
- ✅ Row actions with proper permissions
- ⚠️ Column labels inconsistent (some use columnLabels, some don't)

### Batch Management (BatchView.vue)
- ✅ Excellent section grouping (Academic Intake / Batch)
- ✅ Good form context hints
- ✅ Custom DataTable for course years with row grouping
- ⚠️ Custom DataTable bypasses RecordDraft patterns

### Admission (AdmissionView.vue)
- ⚠️ Massive 650+ line file with embedded validation logic
- ⚠️ 9-section form but no visual progress indicator
- ⚠️ Complex validation in component rather than shared composable
- ✅ Good field grouping with `group` property
- ⚠️ APAAR consent fields conditionally hidden but no visual grouping

### Fee Management (FeeManagementView.vue)
- ⚠️ 57 sections in single definition — too many
- ⚠️ Complex nested conditional fields (waivers, refunds, reversals)
- ⚠️ Payment allocation logic embedded in component
- ⚠️ Cash drawer workflow spread across multiple sections

### Examination & Certificate
- Need to review

### Student Portal
- ✅ Good tabbed layout
- ✅ Clean metric cards
- ⚠️ Duplicate `getStatusColor` function (also in HomeView)

---

## Component-Level Issues

### RecordDraft.vue (Core Component)
- **700+ lines** — too large, does too much
- **Mixed responsibilities**: List, form, details, actions, search, paging
- **Complex state management** with 30+ refs
- **Section menu** lacks keyboard navigation
- **Detail view** renders as nested tables
- **Action dialogs** have inconsistent sizing

### AppShell.vue
- **Dual shell support** (desktop + preview) adds complexity
- **Mobile sidebar** has multiple conflicting implementations
- **Institute picker** and name display duplicated logic

---

## Recommended Improvements Priority

### Phase 1: Design System Foundation (Week 1)
1. **Consolidate styles.css** — Single source of truth for all tokens
2. **Define design tokens** — Colors, spacing, typography, shadows, border-radius
3. **Create CSS custom property system** — Map to PrimeVue Aura tokens
4. **Remove Windows 11 theme** — Stick to PrimeVue Aura with custom preset

### Phase 2: Layout & Navigation (Week 1-2)
5. **Unify sidebar** — Single implementation with CSS custom properties
6. **Standardize topbar** — Consistent height, spacing, components
7. **Fix mobile navigation** — Single drawer implementation
8. **Unify breadcrumb/page title** — Consistent pattern

### Phase 3: Form & Input Standards (Week 2)
9. **Standardize input heights** — 40px base, 36px compact
10. **Unify label styles** — Single label component
11. **Consistent focus rings** — PrimeVue focus + custom accent
11. **Standardize validation states** — Error/success/warning
12. **Create field wrapper component** — Label + input + hint + error

### Phase 4: Table & Data Standards (Week 2-3)
13. **Standardize table density** — Compact/normal/relaxed
14. **Unify action patterns** — Menu vs inline vs column
15. **Consistent empty states** — Illustration + message + action
16. **Standardize pagination** — Page size selector, total count

### Phase 5: Modal & Dialog Standards (Week 3)
17. **Standard modal sizes** — sm(400px), md(600px), lg(800px), xl(1000px)
18. **Sticky action bars** — All forms have sticky submit/cancel
18. **Error summary** — Top of form for validation errors
19. **Consistent close behavior** — ESC, backdrop click, X button

### Phase 6: Module Polish (Week 3-4)
20. **Dashboard** — Use PrimeVue Card/Chart components
21. **Admission form** — Add progress stepper, split validation
22. **Fee Management** — Split into sub-modules
23. **Student Portal** — Extract shared status color composable

---

## Files to Modify

### Core Design System
- `frontend/src/styles.css` — **Complete rewrite** (559 → ~200 lines)
- `frontend/src/main.js` — Update PrimeVue preset
- `frontend/tailwind.config.js` — If using Tailwind (not currently)

### Layout Components
- `frontend/src/components/AppShell.vue` — Unify sidebar/topbar
- `frontend/src/navigation.js` — No changes needed (structure is good)

### Core Components
- `frontend/src/components/RecordDraft.vue` — Refactor into smaller components
- `frontend/src/lib/fields.js` — Standardize field definitions
- `frontend/src/lib/admissionPrint.js` — No UI changes needed

### Views (Priority Order)
1. `frontend/src/views/HomeView.vue` — Dashboard redesign
2. `frontend/src/views/AdmissionView.vue` — Split, add stepper
3. `frontend/src/views/FeeManagementView.vue` — Split sections
4. `frontend/src/views/BatchView.vue` — Standardize custom DataTable
5. `frontend/src/views/InstituteView.vue` — Use RecordDraft
6. `frontend/src/views/StudentPortalView.vue` — Extract shared composables
7. `frontend/src/views/AuthenticationView.vue` — Review
8. `frontend/src/views/ExaminationView.vue` — Review
9. `frontend/src/views/*ReportView.vue` — Review

### Composables (New)
- `frontend/src/composables/useDesignTokens.js`
- `frontend/src/composables/useStatusColor.js`
- `frontend/src/composables/useFormField.js`
- `frontend/src/composables/useModal.js`

---

## Testing Strategy

1. **Visual Regression** — Playwright screenshots at 1920px, 1366px, 768px, 390px
2. **Interaction Tests** — All existing e2e tests must pass
3. **Accessibility** — axe-core integration in CI
4. **Performance** — Lighthouse scores > 90

---

## Success Criteria

- [ ] Single design system file (< 250 lines)
- [ ] All views use consistent spacing/typography/color tokens
- [ ] All forms have 40px input height, consistent labels, focus rings
- [ ] All tables use standard density, action patterns
- [ ] All modals use standard sizes, sticky actions
- [ ] No hardcoded colors in Vue components
- [ ] Responsive at 1920/1366/768/390px
- [ ] All 26 e2e tests pass
- [ ] No console errors in browser
- [ ] Lighthouse accessibility > 95