<?php
declare(strict_types=1);

require_once __DIR__ . '/FeeApi.php';

function api_signed_money_cents(string $value): int|false
{
    if (preg_match('/^-?(0|[1-9][0-9]{0,9})(?:\\.([0-9]{1,2}))?$/', $value, $m) !== 1) return false;
    $magnitude = ((int) $m[1] * 100) + (int) str_pad($m[2] ?? '0', 2, '0');
    return str_starts_with($value, '-') ? -$magnitude : $magnitude;
}

function api_fee_ledger(PDO $pdo, int $instituteId, int $accountId, string $type, string $sourceType, int $sourceId, int $debit, int $credit, int $actor): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO student_fee_ledger_entries
         (institute_id, student_fee_account_id, entry_type, source_type, source_id, debit_amount, credit_amount, posted_at, posted_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?)'
    );
    $stmt->execute([$instituteId, $accountId, $type, $sourceType, $sourceId, api_cents_money($debit), api_cents_money($credit), $actor]);
}

function api_fee_adjustment(array $session, int $instituteId, string $action, ?int $adjustmentId = null): never
{
    api_csrf_guard($session);
    api_authorize_institute($session, $instituteId, $action === 'approve' ? 'fees.approve' : 'fees.manage');
    $pdo = api_db();

    if ($action === 'request') {
        $body = api_body();
        $accountId = filter_var($body['fee_account_id'] ?? null, FILTER_VALIDATE_INT);
        $chargeId = filter_var($body['charge_id'] ?? null, FILTER_VALIDATE_INT);
        $number = trim((string) ($body['adjustment_number'] ?? ''));
        $kind = $body['adjustment_type'] ?? '';
        $amount = api_money_cents($body['amount'] ?? null);
        $reason = trim((string) ($body['reason'] ?? ''));
        if (!$accountId || !$chargeId || $number === '' || strlen($number) > 60
            || !in_array($kind, ['DEBIT','CREDIT'], true) || $amount === false || $amount < 1 || $reason === '') {
            api_error('VALIDATION_FAILED', 'Adjustment request is invalid.', 422);
        }
        $stmt=$pdo->prepare('INSERT INTO student_fee_charge_adjustments (institute_id, student_fee_account_id, student_fee_charge_id, adjustment_number, adjustment_type, amount, reason, requested_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        try {$stmt->execute([$instituteId,$accountId,$chargeId,$number,$kind,api_cents_money($amount),$reason,$session['user_id']]);}
        catch(PDOException $e){if((string)$e->getCode()==='23000')api_error('ADJUSTMENT_CONFLICT','Adjustment number or account/charge is invalid.',409);throw $e;}
        api_json(['id'=>(int)$pdo->lastInsertId(),'status'=>'PENDING'],201);
    }

    $body=api_body(); $decision=$body['decision']??'';
    if(!in_array($decision,['APPROVED','REJECTED'],true)) api_error('VALIDATION_FAILED','Decision must be APPROVED or REJECTED.',422);
    $pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT a.*, c.amount AS charge_amount FROM student_fee_charge_adjustments a JOIN student_fee_charges c ON c.id=a.student_fee_charge_id AND c.institute_id=a.institute_id AND c.student_fee_account_id=a.student_fee_account_id WHERE a.id=? AND a.institute_id=? FOR UPDATE');
        $q->execute([$adjustmentId,$instituteId]);$a=$q->fetch();
        if(!$a || $a['status']!=='PENDING'){ $pdo->rollBack(); api_error('ADJUSTMENT_NOT_PENDING','Adjustment was not found or is not pending.',409);}
        if($decision==='APPROVED' && $a['adjustment_type']==='CREDIT'){
            $balance=$pdo->prepare(
                'SELECT c.amount,
                 COALESCE((SELECT SUM(pa.allocated_amount) FROM fee_payment_allocations pa JOIN fee_payments p ON p.id=pa.fee_payment_id AND p.institute_id=pa.institute_id AND p.status="POSTED" WHERE pa.institute_id=c.institute_id AND pa.student_fee_charge_id=c.id),0) AS paid,
                 COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa JOIN fee_waivers w ON w.id=wa.fee_waiver_id AND w.institute_id=wa.institute_id AND w.status="APPROVED" WHERE wa.institute_id=c.institute_id AND wa.student_fee_charge_id=c.id),0) AS waived,
                 COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type="DEBIT" THEN ad.amount ELSE -ad.amount END) FROM student_fee_charge_adjustments ad WHERE ad.institute_id=c.institute_id AND ad.student_fee_charge_id=c.id AND ad.status="APPROVED"),0) AS adjusted
                 FROM student_fee_charges c WHERE c.id=? AND c.institute_id=? AND c.student_fee_account_id=? FOR UPDATE'
            );
            $balance->execute([$a['student_fee_charge_id'],$instituteId,$a['student_fee_account_id']]);$charge=$balance->fetch();
            $available=api_money_cents($charge['amount'])-api_money_cents($charge['paid'])-api_money_cents($charge['waived'])+api_signed_money_cents((string)$charge['adjusted']);
            if(api_money_cents($a['amount'])>$available){$pdo->rollBack();api_error('ADJUSTMENT_EXCEEDS_BALANCE','Credit adjustment exceeds the unpaid charge balance.',409);}
        }
        $approvedBy=$decision==='APPROVED'?(int)$session['user_id']:null;
        $upd=$pdo->prepare('UPDATE student_fee_charge_adjustments SET status=?, approved_by=?, approved_at=IF(?="APPROVED",UTC_TIMESTAMP(),NULL) WHERE id=? AND institute_id=?');
        $upd->execute([$decision,$approvedBy,$decision,$adjustmentId,$instituteId]);
        if($decision==='APPROVED'){
            api_fee_ledger($pdo,$instituteId,(int)$a['student_fee_account_id'],'ADJUSTMENT','ADJUSTMENT',$adjustmentId,
                $a['adjustment_type']==='DEBIT'?api_money_cents($a['amount']):0,
                $a['adjustment_type']==='CREDIT'?api_money_cents($a['amount']):0,
                (int)$session['user_id']);
        }
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    api_json(['ok'=>true,'status'=>$decision]);
}

