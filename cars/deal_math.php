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
    $cost = round($p['total_cost'] + array_sum(array_map(fn($t)=>round($t['expense'],2),$terms['partners'])),2);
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
    $rows['business'] = ['Tiranga',round($own,2),$p['total_expenses'],round($remaining,2),$commission];
    return compact('net','cost','pool','rows');
}
