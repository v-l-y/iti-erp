<script setup>
import { can } from '../lib/session'
import RecordDraft from '../components/RecordDraft.vue'
import LoadingState from '../components/LoadingState.vue'
import { field, select } from '../lib/fields'
import { codeLabel, courseSession, sessionLabel } from '../lib/labels'
import { formatDetail } from '../lib/recordText'

// The global calendar is maintained by a trusted operator; institutes consume it.
function eligibleIntakes(values, references) {
  const itsu = references.itsu_register_id?.find(item => Number(item.value) === Number(values.itsu_register_id))
  const duration = Number(itsu?.source?.duration_months)
  const shift = Number(itsu?.source?.shift_number)
  if (!duration) return []
  const patterns = duration <= 6 ? ['BATCH_I', 'BATCH_II'] : ['REGULAR']
  return (references.academic_intake_id || []).filter(({ source }) => {
    const allowedShifts = source.training_pattern === 'BATCH_II' ? [6, 7, 8] : [1, 2, 3]
    return source.status === 'ACTIVE' && patterns.includes(source.training_pattern) && allowedShifts.includes(shift)
  })
}

const instituteEndpoint = (id, resource) => id ? `/api/institutes/${id}/${resource}` : null
// Seat counts need the admission.view grant; without it the register shows only the sanctioned seats.
const seatColumns = can('admission.view') ? ['occupied_seats'] : ['seat_capacity']
const definition = {
  writePermission: 'batch.manage',
  title: 'Batches',
  sectionGroups: [
    {title:'Academic Intake',subtitle:'View the shared admission sessions and training calendars.',ids:['sessions','intakes','calendarHistory']},
    {title:'Batch',subtitle:'Create a batch from an active ITSU and compatible intake. Course-year dates are created with the batch and can be adjusted here.',ids:['batches','courseYears','courseYearHistory']},
  ],
  subtitle: 'Use the shared DGT calendar to create institute batches and manage course-year dates.',
  readiness: 'Academic Intake, batch and course-year workflow',
  sections: [
    {
      id: 'sessions', label: 'Academic Sessions', title: 'Academic Session Master',
      description: 'Shared academic session year and official SIDH session code. Maintained by the trusted operator.',
      endpoint: id => instituteEndpoint(id, 'academic-sessions'), readOnly: true,
      columns: ['session_year', 'session_code'],
      columnLabels: {session_year: 'Academic Session', session_code: 'SIDH session number'}, fields: [],
    },
    {
      id: 'intakes', label: 'Academic Intake Master', title: 'Shared DGT Calendar',
      description: 'Shared calendar reference. Choose an active compatible intake when creating a batch.',
      endpoint: id => instituteEndpoint(id, 'academic-intakes'),
      readOnly: true,
      columnWidths: { training_pattern_label: '9rem', source_order_reference: '16rem' },
      columnLabels: {dgt_session:'Academic Session', dgt_session_code:'SIDH session number', training_pattern_label:'Training Pattern'},
      columns: ['dgt_session', 'dgt_session_code', 'training_pattern_label', 'admission_start_date', 'admission_end_date', 'training_start_date', 'training_period_end_date', 'expected_aitt_period', 'status', 'source_order_reference'],
      fields: [],
    },
    {
      id: 'calendarHistory', label: 'Official Calendar History', title: 'DGT Calendar Amendments',
      description: 'Read-only audit of official admission and training date revisions to the shared calendar.',
      endpoint: id => instituteEndpoint(id, 'academic-intake-date-history'),
      readOnly: true,
      columns: ['dgt_session', 'training_pattern_label', 'previous_admission_end_date', 'new_admission_end_date', 'previous_training_start_date', 'previous_training_period_end_date', 'new_training_start_date', 'new_training_period_end_date', 'previous_source_order_reference', 'new_source_order_reference', 'change_reason', 'changed_by', 'changed_at'],
      fields: [],
    },
    {
      id: 'batches', createLabel: 'Create batch', formTitle: 'Create batch', label: 'Batch Register', title: 'Institute Batches',
      description: 'Select an active affiliated ITSU and compatible Active Academic Intake. Batch code and Course Year plans are created automatically. Code = DGT trade code – Unit – Shift – Session (–I/–II for 6-month batches).',
      emptyHint: 'Create a batch for each affiliated ITSU and active intake you will admit trainees to.',
      endpoint: id => instituteEndpoint(id, 'batches'),
      columns: ['batch_code', 'trade_name', 'unit_number', 'shift_name', ...seatColumns, 'status', 'dgt_session', 'admission_status'],
      columnLabels: {trade_name:'Trade',shift_name:'Shift',unit_number:'Unit',dgt_session:'Course session',seat_capacity:'Seats',occupied_seats:'Seats Filled',admission_status:'Admission Status',status:'Batch Status'},
      cellValue: (row, column) => column === 'dgt_session' ? courseSession(row.dgt_session, row.duration_months)
        : column === 'occupied_seats' ? `${row.occupied_seats}/${row.seat_capacity}${Number(row.released_seats) ? ` (${row.released_seats} freed by withdrawal)` : ''}` : row[column],
      fields: [
        field('itsu_register_id', 'Trade Unit and Shift (ITSU)', 'select', true, [], 'Choose an active ITSU with confirmed affiliation', false, {
          endpoint: id => instituteEndpoint(id, 'itsu'),
          filter: row => row.status === 'ACTIVE' && row.affiliation_status === 'AFFILIATED' && row.affiliation_order_number && [row.trade_status, row.shift_status].every(status => status === 'ACTIVE'),
          none: 'Add the affiliation order in Trade Unit first',
          label: row => `${row.trade_name} — Unit ${row.unit_number} — ${row.shift_name}`,
        }),
        {
          ...field('academic_intake_id', 'Academic Intake', 'select', true, [], 'Choose a compatible Active DGT calendar entry', false, {
            endpoint: id => instituteEndpoint(id, 'academic-intakes'),
            label: row => `Academic session ${sessionLabel(row.dgt_session)} — ${row.training_pattern_label}`,
          }),
          dependentOptions: eligibleIntakes,
          chooseFirst: { field: 'itsu_register_id', message: 'Choose the trade unit and shift first' },
        },
        // Only the Principal (batch.status) may create a batch already active; others create it planned.
        { ...select('status', 'Batch status', ['PLANNED', 'ACTIVE']), defaultValue: 'PLANNED', hidden: () => !can('batch.status') },
      ],
      toPayload: values => ({
        itsu_register_id: Number(values.itsu_register_id),
        academic_intake_id: Number(values.academic_intake_id),
        status: values.status || 'PLANNED',
      }),
      rowActions: [
        { label: 'Activate', icon: 'pi pi-play', permission: 'batch.status', when: row => row.status === 'PLANNED', endpoint: (row, id) => instituteEndpoint(id, `batches/${row.id}/status`), payload: () => ({ status: 'ACTIVE' }) },
        { label: 'Complete', icon: 'pi pi-check', permission: 'batch.status', when: row => row.status === 'ACTIVE', endpoint: (row, id) => instituteEndpoint(id, `batches/${row.id}/status`), payload: () => ({ status: 'COMPLETED' }), confirm: row => `Mark batch ${row.batch_code} completed? This cannot be undone.` },
        { label: 'Cancel batch', icon: 'pi pi-times', danger: true, permission: 'batch.status', when: row => ['PLANNED', 'ACTIVE'].includes(row.status), endpoint: (row, id) => instituteEndpoint(id, `batches/${row.id}/status`), payload: () => ({ status: 'CANCELLED' }), confirm: row => `Cancel batch ${row.batch_code}? This cannot be undone.` },
      ],
    },
    {
      id: 'courseYears', searchableSlot: true, label: 'Course Year Plans', title: 'Batch Course Year Plans',
      description: 'One admission covers the full course. Manage First/Second Year dates within the original batch; no new admission is needed for Second Year.',
      endpoint: id => instituteEndpoint(id, 'course-years'),
      noCreate: true, formTitle: 'Update training dates',
      columns: ['batch_code', 'course_year', 'training_session_year', 'training_start_date', 'expected_end_date', 'planning_status'],
      // The search matches the session and dates as the table shows them.
      cellValue: (row, column) => column === 'training_session_year' && row[column] ? sessionLabel(row[column]) : formatDetail(column, row[column]),
      fields: [
        field('course_year_id', 'Batch Course Year', 'select', true, [], 'Choose the course-year plan', false, {
          endpoint: id => instituteEndpoint(id, 'course-years'),
          label: row => `${row.batch_code} — Year ${row.course_year}`,
        }),
        field('training_start_date', 'Training Start Date', 'date'),
        field('expected_end_date', 'Expected End Date', 'date'),
        select('planning_status', 'Planning Status', ['PLANNED', 'CONFIRMED', 'COMPLETED'], true),
        field('change_reason', 'Reason for Change', 'text', true, [], 'Required audit explanation'),
      ],
      submitEndpoint: (values, id) => instituteEndpoint(id, `course-years/${Number(values.course_year_id)}/dates`),
      toPayload: ({ course_year_id, ...values }) => ({
        ...values,
        training_start_date: values.training_start_date || null,
        expected_end_date: values.expected_end_date || null,
      }),
      validate: values => ({
        training_start_date: Boolean(values.training_start_date) !== Boolean(values.expected_end_date)
          ? 'Enter both dates or leave both blank.'
          : !values.training_start_date && values.planning_status !== 'PLANNED'
            ? 'Confirmed or completed plans need both dates.' : '',
      }),
      rowActions: [{
        label: 'Update training dates', icon: 'pi pi-pencil', permission: 'batch.manage',
        openForm: row => ({
          course_year_id: row.id,
          training_start_date: row.training_start_date || '',
          expected_end_date: row.expected_end_date || '',
          planning_status: row.planning_status,
        }),
      }],
    },
    {
      id: 'courseYearHistory', label: 'Course Year Date History', title: 'Institute Training Date History',
      description: 'Read-only audit showing the previous and new course-year dates, status, reason and operator.',
      endpoint: id => instituteEndpoint(id, 'course-year-date-history'),
      readOnly: true,
      emptyHint: 'Changes to training dates appear here.',
      columns: ['batch_code', 'course_year', 'change_source', 'previous_training_calendar', 'new_training_calendar', 'previous_training_start_date', 'previous_expected_end_date', 'new_training_start_date', 'new_expected_end_date', 'previous_planning_status', 'new_planning_status', 'change_reason', 'changed_by', 'changed_at'],
      columnLabels: { change_source: 'Change Type', previous_training_calendar: 'Previous Calendar', new_training_calendar: 'New Calendar' },
      cellValue: (row, column) => column === 'change_source' ? ({ MANUAL: 'Manual update', AUTO_CREATE: 'Created with batch', AUTO_LINK: 'Calendar linked', AUTO_DATES: 'Dates initialized' }[row[column]] || row[column])
        : String(column).endsWith('_calendar') && row[column] ? String(row[column]).replace(/^(\d{4}) (\w+)$/, (_, year, pattern) => `${sessionLabel(year)} ${codeLabel(pattern)}`) : row[column],
      fields: [],
    },
  ],
}
</script>

