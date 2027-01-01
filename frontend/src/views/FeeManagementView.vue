<script setup>
import RecordDraft from '../components/RecordDraft.vue'
import FeeReminderDialog from '../components/FeeReminderDialog.vue'
import FeeSessionTable from '../components/FeeSessionTable.vue'
import { field, text, select, date, money, note } from '../lib/fields'
import { can, session } from '../lib/session'
import { formatIst, rupee, waiverWaiting } from '../lib/datetime'
import { concessionLabel, percentError, percentText, waiverCovers, waiverKinds, waiverTerms, waiverYears, yearPayload } from '../lib/waivers'
import { codeLabel, sessionLabel } from '../lib/labels'
import { CATEGORY_LABELS, sessionTable, structureSession } from '../lib/feeSessionTable'
import { ref } from 'vue'
import { apiGet } from '../lib/api'
import { printFeeReceipt } from '../lib/feeReceiptPrint'
import { openPrintTab } from '../lib/printPage'
import { feeReportHtml, printFeeChart, printFeeStatement } from '../lib/feeReportPrint'
const printing=ref(false)
const reminding=ref(false)
// The tab opens on the click itself: a browser blocks a tab opened after waiting for the server.
async function printReport(){
  const tab=window.open('','_blank')
  if(!tab)return window.alert('Allow pop-ups for this site to print the report.')
  tab.opener=null
  printing.value=true
  try{openPrintTab(feeReportHtml(await apiGet(`/api/institutes/${session.activeInstitute.id}/fee-report`),session.activeInstitute,session.user?.username),tab)}
  catch(error){tab.close();window.alert(`The fee report could not be loaded: ${error.message}`)}
  finally{printing.value=false}
}
const methods=['CASH','UPI','BANK_TRANSFER','CARD','CHEQUE','OTHER']
const indiaToday=()=>new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Kolkata'}).format(new Date())
const dateOnly=value=>value instanceof Date?`${value.getFullYear()}-${String(value.getMonth()+1).padStart(2,'0')}-${String(value.getDate()).padStart(2,'0')}`:String(value||'')
// The finished months of the last two years, latest first.
const pastMonths=()=>{const [year,month]=indiaToday().split('-').map(Number);return Array.from({length:24},(_,index)=>{const day=new Date(year,month-2-index,1);return{label:day.toLocaleString('en-IN',{month:'long',year:'numeric'}),value:dateOnly(day).slice(0,7)}})}
// A payment settles the account's outstanding charges oldest first; the split is shown before posting.
const outstandingCharges=options=>(options.charge_id||[]).map(item=>item.source).filter(row=>row&&Number(row.remaining)>0).sort((a,b)=>Number(a.id)-Number(b.id))
// An extra fee (supplementary exam, I-card) can be chosen to be paid before the rest, so that the receipt names it.
const extraCharges=options=>outstandingCharges(options).filter(row=>Number(row.is_extra))
const splitPayment=(amount,options,payFor)=>{let left=Math.round(Number(amount||0)*100);const parts=[];for(const row of outstandingCharges(options).sort((a,b)=>(Number(b.id)===payFor)-(Number(a.id)===payFor))){if(left<=0)break;const take=Math.min(left,Math.round(Number(row.remaining)*100));parts.push({charge_id:Number(row.id),head:row.head_name,amount:take});left-=take}return{parts,left}}
const fromPaise=paise=>rupee(paise/100)
// A part payment needs a new due date when the account has none or its date has passed. A date still to come is the
// Principal's to change, so other staff see it and are not asked for another.
const dueDateOpen=account=>!account?.next_due_date||account.next_due_date<indiaToday()
const fixedDueDate=account=>account&&!dueDateOpen(account)&&!can('fees.sensitive')?`${formatIst(account.next_due_date)} · only the Principal can change it`:''
const paymentSplitText=(values,options)=>{if(!values.student_fee_account_id)return '';const charges=outstandingCharges(options);if(!charges.length)return 'No outstanding charge on this account.';const{parts,left}=splitPayment(values.amount,options,values.pay_for);if(!Number(values.amount))return `Outstanding: ${charges.map(row=>`${row.head_name} ${fromPaise(Math.round(Number(row.remaining)*100))}`).join(' + ')}`;return parts.map(part=>`${part.head} ${fromPaise(part.amount)}`).join(' + ')+(left>0?` (exceeds outstanding by ${fromPaise(left)})`:'')}
// What the institute adds to the DGT fee, shown to the Principal before the structure is used.
const structureTitle=row=>`${row.trade_name} fee, course session ${structureSession(row)}`
const aboveGlobal=row=>{const own=(row.fee_items||[]).filter(item=>!item.is_global);return own.length
  ? `This structure asks ${rupee(own.reduce((sum,item)=>sum+Number(item.amount),0))} above the DGT fee: ${own.map(item=>`${item.head_name} ${rupee(item.amount)}`).join(', ')}. Under DGT Affiliation Norms 2025, para 7.2(vi), charging above the DGT fee can end the affiliation. Activate it?`
  : `Activate "${structureTitle(row)}"? It has only the DGT fee.`}