function api_waiver(array $session, int $instituteId, string $action, ?int $waiverId=null): never
{
    api_csrf_guard($session);
    api_authorize_institute($session,$instituteId,$action==='approve'?'fees.approve':'fees.manage');
    $pdo=api_db();
    if($action==='request'){
        $body=api_body();$accountId=filter_var($body['fee_account_id']??null,FILTER_VALIDATE_INT);
        $number=trim((string)($body['waiver_number']??''));$amount=api_money_cents($body['amount']??null);$reason=trim((string)($body['reason']??''));
        if(!$accountId||$number===''||strlen($number)>60||$amount===false||$amount<1||$reason==='')api_error('VALIDATION_FAILED','Waiver request is invalid.',422);
        try{$stmt=$pdo->prepare('INSERT INTO fee_waivers (institute_id,student_fee_account_id,waiver_number,amount,reason,requested_by) VALUES (?,?,?,?,?,?)');$stmt->execute([$instituteId,$accountId,$number,api_cents_money($amount),$reason,$session['user_id']]);}
        catch(PDOException $e){if((string)$e->getCode()==='23000')api_error('WAIVER_CONFLICT','Waiver number or fee account is invalid.',409);throw $e;}
        api_json(['id'=>(int)$pdo->lastInsertId(),'status'=>'PENDING'],201);
    }
    $body=api_body();$decision=$body['decision']??'';
    if(!in_array($decision,['APPROVED','REJECTED'],true))api_error('VALIDATION_FAILED','Decision must be APPROVED or REJECTED.',422);
    $allocations=$body['allocations']??[];
    $pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT * FROM fee_waivers WHERE id=? AND institute_id=? FOR UPDATE');$q->execute([$waiverId,$instituteId]);$w=$q->fetch();
        if(!$w||$w['status']!=='PENDING'){ $pdo->rollBack();api_error('WAIVER_NOT_PENDING','Waiver was not found or is not pending.',409);}
        $waiveCents=api_money_cents($w['amount']);
        if($decision==='APPROVED'){
            if(!is_array($allocations)||count($allocations)<1)throw new DomainException('Approved waiver needs charge allocations.');
            $sum=0;$items=[];
            foreach($allocations as $x){
                $cid=filter_var($x['charge_id']??null,FILTER_VALIDATE_INT);$money=api_money_cents($x['amount']??null);
                if(!$cid||$money===false||$money<1)throw new DomainException('Waiver allocation is invalid.');
                $c=$pdo->prepare(
                    'SELECT c.amount,
                     COALESCE((SELECT SUM(pa.allocated_amount) FROM fee_payment_allocations pa JOIN fee_payments p ON p.id=pa.fee_payment_id AND p.institute_id=pa.institute_id AND p.status="POSTED" WHERE pa.institute_id=c.institute_id AND pa.student_fee_charge_id=c.id),0) AS paid,
                     COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa JOIN fee_waivers w ON w.id=wa.fee_waiver_id AND w.institute_id=wa.institute_id AND w.status="APPROVED" WHERE wa.institute_id=c.institute_id AND wa.student_fee_charge_id=c.id),0) AS waived,
                     COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type="DEBIT" THEN ad.amount ELSE -ad.amount END) FROM student_fee_charge_adjustments ad WHERE ad.institute_id=c.institute_id AND ad.student_fee_charge_id=c.id AND ad.status="APPROVED"),0) AS adjusted
                     FROM student_fee_charges c WHERE c.id=? AND c.institute_id=? AND c.student_fee_account_id=? FOR UPDATE'
                );
                $c->execute([$cid,$instituteId,$w['student_fee_account_id']]);$charge=$c->fetch();
                if(!$charge)throw new DomainException('Charge is outside the fee account.');
                $available=api_money_cents($charge['amount'])-api_money_cents($charge['paid'])-api_money_cents($charge['waived'])+api_signed_money_cents((string)$charge['adjusted']);
                if($money>$available)throw new DomainException('Waiver allocation exceeds the unpaid charge balance.');
                $sum+=$money;$items[]=[$cid,$money];
            }
            if($sum!==$waiveCents)throw new DomainException('Allocation total must equal waiver amount.');
            $pdo->prepare("UPDATE fee_waivers SET status='APPROVED',approved_by=?,approved_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=?")->execute([$session['user_id'],$waiverId,$instituteId]);
            $insert=$pdo->prepare('INSERT INTO fee_waiver_allocations (institute_id,fee_waiver_id,student_fee_charge_id,student_fee_account_id,allocated_amount) VALUES (?,?,?,?,?)');
            foreach($items as [$cid,$money])$insert->execute([$instituteId,$waiverId,$cid,$w['student_fee_account_id'],api_cents_money($money)]);
            api_fee_ledger($pdo,$instituteId,(int)$w['student_fee_account_id'],'WAIVER','WAIVER',$waiverId,0,$waiveCents,(int)$session['user_id']);
        }else $pdo->prepare("UPDATE fee_waivers SET status='REJECTED',approved_by=?,approved_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=?")->execute([$session['user_id'],$waiverId,$instituteId]);
        $pdo->commit();
    }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();api_error('WAIVER_VALIDATION_FAILED',$e->getMessage(),422);}
    catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    api_json(['ok'=>true,'status'=>$decision]);
}

