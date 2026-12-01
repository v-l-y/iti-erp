// Permission codes and the names shown for them, shared by the access screen and disabled-button hints.
export const permissionChoices = [
  ['institute.view', 'View institute'], ['institute.manage', 'Manage institute'],
  ['masters.manage', 'Manage shared masters'], ['users.manage', 'Manage users'],
  ['admission.view', 'View admissions'], ['admission.manage', 'Manage admissions'],
  ['admission.review', 'Review admissions'], ['examination.view', 'View exams'],
  ['examination.manage', 'Manage exams'], ['certificate.issue', 'Issue certificates'],
  ['fees.view', 'View fees'], ['fees.manage', 'Manage fees'], ['fees.approve', 'Approve fees'],
]
export const permissionLabel = code => permissionChoices.find(([value]) => value === code)?.[1] || code
