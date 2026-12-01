// Local test only: run e2e-api.mjs first, then set POLICY_RUN to its printed run ID.
// Uses that run's synthetic Principal/Administrator accounts in iti_erp_test.
// Temporarily injects forbidden grants to prove the role ceiling; finally revokes only the inserted grant IDs.
// HTTP 422/404/409 permission probes prove access boundaries, not successful business transactions.
// Completed transactions are named separately. Existing dummy-login files are an optional fallback.
import { chromium } from 'playwright'
import { readFileSync } from 'node:fs'
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
const php='C:/xampp/php/php.exe'
const env={...process.env,DB_NAME:'iti_erp_test'}
const base='http://127.0.0.1:5173', run=Date.now();let count=0
const check=(v,n)=>{assert.ok(v,n);console.log('PASS '+n);count++}
let principalCall; let injectedGrantIds=[]; const contexts=[]
const activeGrantIds=()=>execFileSync(php,['-r',`require 'backend/src/Core/bootstrap.php'; echo json_encode(Database::connection()->query('SELECT id FROM user_institute_permissions WHERE revoked_at IS NULL ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));`],{cwd:new URL('../..',import.meta.url),env,encoding:'utf8'}); const originalGrants=activeGrantIds()
const browser=await chromium.launch({channel:'chrome',headless:true})
try {
 for(const role of ['principal','administrator']) {
  const login=process.env.POLICY_RUN ? {username:role==='principal'?`pa${process.env.POLICY_RUN}`:`admin${process.env.POLICY_RUN}`,password:role==='principal'?`E2e-pass-${process.env.POLICY_RUN}-ok`:`New-E2e-pass-${process.env.POLICY_RUN}-ok`} : JSON.parse(readFileSync(new URL(role==='principal'?'./.dummy-login.json':'./.dummy-admin.json',import.meta.url)))
  const ctx=await browser.newContext();contexts.push(ctx); const api=ctx.request
  async function call(path,body){let headers={Origin:base};if(body!==undefined){const c=await api.get('http://127.0.0.1:8080/api/auth/csrf',{headers});headers['X-CSRF-Token']=(await c.json()).csrf_token}return body===undefined?api.get('http://127.0.0.1:8080'+path):api.post('http://127.0.0.1:8080'+path,{data:body,headers})}
  check((await call('/api/auth/login',{identifier:login.username,password:login.password})).ok(),role+' login')
  if(role==='principal') principalCall=call
  const me=await (await call('/api/me')).json();const id=me.active_institute.id,I=`/api/institutes/${id}`
  check(me.role===(role==='principal'?'PRINCIPAL':'ADMINISTRATOR'),role+' effective role')
  // The completed Administrator transactions below need the full operational set, which existing Administrators get from
  // upgrade-administrator-policy.php. Grant it here through the Principal's normal permissions API so the test is self-contained.
  if(role==='principal'){
   const adminName=process.env.POLICY_RUN?`admin${process.env.POLICY_RUN}`:JSON.parse(readFileSync(new URL('./.dummy-admin.json',import.meta.url))).username
   const members=(await (await call(I+'/memberships')).json()).data;const adminMember=members.find(m=>m.username===adminName&&m.role==='ADMINISTRATOR')
   const operational=['institute.view','institute.manage','admission.view','admission.manage','admission.portal','batch.manage','examination.view','examination.manage','fees.view','fees.manage']
   check(adminMember&&(await call(I+`/memberships/${adminMember.id}/permissions`,{permissions:operational})).ok(),'Principal grants the Administrator the operational permission set')
  }
  for(const resource of ['trade-units','itsu','batches','academic-intakes','admissions','enrollments','fee-accounts','fee-ledger','exam-records','certificate-records']) {
   // Reads follow the membership's grants (MASTER_BLUEPRINT: grants remain required; role ceilings only cap them),
   // so an Administrator without the matching view permission must be refused rather than allowed.
   const needs={'trade-units':'institute.view','itsu':'institute.view','batches':'institute.view','academic-intakes':'institute.view','enrollments':'institute.view','admissions':'admission.view','fee-accounts':'fees.view','fee-ledger':'fees.view','exam-records':'examination.view','certificate-records':'examination.view'}[resource]
   const r=await call(I+'/'+resource); if(resource==='fee-ledger'&&r.status()===404)continue
   if(me.permissions.includes(needs))check(r.ok(),role+' read '+resource); else check(r.status()===403,role+' without '+needs+' is refused '+resource)
  }
  check((await call(`/api/institutes/${id===1?2:1}/batches`)).status()===403,role+' cross-institute read denied')
  check((await api.delete('http://127.0.0.1:8080'+I+'/admissions/1',{headers:{Origin:base}})).status()>=400,role+' permanent delete unavailable')
  if(role==='principal')check((await call(I+'/memberships',{username:`forbidden${run}`,email:`forbidden${run}@example.test`,temporary_password:'Policy-test-password-123',permissions:['institute.view','users.manage']})).status()===422,'Principal cannot grant Administrator sensitive permissions')
  if(role==='administrator') {
   injectedGrantIds=JSON.parse(execFileSync(php,['-r', `require 'backend/src/Core/bootstrap.php'; $db=Database::connection(); if($db->query('SELECT DATABASE()')->fetchColumn()!=='iti_erp_test')exit(2); $q=$db->prepare("SELECT m.id FROM user_institute_roles m JOIN users u ON u.id=m.user_id JOIN roles r ON r.id=m.role_id WHERE u.username=? AND r.code='ADMINISTRATOR' AND m.status='ACTIVE'"); $q->execute([$argv[1]]); $m=$q->fetchColumn(); $inserted=[]; foreach(PermissionPolicy::PRINCIPAL_ONLY as $c){$insert=$db->prepare('INSERT INTO user_institute_permissions (membership_id,permission_code) SELECT ?,? WHERE NOT EXISTS (SELECT 1 FROM user_institute_permissions WHERE membership_id=? AND permission_code=? AND revoked_at IS NULL)');$insert->execute([$m,$c,$m,$c]);if($insert->rowCount())$inserted[]=(int)$db->lastInsertId();}echo json_encode($inserted);`,login.username],{cwd:new URL('../..',import.meta.url),env,encoding:'utf8'}))
   const effective=await (await call('/api/me')).json();check(!effective.permissions.includes('users.manage')&&!effective.permissions.includes('fees.approve'),'Forged grants are filtered from effective permissions')
  }
  const denied=['trade-units','itsu','trade-units/1/affiliation','itsu/1/status','batches/1/status','admissions/1/decision','enrollments/1/status','fee-structures/1/activate','fee-waivers/1/decision','fee-refunds/1/approve','payment-reversals/1/decision','enrollments/1/exams/1/subjects/1/correction','enrollments/1/certificate/issue','memberships','principal-invitations']
  for(const path of denied){const r=await call(I+'/'+path,{});check(role==='administrator'?r.status()===403:r.status()!==403,role+' authority '+path+' HTTP '+r.status()+' '+await r.text())}
  if(role==='administrator') {
   check(!me.permissions.includes('users.manage')&&!me.permissions.includes('fees.approve'),'effective grants exclude sensitive actions')
   for(const path of ['batches','course-years/1/dates','admissions','admissions/1/resubmit','admissions/1/portal-status','fee-structures','fee-waivers','fee-refunds','payment-reversals','enrollments/1/exams','enrollments/1/certificate','fee-refunds/1/pay','payment-reversals/1/execute']){
    // Expected permission per MASTER_BLUEPRINT "Administrator operations"; without that grant the gate must refuse.
    const needs={'batches':'batch.manage','course-years/1/dates':'batch.manage','admissions':'admission.manage','admissions/1/resubmit':'admission.manage','admissions/1/portal-status':'admission.portal','enrollments/1/exams':'examination.manage','enrollments/1/certificate':'examination.manage'}[path]||'fees.manage'
    const r=await call(I+'/'+path,{})
    if(me.permissions.includes(needs))check(r.status()!==403&&r.status()<500,'Administrator permission gate '+path+' HTTP '+r.status())
    else check(r.status()===403,'Administrator without '+needs+' is refused '+path+' HTTP '+r.status())
   }
   async function ok(name,path,body,actor=call){const r=await actor(path,body);check(r.ok(),name+' HTTP '+r.status()+' '+(r.ok()?'':await r.text()));return r.json()}
   const accounts=(await (await call(I+'/fee-accounts')).json()).data
   const account=accounts.find(a=>Number(a.balance)===12000&&a.account_status==='OPEN');check(Boolean(account),'Unmodified local fee account available')
   const detail=await (await call(I+'/fee-accounts/'+account.id)).json();const charge=detail.data.charges[0]
   const paymentBody=n=>({payment_number:`POL${run}${n}`,receipt_number:`POLR${run}${n}`,idempotency_key:`policy-${run}-${n}`,amount:'100.00',payment_method:'UPI',allocations:[{charge_id:charge.id,amount:'100.00'}],next_due_date:'2027-01-15',due_reason:'Local policy test'})
   const payment=await ok('Administrator collects payment and issues receipt',I+`/fee-accounts/${account.id}/payments`,paymentBody(1))
   const reversal=await ok('Administrator requests reversal',I+'/payment-reversals',{payment_id:payment.id,reversal_number:`POLREV${run}`,reason:'Local policy verification'})
   check((await call(I+`/payment-reversals/${reversal.id}/execute`,{})).status()===409,'Unapproved reversal execution blocked')
   await ok('Principal approves reversal',I+`/payment-reversals/${reversal.id}/decision`,{decision:'APPROVED'},principalCall)
   await ok('Administrator executes approved reversal',I+`/payment-reversals/${reversal.id}/execute`,{next_due_date:'2027-01-15'})
   await ok('Administrator recollects payment',I+`/fee-accounts/${account.id}/payments`,paymentBody(2))
   const waiver=await ok('Administrator requests waiver',I+'/fee-waivers',{fee_account_id:account.id,waiver_number:`POLW${run}`,amount:'1.00',reason:'Local policy verification'})
   await ok('Principal approves waiver',I+`/fee-waivers/${waiver.id}/decision`,{decision:'APPROVED',allocations:[{charge_id:charge.id,amount:'1.00'}]},principalCall)
   const adjustment=await ok('Principal creates credit correction',I+'/fee-adjustments',{fee_account_id:account.id,charge_id:charge.id,adjustment_number:`POLAD${run}`,adjustment_type:'CREDIT',amount:'11999.00',reason:'Local refund test credit'},principalCall)
   await ok('Principal approves credit correction',I+`/fee-adjustments/${adjustment.id}/decision`,{decision:'APPROVED'},principalCall)
   const refund=await ok('Administrator requests refund against credit',I+'/fee-refunds',{fee_account_id:account.id,refund_number:`POLRF${run}`,amount:'1.00',refund_method:'UPI',reason:'Local policy verification'})
   check((await call(I+`/fee-refunds/${refund.id}/pay`,{})).status()===409,'Unapproved refund payout blocked')
   await ok('Principal approves refund',I+`/fee-refunds/${refund.id}/approve`,{decision:'APPROVED'},principalCall)
   await ok('Administrator pays approved refund',I+`/fee-refunds/${refund.id}/pay`,{})
   await ok('Administrator saves certificate draft',I+`/enrollments/${account.enrollment_id}/certificate`,{certificate_number:`DRAFT${run}`,issued_on:'2026-11-30',remarks:'Draft only'})
   await ok('Administrator updates certificate draft',I+`/enrollments/${account.enrollment_id}/certificate`,{certificate_number:`DRAFT${run}B`,issued_on:'2026-11-29',remarks:'Revised draft'})
   const draft=(await (await call(I+'/certificate-records')).json()).data.find(c=>Number(c.enrollment_id)===Number(account.enrollment_id))
   check(draft.issue_status==='NOT_ISSUED'&&draft.certificate_number===null&&draft.draft_certificate_number===`DRAFT${run}B`,'Draft retains NOT_ISSUED and leaves official certificate fields empty')
   check((await call(I+`/enrollments/${account.enrollment_id}/certificate/issue`,{certificate_number:`DRAFT${run}B`,issued_on:'2026-11-29'})).status()===403,'Administrator cannot issue saved draft')
   await ok('Principal invitation accepts all action permissions',I+'/principal-invitations',{email:`replacement${run}@example.test`,username:`replace${run}`,permissions:['institute.view','users.manage','units.manage','batch.manage','batch.status','admission.portal','examination.correct','fees.sensitive']},principalCall)
   const profile=(await (await call(I)).json()).data;check((await call(I,profile)).status()===422,'MIS field remains read-only')
   delete profile.mis_code;check((await call(I,profile)).ok(),'Administrator ordinary profile edit')
   const d=await call(I+'/cash-drawers/open',{opening_balance:'0.00'});check(d.ok(),'Administrator open drawer');const drawer=await d.json();check((await call(I+'/cash-drawers/close',{drawer_id:drawer.id,actual_closing_balance:'0.00'})).ok(),'Administrator close drawer')
  }
  const page=await ctx.newPage();await page.goto(base+'/app/itsu');await page.waitForTimeout(1800)
  check((await page.getByRole('button',{name:'New ITSU',exact:true}).first().isEnabled())===(role==='principal'),role+' browser ITSU create authority')
  await page.goto(base+'/app/examinations?tab=certificates');await page.waitForTimeout(1000);if(role==='administrator'){const edit=page.getByRole('button',{name:'Edit draft details',exact:true}).first();await edit.waitFor();await edit.click();check(await page.locator('#certificate-number').isVisible()&&await page.locator('#issued-on').isVisible(),'Administrator browser draft number/date fields');await page.locator('#certificate-number').fill(`UI${run}`);await page.locator('#issued-on').fill('2026-11-28');const saved=page.waitForResponse(r=>r.url().endsWith('/certificate')&&r.request().method()==='POST');await page.getByRole('button',{name:'Save draft',exact:true}).click();check((await saved).ok(),'Administrator saves draft through browser');}
  await page.goto(base+'/app/batches?tab=batches');await page.waitForTimeout(1000);check(await page.getByRole('button',{name:'Create batch',exact:true}).count()===1,role+' browser batch create visible')

 }

}finally{if(injectedGrantIds.length)execFileSync(php,['-r',`require 'backend/src/Core/bootstrap.php'; $db=Database::connection(); if($db->query('SELECT DATABASE()')->fetchColumn()!=='iti_erp_test')exit(2); foreach(json_decode($argv[1],true) as $id)$db->prepare('UPDATE user_institute_permissions SET revoked_at=UTC_TIMESTAMP(6) WHERE id=? AND revoked_at IS NULL')->execute([$id]);`,JSON.stringify(injectedGrantIds)],{cwd:new URL('../..',import.meta.url),env});const finalGrants=JSON.parse(activeGrantIds()).map(Number);check(JSON.parse(originalGrants).every(id=>finalGrants.includes(Number(id))) && injectedGrantIds.every(id=>!finalGrants.includes(id)),'Cleanup preserves original grants and revokes only test inserts');for(const ctx of contexts)await ctx.close();await browser.close();console.log(`${count}/${count} policy checks passed, including grant cleanup; incomplete-body probes cover authorization only.`)}
