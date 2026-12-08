<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/accounting_engine.php';

Auth::check();
$db = Database::getInstance();
$businessId = Auth::user('business_id');
Auth::requireEntityAccess('car', 'read');
$engine = new AccountingEngine($businessId, Auth::user('user_id'));

$registrationSearch = normalizeRegistrationNo(get('registration', ''));
$cars = $db->fetchAll(
    "SELECT c.*
     FROM cars c
     WHERE c.business_id = ?
       AND COALESCE(c.ownership_type, 'OWNED') = 'OWNED'
       AND c.status <> 'CANCELLED'
       AND UPPER(REPLACE(REPLACE(REPLACE(REPLACE(c.registration_no, ' ', ''), '-', ''), '/', ''), '.', '')) LIKE ?
     ORDER BY c.purchase_date DESC, c.created_at DESC",
    [$businessId, '%' . $registrationSearch . '%']
);

$pendingCars = [];
$settledCars = [];
$sellerMissingCars = [];
$dealerPendingCars = [];
foreach ($cars as $car) {
    $pending = $engine->getCarPendingAmounts($car['id']);
    $car['purchase_pending'] = max(0, (float) ($pending['purchase_pending'] ?? 0));
    $car['dealer_pending'] = max(0, (float) ($pending['dealer_pending'] ?? 0));
    if ($car['dealer_pending'] > 0.009) {
        $dealerPendingCars[] = $car;
    }
    if (empty($car['seller_party_id'])) {
        $sellerMissingCars[] = $car;
    } elseif ($car['purchase_pending'] > 0.009) {
        $pendingCars[] = $car;
    } else {
        $settledCars[] = $car;
    }
}

$pageTitle = 'Car Purchase Payments';
$pageIcon = '<i class="ri-hand-coin-line"></i>';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="breadcrumb"><a href="../dashboard.php">Home</a><span>/</span><span>Car Purchase Payments</span></div>

<div class="page-header">
    <div>
        <h1><i class="ri-hand-coin-line"></i> Car Purchase Payments</h1>
        <p class="page-subtitle">Select a bought car, then record a full or part payment to its vehicle owner or purchase dealer.</p>
    </div>
    <div class="page-actions"><a href="add.php" class="btn btn-outline btn-sm"><i class="ri-add-line"></i> Add Bought Car</a></div>
</div>

<form method="GET" class="card no-print">
    <div class="card-body">
        <label class="form-label" for="registration">Vehicle Registration Number</label>
        <input class="form-control" type="search" id="registration" name="registration" value="<?= clean($registrationSearch) ?>" placeholder="e.g. GJ06PC9938">
        <div class="form-actions form-actions-start"><button class="btn btn-primary" type="submit">Find Car Payments</button><a class="btn btn-outline" href="purchase_payments.php">Clear</a></div>
    </div>
</form>
<?php if ($registrationSearch !== ''): ?>
<div class="card"><div class="card-body">
    <?php foreach ($cars as $car): ?>
        <div class="form-actions form-actions-start"><strong><?= clean(formatRegistrationNo($car['registration_no'])) ?></strong>
            <a class="btn btn-outline" href="purchase_payment.php?id=<?= urlencode($car['id']) ?>">Purchase Payments</a>
            <a class="btn btn-outline" href="dealer_payment.php?id=<?= urlencode($car['id']) ?>">Dealer Commission</a>
        </div>
    <?php endforeach; ?>
    <?php if (!$cars): ?><p>No business car matches this registration number.</p><?php endif; ?>
</div></div>
<?php endif; ?>

<div class="stats-grid compact-operational-grid purchase-payment-summary-grid">
    <div class="stat-card"><div class="stat-value flow-out"><?= count($pendingCars) ?></div><div class="stat-label">Cars With Owner Balance Pending</div></div>
    <div class="stat-card"><div class="stat-value flow-out"><?= count($dealerPendingCars) ?></div><div class="stat-label">Cars With Dealer Commission Pending</div></div>
    <div class="stat-card"><div class="stat-value flow-in"><?= count($settledCars) ?></div><div class="stat-label">Owner Payments Complete</div></div>
    <div class="stat-card"><div class="stat-value <?= $sellerMissingCars ? 'flow-out' : 'flow-in' ?>"><?= count($sellerMissingCars) ?></div><div class="stat-label">Cars Missing Owner Link</div></div>
</div>

