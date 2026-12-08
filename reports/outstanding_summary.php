<?php
require_once __DIR__ . '/../includes/functions.php';
$receivablesOnly = get('view') === 'car_receivables';
$pageTitle = $receivablesOnly ? 'Car-wise Receivables' : 'Recovery (Ughrani)';
$pageIcon = '<i class="ri-survey-line"></i>';
require_once __DIR__ . '/../includes/header.php';
Auth::requireBookAccess('outstanding_summary', 'read');
require_once __DIR__ . '/../includes/accounting_engine.php';

$businessId = Auth::user('business_id');
$engine = new AccountingEngine($businessId, Auth::user('user_id'));
$summary = $receivablesOnly ? [] : $engine->getOutstandingSummary();
$partners = $receivablesOnly ? [] : $db->fetchAll("SELECT id FROM partners WHERE business_id = ?", [$businessId]);

$partnerPayable = 0;
$partnerReceivable = 0;
foreach ($partners as $partner) {
    $position = $engine->getPartnerPosition($partner['id']);
    $partnerPayable += $position['pending_payable'] ?? 0;
    $partnerReceivable += $position['pending_receivable'] ?? 0;
}
$receivableTotal = ($summary['debtors_total'] ?? 0) + ($summary['employee_advances_total'] ?? 0) + $partnerReceivable;
$refundBalances = $receivablesOnly ? [] : $db->fetchAll(
    "SELECT current_balance, current_balance_type FROM accounts
     WHERE business_id = ? AND is_active = 1 AND code IN ('BUYER-EXCESS', 'CUST-ADV')",
    [$businessId]
);
$customerAdvances = 0.0;
foreach ($refundBalances as $balance) {
    if ($balance['current_balance_type'] === 'CR') $customerAdvances += (float) $balance['current_balance'];
}
$payableTotal = ($summary['creditors_total'] ?? 0) + $partnerPayable + $customerAdvances;
$cars = $db->fetchAll(
    "SELECT c.id, c.registration_no, c.make, c.model, c.sale_price, c.sold_date, c.ownership_type, buyer.name AS buyer_name
     FROM cars c
     LEFT JOIN debtors_creditors buyer ON buyer.id = c.buyer_party_id AND buyer.business_id = c.business_id
     WHERE c.business_id = ? AND c.status <> 'CANCELLED'
       AND (c.sold_date IS NOT NULL OR (? = 0 AND (c.seller_party_id IS NOT NULL OR c.purchase_dealer_party_id IS NOT NULL)))
     ORDER BY c.sold_date DESC, c.registration_no",
    [$businessId, (int) $receivablesOnly]
);
$carRows = [];
$carReceivableTotal = $carPayableTotal = 0.0;
$canOpenCar = Auth::hasEntityAccess('car', 'read');
foreach ($cars as $car) {
    $pending = $engine->getCarPendingAmounts($car['id']);
    $receivable = (float) $pending['sale_pending'];
    $owner = (float) $pending['purchase_pending'];
    $dealer = (float) $pending['dealer_pending'];
    if (!$receivablesOnly && $car['ownership_type'] === 'COMMISSION') {
        $settlement = $engine->getCommissionSettlement($car['id']);
        if (($settlement['payment_handling'] ?? '') === 'FULL_AMOUNT') {
            $owner = max(0, (float) $settlement['owner_amount'] - (float) $settlement['paid_to_owner_amount']);
        }
    }
    if ($receivable <= 0.009 && ($receivablesOnly || $owner + $dealer <= 0.009)) continue;
    $carRows[] = $car + ['receivable' => $receivable, 'owner' => $owner, 'dealer' => $dealer];
    $carReceivableTotal += $receivable;
    $carPayableTotal += $owner + $dealer;
}
?>

<div class="page-header">
    <h1><i class="ri-survey-line"></i> <?= clean($pageTitle) ?></h1>
    <div class="page-actions no-print">
        <a class="btn btn-outline btn-sm" href="outstanding_summary.php<?= $receivablesOnly ? '' : '?view=car_receivables' ?>"><?= $receivablesOnly ? 'Recovery (Ughrani)' : 'Car-wise Receivables' ?></a>
        <button type="button" onclick="printPage()" class="btn btn-outline btn-sm"><i class="ri-printer-line"></i> Print</button>
    </div>
