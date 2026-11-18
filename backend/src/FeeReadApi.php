<?php
declare(strict_types=1);

require_once __DIR__ . '/FeeApi.php';

function api_fee_account_list(array $session,int $instituteId):never
{
    api_authorize_institute($session,$instituteId,'fees.view');
    $stmt=api_db()->prepare(
        'SELECT a.id,a.enrollment_id,a.fee_structure_id,a.account_status,a.next_due_date,
                st.full_name,st.mobile_number,ad.state_registration_number,
                COALESCE(SUM(l.debit_amount-l.credit_amount),0) AS balance
         FROM student_fee_accounts a
         JOIN enrollments e ON e.id=a.enrollment_id AND e.institute_id=a.institute_id
         JOIN students st ON st.id=e.student_id AND st.institute_id=e.institute_id
         JOIN admissions ad ON ad.id=e.admission_id AND ad.institute_id=e.institute_id
         LEFT JOIN student_fee_ledger_entries l ON l.institute_id=a.institute_id AND l.student_fee_account_id=a.id
         WHERE a.institute_id=? GROUP BY a.id ORDER BY st.full_name,a.id'
    );
    $stmt->execute([$instituteId]);api_json(['data'=>$stmt->fetchAll()]);
}

function api_fee_receipts(array $session,int $instituteId,int $accountId):never
{
    api_authorize_institute($session,$instituteId,'fees.view');
    $stmt=api_db()->prepare('SELECT id,payment_id,receipt_number,received_amount,payment_method,payment_reference,issued_at,issued_by,status,voided_at,void_reason FROM fee_receipts WHERE institute_id=? AND student_fee_account_id=? ORDER BY issued_at DESC');
    $stmt->execute([$instituteId,$accountId]);api_json(['data'=>$stmt->fetchAll()]);
}

