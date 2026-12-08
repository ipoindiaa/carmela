<?php
$pageTitle = 'Trial Balance';
$pageIcon = '<i class="ri-scales-3-line"></i>';
require_once __DIR__ . '/../includes/header.php';
Auth::requireBookAccess('trial_balance', 'read');
require_once __DIR__ . '/../includes/accounting_engine.php';
$businessId = Auth::user('business_id');
$engine = new AccountingEngine($businessId, Auth::user('user_id'));
$asOnDate = get('as_on', date('Y-m-d'));
$accounts = $engine->getTrialBalance($asOnDate);
$canViewLedger = Auth::hasBookAccess('general_ledger', 'read');
$ledgerFromDate = getCurrentFY($asOnDate) . '-04-01';
$buyerAccountIds = array_fill_keys(array_column(Database::getInstance()->fetchAll(
    "SELECT account_id FROM debtors_creditors WHERE business_id = ? AND type = 'BUYER' AND account_id IS NOT NULL",
    [$businessId]
), 'account_id'), true);

$totalDr = $totalCr = $expenseTotal = 0;
$consolidatedDr = $consolidatedCr = 0;
$debtorSummaryIndex = null;
$displayAccounts = $rtoAccounts = [];
foreach ($accounts as $a) {
    if ($a['balance_type'] === 'DR') $totalDr += $a['balance_amount'];
    else $totalCr += $a['balance_amount'];
    if (isset($buyerAccountIds[$a['id']])) {
        // Fold buyer ledgers into debtors for presentation only; retain both
        // sides separately so the displayed columns still reconcile.
        if ($a['balance_type'] === 'DR') $consolidatedDr += $a['balance_amount'];
        else $consolidatedCr += $a['balance_amount'];
        if ($debtorSummaryIndex === null) {
            $debtorSummaryIndex = count($displayAccounts);
            $displayAccounts[] = ['group_name' => 'ASSET', 'is_debtor_summary' => true];
        }
        continue;
    }
    if ($a['code'] === 'RTO-EXP') {
        // Keep the ledger balance in the trial balance, outside the expense group.
        $a['group_name'] = 'RTO Book';
        $a['sub_group'] = 'RTO Book';
        $rtoAccounts[] = $a;
        continue;
    }
    if ($a['group_name'] === 'EXPENSE') {
        $expenseTotal += $a['balance_type'] === 'DR' ? $a['balance_amount'] : -$a['balance_amount'];
    }
    $displayAccounts[] = $a;
}
$displayAccounts = array_merge($displayAccounts, $rtoAccounts);
$balanced = abs($totalDr - $totalCr) < 0.01;
?>

<div class="page-header">
    <h1><i class="ri-scales-3-line"></i> Trial Balance</h1>
    <div class="page-actions">
        <form method="GET" class="inline-form">
            <label class="sr-only" for="trial-balance-date">Trial balance date</label>
            <input type="date" id="trial-balance-date" name="as_on" class="form-control" value="<?= clean($asOnDate) ?>">
            <button type="submit" class="btn btn-outline btn-sm"><i class="ri-filter-line"></i> Apply</button>
        </form>
        <span class="badge badge-lg <?= $balanced ? 'badge-green' : 'badge-red' ?>">
            <?= $balanced ? '✓ Balanced' : '✗ Imbalanced' ?>
        </span>
        <button type="button" onclick="printPage()" class="btn btn-outline btn-sm"><i class="ri-printer-line"></i> Print</button>
    </div>
</div>

<div class="table-container table-container-fill">
    <table>
        <thead><tr><th>Account Code</th><th>Account Name</th><th>Group</th><th class="text-right debit-amount">Debit (₹)</th><th class="text-right credit-amount">Credit (₹)</th></tr></thead>
        <tbody>
        <?php $lastGroup = ''; foreach ($displayAccounts as $a):
            if ($a['group_name'] !== $lastGroup) { $lastGroup = $a['group_name']; ?>
                <tr class="table-group-row"><td colspan="5"><?= ACCOUNT_GROUPS[$a['group_name']] ?? $a['group_name'] ?></td></tr>
            <?php } ?>
            <?php if (!empty($a['is_debtor_summary'])): ?>
                <tr>
                    <td class="text-muted">—</td>
                    <td class="text-bold">Debtors (consolidated)</td>
                    <td class="text-muted">Sundry Debtors</td>
                    <td class="text-right amount debit-amount"><?= $consolidatedDr > 0 ? formatAmount($consolidatedDr) : '' ?></td>
                    <td class="text-right amount credit-amount"><?= $consolidatedCr > 0 ? formatAmount($consolidatedCr) : '' ?></td>
                </tr>
                <?php continue; ?>
            <?php endif; ?>
            <tr>
                <td class="text-muted"><?php if ($canViewLedger): ?><a href="<?= clean(accountLedgerUrl($a['id'], $ledgerFromDate, $asOnDate)) ?>"><?= clean($a['code']) ?></a><?php else: ?><?= clean($a['code']) ?><?php endif; ?></td>
                <td><?php if ($canViewLedger): ?><a class="text-bold" href="<?= clean(accountLedgerUrl($a['id'], $ledgerFromDate, $asOnDate)) ?>"><?= clean($a['name']) ?></a><?php else: ?><?= clean($a['name']) ?><?php endif; ?></td>
                <td class="text-muted"><?= $a['sub_group'] ?></td>
                <td class="text-right amount debit-amount"><?= $a['balance_type'] === 'DR' ? formatAmount($a['balance_amount']) : '' ?></td>
                <td class="text-right amount credit-amount"><?= $a['balance_type'] === 'CR' ? formatAmount($a['balance_amount']) : '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="3">Total Expenses (excluding RTO)</td>
                <td class="text-right amount debit-amount"><?= $expenseTotal >= 0 ? formatAmount($expenseTotal) : '' ?></td>
                <td class="text-right amount credit-amount"><?= $expenseTotal < 0 ? formatAmount(abs($expenseTotal)) : '' ?></td>
            </tr>
            <tr>
                <td colspan="3">Trial Balance Total</td>
                <td class="text-right amount debit-amount"><?= formatAmount($totalDr) ?></td>
                <td class="text-right amount credit-amount"><?= formatAmount($totalCr) ?></td>
            </tr>
        </tfoot>
    </table>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