function api_refund(array $session,int $instituteId,string $action,?int $refundId=null):never
{
    api_csrf_guard($session);
    api_authorize_institute($session,$instituteId,$action==='request'?'fees.manage':'fees.approve');
    $pdo=api_db();
    if($action==='request'){
        $body=api_body();$accountId=filter_var($body['fee_account_id']??null,FILTER_VALIDATE_INT);
        $number=trim((string)($body['refund_number']??''));$amount=api_money_cents($body['amount']??null);
        $method=$body['refund_method']??'';$reason=trim((string)($body['reason']??''));$ref=$body['reference_number']??null;
        if(!$accountId||$number===''||strlen($number)>60||$amount===false||$amount<1
           ||!in_array($method,['CASH','UPI','BANK_TRANSFER','OTHER'],true)||$reason===''||($ref!==null&&strlen((string)$ref)>100))api_error('VALIDATION_FAILED','Refund request is invalid.',422);
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT id FROM student_fee_accounts WHERE id=? AND institute_id=? FOR UPDATE');$q->execute([$accountId,$instituteId]);
            if(!$q->fetchColumn()){$pdo->rollBack();api_error('FEE_ACCOUNT_NOT_FOUND','Fee account was not found.',404);}
            $balance=$pdo->prepare('SELECT SUM(debit_amount-credit_amount) FROM student_fee_ledger_entries WHERE institute_id=? AND student_fee_account_id=?');$balance->execute([$instituteId,$accountId]);
            $net=api_signed_money_cents((string)$balance->fetchColumn());
            $pending=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM fee_refunds WHERE institute_id=? AND student_fee_account_id=? AND status IN ('PENDING','APPROVED')");$pending->execute([$instituteId,$accountId]);
            $credit=max(0,-$net-api_money_cents((string)$pending->fetchColumn()));
            if($amount>$credit){$pdo->rollBack();api_error('REFUND_CREDIT_EXCEEDED','Refund exceeds verified available account credit.',409);}
            $stmt=$pdo->prepare("INSERT INTO fee_refunds (institute_id,student_fee_account_id,refund_number,amount,refund_method,reference_number,reason,requested_by) VALUES (?,?,?,?,?,?,?,?)");
            $stmt->execute([$instituteId,$accountId,$number,api_cents_money($amount),$method,$ref,$reason,$session['user_id']]);$id=(int)$pdo->lastInsertId();$pdo->commit();
        }catch(PDOException $e){if($pdo->inTransaction())$pdo->rollBack();if((string)$e->getCode()==='23000')api_error('REFUND_CONFLICT','Refund number or account is invalid.',409);throw $e;}
        api_json(['id'=>$id,'status'=>'PENDING'],201);
    }
    $body=api_body();$decision=$body['decision']??'';
    if($action==='approve'&&!in_array($decision,['APPROVED','REJECTED'],true))api_error('VALIDATION_FAILED','Decision must be APPROVED or REJECTED.',422);
    $pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT * FROM fee_refunds WHERE id=? AND institute_id=? FOR UPDATE');$q->execute([$refundId,$instituteId]);$r=$q->fetch();
        $expected=$action==='approve'?'PENDING':'APPROVED';
        if(!$r||$r['status']!==$expected){$pdo->rollBack();api_error('REFUND_STATE_INVALID','Refund was not found in the expected state.',409);}
        if($action==='approve'){
            $pdo->prepare('UPDATE fee_refunds SET status=?,approved_by=?,approved_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=?')->execute([$decision,$session['user_id'],$refundId,$instituteId]);
        }else{
            $account=$pdo->prepare('SELECT id FROM student_fee_accounts WHERE id=? AND institute_id=? FOR UPDATE');$account->execute([$r['student_fee_account_id'],$instituteId]);
            $balance=$pdo->prepare('SELECT SUM(debit_amount-credit_amount) FROM student_fee_ledger_entries WHERE institute_id=? AND student_fee_account_id=?');$balance->execute([$instituteId,$r['student_fee_account_id']]);$net=api_signed_money_cents((string)$balance->fetchColumn());
            $reserved=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM fee_refunds WHERE institute_id=? AND student_fee_account_id=? AND id<>? AND status IN ('PENDING','APPROVED')");$reserved->execute([$instituteId,$r['student_fee_account_id'],$refundId]);
            if(api_money_cents($r['amount']) > max(0,-$net-api_money_cents((string)$reserved->fetchColumn()))){$pdo->rollBack();api_error('REFUND_CREDIT_CHANGED','Available credit changed before payout.',409);}
            $drawerId=null;
            if($r['refund_method']==='CASH'){
                $d=$pdo->prepare("SELECT id FROM cash_drawer_sessions WHERE institute_id=? AND opened_by=? AND status='OPEN' FOR UPDATE");$d->execute([$instituteId,$session['user_id']]);$drawerId=$d->fetchColumn();
                if(!$drawerId){$pdo->rollBack();api_error('CASH_DRAWER_REQUIRED','Open a cash drawer before paying a cash refund.',409);}
            }
            $pdo->prepare("UPDATE fee_refunds SET status='PAID',paid_by=?,refunded_at=UTC_TIMESTAMP(),cash_drawer_session_id=? WHERE id=? AND institute_id=?")->execute([$session['user_id'],$drawerId,$refundId,$instituteId]);
            $amountCents=api_money_cents($r['amount']);
            api_fee_ledger($pdo,$instituteId,(int)$r['student_fee_account_id'],'REFUND','REFUND',$refundId,$amountCents,0,(int)$session['user_id']);
            if($drawerId){$movement=$pdo->prepare("INSERT INTO cash_drawer_movements (institute_id,cash_drawer_session_id,movement_type,source_type,source_id,amount,created_by) VALUES (?,?,'REFUND_OUT','REFUND',?,?,?)");$movement->execute([$instituteId,$drawerId,$refundId,$r['amount'],$session['user_id']]);}
        }
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    api_json(['ok'=>true,'status'=>$action==='approve'?$decision:'PAID']);
}

