<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

Auth::check();
$id = trim((string) get('id', ''));
if ($id === '') redirect('new.php?type=JOURNAL_VOUCHER');
Auth::requireBookAccess('jv_register', 'write');
require_once __DIR__ . '/../includes/accounting_engine.php';
$businessId = Auth::user('business_id');
$engine = new AccountingEngine($businessId, Auth::user('user_id'));
$details = $engine->getJournalVoucherDetails($id);
$voucher = $details['voucher'] ?? null;
$writable = Auth::getAccessiblePrimaryAccountIds($businessId, 'write');
if (!$voucher || $voucher['status'] !== 'DRAFT' || (!Auth::isAdmin() && !in_array($voucher['primary_account_id'], $writable, true))) {
    http_response_code(404);
    exit('Editable draft not found.');
}
if (!Auth::isAdmin()) {
    $db = Database::getInstance();
    foreach ($details['lines'] as $line) {
        $account = $db->fetch("SELECT entity_type FROM accounts WHERE id = ? AND business_id = ?", [$line['account_id'], $businessId]);
        if (!$account || (in_array($account['entity_type'], array_values(PRIMARY_BOOK_ACCOUNT_TYPES), true) && !in_array($line['account_id'], $writable, true))) {
            http_response_code(403);
            exit('You need write access to the books used in this draft.');
        }
    }
}
$amounts = [];
$date = $voucher['voucher_date'];
$narration = $voucher['narration'];
$version = hash('sha256', serialize($details));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $version = (string) post('version');
    foreach ((array) ($_POST['amount'] ?? []) as $lineId => $value) $amounts[$lineId] = parseDecimalInput($value);
    $date = (string) post('entry_date');
    $narration = (string) post('narration');
    try {
        $engine->updateDraftVoucher($id, $date, $narration, $amounts, $version);
        setFlash('success', 'Draft saved. Changes are available in History.');
        redirect('jv.php?id=' . urlencode($id));
    } catch (Exception $e) {
        setFlash('error', $e->getMessage());
    }
}
$pageTitle = 'Edit Draft Voucher';
require_once __DIR__ . '/../includes/header.php';
?>
<div class="page-header"><h1>Edit Draft Voucher · <?= clean($voucher['reference_no']) ?></h1>
    <a class="btn btn-outline" href="../reports/change_history.php?entity_type=journal_voucher&amp;entity_id=<?= urlencode($id) ?>">History</a>
</div>
<form method="post" class="card">
    <div class="card-body">
        <?= csrfField() ?>
        <input type="hidden" name="version" value="<?= clean($version) ?>">
        <div class="form-group"><label for="entry_date">Accounting date</label><input id="entry_date" name="entry_date" class="form-control" type="date" required value="<?= clean($date) ?>"></div>
        <div class="form-group"><label for="narration">Narration</label><textarea id="narration" name="narration" class="form-control"><?= clean($narration ?? '') ?></textarea></div>
        <?php foreach ($details['lines'] as $line): ?>
            <div class="form-group">
                <label for="line-<?= clean($line['id']) ?>"><?= clean($line['account_name']) ?></label>
                <input id="line-<?= clean($line['id']) ?>" name="amount[<?= clean($line['id']) ?>]" class="form-control currency-input" inputmode="decimal" required value="<?= clean($amounts[$line['id']] ?? $line['amount']) ?>">
            </div>
        <?php endforeach; ?>
        <p>The draft total is recalculated from the allocations.</p>
        <button type="submit" class="btn btn-primary">Save Draft</button>
        <a href="../reports/jv_register.php" class="btn btn-outline">Cancel</a>
    </div>
</form>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
