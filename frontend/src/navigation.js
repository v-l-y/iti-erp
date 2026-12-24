export const workflowNavigation = [
  { path:'/app/institute', label:'Institute', icon:'pi pi-building', permission:'institute.view', firstSetup:true },
  { path:'/app/trade-units', label:'Trade Unit', permission:'institute.view', icon:'pi pi-objects-column' },
  { path:'/app/itsu', label:'ITSU', permission:'institute.view', icon:'pi pi-sitemap' },
  { path:'/app/batches?tab=intakes', label:'Academic Intake', permission:'institute.view', icon:'pi pi-calendar', tabs:['sessions','intakes','calendarHistory'] },
  { path:'/app/batches?tab=batches', label:'Batch', permission:'institute.view', icon:'pi pi-th-large', tabs:['batches','courseYears','courseYearHistory'] },
  { path:'/app/admissions?tab=application', label:'Admission', permission:'admission.view', icon:'pi pi-user-plus', tabs:['application','resubmit','email','portal','verification'] },
  { path:'/app/admissions?tab=enrollment', label:'Enrollment', permission:'admission.view', icon:'pi pi-users', tabs:['enrollment','enrollmentStatus'] },
  { path:'/app/fees?tab=accounts', label:'Fees', permission:'fees.view', icon:'pi pi-wallet' },
  { path:'/app/examinations?tab=attempts', label:'Exam', permission:'examination.view', icon:'pi pi-graduation-cap', tabs:['attempts'] },
  { path:'/app/examinations?tab=certificates', label:'Certificate', permission:'examination.view', icon:'pi pi-verified', tabs:['certificates'] },
]

export const reportsNavigation = [
  { path:'/app/fee-report', label:'Fee Report', permission:'fees.view', icon:'pi pi-chart-bar' },
  { path:'/app/academic-report', label:'Academic Report', permission:'institute.view', icon:'pi pi-chart-line' },
  { path:'/app/admission-report', label:'Admission Report', permission:'admission.view', icon:'pi pi-chart-pie' },
  { path:'/app/audit-report', label:'Audit Report', permission:'users.manage', icon:'pi pi-shield' },
  { path:'/app/bulk-operations', label:'Bulk Operations', permission:['admission.manage', 'fees.manage'], icon:'pi pi-upload' },
  { path:'/app/send-sms', label:'Send SMS', permission:'admission.manage', icon:'pi pi-comment' },
  { path:'/app/message-settings', label:'Message settings', permission:'users.manage', icon:'pi pi-cog' },
]

export const studentNavigation = [
  { path:'/app/student-portal', label:'My Dashboard', icon:'pi pi-home', permission:'student.profile.view', tabs:['dashboard'] },
  { path:'/app/student-portal?tab=admission', label:'My Admission', icon:'pi pi-id-card', permission:'student.admission.view', tabs:['admission'] },
  { path:'/app/student-portal?tab=fees', label:'My Fees', icon:'pi pi-wallet', permission:'student.fee_account.view', tabs:['fees'] },
  { path:'/app/student-portal?tab=exams', label:'Exam Results', icon:'pi pi-graduation-cap', permission:'student.exam_results.view', tabs:['exams'] },
  { path:'/app/student-portal?tab=certificates', label:'Certificates', icon:'pi pi-verified', permission:'student.certificate.view', tabs:['certificates'] },
  { path:'/app/student-portal?tab=payments', label:'Payment History', icon:'pi pi-history', permission:'student.payment_history.view', tabs:['payments'] },
]

export const navigationGroups = [
  {label:'Workspace',items:[{path:'/app',label:'Overview',icon:'pi pi-home',staffOnly:true}]},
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

// The navigation item that guards a URL (any tab of its page), used by the router to keep people on screens they can use.
export function navigationFor(path) {
  const clean = path.replace(/(.)\/$/,'$1')
  return navigation.filter(item => item.path.split('?')[0] === clean)
}