function api_reversal(array $session,int $instituteId,string $action,?int $reversalId=null):never
{
    api_csrf_guard($session);api_authorize_institute($session,$instituteId,$action==='request'?'fees.manage':'fees.approve');$pdo=api_db();
    if($action==='request'){
        $body=api_body();$paymentId=filter_var($body['payment_id']??null,FILTER_VALIDATE_INT);$number=trim((string)($body['reversal_number']??''));$reason=trim((string)($body['reason']??''));
        if(!$paymentId||$number===''||strlen($number)>60||$reason==='')api_error('VALIDATION_FAILED','Reversal request is invalid.',422);
        $stmt=$pdo->prepare("INSERT INTO fee_payment_reversals (institute_id,original_payment_id,reversal_number,reason,requested_by) SELECT ?,id,?,?,? FROM fee_payments WHERE id=? AND institute_id=? AND status='POSTED'");
        try{$stmt->execute([$instituteId,$number,$reason,$session['user_id'],$paymentId,$instituteId]);}
        catch(PDOException $e){if((string)$e->getCode()==='23000')api_error('REVERSAL_CONFLICT','Payment or reversal number is invalid.',409);throw $e;}
        if($stmt->rowCount()!==1)api_error('PAYMENT_NOT_REVERSIBLE','Posted payment was not found.',404);
        api_json(['id'=>(int)$pdo->lastInsertId(),'status'=>'PENDING'],201);
    }
    $body=api_body();$decision=$body['decision']??'';
    if($action==='approve'&&!in_array($decision,['APPROVED','REJECTED'],true))api_error('VALIDATION_FAILED','Decision must be APPROVED or REJECTED.',422);
    $pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT r.*,p.student_fee_account_id,p.amount,p.payment_method,p.cash_drawer_session_id,p.status AS payment_status FROM fee_payment_reversals r JOIN fee_payments p ON p.id=r.original_payment_id AND p.institute_id=r.institute_id WHERE r.id=? AND r.institute_id=? FOR UPDATE');$q->execute([$reversalId,$instituteId]);$r=$q->fetch();
        $expected=$action==='approve'?'PENDING':'APPROVED';
        if(!$r||$r['status']!==$expected){$pdo->rollBack();api_error('REVERSAL_STATE_INVALID','Reversal was not found in the expected state.',409);}
        if($action==='approve'){
            $pdo->prepare('UPDATE fee_payment_reversals SET status=?,approved_by=?,reversed_at=NULL WHERE id=? AND institute_id=?')->execute([$decision,$session['user_id'],$reversalId,$instituteId]);
        }else{
            $account=$pdo->prepare('SELECT id FROM student_fee_accounts WHERE id=? AND institute_id=? FOR UPDATE');$account->execute([$r['student_fee_account_id'],$instituteId]);
            $paidRefund=$pdo->prepare("SELECT COUNT(*) FROM fee_refunds WHERE institute_id=? AND student_fee_account_id=? AND status='PAID'");$paidRefund->execute([$instituteId,$r['student_fee_account_id']]);
            if((int)$paidRefund->fetchColumn()>0){$pdo->rollBack();api_error('REVERSAL_BLOCKED_BY_REFUND','Payment cannot be reversed after a refund payout.',409);}
            $drawerId=null;
            if($r['payment_method']==='CASH'){
                $drawer=$pdo->prepare("SELECT id FROM cash_drawer_sessions WHERE institute_id=? AND opened_by=? AND status='OPEN' FOR UPDATE");$drawer->execute([$instituteId,$session['user_id']]);$drawerId=$drawer->fetchColumn();
                if(!$drawerId){$pdo->rollBack();api_error('CASH_DRAWER_REQUIRED','Open a cash drawer before reversing cash.',409);}
            }
            $pdo->prepare("UPDATE fee_payments SET status='REVERSED' WHERE id=? AND institute_id=? AND status='POSTED'")->execute([$r['original_payment_id'],$instituteId]);
            $pdo->prepare("UPDATE fee_receipts SET status='VOID',voided_at=UTC_TIMESTAMP(),void_reason=? WHERE payment_id=? AND institute_id=? AND status='ISSUED'")->execute([$r['reason'],$r['original_payment_id'],$instituteId]);
            $amount=api_money_cents($r['amount']);
            api_fee_ledger($pdo,$instituteId,(int)$r['student_fee_account_id'],'REVERSAL','REVERSAL',$reversalId,$amount,0,(int)$session['user_id']);
            if($drawerId){$movement=$pdo->prepare("INSERT INTO cash_drawer_movements (institute_id,cash_drawer_session_id,movement_type,source_type,source_id,amount,created_by) VALUES (?,?,'PAYMENT_REVERSAL_OUT','REVERSAL',?,?,?)");$movement->execute([$instituteId,$drawerId,$reversalId,$r['amount'],$session['user_id']]);}
            $pdo->prepare("UPDATE fee_payment_reversals SET status='EXECUTED',approved_by=?,reversed_at=UTC_TIMESTAMP() WHERE id=? AND institute_id=?")->execute([$session['user_id'],$reversalId,$instituteId]);
        }
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    api_json(['ok'=>true,'status'=>$action==='approve'?$decision:'EXECUTED']);
}