function api_fee_due_date(array $session,int $instituteId,int $accountId):never
{
    api_csrf_guard($session);api_authorize_institute($session,$instituteId,'fees.manage');
    $body=api_body();$date=$body['next_due_date']??null;$reason=trim((string)($body['reason']??''));
    if(($date!==null&&!api_valid_date($date))||$reason===''||strlen($reason)>500)api_error('VALIDATION_FAILED','Due date and reason are invalid.',422);
    $pdo=api_db();$pdo->beginTransaction();
    try{
        $account=$pdo->prepare('SELECT next_due_date FROM student_fee_accounts WHERE id=? AND institute_id=? AND account_status="OPEN" FOR UPDATE');
        $account->execute([$accountId,$instituteId]);$row=$account->fetch();
        if(!$row){$pdo->rollBack();api_error('FEE_ACCOUNT_NOT_FOUND','Open fee account was not found.',404);}
        $q=$pdo->prepare('SELECT COALESCE(SUM(debit_amount-credit_amount),0) FROM student_fee_ledger_entries WHERE institute_id=? AND student_fee_account_id=?');$q->execute([$instituteId,$accountId]);
        $balance=api_signed_money_cents((string)$q->fetchColumn());
        if(($balance>0&&$date===null)||($balance<=0&&$date!==null)){
            $pdo->rollBack();api_error('DUE_DATE_BALANCE_MISMATCH','Open balances need a due date; settled accounts must clear it.',409);
        }
        $pdo->prepare('UPDATE student_fee_accounts SET next_due_date=? WHERE id=? AND institute_id=?')->execute([$date,$accountId,$instituteId]);
        $pdo->prepare("INSERT INTO fee_due_updates (institute_id,student_fee_account_id,previous_due_date,next_due_date,change_source,reason,updated_by) VALUES (?,?,?,?, 'MANUAL',?,?)")
            ->execute([$instituteId,$accountId,$row['next_due_date'],$date,$reason,$session['user_id']]);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    api_json(['ok'=>true,'next_due_date'=>$date]);
}

function api_fee_account_close(array $session,int $instituteId,int $accountId,string $action):never
{
    api_csrf_guard($session);api_authorize_institute($session,$instituteId,'fees.manage');
    $body=$action==='reopen'?api_body():[];$date=$body['next_due_date']??null;$reason=trim((string)($body['reason']??''));
    if($action==='reopen'&&(!api_valid_date($date)||$reason===''||strlen($reason)>500))api_error('VALIDATION_FAILED','Reopening requires a due date and reason.',422);
    $pdo=api_db();$pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT account_status,next_due_date FROM student_fee_accounts WHERE id=? AND institute_id=? FOR UPDATE');
        $q->execute([$accountId,$instituteId]);$row=$q->fetch();
        $expected=$action==='close'?'OPEN':'CLOSED';
        if(!$row||$row['account_status']!==$expected){$pdo->rollBack();api_error('FEE_ACCOUNT_STATE_INVALID','Fee account is not in the expected state.',409);}
        $balance=$pdo->prepare('SELECT COALESCE(SUM(debit_amount-credit_amount),0) FROM student_fee_ledger_entries WHERE institute_id=? AND student_fee_account_id=?');
        $balance->execute([$instituteId,$accountId]);$net=api_signed_money_cents((string)$balance->fetchColumn());
        if(($action==='close'&&($net!==0||$row['next_due_date']!==null))||($action==='reopen'&&$net<=0)){
            $pdo->rollBack();api_error('FEE_ACCOUNT_BALANCE_INVALID','Only a settled account can close; reopening requires an outstanding debit balance.',409);
        }
        $status=$action==='close'?'CLOSED':'OPEN';
        $pdo->prepare('UPDATE student_fee_accounts SET account_status=? WHERE id=? AND institute_id=?')->execute([$status,$accountId,$instituteId]);
        if($action==='reopen'){
            $pdo->prepare('UPDATE student_fee_accounts SET next_due_date=? WHERE id=? AND institute_id=?')->execute([$date,$accountId,$instituteId]);
            $pdo->prepare("INSERT INTO fee_due_updates (institute_id,student_fee_account_id,previous_due_date,next_due_date,change_source,reason,updated_by) VALUES (?,?,NULL,?,'MANUAL',?,?)")
                ->execute([$instituteId,$accountId,$date,$reason,$session['user_id']]);
        }
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    api_json(['ok'=>true,'account_status'=>$status]);
}

function api_cash_adjustment(array $session,int $instituteId):never
{
    api_csrf_guard($session);api_authorize_institute($session,$instituteId,'fees.manage');
    $body=api_body();$drawerId=filter_var($body['drawer_id']??null,FILTER_VALIDATE_INT);
    $type=$body['movement_type']??'';$amount=api_money_cents($body['amount']??null);
    if(!$drawerId||!in_array($type,['ADJUSTMENT_IN','ADJUSTMENT_OUT'],true)||$amount===false||$amount<1)
        api_error('VALIDATION_FAILED','Cash adjustment details are invalid.',422);
    $pdo=api_db();
    $drawer=$pdo->prepare("SELECT id FROM cash_drawer_sessions WHERE id=? AND institute_id=? AND opened_by=? AND status='OPEN' FOR UPDATE");
    $drawer->execute([$drawerId,$instituteId,$session['user_id']]);
    if(!$drawer->fetchColumn())api_error('DRAWER_NOT_OPEN','Open drawer was not found for this collector.',404);
    $stmt=$pdo->prepare('INSERT INTO cash_drawer_movements (institute_id,cash_drawer_session_id,movement_type,source_type,source_id,amount,created_by) VALUES (?,?,?,?,NULL,?,?)');
    $stmt->execute([$instituteId,$drawerId,$type,'MANUAL_ADJUSTMENT',api_cents_money($amount),$session['user_id']]);
    api_json(['id'=>(int)$pdo->lastInsertId()],201);
}

function api_cash_drawers(array $session,int $instituteId):never
{
    api_authorize_institute($session,$instituteId,'fees.view');
    $stmt=api_db()->prepare('SELECT id,opened_by,opened_at,opening_balance,closed_by,closed_at,expected_closing_balance,actual_closing_balance,difference_amount,closing_note,status FROM cash_drawer_sessions WHERE institute_id=? ORDER BY opened_at DESC');
    $stmt->execute([$instituteId]);api_json(['data'=>$stmt->fetchAll()]);
}

function api_fee_read_routes(string $method,string $path,?array $session):bool
{
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/cash-drawers$#',$path,$m)===1&&$method==='GET'){
        if(!$session)api_error('UNAUTHENTICATED','Sign in to continue.',401);
        api_cash_drawers($session,(int)$m[1]);
    }
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/cash-drawers/adjustments$#',$path,$m)===1&&$method==='POST'){
        if(!$session)api_error('UNAUTHENTICATED','Sign in to continue.',401);
        api_cash_adjustment($session,(int)$m[1]);
    }
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)/(close|reopen)$#',$path,$m)===1&&$method==='POST'){
        if(!$session)api_error('UNAUTHENTICATED','Sign in to continue.',401);
        api_fee_account_close($session,(int)$m[1],(int)$m[2],$m[3]);
    }

    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts$#',$path,$m)===1&&$method==='GET'){
        if(!$session)api_error('UNAUTHENTICATED','Sign in to continue.',401);
        api_fee_account_list($session,(int)$m[1]);
    }
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)/receipts$#',$path,$m)===1&&$method==='GET'){
        if(!$session)api_error('UNAUTHENTICATED','Sign in to continue.',401);
        api_fee_receipts($session,(int)$m[1],(int)$m[2]);
    }
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)/due-date$#',$path,$m)===1&&$method==='POST'){
        if(!$session)api_error('UNAUTHENTICATED','Sign in to continue.',401);
        api_fee_due_date($session,(int)$m[1],(int)$m[2]);
    }
    return false;
}
