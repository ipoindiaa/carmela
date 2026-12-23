<?php
function loadDeal($db,$business,$car) {
    if (!isSchemaEnsured('car_deal_terms','v1') && !$db->inTransaction()) {
        $db->query("CREATE TABLE IF NOT EXISTS car_deal_terms (
            business_id CHAR(36) NOT NULL, car_id CHAR(36) NOT NULL,
            terms JSON NOT NULL, PRIMARY KEY(business_id,car_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        markSchemaEnsured('car_deal_terms','v1');
    }
    $row = $db->fetch('SELECT terms FROM car_deal_terms WHERE business_id=? AND car_id=?',[$business,$car]);
    return $row ? json_decode($row['terms'],true,512,JSON_THROW_ON_ERROR) : [];
}
function dealNumber($value) {
    if (!is_scalar($value) || !preg_match('/^\d{1,12}(?:\.\d{1,4})?$/D',(string)$value))
        throw new Exception('Enter non-negative amounts and percentages.');
    return (float)$value;
}
function calculateDeal($p,$terms) {
    if (!$p['partnerships'] || !in_array($p['status'],['SOLD','PENDING_PAYMENT'],true))
        throw new Exception('Select a sold partnership car.');
    $commission = round($terms['commission'],2);
    $net = round($p['sale_price']-$commission,2);
    $booked = $p['worksheet_expense'] ?? 0;
    $cost = round($p['total_cost'] - $booked + array_sum(array_map(fn($t)=>round($t['expense'],2),$terms['partners'])),2);
    $pool = round($net-$cost,2);
    $own = (float)$p['purchase_price'];
    $remaining = $pool;
    $rows = [];
    $percent = 0;
    foreach ($p['partnerships'] as $partner) {
        $key = $partner['partner_id'];
        $t = $terms['partners'][$key] ?? null;
        if (!$t) throw new Exception('Review revised partner terms.');
        $percent += (int)round($t['share']*10000);
        $capital = (float)$partner['funding_amount'];
        $own -= $capital;
        $profit = round($pool*$t['share']/100,2);
        $remaining -= $profit;
        $rows[$key] = [$partner['partner_name'],$capital,round($t['expense'],2),$profit,0];
    }
    if ($percent>1000000 || $net<0 || $own<0 || count($rows)!==count($terms['partners']))
        throw new Exception('Review funding, commission and shares. Combined shares cannot exceed 100%.');
    $rows['business'] = ['Tiranga',round($own,2),round($p['total_expenses']-$booked,2),round($remaining,2),$commission];
    return compact('net','cost','pool','rows');
}

function dealVersion($report,$terms) {
    return hash('sha256',json_encode([$report['car']['sold_date'],$terms,calculateDeal($report,$terms)],JSON_THROW_ON_ERROR));
}

function draftSettlementCars($db,$businessId,$partnerId,$date) {
    return $db->fetchAll(
        "SELECT DISTINCT c.id,c.registration_no FROM cars c
         JOIN car_partnerships cp ON cp.car_id=c.id AND cp.business_id=c.business_id
         JOIN car_deal_terms t ON t.business_id=c.business_id AND t.car_id=c.id
         WHERE c.business_id=? AND cp.partner_id=? AND cp.status='ACTIVE'
           AND c.status IN ('SOLD','PENDING_PAYMENT') AND c.sold_date<=?
           AND NOT EXISTS (SELECT 1 FROM journal_entries j WHERE j.business_id=c.business_id
             AND j.car_id=c.id AND j.transaction_type='PROFIT_DISTRIBUTION' AND j.status='POSTED' AND j.is_reversal=0)",
        [$businessId,$partnerId,$date]);
}

function settlementOffer($db,$engine,$business,$car,$partner,$date,$amount) {
    $report=$engine->getCarProfitability($car);
    if (!$report || $report['worksheet_posted'] || count($report['partnerships'])!==1
        || $report['partnerships'][0]['partner_id']!==$partner || $report['car']['sold_date']>$date) return null;
    $terms=loadDeal($db,$business,$car);
    if (!$terms) return null;
    $row=calculateDeal($report,$terms)['rows'][$partner];
    if ($row[3]<0 || $row[2]+$row[3]<=0) return null;
    $version=dealVersion($report,$terms);
    return ['expense'=>$row[2],'profit'=>$row[3],'version'=>$version,
        'approval'=>hash('sha256',json_encode([$business,$car,$partner,$date,round($amount,2),$version]))];
}

function settleWithDeal($db,$engine,$business,$car,$partner,$date,$amount,$account,$note,$approval) {
    $db->beginTransaction();
    try {
        $db->fetch('SELECT id FROM cars WHERE business_id=? AND id=? FOR UPDATE',[$business,$car]);
        $db->fetch('SELECT id FROM partners WHERE business_id=? AND id=? FOR UPDATE',[$business,$partner]);
        $offer=settlementOffer($db,$engine,$business,$car,$partner,$date,$amount);
        if (!$offer || !hash_equals($offer['approval'],$approval))
            throw new Exception('Settlement details changed. Review the worksheet again before paying.');
        postDeal($db,$engine,$business,$car,$date,$offer['version']);
        $id=$engine->partnerSettlement($partner,$amount,$date,$account,'PAY_TOTAL',$note);
        $db->commit();
        return $id;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

function postDeal($db,$engine,$business,$car,$date,$version) {
    $db->beginTransaction();
    try {
        $db->fetch('SELECT id FROM cars WHERE business_id=? AND id=? FOR UPDATE',[$business,$car]);
        $db->fetch('SELECT car_id FROM car_deal_terms WHERE business_id=? AND car_id=? FOR UPDATE',[$business,$car]);
        $report=$engine->getCarProfitability($car);
        $terms=loadDeal($db,$business,$car);
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if (!$parsed || $parsed->format('Y-m-d')!==$date || !$terms || $report['worksheet_posted'] || !$report['car']['sold_date']
            || $date<$report['car']['sold_date'] || $date>date('Y-m-d')
            || !hash_equals(dealVersion($report,$terms),$version))
            throw new Exception('Refresh the saved worksheet and check the posting date.');
        foreach ($report['settlements'] as $s) {
            if ($s['status']!=='REVERSED') throw new Exception('An allocation already exists. Review it before posting.');
        }
        $deal=calculateDeal($report,$terms);
        $accounts=array_column($db->fetchAll("SELECT code,id FROM accounts WHERE business_id=? AND code='PNL' AND is_active=1",[$business]),'id','code');
        $lines=[]; $allocations=[];
        foreach ($report['partnerships'] as $person) {
            $pid=$person['partner_id'];
            [,, $expense,$profit]=$deal['rows'][$pid];
            $partner=$db->fetch('SELECT * FROM partners WHERE business_id=? AND id=? AND is_active=1 FOR UPDATE',[$business,$pid]);
            if (!$partner || !$partner['capital_account_id'] || !$partner['current_account_id'])
                throw new Exception('Partner accounts are missing.');
            if ($expense>0) {
                $lines[]=['account_id'=>$engine->worksheetExpenseAccount(),'type'=>'DR','amount'=>$expense,'narration'=>'Partner-paid car cost'];
                $lines[]=['account_id'=>$partner['capital_account_id'],'type'=>'CR','amount'=>$expense,'narration'=>'Reimburse partner outlay'];
            }
            if ($profit!=0) {
                if (empty($accounts['PNL'])) throw new Exception('Missing profit allocation account.');
                $lines[]=['account_id'=>$accounts['PNL'],'type'=>$profit>0?'DR':'CR','amount'=>abs($profit),'narration'=>'Worksheet profit allocation'];
                $lines[]=['account_id'=>$partner['current_account_id'],'type'=>$profit>0?'CR':'DR','amount'=>abs($profit),'narration'=>'Partner share'];
                $allocations[]=['partner_id'=>$pid,'profit_amount'=>abs($profit),'outstanding_amount'=>abs($profit),
                    'profit_share_pct'=>$terms['partners'][$pid]['share'],'direction'=>$profit>0?'PAYABLE':'RECEIVABLE'];
            }
        }
        if (!$lines) throw new Exception('Nothing to post.');
        $entry=$engine->postJournalEntry('PROFIT_DISTRIBUTION',$date,'Partner worksheet '.$report['car']['registration_no'],$lines,
            ['car_id'=>$car,'entry_type_id'=>systemEntryTypeId('DEAL_WORKSHEET'),'audit_metadata'=>$terms]);
        foreach ($allocations as $allocation) {
            $db->insert('partner_profit_settlements',$allocation+['id'=>Database::uuid(),'business_id'=>$business,
                'car_id'=>$car,'journal_entry_id'=>$entry,'settlement_date'=>$date,'status'=>'PENDING','settled_amount'=>0,'narration'=>'Settlement worksheet']);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
