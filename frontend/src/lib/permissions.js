// Permission codes and the names shown for them, shared by the access screen and disabled-button hints.
export const permissionChoices = [
  ['institute.view', 'View institute'], ['institute.manage', 'Edit institute profile'],
  ['batch.manage', 'Create batches / update course dates'], ['admission.portal', 'Update portal status / PRN'],
  ['admission.view', 'View admissions'], ['admission.manage', 'Manage admissions'],
   ['examination.view', 'View exams'],
  ['examination.manage', 'Manage exams'],
  ['fees.view', 'View fees'], ['fees.manage', 'Daily fee operations'],
  ['student.accounts.manage', 'Create student logins'],
  ['messages.bulk', 'Send messages in bulk'],
]
export const studentPermissionChoices = [
  ['student.profile.view', 'View own dashboard and profile'],
  ['student.admission.view', 'View own admission'],
  ['student.fee_account.view', 'View own fee account'],
  ['student.exam_results.view', 'View own exam results'],
  ['student.certificate.view', 'View own certificates'],
  ['student.payment_history.view', 'View own payment history'],
]
export const permissionLabel = code => [...permissionChoices, ...studentPermissionChoices].find(([value]) => value === code)?.[1] || code

export const principalPermissionChoices = [...permissionChoices,
  ['masters.manage','Manage shared masters'], ['users.manage','Manage users'],
  ['units.manage','Manage units / ITSU'], ['batch.status','Change batch status'],
  ['admission.review','Review admissions / enrollment status'], ['examination.correct','Correct results'],
  ['certificate.issue','Issue certificates'], ['fees.approve','Approve fees'], ['fees.sensitive','Sensitive fee actions'],
]
