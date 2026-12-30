<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/accounting_engine.php';
Auth::check();
Auth::requireEntityAccess('car', 'read');
$id = get('id');
$businessId = Auth::user('business_id');
$db = Database::getInstance();
$engine = new AccountingEngine($businessId, Auth::user('user_id'));
$p = $engine->getCarProfitability($id);
if (!$p) { http_response_code(404); exit('Car not found.'); }
$car = $p['car'];
$owned = ($car['ownership_type'] ?? 'OWNED') === 'OWNED';
$sold = in_array($car['status'], ['SOLD', 'PENDING_PAYMENT'], true);
$encodedId = urlencode($id);
$detail = $owned ? 'view.php' : (($car['ownership_type'] === 'OUTSIDE') ? '../outside-cars/view.php' : 'commission_view.php');
require_once __DIR__.'/deal_math.php';
$repayments = $rows = [];
$deal = null;
if ($owned && $p['partnerships']) {
    require __DIR__.'/repayment_rows.php';
    $terms = $sold ? loadDeal($db,$businessId,$id) : [];
    if ($terms) {
        try {
            $deal = calculateDeal($p,$terms);
        } catch (Exception $e) {
            http_response_code(422);
            exit(clean($e->getMessage()));
        }
        $rows = $deal['rows'];
        unset($rows['business']);
    } else {
        foreach ($p['partnerships'] as $partner) {
            $rows[$partner['partner_id']] = [$partner['partner_name'], (float)$partner['funding_amount'], 0, 0, 0];
        }
        foreach ($p['settlements'] as $s) {
            $key = $s['partner_id'];
            if ($s['status'] !== 'REVERSED' && isset($rows[$key])) {
                $rows[$key][3] += ($s['direction'] === 'PAYABLE' ? 1 : -1) * abs($s['profit_amount']);
            }
        }
    }
}
$paid = [];
foreach ($repayments as $payment) {
    $key = $payment['partner_id'];
    $paid[$key] = ($paid[$key] ?? 0) + $payment['capital'] + $payment['profit'];
}
$partnerExpense = array_sum(array_column($rows, 2));
$ownExpense = round($p['total_expenses'] - $p['worksheet_expense'], 2);
$totalExpense = round($ownExpense + $partnerExpense, 2);
$cost = $deal['cost'] ?? $p['total_cost'];
$sale = $sold ? ($deal['net'] ?? $p['sale_price']) : null;
$profit = !$sold ? null : ($owned ? round($sale - $cost, 2) : $p['profit']);
$share = array_sum(array_column($rows, 3));
$summary = [
    'ખરીદી કિંમત' => $owned ? $p['purchase_price'] : null,
    'તિરંગા કાર નો ખર્ચ' => $ownExpense,
    'પાર્ટનર નો ખર્ચ' => $partnerExpense,
    'કુલ ખર્ચ' => $totalExpense,
    'પડતર કિંમત' => $owned ? $cost : null,
    'વેચાણ કિંમત' => $sale,
    'કુલ નફો / નુકસાન' => $profit,
    'પાર્ટનર નો નફો' => $sold ? $share : null,
    'તિરંગા નો નફો' => $sold ? round($profit - $share, 2) : null,
];
$categories = ['ડ્રાઇવર બીલ','મીટર બીલ','નંબર પ્લેટ','ગેરેજ બીલ','A. C. કામ','કલર બીલ','સ્પેર પાર્ટ્સ','પાલીસ બિલ','નંબર પ્લેટ બોક્સ','એસેસરીઝ','પેટ્રોલ / ડીઝલ','બેટરી'];
$money = static function ($n) {
    if ($n === null) return '—';
    $paise = (int)round(abs($n)*100);
    return ($n < 0 ? '-' : '') . str_replace(APP_CURRENCY,'',formatAmount(intdiv($paise,100)))
        . ($paise % 100 ? sprintf('.%02d',$paise % 100) : '');
};
$date = static fn($v) => !$v ? '—' : strtr(date('d/m/Y',strtotime($v)),array_map('strval',preg_split('//u','૦૧૨૩૪૫૬૭૮૯',-1,PREG_SPLIT_NO_EMPTY)));
$title = 'કાર હિસાબ પત્રક - '.trim($car['make'].' '.$car['model']).' - '.formatRegistrationNo($car['registration_no']);
?>
<!doctype html>
<html lang="gu">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= clean($title) ?></title>
<style>
body{max-width:780px;margin:20px auto;padding:0 16px;font:14px/1.35 system-ui,sans-serif;color:#111}
nav{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap}
nav button{min-height:44px;padding:8px 16px}
h1{font-size:1.3em;margin:12px 0 2px}
h2,caption{font-size:1em;margin:8px 0 2px;font-weight:700}
table{width:100%;border-collapse:collapse;font-variant-numeric:tabular-nums}
th,td{padding:3px 6px;border:1px solid #444;text-align:right}
tr>:first-child{text-align:left}
.summary th:first-child{width:69%}
.summary tbody th{font-weight:400}
.scroll{overflow:auto}
.detail{font-size:.88em}
.detail :is(th,td){border-color:#999;padding:4px}
.detail td{white-space:nowrap}
.detail .name{white-space:normal;overflow-wrap:anywhere;text-align:left;min-width:9em}
.detail small{display:block}
input{box-sizing:border-box;width:100%;min-width:0;text-align:right;font:inherit;border:1px solid #ccc;padding:4px}
output{display:none}
@page{size:A4 portrait;margin:15mm 14mm 20mm}
@media print{
 .tiranga-print-page{break-before:page;page-break-before:always}
 body{max-width:none;margin:0;padding:0;font-size:9pt}
 nav,input{display:none}
 output{display:inline}
 h1{margin-top:0}
 .scroll{overflow:visible}
 .summary :is(th,td){padding:1.15pt 3pt}
 .detail :is(th,td){padding:2pt}
 .detail .name{min-width:0;width:31%}
 .detail small{font-size:7pt}
 .detail{font-size:7.5pt}
 h2,caption,thead{break-after:avoid}
 thead{display:table-header-group}
 tr,.scroll{break-inside:avoid}
}
</style>
</head>
<body>
<nav><a href="<?= $detail ?>?id=<?= $encodedId ?>">← કારની વિગતો</a><button type="button" onclick="window.print()">Print / Save as PDF</button></nav>
<h1><?= clean($title) ?></h1>
<div>ખરીદી તા. <?= $date($car['purchase_date']) ?></div>
<div>વેચાણ તા. <?= $date($car['sold_date']) ?></div>
<h2>હિસાબનો સારાંશ</h2>
<table class="summary">
<thead><tr><th>વિગત</th><th>રકમ</th></tr></thead>
<tbody>
<?php foreach ($summary as $label=>$value): ?>
<tr><th scope="row"><?= $label ?></th><td><?= $money($value) ?></td></tr>
<?php endforeach; ?>
</tbody></table>
<h2>ખર્ચ ની વિગત</h2>
<table class="summary" id="expenses" data-paise="<?= (int)round($ownExpense*100) ?>">
<thead><tr><th>વિગત</th><th>રકમ</th></tr></thead>
<tbody>
<?php foreach ($categories as $label): ?>
<tr><th scope="row"><?= $label ?></th><td>
<input aria-label="<?= $label ?>" title="માત્ર આ પ્રિન્ટ માટે" inputmode="decimal" autocomplete="off"><output></output>
</td></tr>
<?php endforeach; ?>
<tr><th>કુલ ઈંધણ ખર્ચ</th><td id="rest"><?= $money($ownExpense) ?></td></tr>
<tr><th>પાર્ટનર ની ખર્ચ ની રકમ</th><td><?= $money($partnerExpense) ?></td></tr>
<tr><th>કુલ ખર્ચ</th><td><?= $money($totalExpense) ?></td></tr>
</tbody></table>
<?php if ($rows): ?>
<div class="scroll">
<h2>ભાગીદારીનો અંતિમ હિસાબ - Settlement worksheet</h2>
<table class="detail">
<thead><tr><th>નામ</th><th>મૂડી</th><th>ખર્ચ</th><th>નફો</th><th>કમિશન</th><th>કુલ હક</th><th>કાર સાથે જોડાયેલી ચુકવણી</th><th>બાકી</th></tr></thead>
<tbody>
<?php foreach ($rows as $key=>[$name,$capital,$expense,$gain,$fee]):
    $total = round($capital+$expense+$gain+$fee,2);
    $amount = $paid[$key] ?? 0; ?>
<tr><th class="name"><?= clean($name) ?></th>
<?php foreach ([$capital,$expense,$gain,$fee,$total,$amount,$total-$amount] as $n): ?>
<td>₹<?= $money($n) ?></td>
<?php endforeach; ?></tr>
<?php endforeach; ?>
</tbody></table>
</div>
<?php endif; ?>
<?php if (isset($deal['rows']['business'])):
    [$name,$capital,$expense,$gain,$fee] = $deal['rows']['business'];
    $total = round($capital+$expense+$gain+$fee,2); ?>
<div class="scroll tiranga-print-page">
<table class="detail">
<thead><tr><th>નામ</th><th>મૂડી</th><th>ખર્ચ</th><th>નફો</th><th>કમિશન</th><th>કુલ હક</th><th>કાર સાથે જોડાયેલી ચુકવણી</th><th>બાકી</th></tr></thead>
<tbody><tr><th class="name">Tiranga</th>
<?php foreach ([$capital,$expense,$gain,$fee,$total] as $n): ?><td>₹<?= $money($n) ?></td><?php endforeach; ?>
<td>—</td><td>—</td></tr></tbody>
</table>
</div>
<?php endif; ?>
<?php if ($repayments): ?>
<div class="scroll">
<table class="detail">
<caption>પાર્ટનરને ચૂકવેલ રકમ</caption>
<thead><tr><th>તારીખ</th><th>એન્ટ્રી</th><th>પાર્ટનર</th><th>મૂડી અને ખર્ચ પરત</th><th>નફો ચૂકવ્યો</th><th>કુલ</th></tr></thead>
<tbody>
<?php foreach ($repayments as $payment): ?>
<tr><td><?= clean(formatDate($payment['entry_date'])) ?></td><td><?= clean($payment['reference_no']) ?></td>
<td class="name"><?= clean($payment['name']) ?><?php if ($payment['inferred']): ?><small>તે તારીખે એકમાત્ર વેચાયેલી કાર પરથી અનુમાન</small><?php endif; ?></td>
<?php foreach ([$payment['capital'],$payment['profit'],$payment['capital']+$payment['profit']] as $value): ?>
<td>₹<?= $money($value) ?></td>
<?php endforeach; ?></tr>
<?php endforeach; ?>
</tbody></table>
</div>
<?php endif; ?>
<script>
const table = document.getElementById('expenses');
const budget = Number(table.dataset.paise);
const currency = new Intl.NumberFormat('en-IN',{maximumFractionDigits:2});
const fields = [...table.querySelectorAll('input')];
table.addEventListener('input', ({target}) => {
    const number = target.value.trim().replaceAll(',','');
    const value = Math.round(Number(number)*100);
    const other = fields.reduce((sum,el)=>sum+(el===target?0:Number(el.dataset.paise||0)),0);
    if (!/^\d*(\.\d{0,2})?$/.test(number) || !Number.isSafeInteger(value) || value+other>budget) {
        target.value = target.dataset.previous || '';
        target.setCustomValidity('રકમ તપાસો. કુલ ખર્ચ કરતાં વધુ રકમ વહેંચી શકાતી નથી.');
        target.reportValidity();
        target.setCustomValidity('');
        return;
    }
    target.dataset.previous = target.value;
    target.dataset.paise = value;
    target.nextElementSibling.textContent = value ? currency.format(value/100) : '';
    document.getElementById('rest').textContent = currency.format((budget-other-value)/100);
});
</script>
</body></html>
