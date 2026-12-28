<?php
declare(strict_types=1);

require_once __DIR__ . '/FeeApi.php';
require_once __DIR__ . '/FeeReminders.php';
require_once __DIR__ . '/LeaverFee.php';

final class FeeReadApi extends ApiModule
{

    public function feeAccountList(array $session,int $instituteId):never
    {
        $this->authorizeInstitute($session,$instituteId,'fees.view');
        // Trainee pickers ask only for accounts with money due, or (refunds) with credit to return.
        $balance=match($this->request->query('balance')){'DUE'=>' AND lb.balance>0','CREDIT'=>' AND lb.balance<0',default=>''};
        $this->respondList(
            'SELECT a.id,a.enrollment_id,a.fee_structure_id,a.account_status,a.next_due_date,
                    st.full_name,st.mobile_number,ad.application_number,ad.state_registration_number,b.batch_code,COALESCE(lb.balance,0) AS balance,
                    COALESCE((SELECT SUM(w.amount) FROM fee_waivers w WHERE w.institute_id=a.institute_id AND w.student_fee_account_id=a.id AND w.status=\'PENDING\'),0) AS pending_waiver,
                    ' . LeaverFee::COLUMN . ' AS not_started_fee,
                    EXISTS(SELECT 1 FROM student_fee_charge_adjustments r WHERE r.institute_id=a.institute_id AND r.student_fee_account_id=a.id AND r.not_started_fee=1 AND r.status=\'PENDING\') AS removal_requested',
            // The institute's ledger is totalled once per account and joined, so the cost does not depend on
            // the database choosing the right index for a per-row subquery (it can pick a full scan per account).
            'FROM student_fee_accounts a
             LEFT JOIN (SELECT student_fee_account_id,SUM(debit_amount-credit_amount) AS balance FROM student_fee_ledger_entries
                        WHERE institute_id=? GROUP BY student_fee_account_id) lb ON lb.student_fee_account_id=a.id
             JOIN enrollments e ON e.id=a.enrollment_id AND e.institute_id=a.institute_id
             JOIN students st ON st.id=e.student_id AND st.institute_id=e.institute_id
             JOIN admissions ad ON ad.id=e.admission_id AND ad.institute_id=e.institute_id
             JOIN batches b ON b.id=ad.batch_id AND b.institute_id=ad.institute_id',
            'a.institute_id=?'.$balance,[$instituteId,$instituteId],'st.full_name,a.id',
            ['st.full_name','st.mobile_number','ad.application_number','ad.state_registration_number','b.batch_code','a.account_status','CAST(a.id AS CHAR)'],
            ['account_status'=>'a.account_status'],
        );
    }

    public function feeReceipts(array $session,int $instituteId,int $accountId):never
    {
        $this->authorizeInstitute($session,$instituteId,'fees.view');
        $stmt=$this->db->prepare('SELECT id,payment_id,receipt_number,receipt_book_number,received_amount,payment_method,payment_reference,issued_at,(SELECT username FROM users WHERE users.id=fee_receipts.issued_by) AS issued_by,status,voided_at,void_reason FROM fee_receipts WHERE institute_id=? AND student_fee_account_id=? ORDER BY issued_at DESC');
        $stmt->execute([$instituteId,$accountId]);ApiResponse::json(['data'=>$stmt->fetchAll()]);
    }

    public function feeAccountDetail(array $session,int $instituteId,int $accountId):never
    {
        $this->authorizeInstitute($session,$instituteId,'fees.view');
        $pdo=$this->db;
        $account=$pdo->prepare(
            'SELECT a.id,a.enrollment_id,a.fee_structure_id,a.account_status,a.next_due_date,a.created_at,a.opening_reason,
                    st.full_name,st.mobile_number,ad.application_number,ad.state_registration_number,b.batch_code,
                    fs.structure_name,fs.version_no,t.trade_name,
                    COALESCE((SELECT SUM(l.debit_amount-l.credit_amount) FROM student_fee_ledger_entries l WHERE l.institute_id=a.institute_id AND l.student_fee_account_id=a.id),0) AS balance
             FROM student_fee_accounts a
             JOIN enrollments e ON e.id=a.enrollment_id AND e.institute_id=a.institute_id
             JOIN students st ON st.id=e.student_id AND st.institute_id=e.institute_id
             JOIN admissions ad ON ad.id=e.admission_id AND ad.institute_id=e.institute_id
             JOIN batches b ON b.id=ad.batch_id AND b.institute_id=ad.institute_id
             JOIN fee_structures fs ON fs.id=a.fee_structure_id AND fs.institute_id=a.institute_id
             JOIN itsu_register g ON g.id=b.itsu_register_id AND g.institute_id=b.institute_id
             JOIN trade_units u ON u.id=g.trade_unit_id AND u.institute_id=g.institute_id
             JOIN cts_trades t ON t.id=u.cts_trade_id
             WHERE a.institute_id=? AND a.id=?'
        );
        $account->execute([$instituteId,$accountId]);
        $row=$account->fetch();
        if(!$row)ApiResponse::error('FEE_ACCOUNT_NOT_FOUND','Fee account was not found.',404);
        $row['later_year_fee']=FeeReminders::laterYearFee($pdo,$instituteId,$accountId);

        $queries=[
            'charges'=>['SELECT c.id,c.fee_head_id,COALESCE(c.description,h.head_name) AS head_name,c.amount,c.charged_at,
                               COALESCE((SELECT SUM(pa.allocated_amount) FROM fee_payment_allocations pa JOIN fee_payments p ON p.id=pa.fee_payment_id AND p.institute_id=pa.institute_id WHERE pa.institute_id=c.institute_id AND pa.student_fee_charge_id=c.id AND p.status=\'POSTED\'),0) AS paid_amount,
                               COALESCE((SELECT SUM(wa.allocated_amount) FROM fee_waiver_allocations wa JOIN fee_waivers w ON w.id=wa.fee_waiver_id AND w.institute_id=wa.institute_id WHERE wa.institute_id=c.institute_id AND wa.student_fee_charge_id=c.id AND w.status=\'APPROVED\'),0) AS waived_amount
                               ,COALESCE((SELECT SUM(CASE WHEN ad.adjustment_type=\'DEBIT\' THEN ad.amount ELSE -ad.amount END) FROM student_fee_charge_adjustments ad WHERE ad.institute_id=c.institute_id AND ad.student_fee_charge_id=c.id AND ad.status=\'APPROVED\'),0) AS adjusted_amount
                               ,COALESCE((SELECT SUM(ra.allocated_amount) FROM fee_refund_allocations ra JOIN fee_refunds rf ON rf.id=ra.fee_refund_id AND rf.institute_id=ra.institute_id AND rf.status=\'PAID\' WHERE ra.institute_id=c.institute_id AND ra.student_fee_charge_id=c.id),0) AS refunded_amount
                        FROM student_fee_charges c JOIN fee_heads h ON h.id=c.fee_head_id AND h.institute_id=c.institute_id
                        WHERE c.institute_id=? AND c.student_fee_account_id=? ORDER BY c.charged_at,c.id'],
            'payments'=>['SELECT p.id,p.payment_number,p.amount,p.payment_method,p.reference_number,p.payment_date,p.status,r.receipt_number,r.receipt_book_number
                          FROM fee_payments p LEFT JOIN fee_receipts r ON r.payment_id=p.id AND r.institute_id=p.institute_id
                          WHERE p.institute_id=? AND p.student_fee_account_id=? ORDER BY p.payment_date DESC,p.id DESC'],
            'receipts'=>['SELECT id,payment_id,receipt_number,receipt_book_number,received_amount,payment_method,payment_reference,issued_at,status,voided_at,void_reason FROM fee_receipts WHERE institute_id=? AND student_fee_account_id=? ORDER BY issued_at DESC,id DESC'],
            'ledger'=>['SELECT id,entry_type,source_type,source_id,debit_amount,credit_amount,posted_at FROM student_fee_ledger_entries WHERE institute_id=? AND student_fee_account_id=? ORDER BY posted_at DESC,id DESC'],
            'due_updates'=>['SELECT id,payment_id,previous_due_date,next_due_date,change_source,reason,(SELECT username FROM users WHERE users.id=fee_due_updates.updated_by) AS updated_by,created_at FROM fee_due_updates WHERE institute_id=? AND student_fee_account_id=? ORDER BY created_at DESC,id DESC'],
            'extra_charges'=>['SELECT e.extra_charge_number,h.head_name,e.description,e.amount,e.status,e.reason,e.decision_reason,e.created_at FROM fee_extra_charges e JOIN fee_heads h ON h.id=e.fee_head_id AND h.institute_id=e.institute_id WHERE e.institute_id=? AND e.student_fee_account_id=? ORDER BY e.created_at DESC,e.id DESC'],
        ];
        $data=['account'=>$row];
        foreach($queries as $key=>[$sql]){$q=$pdo->prepare($sql);$q->execute([$instituteId,$accountId]);$data[$key]=$q->fetchAll();}
        // What changed the balance besides charges and payments (the fee statement lists these).
        $corrections=$pdo->prepare(
            "SELECT 'WAIVER' AS entry_type,waiver_number AS entry_number,amount,reason,approved_at AS decided_at FROM fee_waivers
              WHERE institute_id=? AND student_fee_account_id=? AND status='APPROVED'
             UNION ALL SELECT adjustment_type,adjustment_number,amount,reason,approved_at FROM student_fee_charge_adjustments
              WHERE institute_id=? AND student_fee_account_id=? AND status='APPROVED'
             UNION ALL SELECT 'REFUND',refund_number,amount,reason,refunded_at FROM fee_refunds
              WHERE institute_id=? AND student_fee_account_id=? AND status='PAID'
             UNION ALL SELECT 'REVERSAL',r.reversal_number,p.amount,r.reason,r.reversed_at FROM fee_payment_reversals r
              JOIN fee_payments p ON p.id=r.original_payment_id AND p.institute_id=r.institute_id
              WHERE r.institute_id=? AND p.student_fee_account_id=? AND r.status='EXECUTED'
             ORDER BY decided_at"
        );
        $corrections->execute([$instituteId,$accountId,$instituteId,$accountId,$instituteId,$accountId,$instituteId,$accountId]);
        $data['corrections']=$corrections->fetchAll();
        ApiResponse::json(['data'=>$data]);
    }

    public function feeDueDate(array $session,int $instituteId,int $accountId):never
    {
        $this->security->csrfGuard($session);$this->authorizeInstitute($session,$instituteId,'fees.sensitive');
        $body=$this->validatedBody();$date=$body['next_due_date']??null;$reason=trim((string)($body['reason']??''));
        if(($date!==null&&!DateValue::isValid($date))||$reason===''||Text::length($reason)>500)ApiResponse::error('VALIDATION_FAILED','Due date and reason are invalid.',422);
        $pdo=$this->db;$pdo->beginTransaction();
        try{
            $account=$pdo->prepare('SELECT next_due_date FROM student_fee_accounts WHERE id=? AND institute_id=? AND account_status=\'OPEN\' FOR UPDATE');
            $account->execute([$accountId,$instituteId]);$row=$account->fetch();
            if(!$row){$pdo->rollBack();ApiResponse::error('FEE_ACCOUNT_NOT_FOUND','Open fee account was not found.',404);}
            FeePosting::assertDueDateAllowed($pdo,$instituteId,$accountId,$date,$row['next_due_date']);
            $q=$pdo->prepare('SELECT COALESCE(SUM(debit_amount-credit_amount),0) FROM student_fee_ledger_entries WHERE institute_id=? AND student_fee_account_id=?');$q->execute([$instituteId,$accountId]);
            $balance=Money::parseSignedCents((string)$q->fetchColumn());
            if(($balance>0&&$date===null)||($balance<=0&&$date!==null)){
                $pdo->rollBack();ApiResponse::error('DUE_DATE_BALANCE_MISMATCH','Open balances need a due date; settled accounts must clear it.',409);
            }
            $pdo->prepare('UPDATE student_fee_accounts SET next_due_date=? WHERE id=? AND institute_id=?')->execute([$date,$accountId,$instituteId]);
            $pdo->prepare("INSERT INTO fee_due_updates (institute_id,student_fee_account_id,previous_due_date,next_due_date,change_source,reason,updated_by) VALUES (?,?,?,?, 'MANUAL',?,?)")
                ->execute([$instituteId,$accountId,$row['next_due_date'],$date,$reason,$session['user_id']]);
            $this->audit((int)$session['user_id'],null,$instituteId,'DUE_DATE_CHANGED','SUCCESS', 'fee_account', $accountId);
            $pdo->commit();
        }catch(FeePostingException $e){if($pdo->inTransaction())$pdo->rollBack();ApiResponse::error($e->errorCode,$e->getMessage(),$e->status);
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        ApiResponse::json(['ok'=>true,'next_due_date'=>$date]);
    }

    public function feeAccountClose(array $session,int $instituteId,int $accountId,string $action):never
    {
        $this->security->csrfGuard($session);$this->authorizeInstitute($session,$instituteId,'fees.sensitive');
        $body=$action==='reopen'?$this->validatedBody():[];$date=$body['next_due_date']??null;$reason=trim((string)($body['reason']??''));
        if ($date === '') $date = null;
        if($action==='reopen'&&(($date!==null&&(!is_string($date)||!DateValue::isValid($date)))||$reason===''||Text::length($reason)>500))
            ApiResponse::error('VALIDATION_FAILED','Reopening needs a reason of up to 500 characters; a next due date is needed only when an outstanding balance remains.',422);
        $pdo=$this->db;$pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT account_status,next_due_date FROM student_fee_accounts WHERE id=? AND institute_id=? FOR UPDATE');
            $q->execute([$accountId,$instituteId]);$row=$q->fetch();
            $expected=$action==='close'?'OPEN':'CLOSED';
            if(!$row||$row['account_status']!==$expected){$pdo->rollBack();ApiResponse::error('FEE_ACCOUNT_STATE_INVALID','Fee account is not in the expected state.',409);}
            $balance=$pdo->prepare('SELECT COALESCE(SUM(debit_amount-credit_amount),0) FROM student_fee_ledger_entries WHERE institute_id=? AND student_fee_account_id=?');
            $balance->execute([$instituteId,$accountId]);$net=Money::parseSignedCents((string)$balance->fetchColumn());
            if($action==='close'&&($net!==0||$row['next_due_date']!==null)){
                $pdo->rollBack();ApiResponse::error('FEE_ACCOUNT_BALANCE_INVALID','Only a settled account can close.',409);
            }
            $waiting=$pdo->prepare("SELECT waiver_number FROM fee_waivers WHERE institute_id=? AND student_fee_account_id=? AND status='PENDING' LIMIT 1");
            $waiting->execute([$instituteId,$accountId]);
            if($action==='close'&&($number=$waiting->fetchColumn())){
                $pdo->rollBack();ApiResponse::error('WAIVER_PENDING',"Waiver {$number} of this account is waiting. The Principal approves or rejects it before the account is closed.",409);
            }
            $adjustment=$pdo->prepare("SELECT adjustment_number FROM student_fee_charge_adjustments WHERE institute_id=? AND student_fee_account_id=? AND status='PENDING' ORDER BY id LIMIT 1");
            $adjustment->execute([$instituteId,$accountId]);
            if($action==='close'&&($number=$adjustment->fetchColumn())){
                $pdo->rollBack();ApiResponse::error('ADJUSTMENT_PENDING',"Adjustment {$number} of this account is waiting. The Principal approves or rejects it before the account is closed.",409);
            }
            $extraCharge=$pdo->prepare("SELECT extra_charge_number FROM fee_extra_charges WHERE institute_id=? AND student_fee_account_id=? AND status='PENDING' ORDER BY id LIMIT 1");
            $extraCharge->execute([$instituteId,$accountId]);
            if($action==='close'&&($number=$extraCharge->fetchColumn())){
                $pdo->rollBack();ApiResponse::error('EXTRA_CHARGE_PENDING',"Extra charge {$number} of this account is waiting. The Principal approves or rejects it before the account is closed.",409);
            }
            // A normal close is only allowed on a settled account, so its reopen needs no due date: the
            // account goes back to OPEN and remains settled until a later charge creates a balance. A
            // legacy closed account that still carries a debit needs a due date when it is reopened.
            if($action==='reopen'&&$net>0&&$date===null){
                $pdo->rollBack();ApiResponse::error('NEXT_DUE_DATE_REQUIRED','Set a next due date for the outstanding balance.',422);
            }
            if($action==='reopen'&&$net<=0&&$date!==null){
                $pdo->rollBack();ApiResponse::error('DUE_DATE_BALANCE_MISMATCH','A settled account is reopened without a due date; a due date is needed only when an outstanding balance remains.',409);
            }
            if($action==='reopen'&&$date!==null)FeePosting::assertDueDateAllowed($pdo,$instituteId,$accountId,$date,null);
            $status=$action==='close'?'CLOSED':'OPEN';
            if($action==='close'){
                $pdo->prepare('UPDATE student_fee_accounts SET account_status=? WHERE id=? AND institute_id=?')->execute([$status,$accountId,$instituteId]);
            }else{
                $pdo->prepare('UPDATE student_fee_accounts SET account_status=?, next_due_date=? WHERE id=? AND institute_id=?')
                    ->execute([$status,$date,$accountId,$instituteId]);
                // fee_due_updates is also the account's dated note trail. A settled reopen has no due date
                // change but still keeps the required reason here (both dates NULL, MANUAL).
                $pdo->prepare("INSERT INTO fee_due_updates (institute_id,student_fee_account_id,previous_due_date,next_due_date,change_source,reason,updated_by) VALUES (?,?,?,?,'MANUAL',?,?)")
                    ->execute([$instituteId,$accountId,$row['next_due_date'],$date,$reason,$session['user_id']]);
            }
            // Who closed or reopened the account, and when (audit log; the account row keeps only its status).
            $this->audit((int)$session['user_id'],null,$instituteId,$action==='close'?'FEE_ACCOUNT_CLOSED':'FEE_ACCOUNT_REOPENED','SUCCESS', 'fee_account', $accountId);
            $pdo->commit();
        }catch(FeePostingException $e){if($pdo->inTransaction())$pdo->rollBack();ApiResponse::error($e->errorCode,$e->getMessage(),$e->status);
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        ApiResponse::json(['ok'=>true,'account_status'=>$status]);
    }

    public function cashAdjustment(array $session,int $instituteId):never
    {
        $this->security->csrfGuard($session);$this->authorizeInstitute($session,$instituteId,'fees.sensitive');
        $body=$this->validatedBody();$drawerId=filter_var($body['drawer_id']??null,FILTER_VALIDATE_INT);
        $type=$body['movement_type']??'';$amount=Money::parseCents($body['amount']??null);
        $reason=trim((string)($body['reason']??''));
        if(!$drawerId||!in_array($type,['ADJUSTMENT_IN','ADJUSTMENT_OUT'],true)||$amount===false||$amount<1||$reason===''||Text::length($reason)>255)
            ApiResponse::error('VALIDATION_FAILED','Cash adjustment details and a reason of up to 255 characters are required.',422);
        $pdo=$this->db;
        $pdo->beginTransaction();
        try {
            // The Principal (fees.sensitive) may adjust any open drawer of the institute, so a shortage or excess found
            // when counting a cashier's drawer is corrected before it is closed. The movement records who posted it.
            $drawer=$pdo->prepare("SELECT id FROM cash_drawer_sessions WHERE id=? AND institute_id=? AND status='OPEN' FOR UPDATE");
            $drawer->execute([$drawerId,$instituteId]);
            if(!$drawer->fetchColumn()) {
                $pdo->rollBack();
                ApiResponse::error('DRAWER_NOT_OPEN','Open drawer was not found in this institute.',404);
            }
            if ($type === 'ADJUSTMENT_OUT') {
                CashDrawer::requirePayoutCapacity($pdo, $instituteId, (int) $drawerId, $amount,
                    'Cash drawer balance is too low for this adjustment.');
            }
            $stmt=$pdo->prepare('INSERT INTO cash_drawer_movements (institute_id,cash_drawer_session_id,movement_type,source_type,source_id,amount,reason,created_by) VALUES (?,?,?,?,NULL,?,?,?)');
            $stmt->execute([$instituteId,$drawerId,$type,'MANUAL_ADJUSTMENT',Money::formatCents($amount),$reason,$session['user_id']]);
            $id=(int)$pdo->lastInsertId();
            $this->audit((int)$session['user_id'],null,$instituteId,'CASH_DRAWER_ADJUSTED','SUCCESS', 'cash_drawer', (int) $drawerId);
            $pdo->commit();
        } catch (CashDrawerException $error) {
            if($pdo->inTransaction())$pdo->rollBack();
            ApiResponse::error($error->errorCode, $error->getMessage(), $error->status);
        } catch (Throwable $error) {
            if($pdo->inTransaction())$pdo->rollBack();
            throw $error;
        }
        ApiResponse::json(['id'=>$id],201);
    }
    public function cashDrawers(array $session,int $instituteId):never
    {
        $this->authorizeInstitute($session,$instituteId,'fees.view');
        $this->respondList(
            'SELECT d.id,d.opened_by,opener.username AS opened_by_name,d.opened_at,d.opening_balance,d.closed_by,closer.username AS closed_by_name,d.closed_at,
                    d.expected_closing_balance,d.actual_closing_balance,d.difference_amount,d.closing_note,d.status',
            'FROM cash_drawer_sessions d JOIN users opener ON opener.id=d.opened_by LEFT JOIN users closer ON closer.id=d.closed_by',
            'd.institute_id=?', [$instituteId], 'd.opened_at DESC, d.id DESC',
            ['opener.username', 'd.status', 'd.closing_note', 'CAST(d.id AS CHAR)'],
            ['status' => 'd.status'],
        );
    }

    public function cashMovementRegistry(array $session,int $instituteId):never
    {
        $this->authorizeInstitute($session,$instituteId,'fees.view');
        // Cash taken back for a reversed payment or a refund leaves the drawer of the person who pays it out, which is
        // usually not the drawer that took the original payment (that one is often closed by then). original_drawer_id
        // names the drawer that received the reversed payment, so both sides can be traced.
        $this->respondList(
            'SELECT m.id,m.cash_drawer_session_id,m.movement_type,m.source_type,m.source_id,
                    m.amount,m.reason,m.created_by,u.username AS created_by_name,m.created_at,
                    original.cash_drawer_session_id AS original_drawer_id',
            "FROM cash_drawer_movements m
             JOIN users u ON u.id=m.created_by
             LEFT JOIN fee_payment_reversals r ON m.source_type='REVERSAL' AND r.id=m.source_id AND r.institute_id=m.institute_id
             LEFT JOIN fee_payments original ON original.id=r.original_payment_id AND original.institute_id=r.institute_id",
            'm.institute_id=?', [$instituteId], 'm.created_at DESC, m.id DESC',
            ['u.username', 'm.movement_type', 'm.source_type', 'm.reason', 'CAST(m.cash_drawer_session_id AS CHAR)'],
            ['movement_type' => 'm.movement_type'],
        );
    }

    /** Adds the fee heads each payment was applied to, with their amounts (shown in the details and on the receipt). */
    private function withFeeItems(int $instituteId,array $rows,string $paymentKey):array
    {
        $ids=array_values(array_unique(array_map(static fn(array $row):int=>(int)$row[$paymentKey],$rows)));
        $items=[];
        if($ids!==[]){
            $stmt=$this->db->prepare(
                'SELECT pa.fee_payment_id,h.head_code,COALESCE(c.description,h.head_name) AS head_name,pa.allocated_amount AS amount
                 FROM fee_payment_allocations pa
                 JOIN student_fee_charges c ON c.id=pa.student_fee_charge_id AND c.institute_id=pa.institute_id
                 JOIN fee_heads h ON h.id=c.fee_head_id AND h.institute_id=c.institute_id
                 WHERE pa.institute_id=? AND pa.fee_payment_id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY pa.id'
            );
            $stmt->execute([$instituteId,...$ids]);
            foreach($stmt->fetchAll() as $item)$items[$item['fee_payment_id']][]=['head_code'=>$item['head_code'],'head_name'=>$item['head_name'],'amount'=>$item['amount']];
        }
        foreach($rows as &$row)$row['fee_items']=$items[$row[$paymentKey]]??[];
        unset($row);
        return $rows;
    }

    /** Trainee, admission and trade of a fee account, joined from %s (the account id column). */
    private const ACCOUNT_TRAINEE_JOINS='JOIN student_fee_accounts fa ON fa.id=%s AND fa.institute_id=%s
             JOIN enrollments e ON e.id=fa.enrollment_id AND e.institute_id=fa.institute_id
             JOIN students st ON st.id=e.student_id AND st.institute_id=e.institute_id
             JOIN admissions ad ON ad.id=e.admission_id AND ad.institute_id=e.institute_id
             LEFT JOIN batches b ON b.id=ad.batch_id AND b.institute_id=ad.institute_id
             LEFT JOIN itsu_register iu ON iu.id=b.itsu_register_id AND iu.institute_id=b.institute_id
             LEFT JOIN trade_units tu ON tu.id=iu.trade_unit_id AND tu.institute_id=iu.institute_id
             LEFT JOIN cts_trades t ON t.id=tu.cts_trade_id';

    // The registers answer one page with ?limit=&offset=&q= (search), or the whole list without limit.
    public function feePaymentRegistry(array $session,int $instituteId):never
    {
        $this->authorizeInstitute($session,$instituteId,'fees.view');
        $this->respondList(
            'SELECT p.id,p.student_fee_account_id,p.payment_number,p.amount,p.payment_method,
                    p.reference_number,p.payment_date,p.status,st.full_name,r.receipt_number,r.receipt_book_number,r.status AS receipt_status,r.void_reason,
                    ad.application_number,t.trade_name,
                    (SELECT username FROM users WHERE users.id=p.collected_by) AS issued_by',
            'FROM fee_payments p '.sprintf(self::ACCOUNT_TRAINEE_JOINS,'p.student_fee_account_id','p.institute_id').'
             LEFT JOIN fee_receipts r ON r.payment_id=p.id AND r.institute_id=p.institute_id',
            'p.institute_id=?',[$instituteId],'p.payment_date DESC,p.id DESC',
            ['st.full_name','p.payment_number','r.receipt_number','r.receipt_book_number','p.reference_number','ad.application_number'],
            ['status'=>'p.status'],
            fn(array $rows):array=>$this->withFeeItems($instituteId,$rows,'id'),
        );
    }

    public function feeReceiptRegistry(array $session,int $instituteId):never
    {
        $this->authorizeInstitute($session,$instituteId,'fees.view');
        $this->respondList(
            'SELECT r.id,r.student_fee_account_id,r.payment_id,r.receipt_number,r.receipt_book_number,r.received_amount,
                    r.payment_method,r.payment_reference,r.issued_at,r.status,r.voided_at,r.void_reason,
                    st.full_name,p.payment_number,ad.application_number,t.trade_name,
                    (SELECT username FROM users WHERE users.id=r.issued_by) AS issued_by',
            'FROM fee_receipts r '.sprintf(self::ACCOUNT_TRAINEE_JOINS,'r.student_fee_account_id','r.institute_id').'
             JOIN fee_payments p ON p.id=r.payment_id AND p.institute_id=r.institute_id',
            'r.institute_id=?',[$instituteId],'r.issued_at DESC,r.id DESC',
            ['st.full_name','r.receipt_number','r.receipt_book_number','p.payment_number','r.payment_reference','ad.application_number'],
            ['status'=>'r.status'],
            fn(array $rows):array=>$this->withFeeItems($instituteId,$rows,'payment_id'),
        );
    }

    public function feeLedgerRegistry(array $session,int $instituteId):never
    {
        $this->authorizeInstitute($session,$instituteId,'fees.view');
        $this->respondList(
            'SELECT l.id,l.student_fee_account_id,st.full_name,l.entry_type,l.source_type,
                    l.source_id,l.debit_amount,l.credit_amount,l.posted_at',
            'FROM student_fee_ledger_entries l
             JOIN student_fee_accounts fa ON fa.id=l.student_fee_account_id AND fa.institute_id=l.institute_id
             JOIN enrollments e ON e.id=fa.enrollment_id AND e.institute_id=fa.institute_id
             JOIN students st ON st.id=e.student_id AND st.institute_id=e.institute_id',
            'l.institute_id=?',[$instituteId],'l.posted_at DESC,l.id DESC',
            ['st.full_name','l.entry_type','CAST(l.student_fee_account_id AS CHAR)'],
            ['entry_type'=>'l.entry_type'],
        );
    }

    public function feeReadRoutes(string $method,string $path,?array $session):bool
    {
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/(fee-receipts|fee-ledger)$#',$path,$m)===1&&$method==='GET'){
            if(!$session)ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            if($m[2]==='fee-receipts')$this->feeReceiptRegistry($session,(int)$m[1]);
            $this->feeLedgerRegistry($session,(int)$m[1]);
        }
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-payments$#',$path,$m)===1&&$method==='GET'){
            if(!$session)ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->feePaymentRegistry($session,(int)$m[1]);
        }
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/cash-drawer-movements$#',$path,$m)===1&&$method==='GET'){
            if(!$session)ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->cashMovementRegistry($session,(int)$m[1]);
        }
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/cash-drawers$#',$path,$m)===1&&$method==='GET'){
            if(!$session)ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->cashDrawers($session,(int)$m[1]);
        }
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/cash-drawers/adjustments$#',$path,$m)===1&&$method==='POST'){
            if(!$session)ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->cashAdjustment($session,(int)$m[1]);
        }
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)/(close|reopen)$#',$path,$m)===1&&$method==='POST'){
            if(!$session)ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->feeAccountClose($session,(int)$m[1],(int)$m[2],$m[3]);
        }

        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts$#',$path,$m)===1&&$method==='GET'){
            if(!$session)ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->feeAccountList($session,(int)$m[1]);
        }
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)/receipts$#',$path,$m)===1&&$method==='GET'){
            if(!$session)ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->feeReceipts($session,(int)$m[1],(int)$m[2]);
        }
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)$#',$path,$m)===1&&$method==='GET'){
            if(!$session)ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->feeAccountDetail($session,(int)$m[1],(int)$m[2]);
        }
        if(preg_match('#^/api/institutes/([1-9][0-9]*)/fee-accounts/([1-9][0-9]*)/due-date$#',$path,$m)===1&&$method==='POST'){
            if(!$session)ApiResponse::error('UNAUTHENTICATED','Sign in to continue.',401);
            $this->feeDueDate($session,(int)$m[1],(int)$m[2]);
        }
        if (preg_match('#^/api/institutes/([1-9][0-9]*)/fee-report$#', $path, $m) === 1 && $method === 'GET') {
            if (!$session) ApiResponse::error('UNAUTHENTICATED', 'Sign in to continue.', 401);
            $this->feeCollectionReport($session, (int) $m[1]);
            return true;
        }
        return false;
    }

    /**
     * Institute-wide fee collection report.
     * Aggregates: outstanding by batch/trade, aging, collections by period, payment methods, waivers/refunds/reversals.
     */
    public function feeCollectionReport(array $session, int $instituteId): never
    {
        $this->authorizeInstitute($session, $instituteId, 'fees.view');
        $pdo = $this->db;

        // --- Overall Summary ---
        // The ledger is totalled once per account before the join: joining the raw ledger rows would
        // repeat each account once per entry and inflate the account counts. Outstanding is the sum
        // of each account's own net debit; an account in credit cannot cancel another's debt.
        $summary = $pdo->prepare(
            "SELECT
                COUNT(DISTINCT a.id) AS total_accounts,
                SUM(CASE WHEN a.account_status = 'OPEN' THEN 1 ELSE 0 END) AS open_accounts,
                SUM(CASE WHEN a.account_status = 'CLOSED' THEN 1 ELSE 0 END) AS closed_accounts,
                COALESCE(SUM(GREATEST(l.balance, 0)), 0) AS total_outstanding,
                COALESCE(SUM(GREATEST(-l.balance, 0)), 0) AS total_credit
             FROM student_fee_accounts a
             LEFT JOIN (
                SELECT student_fee_account_id, SUM(debit_amount - credit_amount) AS balance
                FROM student_fee_ledger_entries
                WHERE institute_id = ?
                GROUP BY student_fee_account_id
             ) l ON l.student_fee_account_id = a.id
             WHERE a.institute_id = ?"
        );
        $summary->execute([$instituteId, $instituteId]);
        $overall = $summary->fetch(PDO::FETCH_ASSOC);
        $overall['later_year_fee'] = FeeReminders::laterYearFee($pdo, $instituteId);

        // An active enrollment with no fee account has no effective fee structure yet. These trainees are
        // shown as "Pending Structure" even though no empty account row exists to count.
        $pending = $pdo->prepare(
            "SELECT COUNT(*) FROM enrollments e
             WHERE e.institute_id = ? AND e.status IN ('PROVISIONAL','ACTIVE')
               AND NOT EXISTS (SELECT 1 FROM student_fee_accounts a
                               WHERE a.institute_id = e.institute_id AND a.enrollment_id = e.id)"
        );
        $pending->execute([$instituteId]);
        $overall['pending_structure'] = (int) $pending->fetchColumn();

        // --- Collections by Month (this month and the 11 before it) ---
        // payment_date is stored in UTC, 5:30 behind India: both the month and the window are India dates.
        // The window starts on the first day of a month: a partly counted month would look like a poor collection.
        $cutoff = (new DateTimeImmutable('first day of this month 00:00', new DateTimeZone('Asia/Kolkata')))
            ->modify('-11 months')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $monthly = $pdo->prepare(
            "SELECT DATE_FORMAT(p.payment_date + INTERVAL 330 MINUTE, '%Y-%m') AS month,
                    COUNT(*) AS payment_count,
                    COALESCE(SUM(p.amount), 0) AS collected_amount,
                    SUM(CASE WHEN p.payment_method = 'CASH' THEN p.amount ELSE 0 END) AS cash_amount,
                    SUM(CASE WHEN p.payment_method = 'UPI' THEN p.amount ELSE 0 END) AS upi_amount,
                    SUM(CASE WHEN p.payment_method = 'BANK_TRANSFER' THEN p.amount ELSE 0 END) AS bank_amount,
                    SUM(CASE WHEN p.payment_method = 'CARD' THEN p.amount ELSE 0 END) AS card_amount,
                    SUM(CASE WHEN p.payment_method = 'CHEQUE' THEN p.amount ELSE 0 END) AS cheque_amount,
                    SUM(CASE WHEN p.payment_method = 'OTHER' THEN p.amount ELSE 0 END) AS other_amount
             FROM fee_payments p
             WHERE p.institute_id = ? AND p.status = 'POSTED' AND p.payment_date >= ?
             GROUP BY month ORDER BY month"
        );
        $monthly->execute([$instituteId, $cutoff]);
        $monthlyData = $monthly->fetchAll();

        // --- Collections by Batch/Trade ---
        $byBatch = $pdo->prepare(
            "SELECT b.id AS batch_id, b.batch_code, t.trade_name, t.dgt_trade_code, s.shift_name, u.unit_number,
                    COUNT(DISTINCT a.id) AS accounts,
                    SUM(CASE WHEN a.account_status = 'OPEN' THEN 1 ELSE 0 END) AS open_accounts,
                    COALESCE(SUM(GREATEST(l.balance, 0)), 0) AS outstanding,
                    COALESCE(SUM(LEAST(later.amount, GREATEST(l.balance, 0))), 0) AS later_year_fee,
                    COALESCE(SUM(GREATEST(-l.balance, 0)), 0) AS credit_balance
             FROM student_fee_accounts a
             JOIN enrollments e ON e.id = a.enrollment_id AND e.institute_id = a.institute_id
             JOIN admissions ad ON ad.id = e.admission_id AND ad.institute_id = e.institute_id
             JOIN batches b ON b.id = ad.batch_id AND b.institute_id = ad.institute_id
             JOIN itsu_register g ON g.id = b.itsu_register_id AND g.institute_id = b.institute_id
             JOIN trade_units u ON u.id = g.trade_unit_id AND u.institute_id = g.institute_id
             JOIN cts_trades t ON t.id = u.cts_trade_id
             JOIN shifts s ON s.id = g.shift_id
             LEFT JOIN (
                SELECT student_fee_account_id, SUM(debit_amount - credit_amount) AS balance
                FROM student_fee_ledger_entries
                WHERE institute_id = ?
                GROUP BY student_fee_account_id
             ) l ON l.student_fee_account_id = a.id
             LEFT JOIN (" . FeeReminders::notStartedSql() . ") later ON later.student_fee_account_id = a.id
             WHERE a.institute_id = ?
             GROUP BY b.id, b.batch_code, t.trade_name, t.dgt_trade_code, s.shift_name, u.unit_number, s.shift_number
             ORDER BY t.trade_name, u.unit_number, s.shift_number"
        );
        $today = DateValue::todayIst();
        $byBatch->execute([$instituteId, $instituteId, $today, $instituteId]);
        $batchData = $byBatch->fetchAll();

        // --- Aging Analysis (buckets by next_due_date) ---
        // An account that owes only a course year that has not started is not late: its fee is not asked for yet.
        $aging = $pdo->prepare(
            "SELECT
                SUM(CASE WHEN x.due_now > 0 AND x.next_due_date IS NULL THEN 1 ELSE 0 END) AS no_due_date,
                SUM(CASE WHEN x.due_now > 0 AND x.next_due_date < ? THEN 1 ELSE 0 END) AS overdue,
                SUM(CASE WHEN x.due_now > 0 AND x.next_due_date = ? THEN 1 ELSE 0 END) AS due_today,
                SUM(CASE WHEN x.due_now > 0 AND x.next_due_date > ? AND x.next_due_date <= DATE_ADD(?, INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS due_this_week,
                SUM(CASE WHEN x.due_now > 0 AND x.next_due_date > DATE_ADD(?, INTERVAL 7 DAY) AND x.next_due_date <= DATE_ADD(?, INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS due_this_month,
                SUM(CASE WHEN x.due_now > 0 AND x.next_due_date > DATE_ADD(?, INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS due_later,
                SUM(CASE WHEN x.due_now <= 0 AND x.balance > 0 THEN 1 ELSE 0 END) AS later_year_only
             FROM (
                SELECT a.next_due_date, COALESCE(l.balance, 0) AS balance, COALESCE(l.balance, 0) - COALESCE(later.amount, 0) AS due_now
                FROM student_fee_accounts a
                LEFT JOIN (SELECT student_fee_account_id, SUM(debit_amount - credit_amount) AS balance FROM student_fee_ledger_entries WHERE institute_id = ? GROUP BY student_fee_account_id) l ON l.student_fee_account_id = a.id
                LEFT JOIN (" . FeeReminders::notStartedSql() . ") later ON later.student_fee_account_id = a.id
                WHERE a.institute_id = ? AND a.account_status = 'OPEN'
             ) x"
        );
        $aging->execute([$today, $today, $today, $today, $today, $today, $today, $instituteId, $instituteId, $today, $instituteId]);
        $agingData = $aging->fetch(PDO::FETCH_ASSOC);

        // --- Waivers Summary ---
        $waivers = $pdo->prepare(
            "SELECT COUNT(*) AS total, SUM(CASE WHEN status = 'PENDING' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END) AS approved,
                    SUM(CASE WHEN status = 'REJECTED' THEN 1 ELSE 0 END) AS rejected,
                    COALESCE(SUM(CASE WHEN status = 'APPROVED' THEN amount ELSE 0 END), 0) AS approved_amount
             FROM fee_waivers WHERE institute_id = ?"
        );
        $waivers->execute([$instituteId]);
        $waiversData = $waivers->fetch(PDO::FETCH_ASSOC);

        // --- Refunds Summary ---
        $refunds = $pdo->prepare(
            "SELECT COUNT(*) AS total, SUM(CASE WHEN status = 'PENDING' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END) AS approved,
                    SUM(CASE WHEN status = 'PAID' THEN 1 ELSE 0 END) AS paid,
                    SUM(CASE WHEN status = 'REJECTED' THEN 1 ELSE 0 END) AS rejected,
                    COALESCE(SUM(CASE WHEN status IN ('APPROVED','PAID') THEN amount ELSE 0 END), 0) AS approved_amount,
                    COALESCE(SUM(CASE WHEN status = 'PAID' THEN amount ELSE 0 END), 0) AS paid_amount
             FROM fee_refunds WHERE institute_id = ?"
        );
        $refunds->execute([$instituteId]);
        $refundsData = $refunds->fetch(PDO::FETCH_ASSOC);

        // --- Reversals Summary ---
        $reversals = $pdo->prepare(
            "SELECT COUNT(*) AS total, SUM(CASE WHEN r.status = 'PENDING' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN r.status = 'APPROVED' THEN 1 ELSE 0 END) AS approved,
                    SUM(CASE WHEN r.status = 'EXECUTED' THEN 1 ELSE 0 END) AS executed,
                    SUM(CASE WHEN r.status = 'REJECTED' THEN 1 ELSE 0 END) AS rejected,
                    COALESCE(SUM(CASE WHEN r.status = 'EXECUTED' THEN p.amount ELSE 0 END), 0) AS reversed_amount
             FROM fee_payment_reversals r
             JOIN fee_payments p ON p.id = r.original_payment_id AND p.institute_id = r.institute_id
             WHERE r.institute_id = ?"
        );
        $reversals->execute([$instituteId]);
        $reversalsData = $reversals->fetch(PDO::FETCH_ASSOC);

        // --- Charge Adjustments Summary: the amount is what they added to (or took off) the charges ---
        $adjustments = $pdo->prepare(
            "SELECT COUNT(*) AS total, SUM(CASE WHEN status = 'PENDING' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END) AS approved,
                    SUM(CASE WHEN status = 'REJECTED' THEN 1 ELSE 0 END) AS rejected,
                    COALESCE(SUM(CASE WHEN status <> 'APPROVED' THEN 0 WHEN adjustment_type = 'DEBIT' THEN amount ELSE -amount END), 0) AS net_amount
             FROM student_fee_charge_adjustments WHERE institute_id = ?"
        );
        $adjustments->execute([$instituteId]);
        $adjustmentsData = $adjustments->fetch(PDO::FETCH_ASSOC);

        // --- Cash Drawer Summary ---
        $drawers = $pdo->prepare(
            "SELECT
                SUM(CASE WHEN status = 'OPEN' THEN 1 ELSE 0 END) AS open_drawers,
                SUM(CASE WHEN status = 'CLOSED' THEN 1 ELSE 0 END) AS closed_drawers,
                COALESCE(SUM(CASE WHEN status = 'OPEN' THEN opening_balance ELSE 0 END), 0) AS total_opening,
                COALESCE(SUM(CASE WHEN status = 'CLOSED' THEN expected_closing_balance ELSE 0 END), 0) AS total_expected_closing,
                COALESCE(SUM(CASE WHEN status = 'CLOSED' THEN actual_closing_balance ELSE 0 END), 0) AS total_actual_closing,
                COALESCE(SUM(CASE WHEN status = 'CLOSED' THEN difference_amount ELSE 0 END), 0) AS total_difference
             FROM cash_drawer_sessions WHERE institute_id = ?"
        );
        $drawers->execute([$instituteId]);
        $drawersData = $drawers->fetch(PDO::FETCH_ASSOC);

        // --- Fee Head Breakdown (charges by head) ---
        $headBreakdown = $pdo->prepare(
            "SELECT h.head_code, h.head_name,
                    COUNT(DISTINCT c.id) AS charge_count,
                    COALESCE(SUM(c.amount), 0) AS charged_total,
                    COALESCE(SUM(paid.paid), 0) AS paid_total,
                    COALESCE(SUM(waived.waived), 0) AS waived_total,
                    COALESCE(SUM(adj.adjusted), 0) AS adjusted_total,
                    COALESCE(SUM(refunded.refunded), 0) AS refunded_total,
                    -- Per charge: a paid charge reduced later (caution money returned) is a credit, not a negative due.
                    COALESCE(SUM(GREATEST(c.amount - COALESCE(paid.paid, 0) - COALESCE(waived.waived, 0) + COALESCE(adj.adjusted, 0) + COALESCE(refunded.refunded, 0), 0)), 0) AS outstanding_total
             FROM student_fee_charges c
             JOIN fee_heads h ON h.id = c.fee_head_id AND h.institute_id = c.institute_id
             LEFT JOIN (
                 SELECT pa.student_fee_charge_id, SUM(pa.allocated_amount) AS paid
                 FROM fee_payment_allocations pa
                 JOIN fee_payments p ON p.id = pa.fee_payment_id AND p.institute_id = pa.institute_id AND p.status = 'POSTED'
                 WHERE pa.institute_id = ? GROUP BY pa.student_fee_charge_id
             ) paid ON paid.student_fee_charge_id = c.id
             LEFT JOIN (
                 SELECT wa.student_fee_charge_id, SUM(wa.allocated_amount) AS waived
                 FROM fee_waiver_allocations wa
                 JOIN fee_waivers w ON w.id = wa.fee_waiver_id AND w.institute_id = wa.institute_id AND w.status = 'APPROVED'
                 WHERE wa.institute_id = ? GROUP BY wa.student_fee_charge_id
             ) waived ON waived.student_fee_charge_id = c.id
             LEFT JOIN (
                 SELECT ad.student_fee_charge_id, SUM(CASE WHEN ad.adjustment_type = 'DEBIT' THEN ad.amount ELSE -ad.amount END) AS adjusted
                 FROM student_fee_charge_adjustments ad
                 WHERE ad.institute_id = ? AND ad.status = 'APPROVED' GROUP BY ad.student_fee_charge_id
             ) adj ON adj.student_fee_charge_id = c.id
             LEFT JOIN (
                 SELECT ra.student_fee_charge_id, SUM(ra.allocated_amount) AS refunded
                 FROM fee_refund_allocations ra
                 JOIN fee_refunds rf ON rf.id = ra.fee_refund_id AND rf.institute_id = ra.institute_id AND rf.status = 'PAID'
                 WHERE ra.institute_id = ? GROUP BY ra.student_fee_charge_id
             ) refunded ON refunded.student_fee_charge_id = c.id
             WHERE c.institute_id = ?
             GROUP BY h.id ORDER BY h.head_name"
        );
        $headBreakdown->execute([$instituteId, $instituteId, $instituteId, $instituteId, $instituteId]);
        $headData = $headBreakdown->fetchAll();

        // --- Recent receipts (the ERP number and the optional printed-book number are shown together) ---
        $recent = $pdo->prepare(
            "SELECT r.id, r.receipt_number, r.receipt_book_number, r.received_amount, r.payment_method,
                    r.issued_at, r.status, st.full_name, p.payment_number
             FROM fee_receipts r
             JOIN student_fee_accounts fa ON fa.id = r.student_fee_account_id AND fa.institute_id = r.institute_id
             JOIN enrollments e ON e.id = fa.enrollment_id AND e.institute_id = fa.institute_id
             JOIN students st ON st.id = e.student_id AND st.institute_id = e.institute_id
             JOIN fee_payments p ON p.id = r.payment_id AND p.institute_id = r.institute_id
             WHERE r.institute_id = ? ORDER BY r.issued_at DESC, r.id DESC LIMIT 20"
        );
        $recent->execute([$instituteId]);
        $recentData = $recent->fetchAll();

        ApiResponse::json([
            'overall' => $overall,
            'monthly_collections' => $monthlyData,
            'by_batch' => $batchData,
            'aging' => $agingData,
            'waivers' => $waiversData,
            'refunds' => $refundsData,
            'reversals' => $reversalsData,
            'adjustments' => $adjustmentsData,
            'cash_drawers' => $drawersData,
            'fee_heads' => $headData,
            'recent_receipts' => $recentData,
        ]);
    }
}