<template>
  <RecordDraft :definition="definition">
    <template #courseYears="{ records, loading, searching, openForm }">
      <LoadingState v-if="loading && !records.length && !searching" class="records-loading" />
      <DataTable v-else :value="records" :loading="loading" row-group-mode="subheader" group-rows-by="batch_code">
        <template #groupheader="{ data }"><div class="flex flex-column gap-1"><strong>{{ data.trade_name }} · Unit {{ data.unit_number }} · {{ data.shift_name }}</strong><span>{{ data.duration_months }} months · Course session {{ courseSession(data.dgt_session, data.duration_months) }} · Batch {{ data.batch_code }}</span></div></template>
        <Column header="Course Year"><template #body="{ data }">{{ data.course_year === 1 || Number(data.course_year) === 1 ? 'First Year' : 'Second Year' }}</template></Column>
        <Column field="training_session_year" header="Academic Session"><template #body="{ data }">{{ data.training_session_year ? sessionLabel(data.training_session_year) : 'Calendar pending' }}</template></Column>
        <Column header="Training Start" class="white-space-nowrap"><template #body="{ data }">{{ data.training_start_date ? formatDetail('training_start_date', data.training_start_date) : 'Dates pending' }}</template></Column>
        <Column header="Training End" class="white-space-nowrap"><template #body="{ data }">{{ data.expected_end_date ? formatDetail('expected_end_date', data.expected_end_date) : 'Dates pending' }}</template></Column>
        <Column header="Status"><template #body="{ data }">{{ {PLANNED:'Planned',CONFIRMED:'Dates confirmed',COMPLETED:'Completed'}[data.planning_status] || data.planning_status }}</template></Column>
        <Column v-if="can('batch.manage')" header="Actions"><template #body="{ data }"><Button label="Update training dates" icon="pi pi-pencil" size="small" severity="secondary" @click="openForm({course_year_id:data.id,training_start_date:data.training_start_date || '',expected_end_date:data.expected_end_date || '',planning_status:data.planning_status})" /></template></Column>
        <template #empty>{{ searching ? 'No training plans match the search.' : 'No training plans yet. They are created with each batch.' }}</template>
      </DataTable>
    </template>
    <template #form-context="{ section, form, references }">
      <div v-if="section.id === 'batches' && (references.itsu_register_id?.length === 0 || form.itsu_register_id || form.academic_intake_id)" class="surface-100 border-round p-3 mb-3" aria-live="polite">
        <p v-if="references.itsu_register_id?.length === 0" class="m-0" role="status">No eligible ITSU is available. Add the affiliation order in Trade Unit, or check the ITSU affiliation and status. <RouterLink to="/app/itsu">Open ITSU register</RouterLink></p>
        <p v-if="form.itsu_register_id" class="mb-0">Admission capacity: <strong>{{ references.itsu_register_id?.find(item => Number(item.value) === Number(form.itsu_register_id))?.source.unit_strength }}</strong> seats from the CTS trade.</p>
        <template v-for="item in (references.academic_intake_id || []).filter(item => Number(item.value) === Number(form.academic_intake_id))" :key="item.value">
          <p>Academic session: {{ sessionLabel(item.source.dgt_session) }} · SIDH session number: {{ item.source.dgt_session_code }}</p>
          <p>Admission: {{ item.source.admission_start_date || 'Opening unverified' }} to {{ item.source.admission_end_date }}</p>
          <p class="mb-0">Training: {{ item.source.training_start_date }} to {{ item.source.training_period_end_date }}</p>
        </template>
      </div>
    </template>
  </RecordDraft>
</template>