</div>

<p class="text-muted">Current outstanding balances · <?= clean(formatDate(date('Y-m-d'))) ?></p>
<?php if (!$receivablesOnly): ?>
<div class="stats-grid">
    <div class="stat-card"><div class="stat-value text-blue"><?= formatAmount($receivableTotal) ?></div><div class="stat-label">Total Pending to Collect</div></div>
    <div class="stat-card"><div class="stat-value text-yellow"><?= formatAmount($payableTotal) ?></div><div class="stat-label">Total Pending to Pay</div></div>
    <div class="stat-card"><div class="stat-value text-blue"><?= formatAmount($summary['debtors_total'] ?? 0) ?></div><div class="stat-label">Receivable from Debtors / Buyers</div></div>
    <div class="stat-card"><div class="stat-value text-yellow"><?= formatAmount($summary['creditors_total'] ?? 0) ?></div><div class="stat-label">Payable to Creditors / Sellers</div></div>
    <div class="stat-card"><div class="stat-value text-purple"><?= formatAmount($partnerPayable) ?></div><div class="stat-label">Pending Payable to Partners</div></div>
    <div class="stat-card"><div class="stat-value text-red"><?= formatAmount($partnerReceivable) ?></div><div class="stat-label">Pending Receivable from Partners</div></div>
    <div class="stat-card"><div class="stat-value"><?= formatAmount($summary['employee_advances_total'] ?? 0) ?></div><div class="stat-label">Employee Advances Outstanding</div></div>
    <div class="stat-card"><div class="stat-value"><?= formatAmount($customerAdvances) ?></div><div class="stat-label">Customer Tokens and Refundable Overpayments Held</div></div>
</div>
<p class="text-muted">Totals cover the balances shown above. Car-level amounts below are a separate breakdown; do not add them again to the totals.</p>
<?php endif; ?>

<div class="card">
    <div class="card-header"><h3><?= $receivablesOnly ? 'Cars with Buyer Payments Pending' : 'Car-wise Outstanding' ?></h3></div>
    <div class="table-container table-container-inline">
        <table>
            <thead><tr><th>Vehicle Registration</th><th>Buyer</th><th>Sale Date</th><th class="text-right">Sale Price</th><th class="text-right">Pending to Collect</th><?php if (!$receivablesOnly): ?><th class="text-right">Owner / Seller Due</th><th class="text-right">Dealer Due</th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($carRows as $car): ?>
                <tr>
                    <td><?php if ($canOpenCar): ?><a href="../<?= $car['ownership_type'] === 'COMMISSION' ? 'outside-cars/view.php' : 'cars/view.php' ?>?id=<?= urlencode($car['id']) ?>"><?= clean(formatRegistrationNo($car['registration_no'])) ?></a><?php else: ?><?= clean(formatRegistrationNo($car['registration_no'])) ?><?php endif; ?>
                        <div class="text-muted"><?= clean(trim($car['make'] . ' ' . $car['model'])) ?></div></td>
                    <td><?= clean($car['buyer_name'] ?: '—') ?></td>
                    <td><?= $car['sold_date'] ? clean(formatDate($car['sold_date'])) : '—' ?></td>
                    <td class="text-right"><?= $car['sold_date'] ? formatAmount($car['sale_price']) : '—' ?></td>
                    <td class="text-right"><?= formatAmount($car['receivable']) ?></td>
                    <?php if (!$receivablesOnly): ?><td class="text-right"><?= formatAmount($car['owner']) ?></td><td class="text-right"><?= formatAmount($car['dealer']) ?></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$carRows): ?><tr><td colspan="<?= $receivablesOnly ? 5 : 7 ?>" class="text-center text-muted">No cars have pending amounts in this report.</td></tr><?php endif; ?>
            </tbody>
            <tfoot><tr><th colspan="4">Car-wise Total</th><th class="text-right"><?= formatAmount($carReceivableTotal) ?></th><?php if (!$receivablesOnly): ?><th class="text-right" colspan="2"><?= formatAmount($carPayableTotal) ?> total payable</th><?php endif; ?></tr></tfoot>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