const additionalItems=row=>(row.fee_items||[]).filter(item=>!item.is_global).map(item=>({fee_head_id:item.fee_head_id,amount:Number(item.amount)}))
// The structure as it will be saved: the global fee of the chosen trade and session, then the additional heads typed so far.
const chosenGlobalFee=(form,references)=>{
  const trade=references.cts_trade_id?.find(item=>Number(item.value)===Number(form.cts_trade_id))?.source
  const fee=trade&&references.session_year?.find(item=>item.source.trade_category===trade.trade_category&&Number(item.source.session_year)===Number(form.session_year))?.source
  return fee?{trade,fee}:null
}
const structurePreview=(form,references)=>{
  const chosen=chosenGlobalFee(form,references)
  if(!chosen)return null
  const heads=(form.items||[]).map(item=>({...references.items?.find(head=>Number(head.value)===Number(item.fee_head_id))?.source,amount:Number(item.amount||0)})).filter(item=>item.head_name)
  return{trade_name:chosen.trade.trade_name,duration_months:chosen.trade.duration_months,trade_category:chosen.trade.trade_category,session_year:Number(form.session_year),fee_items:[...chosen.fee.fee_items,...heads]}
}
const yearFee=(row,column)=>{
  if(column==='session_year')return row.duration_months?structureSession(row):sessionLabel(row.session_year)
  if(column==='trade_category')return CATEGORY_LABELS[row.trade_category]||'Not set'
  const table=sessionTable(row)
  return{first_year:rupee(table.totals[0]),second_year:table.totals.length>1?rupee(table.totals[1]):'—',course_fee:rupee(table.course)}[column]??row[column]
}
// The global fee has no trade: its heads are shown for one year of training.
const globalCell=(row,column)=>{
  const item=row.fee_items.find(fee=>fee.head_code===column)
  return item?rupee(item.amount):column==='year_total'?rupee(sessionTable(row).totals[0]):yearFee(row,column)
}
// Who a concession of the institute is for.
const concessionGroups=[{label:'Given by the staff (brother or sister, whole fee at once, merit)',value:'CHOSEN'},{label:'Girls and women',value:'FEMALE'},{label:'SC and ST',value:'SC_ST'},{label:'BC and EBC (Bihar category)',value:'BC_EBC'},{label:'EWS',value:'EWS'},{label:'Trainees with disability (PwD)',value:'PWD'}]
// An approval asks for a due date only when it leaves a balance without one; `change` is what it adds to the balance.
const needsDueDate = (row, change) => !row.next_due_date && Number(row.balance) + change > 0.004
const deleteDraft={label:'Delete draft',icon:'pi pi-trash',danger:true,permission:'fees.manage',when:row=>row.status==='DRAFT',confirm:row=>`Delete the draft "${structureTitle(row)}" (version ${row.version_no})? This cannot be undone.`,endpoint:(row,id)=>`/api/institutes/${id}/fee-structures/${row.id}/delete`}
const chargeBases=[{label:'Every year',value:'EVERY_YEAR'},{label:'First year only',value:'FIRST_YEAR'}]
const needsReference=row=>['UPI','BANK_TRANSFER'].includes(row.refund_method)&&!row.reference_number
const definition={
  writePermission: 'fees.manage',
 title:'Fees',subtitle:'Set the fee of each trade and session, student charges, collections and accounting history',readiness:'Fee workflows connected · account history available',
 sections:[
  {
    id: 'globalFees', label: 'Global fee (DGT)', title: 'Global fee by trade category and session', readOnly: true, fields: [],
    description: 'DGT’s norm for all States, the same for every institute here, so it cannot be changed here. Amounts are for one year of training. A fee structure takes them by itself.',
    emptyHint: 'The global fee has not been added yet.',
    endpoint: id => id ? `/api/institutes/${id}/fee-global` : null,
    columns: ['session_year', 'trade_category', 'DGT-TRAINING', 'DGT-PRACTICAL', 'DGT-CBT', 'year_total'],
    columnLabels: { session_year: 'Academic session', 'DGT-TRAINING': 'Training fee', 'DGT-PRACTICAL': 'Practical exam fee', 'DGT-CBT': 'CBT exam fee', year_total: 'Total for a year' }, cellValue: globalCell,
  },
  {
    id: 'heads', writePermission: 'fees.sensitive', createLabel: 'New fee head',
    formTitle: values => values.head_id ? 'Edit additional fee head' : 'New additional fee head',
    emptyHint: 'Add a head for each other charge of your institute, for example library fee, I-card fee or supplementary exam fee.',
    label: 'Additional fee heads', title: 'Additional fee heads',
    columns: ['head_code', 'head_name', 'charge_basis', 'description', 'status'], columnLabels: { charge_basis: 'Charged', description: 'What it is for' }, cellValue: (row, column) => (column === 'charge_basis' ? chargeBases.find(item => item.value === row.charge_basis)?.label : row[column]),
    description: 'The institute’s own charges besides the global fee. Amounts are entered in the fee structure of each trade and session, or for one trainee with “Add extra fee” in Student accounts & charges. An inactive head cannot be used in a draft.',
    endpoint: id => id ? `/api/institutes/${id}/fee-heads?scope=additional` : null,
    submitEndpoint: (values, id) => values.head_id ? `/api/institutes/${id}/fee-heads/${values.head_id}/update` : `/api/institutes/${id}/fee-heads`,
    toPayload: ({ head_code, head_name, charge_basis, description, status }) => ({ head_code, head_name, charge_basis, description: description || null, status: status || 'ACTIVE' }),
    rowActions: [
      { label: 'Edit fee head', icon: 'pi pi-pencil', permission: 'fees.sensitive', openForm: row => ({ head_id: row.id, head_code: row.head_code, head_name: row.head_name, charge_basis: row.charge_basis, description: row.description || '', status: row.status }) },
    ],
    fields: [
      { ...text('head_id', 'Fee head'), hidden: true },
      text('head_code', 'Head code', true),
      text('head_name', 'Head name', true),
      { ...select('charge_basis', 'Charged', chargeBases), defaultValue: 'EVERY_YEAR' },
      { ...note('description', 'What this fee is for'), required: true, hint: 'The service the trainee gets for it. DGT Affiliation Norms 2025, para 7.2(vi): charging above the DGT fee can end the affiliation.' },
      { ...field('status', 'Status', 'select', false, ['ACTIVE', 'INACTIVE']), defaultValue: 'ACTIVE', hidden: values => !values.head_id },
    ],
  },
  {
    id: 'structures', createLabel: 'New fee structure',
    formTitle: values => values.structure_id ? 'Edit fee structure draft' : 'New fee structure',
    emptyHint: 'Choose a trade and a session; the global fee comes in by itself. Then activate the structure.',
    label: 'Fee structures', title: 'Fee structures by trade and course session',
    description: 'One structure for each trade and session, for the whole course: the global fee, and the institute’s additional fees if any. Only the latest session of a trade is Active. Earlier ones still apply to trainees of their own session.',
    endpoint: id => id ? `/api/institutes/${id}/fee-structures?scope=session` : null,
    submitEndpoint: (values, id) => values.structure_id ? `/api/institutes/${id}/fee-structures/${values.structure_id}/update` : `/api/institutes/${id}/fee-structures`,
    toPayload: ({ cts_trade_id, session_year, items }) => ({ cts_trade_id: Number(cts_trade_id), session_year: Number(session_year), items: items.map(item => ({ fee_head_id: Number(item.fee_head_id), amount: Number(item.amount).toFixed(2) })) }),
    columns: ['trade_name', 'trade_category', 'session_year', 'first_year', 'second_year', 'course_fee', 'status'], columnLabels: { trade_name: 'Trade', session_year: 'Course session', course_fee: 'Whole course' }, cellValue: yearFee,
    rowActions: [
      { label: 'Fee items', icon: 'pi pi-list', detailsEndpoint: (row, id) => `/api/institutes/${id}/fee-structures`, detailActions: [{ label: 'Print fee structure', icon: 'pi pi-print', when: row => Boolean(row.session_year), run: (rows, row) => printFeeChart(rows.find(item => item.id === row.id) || row, session.activeInstitute, session.user?.username) || window.alert('Allow pop-ups for this site to print the fee structure.') }], detailsTransform: (rows, row) => {
        const s = rows.find(item => item.id === row.id) || row
        return { session_fee: s }
      } },
      { label: 'Next course session', icon: 'pi pi-arrow-up-right', permission: 'fees.manage', when: row => row.next_session_open && row.status !== 'DRAFT', openForm: row => ({ cts_trade_id: row.cts_trade_id, session_year: row.session_year + 1, items: additionalItems(row) }) },
      { label: 'Edit draft', icon: 'pi pi-pencil', permission: 'fees.manage', when: row => row.status === 'DRAFT' && Boolean(row.session_year), openForm: row => ({ structure_id: row.id, cts_trade_id: row.cts_trade_id, session_year: row.session_year, items: additionalItems(row) }) },
      deleteDraft,
      { label: 'Activate', permission: 'fees.approve', icon: 'pi pi-check', confirm: aboveGlobal, when: row => row.status === 'DRAFT' && Boolean(row.session_year), endpoint: (row, id) => `/api/institutes/${id}/fee-structures/${row.id}/activate` },
      { label: 'Withdraw activation', permission: 'fees.approve', icon: 'pi pi-undo', when: row => row.status === 'ACTIVE' && row.not_yet_effective, confirm: row => `Withdraw the activation of "${structureTitle(row)}"? The course session has not started, so it becomes a draft again.`, endpoint: (row, id) => `/api/institutes/${id}/fee-structures/${row.id}/withdraw` },
    ],
    fields: [
      { ...text('structure_id', 'Fee structure'), hidden: true },
      { ...field('cts_trade_id', 'Trade', 'select', true, [], '', false, { endpoint: id => id ? `/api/master/cts-trades?institute_id=${id}&scope=institute` : null, none: 'This institute has no affiliated trade', label: row => row.trade_name }), hidden: values => Boolean(values.structure_id) },
      { ...field('session_year', 'Course session', 'select', true, [], '', false, { endpoint: id => id ? `/api/institutes/${id}/fee-global` : null, none: 'Choose the trade first', label: row => sessionLabel(row.session_year) }), hidden: values => Boolean(values.structure_id),
        dependentOptions: (form, references) => {
          const trade = references.cts_trade_id?.find(item => Number(item.value) === Number(form.cts_trade_id))?.source
          return (references.session_year || []).filter(item => trade && item.source.trade_category === trade.trade_category)
            .map(({ source }) => ({ label: structureSession({ session_year: source.session_year, duration_months: trade.duration_months }), value: source.session_year }))
        } },
      field('items', 'Additional fees of the institute (optional)', 'feeItems', false, [], 'Enter the amount for one year. DGT’s Affiliation Norms 2025, para 7.2(vi), make charging above the normative fee a ground of de-affiliation.', false, { endpoint: id => id ? `/api/institutes/${id}/fee-heads?scope=additional` : null, none: 'Add an additional fee head first', filter: row => row.status === 'ACTIVE', label: row => row.head_name }),
    ],
  },
  {id:'accounts',serverPaging:true,pinFirstColumn:true,writePermission:'fees.assign',createLabel:'Assign fee',formTitle:'Assign fee',emptyHint:'Assign the fee to each enrolled trainee.',columns:['full_name','account_status','balance','next_due_date','application_number','batch_code'],columnLabels:{account_status:'Status',balance:'Course balance'},label:'Student accounts & charges',title:'Assign fee',description:'Choose an approved trainee. The fee of the whole course for the trade and session is added to the account at once.',endpoint:id=>id?`/api/institutes/${id}/fee-accounts`:null,rowActions:[
    // Collections, due dates and reopening work on this same account list; their forms open for the chosen row.
    // A settled account takes no due date (server: DUE_DATE_BALANCE_MISMATCH); one left on it can still be cleared.
    {label:'Record payment',icon:'pi pi-wallet',permission:'fees.manage',section:'payments',when:row=>row.account_status==='OPEN'&&Number(row.balance)>0,openForm:row=>({student_fee_account_id:Number(row.id)})},
    {label:'Add extra fee',icon:'pi pi-plus-circle',permission:'fees.manage',section:'extraFees',when:row=>row.account_status==='OPEN',openForm:row=>({student_fee_account_id:Number(row.id)})},
    {label:'Change due date',icon:'pi pi-calendar',permission:'fees.sensitive',section:'dueDates',when:row=>row.account_status==='OPEN'&&(Number(row.balance)>0||Boolean(row.next_due_date)),openForm:row=>({student_fee_account_id:Number(row.id)})},
    // A trainee who left does not owe a course year that had not started; the Principal takes it off.
    {label:'Remove next year fee',icon:'pi pi-user-minus',permission:'fees.approve',when:row=>Number(row.not_started_fee)>0,
      collectDueDate:row=>!row.next_due_date&&Number(row.balance)-Number(row.not_started_fee)>0,
      endpoint:(row,id)=>`/api/institutes/${id}/fee-accounts/${row.id}/remove-not-started-fee`,
      prompt:{field:'reason',label:'Reason',title:'Remove next year fee',defaultValue:'Left the course before the next year started',
        message:'This trainee has left, and this fee is for a course year that had not started. A payment already made for it becomes credit that you can refund. A waiting waiver request is rejected.',
        context:row=>`${row.full_name} · ${rupee(row.not_started_fee)} will be removed · balance now ${rupee(row.balance)}`}},
    // Staff ask for the same; the Principal decides it in Charge adjustments.
    {label:'Request next year fee removal',icon:'pi pi-user-minus',permission:'fees.manage',when:row=>Number(row.not_started_fee)>0&&!Number(row.removal_requested)&&!can('fees.approve'),
      endpoint:(row,id)=>`/api/institutes/${id}/fee-accounts/${row.id}/remove-not-started-fee/request`,
      prompt:{field:'reason',label:'Reason',title:'Request next year fee removal',defaultValue:'Left the course before the next year started',
        message:'This trainee has left, and this fee is for a course year that had not started. The request goes to the Principal; the fee stays until it is approved.',
        context:row=>`${row.full_name} · ${rupee(row.not_started_fee)} to be removed · balance now ${rupee(row.balance)}`}},
    {label:'Reopen account',icon:'pi pi-replay',permission:'fees.sensitive',section:'reopen',when:row=>row.account_status==='CLOSED',openForm:row=>({account_id:Number(row.id)})},
    {label:'Account receipts',detailsEndpoint:(row,id)=>`/api/institutes/${id}/fee-accounts/${row.id}/receipts`},{
    label:'Close account',when:row=>can('fees.sensitive') && row.account_status==='OPEN' && Number(row.balance)===0 && !row.next_due_date,
    confirm:row=>`Close the settled fee account for ${row.full_name}?`,
    endpoint:(row,id)=>`/api/institutes/${id}/fee-accounts/${row.id}/close`,
  },{label:'Account history',icon:'pi pi-history',detailsEndpoint:(row,id)=>`/api/institutes/${id}/fee-accounts/${row.id}`,detailActions:[{label:'Print statement',icon:'pi pi-print',run:data=>printFeeStatement(data,session.activeInstitute,session.user?.username)||window.alert('Allow pop-ups for this site to print the statement.')}]}],submitEndpoint:(values,id)=>`/api/institutes/${id}/enrollments/${Number(values.enrollment_id)}/fee-account`,deriveValues:(values,refs)=>({enrollment_ended:(()=>{const row=refs.enrollment_id?.find(item=>Number(item.value)===Number(values.enrollment_id))?.source;return Boolean(can('fees.sensitive')&&row&&!['PROVISIONAL','ACTIVE'].includes(row.status))})()}),toPayload:({recovery_reason})=>(recovery_reason?.trim()?{recovery_reason:recovery_reason.trim()}:{}),validate:(values,options)=>{const enrollment=options.enrollment_id?.find(item=>Number(item.value)===Number(values.enrollment_id))?.source;return{recovery_reason:can('fees.sensitive')&&enrollment&&!['PROVISIONAL','ACTIVE'].includes(enrollment.status)&&!values.recovery_reason?.trim()?'Give the reason for assigning the fee after the enrollment ended.':''}},fields:[field('enrollment_id','Trainee without a fee','select',true,[],'Approved trainees whose fee is not assigned yet. An ended enrollment can only be recovered by the Principal.',false,{serverSearch: true, serverQuery: 'fee_account=NOT_ASSIGNED', endpoint:id=>id?`/api/institutes/${id}/enrollments`:null,filter:row=>row.fee_account_status==='NOT_ASSIGNED'&&(can('fees.sensitive')||['PROVISIONAL','ACTIVE'].includes(row.status)),label:row=>`${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code}${['PROVISIONAL','ACTIVE'].includes(row.status)?'':` · ${row.status} (recovery)`}`}),{...note('recovery_reason','Reason for assigning after the enrollment ended'),hidden:(values)=>!values.enrollment_ended,hint:'Required for a withdrawn, cancelled or completed enrollment; kept with the account and audited.'}]},
  {
    id:'reopen',menuHidden:true,serverPaging:true, writePermission:'fees.sensitive', label:'Reopen account', title:'Reopen fee account',
    description:'Select a closed account to make it OPEN again. Enter a next due date only if the closed account still has an outstanding balance; a settled account reopens without one.',
    endpoint:id=>id ? `/api/institutes/${id}/fee-accounts` : null,
    submitEndpoint:(values,id)=>`/api/institutes/${id}/fee-accounts/${values.account_id}/reopen`,
    deriveValues:(values,options)=>{
      const account=options.account_id?.find(item=>Number(item.value)===Number(values.account_id))?.source
      return { reopen_has_balance: Boolean(account&&Number(account.balance)>0) }
    },
    toPayload:(values,options)=>{
      const account=options.account_id?.find(item=>Number(item.value)===Number(values.account_id))?.source
      const hasBalance=Boolean(account&&Number(account.balance)>0)
      return { next_due_date: hasBalance ? (values.next_due_date||null) : null, reason: values.reason }
    },
    validate:(values,options)=>{
      const account=options.account_id?.find(item=>Number(item.value)===Number(values.account_id))?.source
      return { next_due_date: account&&Number(account.balance)>0&&!values.next_due_date ? 'Enter a next due date for the outstanding balance.' : '' }
    },
    fields:[
      field('account_id','Closed account','select',true,[],'',false,{
        serverSearch: true, serverQuery: 'account_status=CLOSED', endpoint:id=>`/api/institutes/${id}/fee-accounts`,
        filter:row=>row.account_status==='CLOSED',
        label:row=>`${row.application_number || '#' + row.id} · ${row.full_name} · balance ${rupee(row.balance)}`,
      }),
      {
        ...date('next_due_date','Next due date'),
        required:values=>Boolean(values.reopen_has_balance),
        hidden:values=>!values.reopen_has_balance,
        hint:'Required only when the closed account still has an outstanding balance.',
      },
      field('reason','Reason','textarea',true),
    ],
  },
  {id:'adjustments',serverPaging:true,writePermission:'fees.manage',createLabel:'New adjustment',formTitle:'New adjustment',label:'Charge adjustments',title:'Charge adjustment requests',columns:['adjustment_number','full_name','adjustment_type','amount','status','reason','requested_by_name','decided_by_name','decision_reason','created_at'],columnWidths:{reason:'14rem'},columnLabels:{full_name:'Trainee',requested_by_name:'Requested by',decided_by_name:'Decided by',decision_reason:'Decision reason'},description:'Request a debit or credit adjustment, then approve or reject pending requests. Credit corrections are checked against the assessed charge amount and can create refundable credit when prior payments exceed the corrected amount.',endpoint:id=>id?`/api/institutes/${id}/fee-adjustments`:null,savedMessage:r=>`Adjustment ${r.adjustment_number} requested for approval.`,toPayload:({fee_account_id,charge_id,adjustment_type,amount,reason})=>({fee_account_id,charge_id,adjustment_type,amount:Number(amount||0).toFixed(2),reason}),rowActions:[{label:'Approve',permission:'fees.approve',icon:'pi pi-check',collectDueDate:row=>needsDueDate(row,(row.adjustment_type==='DEBIT'?1:-1)*Number(row.amount)),when:row=>row.status==='PENDING',endpoint:(row,id)=>`/api/institutes/${id}/fee-adjustments/${row.id}/decision`,payload:()=>({decision:'APPROVED'}),confirm:row=>Number(row.not_started_fee)?`Remove the next year fee of ${row.full_name}, ${rupee(row.amount)}? A payment already made for it becomes credit, and a waiting waiver request is rejected.`:`Approve ${codeLabel(row.adjustment_type).toLowerCase()} adjustment ${row.adjustment_number} of ${rupee(row.amount)} for ${row.full_name}?`},{label:'Reject',permission:'fees.approve',icon:'pi pi-times',when:row=>row.status==='PENDING',endpoint:(row,id)=>`/api/institutes/${id}/fee-adjustments/${row.id}/decision`,payload:()=>({decision:'REJECTED'}),prompt:{field:'decision_reason',label:'Reason for rejecting',title:'Reject request',message:'The request stays in the list as rejected, with this reason.',context:row=>`${row.adjustment_number} · ${row.full_name} · ${rupee(row.amount)}`}}],fields:[field('fee_account_id','Fee account','select',true,[],'Choose the account with the charge',false,{serverSearch: true, endpoint:id=>id?`/api/institutes/${id}/fee-accounts`:null,label:row=>`${row.application_number || '#' + row.id} · ${row.full_name} · ${rupee(row.balance)}`}),{...field('charge_id','Charge','select',true,[],'Choose the charge after selecting the fee account.'),loadOptionsFrom:{accountField:'fee_account_id',includeSettled:true,endpoint:accountId=>`/api/institutes/${session.activeInstitute?.id}/fee-accounts/${accountId}`}},select('adjustment_type','Adjustment type',['DEBIT','CREDIT']),money('amount','Amount (₹)'),field('reason','Reason','textarea',true)]},
  {id:'payments',menuHidden:true,serverPaging:true,emptyHint:'A receipt is added when a payment is recorded.',columns:['receipt_number','full_name','received_amount','status','payment_method','issued_at','payment_reference','receipt_book_number'],columnLabels:{receipt_book_number:'Receipt book no.',received_amount:'Amount'},savedMessage:r=>`Payment ${r.payment_number} posted · receipt ${r.receipt_number}${r.receipt_book_number?` · book ${r.receipt_book_number}`:''} · balance now ${rupee(r.balance)}.`,createLabel:'Record payment',formTitle:'Record payment',saveLabel:'Post payment',requestKeyField:'idempotency_key',label:'Payments & allocations',title:'Record payment',description:'Post one collection, in one receipt, against the outstanding charges of the account: the amount is applied to the oldest charge first, or to the extra fee you choose, and the split is shown before posting. Cash collections require the current user to have an open drawer.',deriveValues:(values,options)=>({has_extra_fee:extraCharges(options).length>0,allocation_split:paymentSplitText(values,options),waiver_waiting:waiverWaiting(options.student_fee_account_id?.find(item=>Number(item.value)===Number(values.student_fee_account_id))?.source),due_date_fixed:fixedDueDate(options.student_fee_account_id?.find(item=>Number(item.value)===Number(values.student_fee_account_id))?.source)}),endpoint:id=>id?`/api/institutes/${id}/fee-receipts`:null,submitEndpoint:(values,id)=>`/api/institutes/${id}/fee-accounts/${Number(values.student_fee_account_id)}/payments`,rowActions:[{label:'Print receipt',icon:'pi pi-print',run:row=>printFeeReceipt(row,session.activeInstitute,session.user?.username)||window.alert('Allow pop-ups for this site to print the receipt.')}],toPayload:({receipt_book_number,amount,payment_method,payment_date,reference_number,next_due_date,due_date_reason,due_date_fixed,pay_for},options)=>({receipt_book_number:receipt_book_number||null,amount:Number(amount||0).toFixed(2),payment_method,payment_date:payment_date||null,reference_number:reference_number||null,next_due_date:due_date_fixed?null:next_due_date||null,due_reason:due_date_reason||null,allocations:splitPayment(amount,options,pay_for).parts.map(part=>({charge_id:part.charge_id,amount:(part.amount/100).toFixed(2)}))}),validate:(values,options)=>{const account=options.student_fee_account_id?.find(item=>Number(item.value)===Number(values.student_fee_account_id))?.source;const amount=Number(values.amount||0);const remaining=Number(account?.balance||0)-amount;const split=splitPayment(values.amount,options);const owed=Math.round(Number(account?.balance||0)*100);return{payment_date:dateOnly(values.payment_date)&&dateOnly(values.payment_date)>indiaToday()?'The payment date cannot be in the future.':'',reference_number:['UPI','BANK_TRANSFER','CARD','CHEQUE'].includes(values.payment_method)&&!String(values.reference_number||'').trim()?'Enter the transaction or cheque number.':'',amount:values.amount&&account&&Math.round(amount*100)>owed?`The amount is more than the total outstanding of the account (${fromPaise(Math.max(0,owed))}).`:values.amount&&values.student_fee_account_id&&split.left>0?'The amount is more than the outstanding charges.':'',next_due_date:account&&amount>0&&remaining>0.004&&!values.next_due_date&&dueDateOpen(account)?'Set the next due date while a balance remains.':account&&amount>0&&remaining<=0&&values.next_due_date?'Clear the due date when this payment settles the balance.':''}},fields:[field('student_fee_account_id','Fee account','select',true,[],'Choose the student account',false,{serverSearch: true, serverQuery: 'account_status=OPEN', endpoint:id=>id?`/api/institutes/${id}/fee-accounts`:null,filter:row=>row.account_status==='OPEN',label:row=>`${row.application_number || '#' + row.id} · ${row.full_name} · balance ${rupee(row.balance)} · due ${row.next_due_date?formatIst(row.next_due_date):'not set'}`}),{...text('receipt_book_number','Receipt book no.'),hint:'Optional cross-reference to the printed receipt book. The ERP receipt number is issued automatically after posting.'},{...field('pay_for','Pay first','select',false,[],'Choose the extra fee to take its money now; the rest of the fee stays due.'),defaultValue:'OLDEST',hidden:values=>!values.has_extra_fee,dependentOptions:(form,references)=>[{label:'Oldest charge',value:'OLDEST'},...extraCharges(references).map(row=>({label:`${row.head_name} · ${rupee(row.remaining)}`,value:Number(row.id)}))]},money('amount','Payment amount (₹)'),select('payment_method','Payment method',methods),{...date('payment_date','Payment date'),hint:"Leave empty to use today's date. It cannot be in the future or before the admission or account opening date."},{...text('reference_number','Transaction reference'),hint:'UPI, bank or card transaction number, or the cheque number. Not needed for cash.'},{...field('charge_id','Outstanding charges','select',false),hidden:()=>true,loadOptionsFrom:{accountField:'student_fee_account_id',endpoint:accountId=>`/api/institutes/${session.activeInstitute?.id}/fee-accounts/${accountId}`}},{...field('waiver_waiting','Waiver waiting','text',false,[],'',true),wide:true,hidden:values=>!values.waiver_waiting},{...field('allocation_split','Applied to','textarea',false,[],'One receipt for the whole amount.',true),rows:2},{...field('due_date_fixed','Due date of the account','text',false,[],'A payment of the whole balance clears it.',true),hidden:values=>!values.due_date_fixed},{...date('next_due_date','Next due date'),hidden:values=>Boolean(values.due_date_fixed),hint:'Needed when some balance remains. Not needed when the fee is paid in full. Empty keeps a recorded date that has not passed.'},{...note('due_date_reason','Due-date update reason'),hidden:values=>!values.next_due_date}]},
  {
    id: 'extraFees', menuHidden: true, serverPaging: true, writePermission: 'fees.manage', createLabel: 'Add extra fee', formTitle: 'Add extra fee', saveLabel: 'Add fee',
    label: 'Add extra fee', title: 'Extra fee of one trainee', description: 'A fee outside the fee structure, for one trainee: supplementary exam, I-card, duplicate certificate. Record the payment afterwards; the receipt and reports name this fee.',
    savedMessage: r => `${r.head_name} of ${rupee(r.amount)} added · balance now ${rupee(r.balance)}. Use Record payment to take the money.`,
    endpoint: id => id ? `/api/institutes/${id}/fee-accounts` : null,
    submitEndpoint: (values, id) => `/api/institutes/${id}/fee-accounts/${Number(values.student_fee_account_id)}/extra-fee`,
    toPayload: ({ fee_head_id, amount, note, next_due_date }) => ({ fee_head_id, amount: Number(amount || 0).toFixed(2), note: note || '', next_due_date: next_due_date || null }),
    fields: [
      field('student_fee_account_id', 'Fee account', 'select', true, [], 'Choose the student account', false, { serverSearch: true, serverQuery: 'account_status=OPEN', endpoint: id => id ? `/api/institutes/${id}/fee-accounts` : null, filter: row => row.account_status === 'OPEN', label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · balance ${rupee(row.balance)} · due ${row.next_due_date ? formatIst(row.next_due_date) : 'not set'}` }),
      field('fee_head_id', 'Fee head', 'select', true, [], 'Not in the list? The Principal adds it under Additional fee heads. Do not use this to charge more than the DGT training fee.', false, { endpoint: id => id ? `/api/institutes/${id}/fee-heads?scope=additional` : null, none: 'The Principal adds it first under Additional fee heads', filter: row => row.status === 'ACTIVE', label: row => row.head_name }),
      money('amount', 'Amount (₹)'),
      { ...text('note', 'Note'), hint: 'Optional, shown with the fee, for example July 2026 exam.' },
      { ...date('next_due_date', 'Due date'), hint: 'Optional. Empty keeps the due date of the account; a fully paid account becomes due today. Only the Principal can change a date already set.' },
    ],
  },
  {id:'dueDates',menuHidden:true,serverPaging:true,writePermission:'fees.sensitive',createLabel:'Change due date',formTitle:'Change due date',label:'Update due date',title:'Change student fee due date',description:'Set or clear the due date for an open account. Previous changes are available in that account’s history.',endpoint:id=>id?`/api/institutes/${id}/fee-accounts`:null,submitEndpoint:(values,id)=>`/api/institutes/${id}/fee-accounts/${Number(values.student_fee_account_id)}/due-date`,toPayload:({student_fee_account_id,next_due_date,reason})=>({next_due_date:next_due_date||null,reason}),fields:[field('student_fee_account_id','Fee account','select',true,[],'Choose an open student account',false,{serverSearch: true, serverQuery: 'account_status=OPEN', endpoint:id=>id?`/api/institutes/${id}/fee-accounts`:null,filter:row=>row.account_status==='OPEN',label:row=>`${row.application_number || '#' + row.id} · ${row.full_name} · balance ${rupee(row.balance)} · due ${row.next_due_date?formatIst(row.next_due_date):'not set'}`}),date('next_due_date','New due date'),field('reason','Reason for change','textarea',true)]},
  {id:'receipts',emptyHint:'A receipt is added when a payment is recorded.',serverPaging:true,columns:['receipt_number','full_name','received_amount','status','payment_method','issued_at','payment_reference','receipt_book_number'],columnLabels:{receipt_book_number:'Receipt book no.',received_amount:'Amount'},label:'Receipts',title:'Receipt register',description:'Receipt snapshots remain available after issue. A reversal voids a receipt without deleting it.',endpoint:id=>id?`/api/institutes/${id}/fee-receipts`:null,readOnly:true,rowActions:[{label:'Print receipt',icon:'pi pi-print',run:row=>printFeeReceipt(row,session.activeInstitute,session.user?.username)||window.alert('Allow pop-ups for this site to print the receipt.')}],fields:[]},
  {
    id: 'concessions', writePermission: 'fees.sensitive', createLabel: 'New concession', formTitle: values => values.concession_id ? 'Edit concession' : 'New concession',
    label: 'Concessions', title: 'Fee concessions of the institute',
    description: 'No DGT or Bihar order sets a concession for private ITIs, so the institute decides its own. When a fee account is opened, a waiver request is made by itself for a girl, SC/ST, BC/EBC, EWS or PwD trainee; if more than one fits, only the highest. It is given on the training fee only, not on the exam fees. The fee goes down only after the Principal approves the request.',
    emptyHint: 'No concession yet. Add one only if your institute gives it.',
    endpoint: id => id ? `/api/institutes/${id}/fee-concessions` : null,
    submitEndpoint: (values, id) => `/api/institutes/${id}/fee-concessions${values.concession_id ? `/${values.concession_id}/update` : ''}`,
    toPayload: v => ({ concession_name: v.concession_name, applies_to: v.applies_to, percent: String(v.percent), course_year: yearPayload(v.course_year), status: v.status || 'ACTIVE' }),
    columns: ['concession_name', 'applies_to', 'percent', 'covers', 'status'], columnLabels: { concession_name: 'Concession', applies_to: 'For', covers: 'Given on' },
    cellValue: (row, column) => column === 'applies_to' ? concessionGroups.find(item => item.value === row.applies_to)?.label : column === 'percent' ? percentText(row.percent) : column === 'covers' ? waiverCovers(row) : row[column],
    rowActions: [{ label: 'Edit concession', icon: 'pi pi-pencil', permission: 'fees.sensitive', openForm: row => ({ concession_id: row.id, concession_name: row.concession_name, applies_to: row.applies_to, percent: Number(row.percent), course_year: String(row.course_year || 'ALL'), status: row.status }) }],
    validate: v => ({ percent: percentError(v.percent) }),
    fields: [
      { ...text('concession_id', 'Concession'), hidden: true },
      text('concession_name', 'Name', true),
      { ...select('applies_to', 'For', concessionGroups), hint: 'A group is read from the admission record. The staff gives the first one from Waivers.' },
      money('percent', 'Percent (%)'),
      { ...select('course_year', 'Course year', waiverYears), defaultValue: 'ALL' },
      { ...field('status', 'Status', 'select', false, ['ACTIVE', 'INACTIVE']), defaultValue: 'ACTIVE', hidden: values => !values.concession_id },
    ],
  },
  {id:'waivers',serverPaging:true,savedMessage:r=>`Waiver ${r.waiver_number} requested for the Principal's approval.`,createLabel:'Request waiver',formTitle:'Request a fee waiver',writePermission:'fees.manage',label:'Waivers',title:'Waiver requests',columns:['waiver_number','full_name','amount','status','covers','reason','requested_by_name','decided_by_name','decision_reason','created_at'],cellValue:(row,column)=>column==='covers'?`${row.concession_name?`${row.concession_name}: `:''}${row.percent?`${percentText(row.percent)} of `:''}${row.percent?waiverCovers(row).toLowerCase():waiverCovers(row)}`:row[column],columnWidths:{covers:'9rem',reason:'14rem'},columnLabels:{covers:'Given on',full_name:'Trainee',requested_by_name:'Requested by',decided_by_name:'Decided by',decision_reason:'Decision reason'},description:'A waiver is given on the training fee only, for the whole course or one course year; the exam fees are always paid. The Principal approves or rejects it from the list; until then the fee stays as in the fee structure. On approval it is split over the unpaid training fee it covers, in proportion to what is unpaid in each year; if the chosen year is already paid, it goes to the other year. A scholarship is paid to the trainee, so it is not a waiver.',endpoint:id=>id?`/api/institutes/${id}/fee-waivers`:null,submitEndpoint:(v,id)=>`/api/institutes/${id}/fee-waivers`,toPayload:v=>({fee_account_id:v.student_fee_account_id,reason:v.reason,...waiverTerms(v)}),rowActions:[{label:'Approve',permission:'fees.approve',icon:'pi pi-check',collectDueDate:row=>needsDueDate(row,-Number(row.amount)),when:row=>row.status==='PENDING',endpoint:(row,id)=>`/api/institutes/${id}/fee-waivers/${row.id}/decision`,payload:()=>({decision:'APPROVED'}),confirm:row=>`Approve waiver ${row.waiver_number} of ${rupee(row.amount)} for ${row.full_name}? Given on: ${waiverCovers(row).toLowerCase()}.${row.course_year?' What is already paid for that year is given on the other year.':''}`},{label:'Reject',permission:'fees.approve',icon:'pi pi-times',when:row=>row.status==='PENDING',endpoint:(row,id)=>`/api/institutes/${id}/fee-waivers/${row.id}/decision`,payload:()=>({decision:'REJECTED'}),prompt:{field:'decision_reason',label:'Reason for rejecting',title:'Reject waiver',message:'The waiver stays in the list as rejected, with this reason.',context:row=>`${row.waiver_number} · ${row.full_name} · ${rupee(row.amount)}`}}],validate:v=>({amount:v.amount!==undefined&&v.amount!==''&&v.amount!==null&&Number(v.amount)<=0?'Enter a waiver amount greater than zero.':'',percent:percentError(v.percent)}),fields:[field('student_fee_account_id','Fee account','select',true,[],'Account that receives the concession',false,{serverSearch: true, serverQuery: 'account_status=OPEN&balance=DUE', endpoint:id=>id?`/api/institutes/${id}/fee-accounts`:null,filter:row=>row.account_status==='OPEN',label:row=>`${row.application_number || '#' + row.id} · ${row.full_name} · balance ${rupee(row.balance)}${Number(row.pending_waiver)>0?` · waiver of ${rupee(row.pending_waiver)} waiting`:''}`}),{...select('waiver_by','Waiver by',waiverKinds),defaultValue:'AMOUNT'},
    {...field('fee_concession_id','Concession','select',true,[],'',false,{endpoint:id=>id?`/api/institutes/${id}/fee-concessions`:null,none:'Add a concession in the Concessions tab first',filter:row=>row.status==='ACTIVE',label:concessionLabel}),hidden:v=>v.waiver_by!=='CONCESSION'},
    {...money('amount','Waiver amount (₹)'),hidden:v=>v.waiver_by!=='AMOUNT',hint:'Up to the unpaid training fee, less any waiver already waiting for approval.'},
    {...money('percent','Percent (%)'),hidden:v=>v.waiver_by!=='PERCENT',hint:'Of the training fee of the course year chosen below, to the nearest rupee.'},
    {...select('course_year','Course year',waiverYears),defaultValue:'ALL',hidden:v=>v.waiver_by==='CONCESSION'},
    field('reason','Reason','textarea',true)]},
  {id:'refunds',serverPaging:true,createLabel:'Request refund',formTitle:'Request refund',columnWidths:{reason:'12rem'},label:'Refunds',title:'Refund requests and payouts',description:'Refund requests are restricted to available net account credit. Review, approve or reject, then pay approved refunds.',columns:['refund_number','full_name','amount','status','refund_method','reference_number','reason','requested_by_name','decided_by_name','decision_reason','cancelled_reason','created_at'],columnLabels:{full_name:'Trainee',requested_by_name:'Requested by',decided_by_name:'Decided by',decision_reason:'Decision reason',refund_method:'Method',reference_number:'Transaction no.',cancelled_reason:'Cancellation reason'},endpoint:id=>id?`/api/institutes/${id}/fee-refunds`:null,savedMessage:r=>`Refund ${r.refund_number} requested for approval.`,toPayload:({fee_account_id,amount,refund_method,reference_number,reason})=>({fee_account_id,amount:Number(amount||0).toFixed(2),refund_method,reference_number:reference_number||null,reason}),rowActions:[{label:'Approve',permission:'fees.approve',icon:'pi pi-check',when:row=>row.status==='PENDING',endpoint:(row,id)=>`/api/institutes/${id}/fee-refunds/${row.id}/approve`,payload:()=>({decision:'APPROVED'}),confirm:row=>`Approve refund ${row.refund_number} of ${rupee(row.amount)} to ${row.full_name}?`},{label:'Reject',permission:'fees.approve',icon:'pi pi-times',when:row=>row.status==='PENDING',endpoint:(row,id)=>`/api/institutes/${id}/fee-refunds/${row.id}/approve`,payload:()=>({decision:'REJECTED'}),prompt:{field:'decision_reason',label:'Reason for rejecting',title:'Reject request',message:'The request stays in the list as rejected, with this reason.',context:row=>`${row.refund_number} · ${row.full_name} · ${rupee(row.amount)}`}},{label:'Cancel',permission:'fees.approve',icon:'pi pi-ban',when:row=>['PENDING','APPROVED'].includes(row.status),endpoint:(row,id)=>`/api/institutes/${id}/fee-refunds/${row.id}/cancel`,prompt:{field:'reason',label:'Cancellation reason',title:'Cancel refund request',message:'The request stays in the list with this reason.',context:row=>`${row.refund_number} · ${row.full_name} · ${rupee(row.amount)}`}},{label:'Pay',permission:'fees.manage',icon:'pi pi-wallet',when:row=>row.status==='APPROVED'&&!needsReference(row),endpoint:(row,id)=>`/api/institutes/${id}/fee-refunds/${row.id}/pay`,confirm:row=>`Record that refund ${row.refund_number} of ${rupee(row.amount)} is paid to ${row.full_name}?`},{label:'Pay',permission:'fees.manage',icon:'pi pi-wallet',when:row=>row.status==='APPROVED'&&needsReference(row),endpoint:(row,id)=>`/api/institutes/${id}/fee-refunds/${row.id}/pay`,prompt:{field:'reference_number',label:'Transaction number',maxLength:100,title:'Pay refund',message:'Send the money first, then enter its UPI or bank transaction number.',context:row=>`${row.refund_number} · ${row.full_name} · ${rupee(row.amount)}`}}],fields:[field('fee_account_id','Fee account','select',true,[],'Choose the account with available credit',false,{serverSearch: true, endpoint:id=>id?`/api/institutes/${id}/fee-accounts`:null,label:row=>`${row.application_number || '#' + row.id} · ${row.full_name} · ${rupee(row.balance)}`}),money('amount','Refund amount (₹)'),select('refund_method','Refund method',['CASH','UPI','BANK_TRANSFER','OTHER']),{...text('reference_number','Transaction number'),hint:'Leave empty if the money is not sent yet. A UPI or bank refund asks for it when it is paid.'},field('reason','Reason','textarea',true)]},
  {id:'reversals',serverPaging:true,createLabel:'Request reversal',formTitle:'Request payment reversal',columnWidths:{reason:'12rem'},label:'Payment reversals',title:'Payment reversal workflow',columns:['reversal_number','full_name','amount','status','reason','requested_by_name','decided_by_name','decision_reason','cancelled_reason','created_at'],columnLabels:{full_name:'Trainee',requested_by_name:'Requested by',decided_by_name:'Decided by',decision_reason:'Decision reason',cancelled_reason:'Cancellation reason'},description:'Request a reversal against a posted payment. An authorized reviewer approves or rejects; approved reversals must then be executed.',endpoint:id=>id?`/api/institutes/${id}/payment-reversals`:null,savedMessage:r=>`Reversal ${r.reversal_number} requested for approval.`,toPayload:({payment_id,reason})=>({payment_id,reason}),rowActions:[{label:'Approve',permission:'fees.approve',icon:'pi pi-check',when:row=>row.status==='PENDING',endpoint:(row,id)=>`/api/institutes/${id}/payment-reversals/${row.id}/decision`,payload:()=>({decision:'APPROVED'}),confirm:row=>`Approve reversal ${row.reversal_number} of the ${rupee(row.amount)} payment of ${row.full_name}?`},{label:'Reject',permission:'fees.approve',icon:'pi pi-times',when:row=>row.status==='PENDING',endpoint:(row,id)=>`/api/institutes/${id}/payment-reversals/${row.id}/decision`,payload:()=>({decision:'REJECTED'}),prompt:{field:'decision_reason',label:'Reason for rejecting',title:'Reject request',message:'The request stays in the list as rejected, with this reason.',context:row=>`${row.reversal_number} · ${row.full_name} · ${rupee(row.amount)}`}},{label:'Cancel',permission:'fees.approve',icon:'pi pi-ban',when:row=>['PENDING','APPROVED'].includes(row.status),endpoint:(row,id)=>`/api/institutes/${id}/payment-reversals/${row.id}/cancel`,prompt:{field:'reason',label:'Cancellation reason',title:'Cancel reversal request',message:'The request stays in the list with this reason.',context:row=>`${row.reversal_number} · ${row.full_name} · ${rupee(row.amount)}`}},{label:'Execute',permission:'fees.manage',icon:'pi pi-bolt',collectDueDate:row=>needsDueDate(row,Number(row.amount)),when:row=>row.status==='APPROVED',endpoint:(row,id)=>`/api/institutes/${id}/payment-reversals/${row.id}/execute`,confirm:row=>`Execute reversal ${row.reversal_number}? The ${rupee(row.amount)} payment of ${row.full_name} is reversed and its receipt becomes void. This cannot be undone.`}],fields:[field('payment_id','Posted payment','select',true,[],'Choose a posted payment to reverse',false,{serverSearch: true, serverQuery: 'status=POSTED', endpoint:id=>id?`/api/institutes/${id}/fee-payments`:null,filter:row=>row.status==='POSTED',label:row=>`${row.application_number || '#' + row.id} · ${row.full_name} · ${row.payment_number} · ${rupee(row.amount)}`}),field('reason','Reason','textarea',true)]},
  {id:'cash',serverPaging:true,emptyHint:'Open your drawer with “Drawer action” before you take cash.',createLabel:'Drawer action',formTitle:'Open, adjust or close drawer',label:'Cash drawer',title:'Drawer sessions and adjustments',description:'Open your cash drawer, post a manual cash adjustment or reconcile and close an open drawer. The server calculates expected cash and difference.',columns:['opened_by_name','opened_at','opening_balance','closed_by_name','closed_at','expected_closing_balance','actual_closing_balance','difference_amount','closing_note','status'],columnLabels:{opened_by_name:'Opened by',closed_by_name:'Closed by',expected_closing_balance:'Expected closing',actual_closing_balance:'Counted closing',difference_amount:'Difference',closing_note:'Reason'},endpoint:id=>id?`/api/institutes/${id}/cash-drawers`:null,submitEndpoint:(values,id)=>`/api/institutes/${id}/cash-drawers/${values.action==='OPEN'?'open':values.action==='CLOSE'?'close':'adjustments'}`,toPayload:values=>values.action==='OPEN'?{opening_balance:Number(values.opening_balance||0).toFixed(2)}:values.action==='CLOSE'?{drawer_id:values.drawer_id,actual_closing_balance:Number(values.actual_closing_balance||0).toFixed(2),closing_note:values.closing_note||null}:{drawer_id:values.adjust_drawer_id,movement_type:values.movement_type,amount:Number(values.movement_amount||0).toFixed(2),reason:values.adjustment_reason},validate:values=>({opening_balance:values.action==='OPEN'&&(values.opening_balance===''||values.opening_balance===null)?'Enter the opening balance.':'',drawer_id:values.action==='CLOSE'&&!values.drawer_id?'Choose an open drawer.':'',adjust_drawer_id:values.action==='ADJUST'&&!values.adjust_drawer_id?'Choose the open drawer to adjust.':'',actual_closing_balance:values.action==='CLOSE'&&(values.actual_closing_balance===''||values.actual_closing_balance===null)?'Enter the counted closing balance.':'',movement_amount:values.action==='ADJUST'&&(!values.movement_amount||Number(values.movement_amount)<=0)?'Enter an adjustment amount greater than zero.':'',adjustment_reason:values.action==='ADJUST'&&!String(values.adjustment_reason||'').trim()?'Enter a reason for the manual adjustment.':values.action==='ADJUST'&&String(values.adjustment_reason).length>255?'Use 255 characters or fewer.':''}),fields:[select('action','Action',()=>['OPEN','CLOSE',...(can('fees.sensitive')?['ADJUST']:[])]),{...money('opening_balance','Opening balance (₹)',false),hidden:v=>v.action!=='OPEN',required:true},{...field('drawer_id','Open drawer','select',false,[],'Drawer to close',false,{endpoint:id=>id?`/api/institutes/${id}/cash-drawers`:null,filter:row=>row.status==='OPEN'&&(Number(row.opened_by)===Number(session.user?.id)||can('fees.approve')),label:row=>`Drawer of ${row.opened_by_name} · opened ${formatIst(row.opened_at)} · ${rupee(row.opening_balance)}`}),hidden:v=>v.action!=='CLOSE',required:true},{...field('adjust_drawer_id','Open drawer to adjust','select',false,[],'Any open drawer of the institute; the adjustment records who posted it.',false,{endpoint:id=>id?`/api/institutes/${id}/cash-drawers?status=OPEN`:null,filter:row=>row.status==='OPEN',label:row=>`Drawer of ${row.opened_by_name} · opened ${formatIst(row.opened_at)} · ${rupee(row.opening_balance)}`}),hidden:v=>v.action!=='ADJUST',required:true},{...money('actual_closing_balance','Counted closing balance (₹)',false),hidden:v=>v.action!=='CLOSE',required:true},{...note('closing_note','Closing note'),hidden:v=>v.action!=='CLOSE',hint:'Needed when the counted cash differs from the expected cash, or when you close another collector’s drawer.'},{...select('movement_type','Adjustment direction',['ADJUSTMENT_IN','ADJUSTMENT_OUT'],false),hidden:v=>v.action!=='ADJUST',required:true},{...money('movement_amount','Adjustment amount (₹)',false),hidden:v=>v.action!=='ADJUST',required:true},{...field('adjustment_reason','Adjustment reason','textarea',false),hidden:v=>v.action!=='ADJUST',required:true}]},
  {id:'cashMovements',emptyHint:'Cash received, paid out and adjusted appears here.',serverPaging:true,label:'Cash movement history',columns:['created_at','movement_type','amount','source_type','reason','created_by_name'],columnLabels:{created_at:'Date',source_type:'For',created_by_name:'Recorded by'},title:'Institute cash movements',description:'Read-only inflows, outflows and manual adjustments with their recorded reasons.',endpoint:id=>id?`/api/institutes/${id}/cash-drawer-movements`:null,readOnly:true,fields:[]},
  {
    id: 'monthClosing', writePermission: 'fees.sensitive', createLabel: 'Close a month', formTitle: 'Close a fee month', saveLabel: 'Close month',
    label: 'Month closing', title: 'Closed fee months', emptyHint: 'No month is closed yet. Close a month after its cash and bank entries are checked.',
    description: 'After a month is closed, no payment can be dated in it or before it. Refunds, reversals and corrections are still possible; they are recorded on the day they are made.',
    columns: ['action', 'closed_to', 'changed_by_name', 'created_at', 'reason'], columnLabels: { action: 'Entry', closed_to: 'Closed up to', changed_by_name: 'Done by', created_at: 'Done on' },
    cellValue: (row, column) => column === 'action' ? (row.action === 'CLOSE' ? 'Closed' : 'Closing taken back') : row[column],
    endpoint: id => id ? `/api/institutes/${id}/fee-month-closings` : null,
    rowActions: [
      { label: 'Take back last closing', permission: 'fees.sensitive', icon: 'pi pi-lock-open', when: row => Boolean(Number(row.is_latest)) && Boolean(row.closed_to), endpoint: (row, id) => `/api/institutes/${id}/fee-month-closings/reopen`,
        prompt: { field: 'reason', label: 'Reason', title: 'Take back the last closing' } },
    ],
    fields: [{ ...select('month', 'Close up to the end of', pastMonths()), hint: 'Check the Collection Register of the month first. Every earlier month is closed with it.' }],
  },
  {id:'ledger',emptyHint:'Charges, payments, waivers and refunds appear here as they are recorded.',serverPaging:true,label:'Fee ledger',title:'Student fee ledger',columns:['full_name','entry_type','debit_amount','credit_amount','posted_at'],description:'Read-only accounting history for charges, payments, waivers, refunds, reversals and adjustments.',endpoint:id=>id?`/api/institutes/${id}/fee-ledger`:null,readOnly:true,fields:[]},
 ],
}
</script>
<template>
  <RecordDraft :definition="definition">
    <template #header-actions>
      <Button v-if="can('fees.view')" label="Print fee report" icon="pi pi-print" severity="secondary" :loading="printing" @click="printReport" />
      <Button v-if="can('fees.manage')" label="Fee reminder" icon="pi pi-envelope" severity="secondary" @click="reminding = true" />
      <FeeReminderDialog v-model:visible="reminding" />
    </template>
    <template #details="{ record }">
      <FeeSessionTable v-if="record.session_fee" :structure="record.session_fee" />
    </template>
    <template #form-context="{ section, form, references, loading }">
      <div v-if="section.id === 'accounts' && !loading" class="surface-100 border-round p-3 mb-3" role="status">
        <p v-if="!(references.enrollment_id || []).length" class="mt-0">Type the trainee's name, SRN or mobile in Enrollment to find an active enrollment without a fee account. If none appears, approve the admission first.</p>
        <p class="mt-0">The fee of the trade and session is applied. If there is none, the account cannot be opened. <RouterLink to="/app/fees?tab=structures">Open fee structures</RouterLink></p>
        <p class="mb-0">SIDH verification and PRN are recorded separately; they do not block opening the fee account.</p>
      </div>
    </template>
    <template #form-summary="{ section, form, references }">
      <FeeSessionTable v-if="section.id === 'structures' && structurePreview(form, references)" :structure="structurePreview(form, references)" />
    </template>
  </RecordDraft>
</template>