function api_fee_workflow_registry(array $session, int $instituteId, string $kind): never
{
    api_authorize_institute($session, $instituteId, 'fees.view');
    $sql = match ($kind) {
        'fee-adjustments' => "SELECT a.id,a.student_fee_account_id,a.student_fee_charge_id,a.adjustment_number,a.adjustment_type,a.amount,a.reason,a.status,a.created_at,st.full_name FROM student_fee_charge_adjustments a JOIN student_fee_accounts fa ON fa.id=a.student_fee_account_id AND fa.institute_id=a.institute_id JOIN enrollments e ON e.id=fa.enrollment_id AND e.institute_id=fa.institute_id JOIN students st ON st.id=e.student_id AND st.institute_id=e.institute_id WHERE a.institute_id=? ORDER BY a.created_at DESC,a.id DESC",
        'fee-waivers' => "SELECT w.id,w.student_fee_account_id,w.waiver_number,w.amount,w.reason,w.status,w.created_at,st.full_name FROM fee_waivers w JOIN student_fee_accounts fa ON fa.id=w.student_fee_account_id AND fa.institute_id=w.institute_id JOIN enrollments e ON e.id=fa.enrollment_id AND e.institute_id=fa.institute_id JOIN students st ON st.id=e.student_id AND st.institute_id=e.institute_id WHERE w.institute_id=? ORDER BY w.created_at DESC,w.id DESC",
        'fee-refunds' => "SELECT r.id,r.student_fee_account_id,r.refund_number,r.amount,r.refund_method,r.reference_number,r.reason,r.status,r.created_at,st.full_name FROM fee_refunds r JOIN student_fee_accounts fa ON fa.id=r.student_fee_account_id AND fa.institute_id=r.institute_id JOIN enrollments e ON e.id=fa.enrollment_id AND e.institute_id=fa.institute_id JOIN students st ON st.id=e.student_id AND st.institute_id=e.institute_id WHERE r.institute_id=? ORDER BY r.created_at DESC,r.id DESC",
        'payment-reversals' => "SELECT r.id,r.original_payment_id,p.student_fee_account_id,r.reversal_number,r.reason,r.status,r.created_at,st.full_name FROM fee_payment_reversals r JOIN fee_payments p ON p.id=r.original_payment_id AND p.institute_id=r.institute_id JOIN student_fee_accounts fa ON fa.id=p.student_fee_account_id AND fa.institute_id=p.institute_id JOIN enrollments e ON e.id=fa.enrollment_id AND e.institute_id=fa.institute_id JOIN students st ON st.id=e.student_id AND st.institute_id=e.institute_id WHERE r.institute_id=? ORDER BY r.created_at DESC,r.id DESC",
        default => throw new LogicException('Unsupported fee workflow registry.'),
    };
    $stmt = api_db()->prepare($sql);
    $stmt->execute([$instituteId]);
    api_json(['data' => $stmt->fetchAll()]);
}

