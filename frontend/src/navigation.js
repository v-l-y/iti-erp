export const workflowNavigation = [
  { path:'/app/institute', label:'Institute', icon:'pi pi-building', permission:'institute.view', firstSetup:true },
  { path:'/app/trade-units', label:'Trade Unit', permission:'institute.view', icon:'pi pi-objects-column' },
  { path:'/app/itsu', label:'ITSU', permission:'institute.view', icon:'pi pi-sitemap' },
  { path:'/app/batches?tab=intakes', label:'Academic Intake', permission:'institute.view', icon:'pi pi-calendar', tabs:['sessions','intakes','calendarHistory'] },
  { path:'/app/batches?tab=batches', label:'Batch', permission:'institute.view', icon:'pi pi-th-large', tabs:['batches','availability','courseYears','courseYearHistory'] },
  { path:'/app/admissions?tab=application', label:'Admission', permission:'admission.view', icon:'pi pi-user-plus', tabs:['application','resubmit','portal','verification'] },
  { path:'/app/admissions?tab=enrollment', label:'Enrollment', permission:'admission.view', icon:'pi pi-users', tabs:['enrollment','enrollmentStatus'] },
  { path:'/app/fees?tab=accounts', label:'Fees', permission:'fees.view', icon:'pi pi-wallet' },
  { path:'/app/examinations?tab=attempts', label:'Exam', permission:'examination.view', icon:'pi pi-graduation-cap', tabs:['attempts'] },
  { path:'/app/examinations?tab=certificates', label:'Certificate', permission:'examination.view', icon:'pi pi-verified', tabs:['certificates'] },
]

export const reportsNavigation = [
  { path:'/app/fee-report', label:'Fee Report', permission:'fees.view', icon:'pi pi-chart-bar' },
  { path:'/app/academic-report', label:'Academic Report', permission:'institute.view', icon:'pi pi-chart-line' },
  { path:'/app/admission-report', label:'Admission Report', permission:'admission.view', icon:'pi pi-chart-pie' },
  { path:'/app/audit-report', label:'Audit Report', permission:'institute.view', icon:'pi pi-shield' },
  { path:'/app/bulk-operations', label:'Bulk Operations', permission:'admission.manage', icon:'pi pi-upload' },
]

export const studentNavigation = [
  { path:'/app/student-portal', label:'My Dashboard', icon:'pi pi-home', permission:'student.profile.view' },
  { path:'/app/student-portal?tab=admission', label:'My Admission', icon:'pi pi-id-card', permission:'student.admission.view' },
  { path:'/app/student-portal?tab=fees', label:'My Fees', icon:'pi pi-wallet', permission:'student.fee_account.view' },
  { path:'/app/student-portal?tab=exams', label:'Exam Results', icon:'pi pi-graduation-cap', permission:'student.exam_results.view' },
  { path:'/app/student-portal?tab=certificates', label:'Certificates', icon:'pi pi-verified', permission:'student.certificate.view' },
  { path:'/app/student-portal?tab=payments', label:'Payment History', icon:'pi pi-history', permission:'student.payment_history.view' },
]

export const navigationGroups = [
  {label:'Workspace',items:[{path:'/app',label:'Overview',icon:'pi pi-home'}]},
  {label:'Institute workflow',items:workflowNavigation},
  {label:'Reports & tools',items:reportsNavigation},
  {label:'Student Portal',items:studentNavigation},
  {label:'Access',items:[{path:'/app/authentication',label:'Users & permissions', permission:'users.manage',icon:'pi pi-shield'}]},
]
export const navigation = navigationGroups.flatMap(group => group.items)
export function currentNavigation(route) {
  const path = route.path.replace(/^\/ui(?=\/|$)/,'/app').replace(/(.)\/$/,'$1')
  const defaults = {'/app/batches':'intakes','/app/admissions':'application','/app/examinations':'attempts','/app/student-portal':'dashboard'}
  const tab = String(route.query.tab || defaults[path] || '')
  return navigation.find(item => item.path.split('?')[0] === path && (!item.tabs || item.tabs.includes(tab)))
}