<div class="card">
    <div class="card-header"><div><h3><i class="ri-money-rupee-circle-line"></i> Pay Pending Owner Balance</h3><div class="card-header-note">Only these cars have an amount still payable to their vehicle owner / seller.</div></div></div>
    <div class="card-body card-body-flush">
        <div class="table-container table-container-inline">
            <table>
                <thead><tr><th>Car</th><th>Purchase Date</th><th class="text-right">Owner Balance Pending</th><th class="text-center">Action</th></tr></thead>
                <tbody>
                <?php foreach ($pendingCars as $car): ?><tr>
                    <td><a href="view.php?id=<?= clean($car['id']) ?>" class="text-bold"><?= clean(formatRegistrationNo($car['registration_no'])) ?></a><div class="text-muted"><?= clean(trim($car['make'] . ' ' . $car['model'])) ?></div></td>
                    <td><?= formatDate($car['purchase_date']) ?></td>
                    <td class="text-right amount flow-out"><?= formatAmount($car['purchase_pending']) ?></td>
                    <td class="text-center"><a href="purchase_payment.php?id=<?= clean($car['id']) ?>" class="btn btn-primary btn-sm"><i class="ri-hand-coin-line"></i> Pay Now</a></td>
                </tr><?php endforeach; ?>
                <?php if (empty($pendingCars)): ?><tr><td colspan="4" class="text-center text-muted empty-table-cell">No bought car currently has an owner payment pending.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card detail-subsection">
    <div class="card-header"><div><h3><i class="ri-user-shared-line"></i> Pay Pending Dealer / Broker Commission</h3><div class="card-header-note">Commission still payable to the dealer or broker through whom these cars were purchased.</div></div></div>
    <div class="card-body card-body-flush">
        <div class="table-container table-container-inline">
            <table>
                <thead><tr><th>Car</th><th>Purchase Date</th><th class="text-right">Dealer Balance Pending</th><th class="text-center">Action</th></tr></thead>
                <tbody>
                <?php foreach ($dealerPendingCars as $car): ?><tr>
                    <td><a href="view.php?id=<?= clean($car['id']) ?>" class="text-bold"><?= clean(formatRegistrationNo($car['registration_no'])) ?></a><div class="text-muted"><?= clean(trim($car['make'] . ' ' . $car['model'])) ?></div></td>
                    <td><?= formatDate($car['purchase_date']) ?></td>
                    <td class="text-right amount flow-out"><?= formatAmount($car['dealer_pending']) ?></td>
                    <td class="text-center"><a href="dealer_payment.php?id=<?= clean($car['id']) ?>" class="btn btn-primary btn-sm"><i class="ri-secure-payment-line"></i> Pay Now</a></td>
                </tr><?php endforeach; ?>
                <?php if (empty($dealerPendingCars)): ?><tr><td colspan="4" class="text-center text-muted empty-table-cell">No car currently has a dealer / broker commission pending.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card detail-subsection">
    <div class="card-header"><div><h3><i class="ri-file-list-3-line"></i> Payment Details for Other Bought Cars</h3><div class="card-header-note">Open a car to view its owner-payment history, even when its balance is already complete.</div></div></div>
    <div class="card-body card-body-flush">
        <div class="table-container table-container-inline">
            <table>
                <thead><tr><th>Car</th><th>Purchase Date</th><th class="text-right">Balance</th><th class="text-center">Action</th></tr></thead>
                <tbody>
                <?php foreach ($settledCars as $car): ?><tr>
                    <td><a href="view.php?id=<?= clean($car['id']) ?>" class="text-bold"><?= clean(formatRegistrationNo($car['registration_no'])) ?></a><div class="text-muted"><?= clean(trim($car['make'] . ' ' . $car['model'])) ?></div></td>
                    <td><?= formatDate($car['purchase_date']) ?></td>
                    <td class="text-right amount flow-in">Complete</td>
                    <td class="text-center"><a href="purchase_payment.php?id=<?= clean($car['id']) ?>" class="btn btn-outline btn-sm">View Details</a></td>
                </tr><?php endforeach; ?>
                <?php if (empty($settledCars)): ?><tr><td colspan="4" class="text-center text-muted empty-table-cell">No completed owner-payment history yet.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if (!empty($sellerMissingCars)): ?>
<div class="card detail-subsection">
    <div class="card-header"><div><h3><i class="ri-hand-coin-line"></i> Purchases Without an Owner Ledger</h3><div class="card-header-note">Open the car’s payments by registration. Repair an older purchase only if it was incorrectly recorded as paid.</div></div></div>
    <div class="card-body card-body-flush">
        <div class="table-container table-container-inline">
            <table>
                <thead><tr><th>Car</th><th>Purchase Date</th><th class="text-right">Purchase Price</th><th class="text-center">Action</th></tr></thead>
                <tbody>
                <?php foreach ($sellerMissingCars as $car): ?><tr>
                    <td><a href="view.php?id=<?= clean($car['id']) ?>" class="text-bold"><?= clean(formatRegistrationNo($car['registration_no'])) ?></a><div class="text-muted"><?= clean(trim($car['make'] . ' ' . $car['model'])) ?></div></td>
                    <td><?= formatDate($car['purchase_date']) ?></td>
                    <td class="text-right amount"><?= formatAmount($car['purchase_price']) ?></td>
                    <td class="text-center"><a href="purchase_payment.php?id=<?= clean($car['id']) ?>" class="btn btn-primary btn-sm">Purchase Payments</a></td>
                </tr><?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