function api_fee_extra_routes(string $method,string $path,?array $session):bool
{
    if(!$session && preg_match('#^/api/institutes/[1-9][0-9]*/(fee-adjustments|fee-waivers|fee-refunds|payment-reversals)(/|$)#',$path))api_error('UNAUTHENTICATED','Sign in to continue.',401);
    if($method==='GET'&&preg_match('#^/api/institutes/([1-9][0-9]*)/(fee-adjustments|fee-waivers|fee-refunds|payment-reversals)$#',$path,$m)===1){
        api_fee_workflow_registry($session,(int)$m[1],$m[2]);
    }
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-adjustments$#',$path,$m)===1&&$method==='POST')api_fee_adjustment($session,(int)$m[1],'request');
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-adjustments/([1-9][0-9]*)/decision$#',$path,$m)===1&&$method==='POST')api_fee_adjustment($session,(int)$m[1],'approve',(int)$m[2]);
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-waivers$#',$path,$m)===1&&$method==='POST')api_waiver($session,(int)$m[1],'request');
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-waivers/([1-9][0-9]*)/decision$#',$path,$m)===1&&$method==='POST')api_waiver($session,(int)$m[1],'approve',(int)$m[2]);
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-refunds$#',$path,$m)===1&&$method==='POST')api_refund($session,(int)$m[1],'request');
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-refunds/([1-9][0-9]*)/approve$#',$path,$m)===1&&$method==='POST')api_refund($session,(int)$m[1],'approve',(int)$m[2]);
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-refunds/([1-9][0-9]*)/pay$#',$path,$m)===1&&$method==='POST')api_refund($session,(int)$m[1],'pay',(int)$m[2]);
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/payment-reversals$#',$path,$m)===1&&$method==='POST')api_reversal($session,(int)$m[1],'request');
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/payment-reversals/([1-9][0-9]*)/decision$#',$path,$m)===1&&$method==='POST')api_reversal($session,(int)$m[1],'approve',(int)$m[2]);
    if(preg_match('#^/api/institutes/([1-9][0-9]*)/payment-reversals/([1-9][0-9]*)/execute$#',$path,$m)===1&&$method==='POST')api_reversal($session,(int)$m[1],'execute',(int)$m[2]);
    return false;
}
