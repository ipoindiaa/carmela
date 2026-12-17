<?php
$pageTitle = 'Car Detail';
$pageIcon = '<i class="ri-car-line"></i>';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/accounting_engine.php';
require_once __DIR__ . '/../includes/attachments.php';
require_once __DIR__ . '/deal_math.php';

Auth::check();
$db = Database::getInstance();
$id = get('id');
$businessId = Auth::user('business_id');
$engine = new AccountingEngine($businessId, Auth::user('user_id'));
Auth::requireEntityAccess('car', 'read');
$engine->syncCarPartyLinks($id);

$car = $db->fetch("SELECT c.*, a.current_balance as total_cost FROM cars c LEFT JOIN accounts a ON a.id = c.account_id WHERE c.id = ? AND c.business_id = ?", [$id, $businessId]);
if (!$car) { setFlash('error', 'Car not found.'); redirect('list.php'); }
if (($car['ownership_type'] ?? 'OWNED') === 'COMMISSION') { redirect('commission_view.php?id=' . urlencode($id)); }
if (($car['ownership_type'] ?? 'OWNED') === 'OUTSIDE') { redirect('../outside-cars/view.php?id=' . urlencode($id)); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');
    Auth::requireEntityAccess('car', $action === 'delete_car_image' ? 'delete' : 'write');
    verifyCsrf();
    try {
        if ($car['status'] === 'CANCELLED') throw new Exception('Deleted cars are read-only. Their history remains available.');
        if ($action === 'post_deal_terms') {
            Auth::requireAnyBookAccess(Auth::getPrimaryBookKeys(),'write');
            if (post('confirm_deal')!=='1') throw new Exception('Confirm the allocation before posting.');
            postDeal($db,$engine,$businessId,$id,post('deal_date'),post('deal_version'));
            setFlash('success','Partner allocation posted. Use Settle Partner Investment / Profit to pay.');
        } elseif ($action === 'save_deal_terms') {
            $report = $engine->getCarProfitability($id);
            $terms = ['commission'=>dealNumber(post('retained')), 'partners'=>[]];
            foreach ($report['partnerships'] as $person) {
                $key = $person['partner_id'];
                $terms['partners'][$key] = ['expense'=>dealNumber($_POST['paid_cost'][$key] ?? ''),
                    'share'=>dealNumber($_POST['deal_share'][$key] ?? '')];
            }
            calculateDeal($report, $terms);
            $old = loadDeal($db, $businessId, $id);
            $db->beginTransaction();
            $db->fetch('SELECT id FROM cars WHERE business_id=? AND id=? FOR UPDATE',[$businessId,$id]);
            if ($engine->getCarProfitability($id)['worksheet_posted']) throw new Exception('Reverse the posted allocation before editing.');
            $db->query("INSERT INTO car_deal_terms (business_id,car_id,terms) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE terms=VALUES(terms)", [$businessId,$id,json_encode($terms,JSON_THROW_ON_ERROR)]);
            Auth::auditUpdate('car',$id,$old,$terms,'Settlement worksheet updated','cars');
            $db->commit();
            setFlash('success','Settlement calculation saved. No journal posted.');
        } elseif ($action === 'update_details') {
            $year = intval(post('year')) ?: null;
            if ($year && ($year < 1900 || $year > intval(date('Y')) + 1)) throw new Exception('Enter a valid vehicle year.');
            $expectedSalePrice = parseDecimalInput(post('expected_sale_price', '0'));
            $oldDetails = array_intersect_key($car, array_flip(['make', 'model', 'year', 'color', 'has_second_key', 'expected_sale_price', 'notes']));
            $db->query(
                "UPDATE cars SET make = ?, model = ?, year = ?, color = ?, has_second_key = ?, expected_sale_price = ?, partner_id = NULL, notes = ? WHERE id = ? AND business_id = ?",
                [post('make'), post('model'), $year, post('color'), post('has_second_key') === '1' ? 1 : 0, $expectedSalePrice, post('notes'), $id, $businessId]
            );
            $updatedCar = $db->fetch("SELECT * FROM cars WHERE id = ? AND business_id = ?", [$id, $businessId]);
            $newDetails = array_intersect_key($updatedCar ?: [], array_flip(['make', 'model', 'year', 'color', 'has_second_key', 'expected_sale_price', 'notes']));
            Auth::auditUpdate('car', $id, $oldDetails, $newDetails, 'Car details updated', 'cars');
            setFlash('success', 'Car details updated.');
        } elseif ($action === 'correct_purchase_amount') {
            $_SESSION['car_purchase_amount_correction_draft'][$id] = [
                'purchase_amount' => post('purchase_amount'),
                'correction_date' => post('correction_date'),
                'correction_reason' => post('correction_reason'),
            ];
            if (post('confirm_purchase_amount_correction') !== '1') {
                throw new Exception('Confirm that this is an accounting correction before saving.');
            }
            $entryId = $engine->correctCarPurchaseAmount(
                $id,
                parseDecimalInput(post('purchase_amount')),
                post('correction_date'),
                post('correction_reason')
            );
            unset($_SESSION['car_purchase_amount_correction_draft'][$id]);
            setFlash('success', 'Agreed purchase price saved. ' . ($entryId ? 'The adjustment is recorded in History.' : 'No ledger adjustment was needed.'));
        } elseif ($action === 'correct_partner_funding') {
            $partnerIds = array_values((array) ($_POST['partner_ids'] ?? []));
            $amounts = array_values((array) ($_POST['partner_amounts'] ?? []));
            $shares = array_values((array) ($_POST['partner_profit_share_pcts'] ?? []));
            $_SESSION['car_partner_funding_draft'][$id] = [
                'partner_ids' => $partnerIds,
                'amounts' => $amounts,
                'shares' => $shares,
                'correction_date' => post('correction_date'),
                'correction_reason' => post('correction_reason'),
            ];
            $partnerFunding = [];
            $seen = [];
            $rowCount = max(count($partnerIds), count($amounts), count($shares));
            for ($index = 0; $index < $rowCount; $index++) {
                $partnerId = trim((string) ($partnerIds[$index] ?? ''));
                $amountInput = trim((string) ($amounts[$index] ?? ''));
                $shareInput = trim((string) ($shares[$index] ?? ''));
                if ($partnerId === '') {
                    if ($amountInput !== '' || $shareInput !== '') throw new Exception('Select a partner for every funding row.');
                    continue;
                }
                if (isset($seen[$partnerId])) throw new Exception('Each partner can appear only once.');
                $seen[$partnerId] = true;
                $partnerFunding[] = [
                    'partner_id' => $partnerId,
                    'amount' => $amountInput === '' ? 0 : parseDecimalInput($amountInput),
                    'profit_share_pct' => $shareInput,
                ];
            }
            $engine->correctCarPartnerFunding($id, $partnerFunding, post('correction_date'), post('correction_reason'));
            unset($_SESSION['car_partner_funding_draft'][$id]);
            setFlash('success', 'Partner funding updated. Financial corrections and field changes are preserved in History.');
        } elseif ($action === 'upload_car_images') {
            $imageType = strtoupper(post('image_type', 'SELLER')) === 'BUYER' ? 'BUYER' : 'SELLER';
            $count = uploadEntityAttachments($businessId, 'CAR', $id, $imageType, 'car_images', Auth::user('user_id'), 'documents');
            setFlash('success', $count > 0 ? "$count file uploaded." : 'No file selected.');
        } elseif ($action === 'delete_car_image') {
            deleteAttachment($businessId, post('attachment_id'), 'CAR', $id);
            setFlash('success', 'Car file deleted.');
        } elseif ($action === 'return_car') {
            $engine->returnSoldCar($id, post('return_reason'));
            setFlash('success', 'Car return recorded. Car is back in stock.');
        } elseif ($action === 'second_key_event') {
            $engine->recordSecondKeyEvent($id, post('event_type'), post('event_date'), post('narration'));
            setFlash('success', 'Second key event saved.');
        } elseif ($action === 'forfeit_token') {
            $engine->forfeitCarToken(post('token_id'), post('forfeit_date'), post('forfeit_reason'));
            setFlash('success', 'Token forfeited. It is now profit of this car.');
        } elseif ($action === 'refund_token') {
            $engine->refundCarToken(post('token_id'), post('refund_amount'), post('refund_date'), post('payment_account'), post('refund_reason'));
            setFlash('success', 'Token refunded.');
        }
        redirect($action === 'correct_partner_funding' ? "view.php?id=$id&edit_funding=1#car-partner-terms" : ($action === 'correct_purchase_amount' ? "view.php?id=$id&edit=1#purchase-amount-correction" : "view.php?id=$id"));
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        setFlash('error', $e->getMessage());
        redirect($action === 'correct_partner_funding' ? "view.php?id=$id&edit_funding=1#car-partner-terms" : ($action === 'correct_purchase_amount' ? "view.php?id=$id&edit=1#purchase-amount-correction" : "view.php?id=$id"));
    }
}

require_once __DIR__ . '/../includes/header.php';
$profitability = $engine->getCarProfitability($id);
$profit = $profitability['status'] === 'SOLD' ? $profitability['profit'] : null;
$expenses = $profitability['total_expenses'];
$carTotalCost = $profitability['total_cost'] ?? $car['purchase_price'];
$partnerships = $profitability['partnerships'];
$partners = $db->fetchAll("SELECT id, name, partner_type FROM partners WHERE business_id = ? AND is_active = 1 ORDER BY name", [$businessId]);
$paymentAccounts = $db->fetchAll("SELECT id, name, code FROM accounts WHERE business_id = ? AND entity_type IN ('CASH','BANK') AND entity_id IS NULL AND is_active = 1 ORDER BY FIELD(entity_type, 'CASH', 'BANK'), name", [$businessId]);
$buyerImages = fetchEntityAttachments($businessId, 'CAR', $id, 'BUYER');
$sellerImages = fetchEntityAttachments($businessId, 'CAR', $id, 'SELLER');

$buyerParty = !empty($car['buyer_party_id']) ? $db->fetch("SELECT * FROM debtors_creditors WHERE id = ? AND business_id = ?", [$car['buyer_party_id'], $businessId]) : null;
$sellerParty = !empty($car['seller_party_id']) ? $db->fetch("SELECT * FROM debtors_creditors WHERE id = ? AND business_id = ?", [$car['seller_party_id'], $businessId]) : null;
$isPaymentBasedPurchase = strtoupper(trim((string) ($car['purchase_amount_mode'] ?? 'FIXED'))) === 'PAYMENTS';
$purchaseAmountLabel = $isPaymentBasedPurchase ? 'Purchase Amount (from Payments)' : 'Purchase Price';
$carPending = $engine->getCarPendingAmounts($id);
$buyerOutstanding = (float) ($carPending['sale_pending'] ?? 0);
$sellerOutstanding = (float) ($carPending['purchase_pending'] ?? 0);
$dealerSettlement = $engine->getCarDealerSettlement($id);
$dealerParty = $dealerSettlement['dealer'];
$dealerCommissionTotal = (float) $dealerSettlement['commission_total'];
$dealerPaidTotal = (float) $dealerSettlement['paid_total'];
$dealerOutstanding = (float) $dealerSettlement['pending'];
$buyerHistory = $buyerParty ? $db->fetchAll(
    "SELECT je.id, je.entry_date, je.created_at, je.reference_no, je.transaction_type, je.narration, jl.amount, jl.entry_type
     FROM journal_entries je
     JOIN journal_lines jl ON jl.journal_entry_id = je.id AND jl.account_id = ?
     WHERE je.business_id = ? AND je.status IN ('POSTED','REVERSED') AND je.car_id = ?
     ORDER BY je.entry_date DESC, je.created_at DESC LIMIT 12",
    [$buyerParty['account_id'], $businessId, $id]
) : [];
$sellerHistory = $sellerParty ? $db->fetchAll(
    "SELECT je.id, je.entry_date, je.created_at, je.reference_no, je.transaction_type, je.narration, jl.amount, jl.entry_type,
            payment_account.name AS payment_account_name, payment_account.code AS payment_account_code
     FROM journal_entries je
     JOIN journal_lines jl ON jl.journal_entry_id = je.id AND jl.account_id = ?
     LEFT JOIN journal_lines payment_line ON payment_line.journal_entry_id = je.id
         AND payment_line.account_id IN (
             SELECT id FROM accounts WHERE business_id = ? AND entity_type IN ('CASH', 'BANK')
         )
         AND ((je.transaction_type = 'PURCHASE_PAYMENT_REPAIR' AND payment_line.entry_type = 'DR')
              OR (je.transaction_type <> 'PURCHASE_PAYMENT_REPAIR' AND payment_line.entry_type = 'CR'))
     LEFT JOIN accounts payment_account ON payment_account.id = payment_line.account_id
     WHERE je.business_id = ? AND je.status IN ('POSTED','REVERSED') AND je.car_id = ?
     ORDER BY je.entry_date DESC, je.created_at DESC",
    [$sellerParty['account_id'], $businessId, $businessId, $id]
) : [];
$sellerPaymentTotalRow = $sellerParty ? $db->fetch(
    "SELECT COALESCE(SUM(jl.amount), 0) AS payment_total
     FROM journal_entries je
     JOIN journal_lines jl ON jl.journal_entry_id = je.id
     WHERE je.business_id = ? AND je.status = 'POSTED' AND je.car_id = ?
       AND jl.account_id = ? AND jl.entry_type = 'DR'
       AND je.transaction_type IN ('CAR_PURCHASE', 'PURCHASE_PAYMENT_REPAIR', 'LOAN_REPAID')",
    [$businessId, $id, $sellerParty['account_id']]
) : null;
$sellerPaymentsTotal = (float) ($sellerPaymentTotalRow['payment_total'] ?? 0);
$purchasePaidAtPurchaseRow = $db->fetch(
    "SELECT COALESCE(SUM(CASE
            WHEN je.transaction_type = 'CAR_PURCHASE' AND jl.entry_type = 'CR' THEN jl.amount
            WHEN je.transaction_type = 'PURCHASE_PAYMENT_REPAIR' AND jl.entry_type = 'DR' THEN -jl.amount
            ELSE 0
        END), 0) AS total
     FROM journal_entries je
     JOIN journal_lines jl ON jl.journal_entry_id = je.id
     JOIN accounts payment_account ON payment_account.id = jl.account_id
     WHERE je.business_id = ? AND je.car_id = ?
       AND je.transaction_type IN ('CAR_PURCHASE', 'PURCHASE_PAYMENT_REPAIR')
       AND je.status = 'POSTED' AND je.is_reversal = 0
       AND payment_account.entity_type IN ('CASH', 'BANK')",
    [$businessId, $id]
);
$purchasePaidAtPurchase = round(max(0, floatval($purchasePaidAtPurchaseRow['total'] ?? 0)), 2);
$sellerPaidLaterRow = $sellerParty ? $db->fetch(
    "SELECT COALESCE(SUM(jl.amount), 0) AS total
     FROM journal_entries je
     JOIN journal_lines jl ON jl.journal_entry_id = je.id
     WHERE je.business_id = ? AND je.car_id = ?
       AND je.status = 'POSTED' AND je.is_reversal = 0
       AND je.transaction_type = 'LOAN_REPAID'
       AND jl.account_id = ? AND jl.entry_type = 'DR'",
    [$businessId, $id, $sellerParty['account_id']]
) : null;
$sellerPaidLater = round(max(0, floatval($sellerPaidLaterRow['total'] ?? 0)), 2);
$purchaseTotalPaid = round($purchasePaidAtPurchase + $sellerPaidLater, 2);
$activePartnerFundingRow = $db->fetch(
    "SELECT COALESCE(SUM(funding_amount), 0) AS total FROM car_partnerships WHERE business_id = ? AND car_id = ? AND status = 'ACTIVE'",
    [$businessId, $id]
);
$activePartnerFunding = round(floatval($activePartnerFundingRow['total'] ?? 0), 2);
$sellerAgreedPurchaseAmount = round(max(0, floatval($car['purchase_price']) - $activePartnerFunding), 2);
$sellerRefundDue = round(max(0, $purchaseTotalPaid - $sellerAgreedPurchaseAmount), 2);
$purchaseBalanceAtBuying = round(max(0, $sellerAgreedPurchaseAmount - $purchasePaidAtPurchase), 2);

// One acquisition history for the car: owner movements and dealer movements are
// kept in separate columns so no row ever shows an unlabelled "Amount".
$acquisitionHistory = [];
foreach ($sellerHistory as $row) {
    $isRepair = $row['transaction_type'] === 'PURCHASE_PAYMENT_REPAIR';
    $isPurchaseAmountCorrection = $row['transaction_type'] === 'PURCHASE_AMOUNT_CORRECTION';
    $isOwnerPayment = $row['entry_type'] === 'DR' && !$isPurchaseAmountCorrection;
    $isHistoricalRebuild = stripos((string) ($row['narration'] ?? ''), 'Historical seller payable reconstruction') !== false;
    $isPurchaseBalanceLine = stripos((string) ($row['narration'] ?? ''), 'Pending purchase payment') !== false;
    $acquisitionHistory[] = [
        'id' => $row['id'],
        'entry_date' => $row['entry_date'],
        'created_at' => $row['created_at'],
        'reference_no' => $row['reference_no'],
        'event' => $isPurchaseAmountCorrection
            ? ($row['entry_type'] === 'DR' ? 'Purchase value reduced — owner refund / advance receivable' : 'Purchase value increased — additional owner payable')
            : ($row['transaction_type'] === 'CAR_PURCHASE'
            ? ($isOwnerPayment ? 'Amount paid to owner at purchase' : ($isHistoricalRebuild ? 'Full purchase value recorded to owner' : ($isPurchaseBalanceLine ? 'Balance left payable after purchase payment' : 'Owner payable created')))
            : ($isRepair ? ($isOwnerPayment ? 'Historical payment reconstructed' : 'Historical payable reconstructed') : ($isOwnerPayment ? 'Later payment to owner' : 'Owner ledger movement'))),
        'payment_source' => ($isOwnerPayment || $isRepair) && !$isPurchaseAmountCorrection && !empty($row['payment_account_name'])
            ? trim($row['payment_account_name'] . (!empty($row['payment_account_code']) ? ' (' . $row['payment_account_code'] . ')' : ''))
            : '',
        'owner_payable' => $row['entry_type'] === 'CR' && !$isPurchaseAmountCorrection ? (float) $row['amount'] : null,
        'owner_paid' => $isOwnerPayment ? (float) $row['amount'] : null,
        'owner_adjustment' => $isPurchaseAmountCorrection ? (float) $row['amount'] : null,
        'owner_adjustment_direction' => $isPurchaseAmountCorrection && $row['entry_type'] === 'DR' ? 'DOWN' : ($isPurchaseAmountCorrection ? 'UP' : null),
        'dealer_payable' => null,
        'dealer_paid' => null,
    ];
}
foreach ($dealerSettlement['history'] as $row) {
    $isDealerPayment = $row['entry_type'] === 'DR';
    $acquisitionHistory[] = [
        'id' => $row['id'],
        'entry_date' => $row['entry_date'],
        'created_at' => $row['created_at'],
        'reference_no' => $row['reference_no'],
        'event' => $isDealerPayment ? 'Commission paid to dealer / broker' : 'Dealer / broker commission payable created',
        'payment_source' => $isDealerPayment && !empty($row['payment_account_name'])
            ? trim($row['payment_account_name'] . (!empty($row['payment_account_code']) ? ' (' . $row['payment_account_code'] . ')' : ''))
            : '',
        'owner_payable' => null,
        'owner_paid' => null,
        'owner_adjustment' => null,
        'owner_adjustment_direction' => null,
        'dealer_payable' => $isDealerPayment ? null : (float) $row['amount'],
        'dealer_paid' => $isDealerPayment ? (float) $row['amount'] : null,
    ];
}
usort($acquisitionHistory, static function ($left, $right) {
    return strtotime(($right['entry_date'] ?? '') . ' ' . ($right['created_at'] ?? ''))
        <=> strtotime(($left['entry_date'] ?? '') . ' ' . ($left['created_at'] ?? ''));
});
$rtoRecords = $db->fetchAll(
    "SELECT * FROM rto_records WHERE business_id = ? AND car_id = ? ORDER BY created_at DESC",
    [$businessId, $id]
);
$rtoHistory = $db->fetchAll(
    "(SELECT
        r.id AS record_id,
        je.id AS entry_id,
        je.entry_date,
        je.created_at,
        r.rto_type,
        r.party_name,
        r.agent_name,
        'EXPENSE' AS money_type,
        0 AS received_amount,
        r.expense_amount AS spent_amount
      FROM rto_records r
      JOIN journal_entries je ON je.id = r.expense_entry_id
      WHERE r.business_id = ? AND r.car_id = ? AND r.expense_entry_id IS NOT NULL)
     UNION ALL
     (SELECT
        r.id AS record_id,
        rr.journal_entry_id AS entry_id,
        rr.received_date AS entry_date,
        je.created_at,
        r.rto_type,
        r.party_name,
        r.agent_name,
        'RECEIVE' AS money_type,
        rr.amount AS received_amount,
        0 AS spent_amount
      FROM rto_recoveries rr
      JOIN rto_records r ON r.id = rr.rto_record_id
      LEFT JOIN journal_entries je ON je.id = rr.journal_entry_id
      WHERE r.business_id = ? AND r.car_id = ?)
     ORDER BY entry_date DESC, created_at DESC",
    [$businessId, $id, $businessId, $id]
);
$rtoSpent = array_sum(array_map(static fn($row) => (float) $row['expense_amount'], $rtoRecords));
$rtoRecovered = array_sum(array_map(static fn($row) => (float) $row['recovered_amount'], $rtoRecords));
$rtoPending = max(0, $rtoSpent - $rtoRecovered);
$keyEvents = $db->fetchAll(
    "SELECT ske.*, u.full_name FROM car_second_key_events ske LEFT JOIN users u ON u.id = ske.created_by WHERE ske.business_id = ? AND ske.car_id = ? ORDER BY ske.event_date DESC, ske.created_at DESC",
    [$businessId, $id]
);
$tokenSummary = $engine->getCarTokenSummary($id);

$carSummaryValue = 'In Stock';
$carSummaryLabel = 'Sale Price: N/A';
$carSummaryClass = 'green';
if ($car['status'] === 'SOLD') {
    $carSummaryValue = formatAmount($profit ?? 0, true);
    $carSummaryLabel = 'Profit / Loss';
    $carSummaryClass = ($profit ?? 0) >= 0 ? 'green' : 'red';
} elseif ($car['status'] === 'PENDING_PAYMENT') {
    $carSummaryValue = formatAmount((float) ($car['sale_price'] ?? 0));
    $carSummaryLabel = 'Sale Agreed - Payment Pending';
    $carSummaryClass = 'amber';
} elseif ($car['status'] === 'CANCELLED') {
    $carSummaryValue = 'Cancelled';
    $carSummaryLabel = 'Purchase Reversed';
    $carSummaryClass = 'neutral';
}

// Includes direct car entries and the car's exact allocation from multi-account bills.
$ledger = $engine->getCarTimeline($id);

// Current per-car partner terms, including partners with profit share but no cash contribution.
$contributions = $db->fetchAll(
    "SELECT cp.*, cp.funding_amount AS amount, c.purchase_date AS contribution_date, p.name AS partner_name
     FROM car_partnerships cp
     JOIN partners p ON p.id = cp.partner_id
     JOIN cars c ON c.id = cp.car_id
     WHERE cp.business_id = ? AND cp.car_id = ? AND cp.status = 'ACTIVE'
     ORDER BY cp.created_at", [$businessId, $id]);
$totalPartnerFunding = round(array_sum(array_map(static fn($row) => floatval($row['amount']), $contributions)), 2);
$fundingSalePosted = in_array($car['status'], ['SOLD', 'PENDING_PAYMENT'], true);
$canEditFunding = ($fundingSalePosted || $car['status'] === 'IN_STOCK') && Auth::hasEntityAccess('car', 'write');
$partnerFundingDraft = $_SESSION['car_partner_funding_draft'][$id] ?? null;
unset($_SESSION['car_partner_funding_draft'][$id]);
$purchaseAmountCorrectionDraft = $_SESSION['car_purchase_amount_correction_draft'][$id] ?? null;
unset($_SESSION['car_purchase_amount_correction_draft'][$id]);
$saleEntryId = null;
if (in_array($car['status'], ['SOLD', 'PENDING_PAYMENT'], true) && Auth::hasEntityAccess('car', 'write')) {
    $postedSale = $db->fetch(
        "SELECT id FROM journal_entries WHERE business_id = ? AND car_id = ? AND entry_date = ?
         AND transaction_type = 'CAR_SALE' AND entry_type_id = ? AND status = 'POSTED' AND is_reversal = 0
         ORDER BY created_at DESC, id DESC LIMIT 1",
        [$businessId, $id, $car['sold_date'], systemEntryTypeId('CAR_SALE')]
    );
    if ($postedSale && Auth::canAccessTransactionEntry($postedSale['id'], $businessId, 'write')) {
        $saleEntryId = $postedSale['id'];
    }
}
?>

<div class="page-header">
    <h1><i class="ri-car-line"></i> <?= clean(formatRegistrationNo($car['registration_no'])) ?></h1>
    <div class="page-actions car-detail-actions">
        <a href="account_sheet.php?id=<?= urlencode($id) ?>" class="btn btn-outline btn-sm"><i class="ri-file-list-3-line"></i> કાર હિસાબ પત્રક</a>
        <?php if ($car['status'] !== 'CANCELLED' && Auth::hasEntityAccess('car', 'write')): ?><a href="view.php?id=<?= $car['id'] ?>&amp;edit=1" class="btn btn-outline btn-sm"><i class="ri-edit-line"></i> Edit / Correct</a><?php endif; ?>
        <?php if ($saleEntryId && get('edit') === '1'): ?>
            <a href="../transactions/edit.php?id=<?= urlencode($saleEntryId) ?>#corrected_amount" class="btn btn-outline btn-sm"><i class="ri-edit-2-line"></i> Edit Sale Price</a>
        <?php endif; ?>
        <a href="../reports/change_history.php?entity_type=car&amp;entity_id=<?= $car['id'] ?>" class="btn btn-outline btn-sm"><i class="ri-history-line"></i> History</a>
        <?php if ($car['status'] !== 'CANCELLED' && Auth::hasEntityAccess('car', 'delete')): ?><a href="../delete_record.php?entity_type=car&amp;id=<?= clean($car['id']) ?>" class="btn btn-danger btn-sm"><i class="ri-delete-bin-line"></i> Delete</a><?php endif; ?>
        <?php if ($buyerOutstanding > 0 && !empty($carPending['buyer_party_id'])): ?>
            <a href="../transactions/new.php?<?= http_build_query(['type' => 'LOAN_RECEIVED', 'party_id' => $carPending['buyer_party_id'], 'car_id' => $car['id'], 'amount' => round($buyerOutstanding), 'narration' => 'Car payment clearing - ' . $car['registration_no']]) ?>" class="btn btn-success btn-sm"><i class="ri-arrow-down-circle-line"></i> Receive Pending</a>
        <?php endif; ?>
        <a href="purchase_payment.php?id=<?= clean($car['id']) ?>" class="btn <?= $sellerOutstanding > 0.009 ? 'btn-primary' : 'btn-outline' ?> btn-sm"><i class="ri-hand-coin-line"></i> Purchase Payments<?= $sellerOutstanding > 0.009 ? ' · ' . formatAmount($sellerOutstanding) : '' ?></a>
        <a href="dealer_payment.php?id=<?= clean($car['id']) ?>" class="btn <?= $dealerOutstanding > 0.009 ? 'btn-primary' : 'btn-outline' ?> btn-sm"><i class="ri-user-shared-line"></i> Dealer Commission<?= $dealerOutstanding > 0.009 ? ' · ' . formatAmount($dealerOutstanding) : '' ?></a>
        <?php if ($car['status'] === 'IN_STOCK'): ?>
            <a href="../transactions/new.php?<?= http_build_query(['type' => 'CAR_TOKEN_RECEIVED', 'car_id' => $car['id'], 'narration' => 'Token received for ' . $car['registration_no']]) ?>" class="btn btn-outline btn-sm"><i class="ri-hand-coin-line"></i> Receive Token</a>
            <a href="../transactions/new.php?type=CAR_EXPENSE&car_id=<?= $car['id'] ?>" class="btn btn-outline btn-sm"><i class="ri-tools-line"></i> Add Expense</a>
            <a href="../transactions/new.php?<?= http_build_query(['type' => 'CAR_SALE', 'car_id' => $car['id']]) ?>" class="btn btn-success btn-sm"><i class="ri-money-rupee-circle-line"></i> Sell Car</a>
        <?php endif; ?>
        <?php if (in_array($car['status'], ['SOLD', 'PENDING_PAYMENT'], true) || $sellerParty || $dealerParty): ?><a href="#payment-history" class="btn btn-outline btn-sm"><i class="ri-wallet-3-line"></i> Payment History</a><?php endif; ?>
        <?php if (!empty($car['buyer_party_id'])): ?><a href="loan_commission.php?car_id=<?= urlencode($car['id']) ?>" class="btn btn-outline btn-sm"><i class="ri-bank-card-line"></i> Loan Commission</a><?php endif; ?>
        <a href="../rto/list.php?car_id=<?= clean($car['id']) ?>" class="btn btn-outline btn-sm"><i class="ri-file-shield-2-line"></i> RTO</a>
        <a href="list.php<?= $car['status'] === 'CANCELLED' ? '?status=CANCELLED' : '' ?>" class="btn btn-outline btn-sm"><i class="ri-arrow-left-line"></i> Back</a>
    </div>
</div>

<?php if (get('edit') === '1' && $car['status'] !== 'CANCELLED' && Auth::hasEntityAccess('car', 'write')): ?>
<div class="card car-edit-card">
    <div class="card-header"><h3><i class="ri-edit-line"></i> Edit Car Details</h3></div>
    <div class="card-body">
        <form method="POST" data-confirm-submit="Save these car detail changes? Every changed field will be recorded in History.">
            <?= csrfField() ?><input type="hidden" name="action" value="update_details">
            <div class="alert alert-info"><i class="ri-information-line"></i> Registration, purchase date, sale amounts, and status come from accounting entries and remain read-only. <?= $isPaymentBasedPurchase ? 'This car’s purchase amount is calculated from recorded owner payments.' : 'Use the Purchase Amount Correction section below to safely correct a wrongly entered buying amount.' ?></div>
            <div class="form-row-3">
                <div class="form-group"><label class="form-label">Make</label><input type="text" name="make" class="form-control" value="<?= clean($car['make']) ?>"></div>
                <div class="form-group"><label class="form-label">Model</label><input type="text" name="model" class="form-control" value="<?= clean($car['model']) ?>"></div>
                <div class="form-group"><label class="form-label">Year</label><input type="number" name="year" class="form-control" value="<?= clean($car['year']) ?>" min="1900" max="<?= date('Y') + 1 ?>"></div>
            </div>
            <div class="form-row">
                <div class="form-group"><label class="form-label">Color</label><input type="text" name="color" class="form-control" value="<?= clean($car['color']) ?>"></div>
                <div class="form-group"><label class="form-label">Second Key</label><select name="has_second_key" class="form-control"><option value="0" <?= empty($car['has_second_key']) ? 'selected' : '' ?>>No</option><option value="1" <?= !empty($car['has_second_key']) ? 'selected' : '' ?>>Yes</option></select></div>
            </div>
            <div class="form-row">
                <div class="form-group"><label class="form-label">Reference Selling Price (₹)</label><input type="text" name="expected_sale_price" class="form-control currency-input" value="<?= clean($car['expected_sale_price'] ?? 0) ?>"><div class="form-hint">A reminder price only — never included in accounting, cost, profit, or balance calculations.</div></div>
            </div>
            <div class="form-group"><label class="form-label">Notes</label><textarea name="notes" class="form-control" rows="2"><?= clean($car['notes']) ?></textarea></div>
            <div class="form-actions form-actions-start"><button type="submit" class="btn btn-primary"><i class="ri-save-line"></i> Update Car</button><a href="view.php?id=<?= $car['id'] ?>" class="btn btn-outline">Cancel</a></div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (get('edit') === '1' && $car['status'] !== 'CANCELLED' && Auth::hasEntityAccess('car', 'write')): ?>
<div class="card car-edit-card" id="purchase-amount-correction">
    <div class="card-header"><div><h3><i class="ri-edit-2-line"></i> Edit Purchase Price</h3><div class="card-header-note">Set the agreed total or update it when the deal changes.</div></div></div>
    <div class="card-body">
        <?php if (($car['ownership_type'] ?? 'OWNED') !== 'OWNED'): ?>
            <div class="alert alert-warning"><i class="ri-information-line"></i><div><strong>This is not a bought business car.</strong><span>Commission and outside cars do not have a business purchase amount to correct.</span></div></div>
        <?php elseif (!$sellerParty): ?>
            <div class="alert alert-warning"><i class="ri-information-line"></i><div><strong>No vehicle owner / seller is linked to this car.</strong><span>Link the original seller first so the correction updates the correct party ledger.</span></div></div>
            <div class="form-actions form-actions-start"><a href="purchase_payment.php?id=<?= clean($car['id']) ?>" class="btn btn-primary"><i class="ri-tools-line"></i> Fix Historical Purchase Record</a></div>
        <?php else: ?>
            <?php $soldPriceCorrection = in_array($car['status'], ['SOLD', 'PENDING_PAYMENT'], true); ?>
            <?php if ($soldPriceCorrection): ?><p>The cost adjustment is recorded on the sale date. The buyer’s sale and receipts remain recorded.</p><?php endif; ?>
            <div class="alert alert-info"><i class="ri-information-line"></i><div><strong>Current purchase amount: <?= formatAmount($car['purchase_price']) ?></strong><span>This does not edit or delete the original purchase. It posts a dated correction against <?= clean($sellerParty['name']) ?>, updates this car's cost and purchase balance, and keeps the full audit history. No Cash or Bank amount is moved by this correction.</span></div></div>
            <form method="POST" data-confirm-submit="Save this purchase amount correction? The original purchase entry will remain in History and the seller balance will be adjusted.">
                <?= csrfField() ?><input type="hidden" name="action" value="correct_purchase_amount">
                <div class="form-row-3">
                    <div class="form-group"><label class="form-label" for="purchase_amount">Agreed Purchase Price (₹) *</label><input id="purchase_amount" type="text" name="purchase_amount" class="form-control currency-input" inputmode="decimal" value="<?= clean($purchaseAmountCorrectionDraft['purchase_amount'] ?? ($isPaymentBasedPurchase ? '' : $car['purchase_price'])) ?>" required><div class="form-hint">Include amounts already paid. Once saved, later installments reduce the balance without increasing the price.</div><output id="purchase-price-preview" class="form-hint" aria-live="polite"></output></div>
                    <div class="form-group"><label class="form-label" for="correction_date">Correction Date *</label><input id="correction_date" type="date" name="correction_date" class="form-control" value="<?= clean($soldPriceCorrection ? $car['sold_date'] : ($purchaseAmountCorrectionDraft['correction_date'] ?? date('Y-m-d'))) ?>" <?= $soldPriceCorrection ? 'readonly' : '' ?> required></div>
                    <div class="form-group"><label class="form-label">Vehicle Owner / Seller</label><div class="form-control form-control-readonly"><?= clean($sellerParty['name']) ?></div><div class="form-hint">The seller ledger is linked automatically.</div></div>
                </div>
                <div class="form-group"><label class="form-label" for="correction_reason">Reason for Correction *</label><textarea id="correction_reason" name="correction_reason" class="form-control" rows="3" minlength="5" maxlength="500" required placeholder="Example: Purchase was entered as ₹11,50,000; confirmed owner deal is ₹11,00,000."><?= clean($purchaseAmountCorrectionDraft['correction_reason'] ?? '') ?></textarea></div>
                <label class="check-row"><input type="checkbox" name="confirm_purchase_amount_correction" value="1" required> <span>I confirm this is a correction to the agreed purchase value. I understand the original voucher is preserved and the owner payable or owner refund receivable will be adjusted automatically.</span></label>
                <div class="form-actions form-actions-start"><button type="submit" class="btn btn-primary"><i class="ri-save-line"></i> Save Purchase Amount Correction</button><a href="view.php?id=<?= clean($car['id']) ?>" class="btn btn-outline">Cancel</a></div>
            </form>
            <script>
            (() => {
                const field = document.getElementById('purchase_amount');
                const preview = document.getElementById('purchase-price-preview');
                const covered = <?= json_encode(round($purchaseTotalPaid + $activePartnerFunding, 2)) ?>;
                const currency = new Intl.NumberFormat('en-IN', {style: 'currency', currency: 'INR'});
                const update = () => {
                    const price = Number(field.value.replace(/[,\s]/g, ''));
                    const balance = Math.round((price - covered) * 100) / 100;
                    preview.textContent = price > 0 && Number.isFinite(price)
                        ? (balance < 0 ? 'Seller refund / advance: ' : 'Pending to seller: ') + currency.format(Math.abs(balance))
                        : '';
                };
                field.addEventListener('input', update);
                update();
            })();
            </script>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- Car Summary Cards -->
<div class="stats-grid car-detail-stats-grid">
    <div class="stat-card">
        <div class="stat-header"><div class="stat-icon stat-icon-blue"><i class="ri-shopping-cart-line"></i></div></div>
        <div class="stat-value flow-out"><?= formatAmount($car['purchase_price']) ?></div>
        <div class="stat-label"><?= clean($purchaseAmountLabel) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-header"><div class="stat-icon stat-icon-amber"><i class="ri-tools-line"></i></div></div>
        <div class="stat-value flow-out"><?= formatAmount(max(0, $expenses)) ?></div>
        <div class="stat-label">Total Expenses</div>
    </div>
    <div class="stat-card">
        <div class="stat-header"><div class="stat-icon stat-icon-purple"><i class="ri-calculator-line"></i></div></div>
        <div class="stat-value flow-out"><?= formatAmount($carTotalCost) ?></div>
        <div class="stat-label">Total Cost</div>
    </div>
    <div class="stat-card">
        <div class="stat-header"><div class="stat-icon stat-icon-amber"><i class="ri-group-line"></i></div></div>
        <div class="stat-value amount <?= ($profitability['partner_profit_pool'] ?? 0) >= 0 ? 'positive' : 'negative' ?>"><?= $car['status'] === 'SOLD' ? formatAmount($profitability['partner_profit_pool'] ?? 0, true) : '—' ?></div>
        <div class="stat-label">Partner Profit Pool</div>
        <div class="table-secondary">Sale price − purchase amount</div>
    </div>
    <div class="stat-card">
        <div class="stat-header"><div class="stat-icon stat-icon-blue"><i class="ri-price-tag-3-line"></i></div></div>
        <div class="stat-value"><?= !empty($car['expected_sale_price']) ? formatAmount($car['expected_sale_price']) : 'Not set' ?></div>
        <div class="stat-label">Reference Selling Price</div>
    </div>
    <div class="stat-card">
        <div class="stat-header"><div class="stat-icon stat-icon-<?= clean($carSummaryClass) ?>"><i class="ri-line-chart-line"></i></div></div>
        <div class="stat-value text-<?= clean($carSummaryClass) ?>"><?= $carSummaryValue ?></div>
        <div class="stat-label"><?= $carSummaryLabel ?></div>
    </div>
</div>

<div class="stats-grid compact-operational-grid car-detail-pending-grid">
    <div class="stat-card"><div class="stat-value flow-in"><?= formatAmount($buyerOutstanding) ?></div><div class="stat-label">Sale Pending</div></div>
    <div class="stat-card"><div class="stat-value flow-out"><?= formatAmount($sellerOutstanding) ?></div><div class="stat-label">Owner Pending</div></div>
    <div class="stat-card"><div class="stat-value flow-out"><?= formatAmount($dealerOutstanding) ?></div><div class="stat-label">Dealer Pending</div></div>
    <div class="stat-card"><div class="stat-value flow-out"><?= formatAmount($rtoSpent) ?></div><div class="stat-label">RTO Spent</div></div>
    <div class="stat-card"><div class="stat-value flow-in"><?= formatAmount($rtoRecovered) ?></div><div class="stat-label">RTO Recovered</div></div>
    <div class="stat-card"><div class="stat-value flow-in"><?= formatAmount($profitability['loan_commission_income'] ?? 0) ?></div><div class="stat-label">Loan Commission Income</div></div>
    <div class="stat-card"><div class="stat-value flow-in"><?= formatAmount($tokenSummary['available']) ?></div><div class="stat-label">Token Held</div></div>
</div>

<div class="card" id="purchase-source">
    <div class="card-header">
        <div><h3><i class="ri-shopping-bag-3-line"></i> Purchase Source &amp; Settlement</h3><div class="card-header-note">Who this car was bought from, who it was bought through, and exactly what is still owed to each of them.</div></div>
        <div class="card-header-actions">
            <?php if ($isPaymentBasedPurchase || $sellerParty): ?><a href="purchase_payment.php?id=<?= clean($car['id']) ?>" class="btn <?= ($isPaymentBasedPurchase || $sellerOutstanding > 0.009) ? 'btn-primary' : 'btn-outline' ?> btn-sm"><i class="ri-hand-coin-line"></i> <?= $isPaymentBasedPurchase ? 'Add Purchase Payment' : 'Pay Pending Owner Balance' ?></a><?php endif; ?>
            <a href="dealer_payment.php?id=<?= clean($car['id']) ?>" class="btn <?= $dealerOutstanding > 0.009 ? 'btn-primary' : 'btn-outline' ?> btn-sm"><i class="ri-secure-payment-line"></i> <?= $dealerParty ? 'Pay Pending Dealer Commission' : 'Add Purchase Dealer' ?></a>
        </div>
    </div>
    <div class="card-body">
        <div class="grid-2">
            <div class="table-container table-container-inline table-columns-compact">
                <table class="detail-table">
                    <tr><td class="text-muted">Vehicle Owner / Seller</td><td>
                        <?php if ($sellerParty): ?><a href="../parties/view.php?id=<?= urlencode($sellerParty['id']) ?>" class="text-bold"><?= clean($sellerParty['name']) ?></a><?php else: ?><span class="text-muted">Not recorded</span><?php endif; ?>
                    </td></tr>
                    <tr><td class="text-muted"><?= clean($purchaseAmountLabel) ?></td><td class="amount flow-out"><?= formatAmount($car['purchase_price']) ?></td></tr>
                    <tr><td class="text-muted">Paid at Purchase</td><td class="amount flow-in"><?= formatAmount($purchasePaidAtPurchase) ?></td></tr>
                    <tr><td class="text-muted">Paid Later to Owner</td><td class="amount flow-in"><?= formatAmount($sellerPaidLater) ?></td></tr>
                    <tr><td class="text-muted">Total Paid to Owner</td><td class="amount text-bold flow-in"><?= formatAmount($purchaseTotalPaid) ?></td></tr>
                    <tr><td class="text-muted"><?= $isPaymentBasedPurchase ? 'Final Price Balance Pending' : 'Owner Balance Pending' ?></td><td class="amount text-bold <?= $sellerOutstanding > 0.009 ? 'flow-out' : 'flow-in' ?>"><?= formatAmount($sellerOutstanding) ?></td></tr>
                    <?php if ($sellerRefundDue > 0.009): ?><tr><td class="text-muted">Owner Refund / Advance Due</td><td class="amount text-bold flow-in"><?= formatAmount($sellerRefundDue) ?></td></tr><?php endif; ?>
                </table>
            </div>
            <div class="table-container table-container-inline table-columns-compact">
                <table class="detail-table">
                    <tr><td class="text-muted">Purchase Dealer / Broker</td><td>
                        <?php if ($dealerParty): ?>
                            <a href="../parties/dealer_ledger.php?id=<?= urlencode($dealerParty['id']) ?>" class="text-bold"><?= clean($dealerParty['name']) ?></a>
                            <?php if ($sellerParty && $dealerParty['id'] === $sellerParty['id']): ?> <span class="badge badge-blue">Same as owner</span><?php endif; ?>
                        <?php else: ?><span class="text-muted">No dealer / broker recorded</span><?php endif; ?>
                    </td></tr>
                    <tr><td class="text-muted">Dealer Commission</td><td class="amount flow-out"><?= formatAmount($dealerCommissionTotal) ?></td></tr>
                    <tr><td class="text-muted">Dealer Commission Paid</td><td class="amount flow-in"><?= formatAmount($dealerPaidTotal) ?></td></tr>
                    <tr><td class="text-muted">Dealer Balance Pending</td><td class="amount text-bold <?= $dealerOutstanding > 0.009 ? 'flow-out' : 'flow-in' ?>"><?= formatAmount($dealerOutstanding) ?></td></tr>
                    <tr><td class="text-muted">Sale Broker / Sale Commission</td><td><span class="text-muted">Recorded separately at sale time — never mixed with the purchase dealer.</span></td></tr>
                </table>
            </div>
        </div>
        <div class="alert alert-info">
            <i class="ri-information-line"></i>
            <div>
                <strong>In plain language</strong>
                <span><?php if ($isPaymentBasedPurchase): ?>Purchase amount is built from actual owner payments: <?= formatAmount($purchasePaidAtPurchase) ?> while buying + <?= formatAmount($sellerPaidLater) ?> paid later = <?= formatAmount($purchaseTotalPaid) ?>. Add another purchase payment whenever money is paid to the owner.<?php else: ?>Purchase <?= formatAmount($car['purchase_price']) ?>: <?= formatAmount($purchasePaidAtPurchase) ?> paid while buying + <?= formatAmount($sellerPaidLater) ?> paid later = <?= formatAmount($purchaseTotalPaid) ?> paid to the owner. Pending: <?= formatAmount($sellerOutstanding) ?>.<?php endif; ?><?php if ($sellerRefundDue > 0.009): ?> The owner has <?= formatAmount($sellerRefundDue) ?> to refund or carry as an advance because the corrected purchase value is lower than the amount already paid.<?php endif; ?><?php if ($dealerCommissionTotal > 0.009): ?> Dealer commission <?= formatAmount($dealerCommissionTotal) ?>: <?= formatAmount($dealerPaidTotal) ?> paid, <?= formatAmount($dealerOutstanding) ?> pending. This commission is part of this car's total cost; money paid to the owner is not an expense.<?php endif; ?></span>
            </div>
        </div>
        <?php if (in_array($car['status'], ['SOLD', 'PENDING_PAYMENT'], true) && ($sellerOutstanding > 0.009 || $dealerOutstanding > 0.009)): ?>
        <div class="alert alert-warning">
            <i class="ri-alert-line"></i>
            <div><strong>This car is sold but acquisition balances are still open.</strong><span>Owner pending <?= formatAmount($sellerOutstanding) ?> · Dealer pending <?= formatAmount($dealerOutstanding) ?>. Clear them using the payment actions above so the purchase side is fully settled.</span></div>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="grid-2 car-detail-main-grid">
    <!-- Car Details -->
    <div class="card">
        <div class="card-header"><h3><i class="ri-car-line"></i> Car Details</h3></div>
        <div class="card-body">
            <div class="table-container table-container-inline table-columns-compact">
            <table class="detail-table">
                <tr><td class="text-muted">Registration</td><td class="text-bold"><?= clean(formatRegistrationNo($car['registration_no'])) ?></td></tr>
                <tr><td class="text-muted">Make / Model</td><td><?= clean($car['make'] . ' ' . $car['model']) ?></td></tr>
                <tr><td class="text-muted">Year</td><td><?= $car['year'] ?: '-' ?></td></tr>
                <tr><td class="text-muted">Color</td><td><?= clean($car['color'] ?: '-') ?></td></tr>
                <tr><td class="text-muted">Purchase Date</td><td><?= formatDate($car['purchase_date']) ?></td></tr>
                <tr><td class="text-muted">Owner's Name</td><td>
                    <?php if ($sellerParty): ?><a href="../parties/view.php?id=<?= urlencode($sellerParty['id']) ?>" class="text-bold"><?= clean($sellerParty['name']) ?></a><?php else: ?><span class="text-muted">Not recorded</span><?php endif; ?>
                </td></tr>
                <tr><td class="text-muted">Dealer's Name</td><td>
                    <?php if ($dealerParty): ?><a href="../parties/dealer_ledger.php?id=<?= urlencode($dealerParty['id']) ?>" class="text-bold"><?= clean($dealerParty['name']) ?></a><?php else: ?><span class="text-muted">Not recorded</span><?php endif; ?>
                </td></tr>
                <tr><td class="text-muted">Status</td><td>
                    <?php $sb = ['IN_STOCK'=>'badge-blue','SOLD'=>'badge-green','PENDING_PAYMENT'=>'badge-yellow','CANCELLED'=>'badge-gray']; ?>
                    <span class="badge <?= $sb[$car['status']] ?? 'badge-gray' ?>"><?= CAR_STATUS[$car['status']] ?></span>
                </td></tr>
                <?php if ($car['status'] === 'CANCELLED'): ?><tr><td class="text-muted">Correction Status</td><td>Purchase cancelled and archived for correction.</td></tr><?php endif; ?>
                <?php if ($car['sold_date']): ?><tr><td class="text-muted">Sold Date</td><td><?= formatDate($car['sold_date']) ?></td></tr><?php endif; ?>
                <?php if ($car['sale_price']): ?><tr><td class="text-muted">Sale Price</td><td class="amount flow-in"><?= formatAmount($car['sale_price']) ?><?php if (!empty($car['expected_sale_price']) && $car['sale_price'] < $car['expected_sale_price']): ?> <span class="badge badge-yellow">Sold below reference</span><?php endif; ?></td></tr><?php endif; ?>
                <tr><td class="text-muted">Reference Selling Price</td><td class="amount"><?php if (!empty($car['expected_sale_price'])): ?><?= formatAmount($car['expected_sale_price']) ?><div class="table-secondary">Reference only — not part of calculations</div><?php else: ?><span class="text-muted">Not set</span><?php endif; ?></td></tr>
                <?php if (!empty($car['sale_commission_amount'])): ?><tr><td class="text-muted">Commission Income</td><td class="amount flow-in"><?= formatAmount($car['sale_commission_amount']) ?></td></tr><?php endif; ?>
                <?php if (!empty($car['sale_price']) || !empty($car['sale_commission_amount'])): ?><tr><td class="text-muted">Total Buyer Amount</td><td class="amount text-bold flow-in"><?= formatAmount((float) ($car['sale_price'] ?? 0) + (float) ($car['sale_commission_amount'] ?? 0)) ?></td></tr><?php endif; ?>
                <?php if ($car['status'] === 'SOLD'): ?><tr><td class="text-muted">Partner Profit Pool</td><td class="amount text-bold <?= ($profitability['partner_profit_pool'] ?? 0) >= 0 ? 'positive' : 'negative' ?>"><?= formatAmount($profitability['partner_profit_pool'] ?? 0, true) ?><div class="table-secondary">Sale price − purchase amount; expenses and commission stay separate.</div></td></tr><?php endif; ?>
                <?php if ($car['status'] === 'SOLD'): ?><tr><td class="text-muted">Net Business Profit / Loss</td><td class="amount text-bold <?= ($profitability['profit'] ?? 0) >= 0 ? 'positive' : 'negative' ?>"><?= formatAmount($profitability['profit'] ?? 0, true) ?><div class="table-secondary">Includes total cost, commission, loan and token effects. RTO is excluded.</div></td></tr><?php endif; ?>
                <?php if ($car['buyer_name']): ?><tr><td class="text-muted">Buyer</td><td><?= clean($car['buyer_name']) ?></td></tr><?php endif; ?>
                <?php if ($buyerParty): ?><tr><td class="text-muted">Buyer Outstanding</td><td class="amount flow-in"><?= formatAmount($buyerOutstanding) ?></td></tr><?php endif; ?>
                <tr><td class="text-muted">Second Key</td><td><span class="badge <?= !empty($car['has_second_key']) ? 'badge-green' : 'badge-gray' ?>"><?= !empty($car['has_second_key']) ? 'Yes' : 'No' ?></span></td></tr>
            </table>
            </div>
        </div>
    </div>

    <!-- Partner Funding -->
    <div class="card" id="car-partner-terms">
        <div class="card-header">
            <div><h3><i class="ri-group-line"></i> Partner Funding</h3><div class="card-header-note">Partners, invested amount, and profit ownership for this car.</div></div>
            <div class="card-header-actions">
                <a href="../reports/change_history.php?entity_type=car&amp;entity_id=<?= clean($car['id']) ?>" class="btn btn-outline btn-sm"><i class="ri-history-line"></i> History</a>
                <?php if ($canEditFunding && get('edit_funding') !== '1'): ?>
                    <a href="view.php?id=<?= clean($car['id']) ?>&amp;edit_funding=1#car-partner-terms" class="btn btn-outline btn-sm"><i class="ri-edit-line"></i> Edit Funding</a>
                <?php endif; ?>
            </div>
        </div>
        <?php if (get('edit_funding') === '1' && $canEditFunding): ?>
            <?php
                $fundingRows = $contributions ?: [['partner_id' => '', 'amount' => '', 'profit_share_pct' => '']];
                if (is_array($partnerFundingDraft)) {
                    $draftRowCount = max(count($partnerFundingDraft['partner_ids'] ?? []), count($partnerFundingDraft['amounts'] ?? []), count($partnerFundingDraft['shares'] ?? []));
                    $fundingRows = [];
                    for ($draftIndex = 0; $draftIndex < $draftRowCount; $draftIndex++) {
                        $fundingRows[] = [
                            'partner_id' => $partnerFundingDraft['partner_ids'][$draftIndex] ?? '',
                            'amount' => $partnerFundingDraft['amounts'][$draftIndex] ?? '',
                            'profit_share_pct' => $partnerFundingDraft['shares'][$draftIndex] ?? '',
                        ];
                    }
                    if (empty($fundingRows)) $fundingRows = [['partner_id' => '', 'amount' => '', 'profit_share_pct' => '']];
                }
            ?>
            <div class="card-body partner-funding-editor">
                <div class="correction-notice compact-correction-notice">
                    <i class="ri-shield-check-line"></i>
                    <div><strong>Current funding total: <?= formatAmount($totalPartnerFunding) ?></strong><span><?= $fundingSalePosted
                        ? 'You can reallocate the existing funding and correct profit shares without changing the car cost. If a profit or loss share has been paid or collected, reverse the settlement before changing the split.'
                        : 'Add or remove partners and adjust amounts. Financial changes will reverse the old entries and preserve them in History.' ?></span></div>
                </div>
                <form method="POST" id="partner-funding-correction-form" data-confirm-submit="Save these partner funding changes? Financial reallocations will reverse the old entries and preserve them in History.">
                    <?= csrfField() ?><input type="hidden" name="action" value="correct_partner_funding">
                    <div id="partner-funding-editor-rows">
                        <?php foreach ($fundingRows as $fundingRow): ?>
                            <div class="form-row partner-row car-partner-row partner-funding-edit-row">
                                <div class="form-group partner-select-group">
                                    <label class="form-label">Partner *</label>
                                    <select name="partner_ids[]" class="form-control" data-search-placeholder="Search partners">
                                        <option value="">Select partner</option>
                                        <?php foreach ($partners as $partner): ?><option value="<?= clean($partner['id']) ?>" <?= ($fundingRow['partner_id'] ?? '') === $partner['id'] ? 'selected' : '' ?>><?= clean($partner['name']) ?> (<?= $partner['partner_type'] === 'CARWISE' ? 'Car-wise' : 'Main' ?>)</option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label class="form-label">Funding Amount</label>
                                    <div class="input-group"><span class="input-prefix">₹</span><input type="text" name="partner_amounts[]" class="form-control currency-input" value="<?= clean($fundingRow['amount'] ?? '') ?>" inputmode="decimal" autocomplete="off"></div>
                                </div>
                                <div class="form-group">
                                    <label class="form-label">Manual Profit Share %</label>
                                    <input type="number" name="partner_profit_share_pcts[]" class="form-control" value="<?= clean($fundingRow['profit_share_pct'] ?? '') ?>" placeholder="Enter agreed share" min="0" max="100" step="0.01">
                                </div>
                                <div class="form-group partner-row-action"><button type="button" class="btn btn-outline btn-icon" title="Remove partner" aria-label="Remove partner" onclick="removeFundingEditRow(this)"><i class="ri-delete-bin-line"></i></button></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="btn btn-outline btn-sm partner-add-row" onclick="addFundingEditRow()"><i class="ri-add-line"></i> Add Partner</button>
                    <div class="form-hint field-status" id="partner-funding-total-status" aria-live="polite">Profit share is manual and is not calculated from funding.</div>
                    <div class="form-row partner-correction-meta">
                        <div class="form-group"><label class="form-label">Correction Date *</label><input type="date" name="correction_date" class="form-control" value="<?= clean($fundingSalePosted ? $car['sold_date'] : ($partnerFundingDraft['correction_date'] ?? date('Y-m-d'))) ?>" <?= $fundingSalePosted ? 'readonly' : '' ?> required><?php if ($fundingSalePosted): ?><div class="form-hint">The correction affects the sale date. The actual save time remains in History.</div><?php endif; ?></div>
                        <div class="form-group"><label class="form-label">Reason for Change *</label><input type="text" name="correction_reason" class="form-control" value="<?= clean($partnerFundingDraft['correction_reason'] ?? '') ?>" minlength="5" maxlength="500" placeholder="Why are these terms changing?" required></div>
                    </div>
                    <div class="form-actions form-actions-start"><button type="submit" class="btn btn-primary"><i class="ri-save-line"></i> Update Partner Funding</button><a href="view.php?id=<?= clean($car['id']) ?>#car-partner-terms" class="btn btn-outline">Cancel</a></div>
                </form>
            </div>
        <?php else: ?>
            <div class="card-body card-body-flush">
                <div class="table-container table-container-inline partner-funding-table">
                    <table>
                        <thead><tr><th>Partner</th><th class="text-right">Invested</th><th class="text-right">Funding %</th><th class="text-right">Profit Share %</th><th>Terms Added</th></tr></thead>
                        <tbody>
                        <?php foreach ($contributions as $c): ?>
                            <tr>
                                <td><a href="../partners/view.php?id=<?= clean($c['partner_id']) ?>" class="text-bold"><?= clean($c['partner_name']) ?></a></td>
                                <td class="text-right amount"><?= formatAmount($c['amount']) ?></td>
                                <td class="text-right"><?= formatPlainNumber($c['funding_pct']) ?>%</td>
                                <td class="text-right"><?= formatPlainNumber($c['profit_share_pct']) ?>%</td>
                                <td><?= renderDateTimeStack($c['contribution_date'], $c['created_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($contributions)): ?><tr><td colspan="5" class="text-center text-muted empty-table-cell">Fully business-funded. No partner terms are assigned.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php $gujaratiRepayments = false; include __DIR__ . '/partner_repayments.php'; ?>
                <?php $dealReport = $profitability; include __DIR__ . '/deal_summary.php'; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if (get('edit_funding') === '1' && $canEditFunding): ?>
<script>
function resetFundingSelect(row) {
    row.querySelectorAll('.custom-select').forEach((wrapper) => {
        const select = wrapper.querySelector('select');
        if (!select) return;
        select.classList.remove('custom-select-native');
        select.removeAttribute('data-select-enhanced');
        select.removeAttribute('tabindex');
        wrapper.replaceWith(select);
    });
}
function addFundingEditRow() {
    const container = document.getElementById('partner-funding-editor-rows');
    const source = container?.querySelector('.partner-funding-edit-row');
    if (!container || !source) return;
    const row = source.cloneNode(true);
    resetFundingSelect(row);
    row.querySelectorAll('input').forEach((input) => input.value = '');
    row.querySelectorAll('select').forEach((select) => select.selectedIndex = 0);
    container.appendChild(row);
    if (typeof initCurrencyInputs === 'function') initCurrencyInputs(row);
    if (typeof enhanceSelects === 'function') enhanceSelects(row);
    updateFundingEditTotal();
}
function removeFundingEditRow(button) {
    const container = document.getElementById('partner-funding-editor-rows');
    const rows = container?.querySelectorAll('.partner-funding-edit-row') || [];
    if (rows.length === 1) {
        const row = rows[0];
        const select = row.querySelector('select');
        if (select) {
            select.value = '';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }
        row.querySelectorAll('input').forEach((input) => input.value = '');
        updateFundingEditTotal();
        return;
    }
    button.closest('.partner-funding-edit-row')?.remove();
    updateFundingEditTotal();
}

function parseFundingEditAmount(value) {
    const normalized = String(value || '').replace(/[^0-9.-]/g, '');
    const amount = Number(normalized);
    return Number.isFinite(amount) ? amount : 0;
}
function formatFundingEditAmount(value) {
    return new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 2 }).format(value);
}
function updateFundingEditTotal() {
    const form = document.getElementById('partner-funding-correction-form');
    const status = document.getElementById('partner-funding-total-status');
    if (!form || !status) return true;
    const allocated = Array.from(form.querySelectorAll('input[name="partner_amounts[]"]'))
        .reduce((sum, input) => sum + parseFundingEditAmount(input.value), 0);
    if (allocated > 0) {
        status.className = 'form-hint text-green';
        status.textContent = `Total funding: ${formatFundingEditAmount(allocated)}`;
    } else {
        status.className = 'form-hint text-muted';
        status.textContent = 'Enter funding amounts for partners.';
    }
    return true;
}
document.getElementById('partner-funding-editor-rows')?.addEventListener('input', function(event) {
    if (event.target.matches('input[name="partner_amounts[]"]')) updateFundingEditTotal();
});
document.getElementById('partner-funding-correction-form')?.addEventListener('submit', function(event) {
    const incompleteShare = Array.from(this.querySelectorAll('.partner-funding-edit-row')).some((row) => {
        const partnerId = row.querySelector('select[name="partner_ids[]"]')?.value || '';
        const profitShare = row.querySelector('input[name="partner_profit_share_pcts[]"]')?.value.trim() || '';
        return partnerId !== '' && profitShare === '';
    });
    if (incompleteShare) {
        event.preventDefault();
        const status = document.getElementById('partner-funding-total-status');
        if (status) {
            status.className = 'form-hint text-red';
            status.textContent = 'Enter a manual profit share for every selected partner. It is not calculated from funding.';
            status.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        return;
    }
    const allocated = Array.from(this.querySelectorAll('input[name="partner_amounts[]"]'))
        .reduce((sum, input) => sum + parseFundingEditAmount(input.value), 0);
    if (allocated <= 0) {
        event.preventDefault();
        const status = document.getElementById('partner-funding-total-status');
        if (status) {
            status.className = 'form-hint text-red';
            status.textContent = 'Enter at least one partner with a funding amount.';
            status.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }
});
updateFundingEditTotal();
</script>
<?php endif; ?>

<div class="card car-images-card">
    <div class="card-header">
        <h3><i class="ri-attachment-2"></i> Car Files</h3>
    </div>
    <div class="card-body">
        <?php if (Auth::hasEntityAccess('car', 'write')): ?>
        <form method="POST" enctype="multipart/form-data" class="attachment-upload-panel car-images-upload-panel">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="upload_car_images">
            <div class="form-group">
                <label class="form-label">File Source</label>
                <select name="image_type" class="form-control searchable-select">
                    <option value="SELLER">From Seller</option>
                    <option value="BUYER">From Buyer</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label">Upload Files</label>
                <input type="file" name="car_images[]" class="form-control" accept="<?= clean(attachmentAcceptAttribute('documents')) ?>" multiple>
                <div class="form-hint">Photos, RC, delivery proofs, PDF, Office documents, text/CSV, or archives. Maximum 10 MB each.</div>
            </div>
            <button type="submit" class="btn btn-primary"><i class="ri-upload-cloud-2-line"></i> Upload</button>
        </form>
        <?php endif; ?>

        <div class="attachment-columns car-images-columns">
            <?php foreach ([['title' => 'From Seller', 'items' => $sellerImages], ['title' => 'From Buyer', 'items' => $buyerImages]] as $group): ?>
                <div>
                    <h4 class="attachment-group-title"><?= clean($group['title']) ?></h4>
                    <?php if (empty($group['items'])): ?>
                        <div class="empty-state compact">No files uploaded.</div>
                    <?php else: ?>
                        <div class="attachment-grid">
                            <?php foreach ($group['items'] as $attachment): ?>
                                <?php $url = attachmentUrl($attachment); $shareUrl = attachmentUrl($attachment, true); $isImage = attachmentIsImage($attachment); ?>
                                <div class="attachment-card">
                                    <a href="<?= clean($url) ?>" target="_blank" rel="noopener" class="attachment-preview">
                                        <?php if ($isImage): ?>
                                            <img src="<?= clean($url) ?>" alt="<?= clean($attachment['original_name']) ?>">
                                        <?php else: ?>
                                            <div class="attachment-file-icon"><i class="<?= clean(attachmentIconClass($attachment)) ?>"></i><span><?= clean(attachmentTypeLabel($attachment)) ?></span></div>
                                        <?php endif; ?>
                                    </a>
                                    <div class="attachment-meta">
                                        <strong><?= clean($attachment['original_name']) ?></strong>
                                        <span><?= formatTimestamp($attachment['created_at'], 'd M Y, h:i A') ?></span>
                                    </div>
                                    <div class="attachment-actions">
                                        <a href="<?= clean($url) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline"><i class="ri-eye-line"></i> Open</a>
                                        <button type="button" class="btn btn-sm btn-outline" data-share-url="<?= clean($shareUrl) ?>" data-share-title="<?= clean($attachment['original_name']) ?>"><i class="ri-share-forward-line"></i> Share</button>
                                        <?php if (Auth::hasEntityAccess('car', 'delete')): ?><form method="POST" data-confirm-submit="Delete this file? The deletion will be recorded in History." class="inline-form">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_car_image">
                                            <input type="hidden" name="attachment_id" value="<?= clean($attachment['id']) ?>">
                                            <button type="submit" class="btn btn-sm btn-outline text-red"><i class="ri-delete-bin-line"></i> Delete</button>
                                        </form><?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="grid-2 car-support-grid">
    <?php if (in_array($car['status'], ['SOLD', 'PENDING_PAYMENT'], true) || $sellerParty || $dealerParty): ?>
    <div class="card" id="payment-history">
        <div class="card-header"><h3><i class="ri-wallet-3-line"></i> Payment History</h3></div>
        <div class="card-body">
            <?php if (in_array($car['status'], ['SOLD', 'PENDING_PAYMENT'], true)): ?>
            <h4 class="attachment-group-title">Buyer Receivable &amp; Collection History</h4>
            <?php if (empty($buyerHistory)): ?><p class="text-muted">No buyer outstanding history.</p><?php else: ?>
            <table class="table-compact"><thead><tr><th>Date / Time</th><th>Ref</th><th>Event</th><th class="text-right">Amount</th></tr></thead><tbody>
                <?php foreach ($buyerHistory as $row): ?><?php $buyerEvent = $row['transaction_type'] === 'CAR_SALE' && $row['entry_type'] === 'DR' ? 'Buyer receivable created' : ($row['transaction_type'] === 'LOAN_RECEIVED' && $row['entry_type'] === 'CR' ? 'Cash / bank collection' : 'Buyer ledger movement'); ?><tr><td><?= renderDateTimeStack($row['entry_date'], $row['created_at']) ?></td><td><a href="../transactions/view.php?id=<?= $row['id'] ?>"><?= clean($row['reference_no']) ?></a></td><td><?= clean($buyerEvent) ?></td><td class="text-right amount <?= $row['entry_type'] === 'DR' ? 'flow-out' : 'flow-in' ?>"><?= formatAmount($row['amount']) ?></td></tr><?php endforeach; ?>
            </tbody></table><?php endif; ?>
            <?php endif; ?>
            <div class="detail-subsection">
                <h4 class="attachment-group-title">Owner &amp; Dealer Payment History</h4>
                <div class="form-hint">Owner payments settle the purchase price and are never an expense. Dealer / broker commission is a separate cost of this car.</div>
            </div>
            <?php if (empty($acquisitionHistory)): ?><p class="text-muted">No owner or dealer payable history.</p><?php else: ?>
            <div class="table-container table-container-inline">
            <table class="table-compact"><thead><tr><th>Date / Time</th><th>Ref</th><th>What Happened</th><th>Cash / Bank</th><th class="text-right">Owner Payable Created</th><th class="text-right">Paid to Owner</th><th class="text-right">Purchase Correction</th><th class="text-right">Dealer Payable Created</th><th class="text-right">Paid to Dealer</th></tr></thead><tbody>
                <?php foreach ($acquisitionHistory as $row): ?><tr>
                    <td><?= renderDateTimeStack($row['entry_date'], $row['created_at']) ?></td>
                    <td><a href="../transactions/view.php?id=<?= clean($row['id']) ?>"><?= clean($row['reference_no']) ?></a></td>
                    <td><?= clean($row['event']) ?></td>
                    <td><?= clean($row['payment_source'] ?: '—') ?></td>
                    <td class="text-right amount flow-out"><?= $row['owner_payable'] !== null ? formatAmount($row['owner_payable']) : '—' ?></td>
                    <td class="text-right amount flow-in"><?= $row['owner_paid'] !== null ? formatAmount($row['owner_paid']) : '—' ?></td>
                    <td class="text-right amount <?= ($row['owner_adjustment_direction'] ?? '') === 'DOWN' ? 'flow-in' : 'flow-out' ?>"><?php if ($row['owner_adjustment'] !== null): ?><?= ($row['owner_adjustment_direction'] ?? '') === 'DOWN' ? '− ' : '+ ' ?><?= formatAmount($row['owner_adjustment']) ?><?php else: ?>—<?php endif; ?></td>
                    <td class="text-right amount flow-out"><?= $row['dealer_payable'] !== null ? formatAmount($row['dealer_payable']) : '—' ?></td>
                    <td class="text-right amount flow-in"><?= $row['dealer_paid'] !== null ? formatAmount($row['dealer_paid']) : '—' ?></td>
                </tr><?php endforeach; ?>
            </tbody></table>
            </div><?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <div class="card">
        <div class="card-header"><h3><i class="ri-key-2-line"></i> Second Key</h3></div>
        <div class="card-body">
            <?php if ($car['status'] !== 'CANCELLED' && Auth::hasEntityAccess('car', 'write')): ?><form method="POST" class="inline-entry-form">
                <?= csrfField() ?><input type="hidden" name="action" value="second_key_event">
                <select name="event_type" class="form-control"><option value="RECEIVED">Second Key Received</option><option value="GIVEN">Second Key Given</option></select>
                <input type="date" name="event_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                <input type="text" name="narration" class="form-control" placeholder="Narration">
                <button type="submit" class="btn btn-primary btn-sm">Save</button>
            </form><?php endif; ?>
            <?php if (empty($keyEvents)): ?><p class="text-muted detail-subsection">No key movement recorded.</p><?php else: ?>
            <table class="table-compact detail-subsection"><thead><tr><th>Date / Time</th><th>Event</th><th>Narration</th><th class="text-center">Action</th></tr></thead><tbody>
                <?php foreach ($keyEvents as $event): ?><tr><td><?= renderDateTimeStack($event['event_date'], $event['created_at']) ?></td><td><span class="badge <?= $event['event_type'] === 'RECEIVED' ? 'badge-green' : 'badge-yellow' ?>"><?= clean($event['event_type']) ?></span></td><td><?= clean($event['narration'] ?: '-') ?></td><td class="text-center"><?php if ($car['status'] !== 'CANCELLED' && Auth::hasEntityAccess('car', 'delete')): ?><a href="../delete_record.php?entity_type=second_key_event&amp;id=<?= clean($event['id']) ?>" class="btn btn-sm btn-outline text-red" title="Delete second key event"><i class="ri-delete-bin-line"></i></a><?php endif; ?></td></tr><?php endforeach; ?>
            </tbody></table><?php endif; ?>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div><h3><i class="ri-hand-coin-line"></i> Buyer Token History</h3><div class="card-header-note">Advances received for this car and how they were adjusted or returned.</div></div>
        <div class="card-header-actions"><?php if ($car['status'] === 'IN_STOCK'): ?><a href="../transactions/new.php?<?= http_build_query(['type' => 'CAR_TOKEN_RECEIVED', 'car_id' => $car['id'], 'narration' => 'Token received for ' . $car['registration_no']]) ?>" class="btn btn-outline btn-sm"><i class="ri-add-line"></i> Receive Token</a><?php endif; ?><a href="../transactions/new.php?<?= http_build_query(['type' => 'TOKEN_REFUND', 'car_id' => $car['id'], 'narration' => 'Token return for ' . $car['registration_no']]) ?>" class="btn btn-outline btn-sm"><i class="ri-refund-2-line"></i> Return Token</a></div>
    </div>
    <div class="card-body card-body-flush">
        <div class="table-container table-container-inline">
            <table>
                <thead><tr><th>Date</th><th>Buyer</th><th>Receipt</th><th class="text-right">Received</th><th class="text-right">Adjusted</th><th class="text-right">Returned</th><th class="text-right">Available</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($tokenSummary['rows'] as $token): ?>
                    <?php $tokenStatus = strtoupper((string) $token['status']); ?>
                    <tr>
                        <td><?= formatDate($token['received_date']) ?></td>
                        <td><a href="../parties/view.php?id=<?= urlencode($token['party_id']) ?>" class="text-bold"><?= clean($token['party_name']) ?></a></td>
                        <td><a href="../transactions/view.php?id=<?= urlencode($token['journal_entry_id']) ?>"><?= clean($token['reference_no'] ?: 'View') ?></a></td>
                        <td class="text-right amount flow-in"><?= formatAmount($token['amount']) ?></td>
                        <td class="text-right amount"><?= formatAmount($token['applied_amount']) ?></td>
                        <td class="text-right amount flow-out"><?= formatAmount($token['refunded_amount'] ?? 0) ?></td>
                        <td class="text-right amount"><?= formatAmount(max(0, floatval($token['amount']) - floatval($token['applied_amount']) - floatval($token['refunded_amount'] ?? 0))) ?></td>
                        <td><span class="badge <?= $tokenStatus === 'APPLIED' ? 'badge-green' : ($tokenStatus === 'FORFEITED' ? 'badge-yellow' : ($tokenStatus === 'REFUNDED' || $tokenStatus === 'REVERSED' ? 'badge-red' : 'badge-blue')) ?>"><?= clean($token['status']) ?></span></td>
                        <td class="text-nowrap">
                            <?php if (in_array($tokenStatus, ['OPEN', 'PARTIAL'], true) && (floatval($token['amount']) - floatval($token['applied_amount']) - floatval($token['refunded_amount'] ?? 0) > 0.009)): ?>
                                <form method="POST" class="inline-form token-action-form" data-confirm-submit="Forfeit this token? It will become profit of this car. A buyer who later returns can still get it refunded here.">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="forfeit_token">
                                    <input type="hidden" name="token_id" value="<?= clean($token['id']) ?>">
                                    <input type="date" name="forfeit_date" value="<?= date('Y-m-d') ?>" required class="form-control token-action-date">
                                    <input type="text" name="forfeit_reason" placeholder="Reason (who, why)" required class="form-control token-action-reason">
                                    <button class="btn btn-outline btn-sm" type="submit"><i class="ri-hand-coin-line"></i> Forfeit → Profit</button>
                                </form>
                            <?php elseif ($tokenStatus === 'FORFEITED'): ?>
                                <form method="POST" class="inline-form token-action-form" data-confirm-submit="Refund this forfeited token? This reduces this car's profit.">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="refund_token">
                                    <input type="hidden" name="token_id" value="<?= clean($token['id']) ?>">
                                    <input type="hidden" name="refund_amount" value="<?= clean(max(0, floatval($token['amount']) - floatval($token['applied_amount']) - floatval($token['refunded_amount'] ?? 0))) ?>">
                                    <select name="payment_account" class="form-control token-action-account" required>
                                        <?php foreach ($paymentAccounts as $pa): ?><option value="<?= clean($pa['id']) ?>"><?= clean($pa['name']) ?></option><?php endforeach; ?>
                                    </select>
                                    <input type="date" name="refund_date" value="<?= date('Y-m-d') ?>" required class="form-control token-action-date">
                                    <input type="text" name="refund_reason" placeholder="Reason (who, why)" required class="form-control token-action-reason">
                                    <button class="btn btn-outline btn-sm" type="submit"><i class="ri-refund-2-line"></i> Refund</button>
                                </form>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($tokenSummary['rows'])): ?><tr><td colspan="9" class="text-center text-muted empty-table-cell">No token received for this car.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><h3><i class="ri-file-shield-2-line"></i> RTO Money History</h3><a href="../rto/list.php?car_id=<?= clean($car['id']) ?>" class="btn btn-sm btn-outline">Open RTO Book</a></div>
    <div class="card-body card-body-flush">
        <table><thead><tr><th>Date</th><th>RTO Narration</th><th>Buyer / Agent</th><th>Money Type</th><th class="text-right">Received</th><th class="text-right">Spent</th></tr></thead><tbody>
            <?php if (empty($rtoHistory)): ?><tr><td colspan="6" class="text-center text-muted empty-table-cell">No RTO money history for this car.</td></tr><?php else: ?>
            <?php foreach ($rtoHistory as $rto): ?><tr>
                <td><?= formatDate($rto['entry_date']) ?></td><td><?= clean($rto['rto_type']) ?></td><td><?= clean($rto['party_name'] ?: '-') ?><div class="text-muted"><?= clean($rto['agent_name'] ?: '-') ?></div></td><td><span class="badge <?= ($rto['money_type'] === 'RECEIVE') ? 'badge-green' : 'badge-red' ?>"><?= $rto['money_type'] === 'RECEIVE' ? 'Money In' : 'Money Out' ?></span></td><td class="text-right amount flow-in"><?= formatAmount($rto['received_amount']) ?></td><td class="text-right amount flow-out"><?= formatAmount($rto['spent_amount']) ?></td>
            </tr><?php endforeach; ?><?php endif; ?>
        </tbody></table>
    </div>
</div>

<?php if (in_array($car['status'], ['SOLD', 'PENDING_PAYMENT'], true)): ?>
<div class="card">
    <div class="card-header"><h3><i class="ri-arrow-go-back-line"></i> Return Car</h3></div>
    <div class="card-body">
        <form method="POST" class="inline-entry-form" onsubmit="return confirm('Return this car and reverse sale entry?');">
            <?= csrfField() ?><input type="hidden" name="action" value="return_car">
            <input type="text" name="return_reason" class="form-control" placeholder="Reason for return" required>
            <button type="submit" class="btn btn-outline btn-sm"><i class="ri-arrow-go-back-line"></i> Return Car</button>
        </form>
        <div class="form-hint">If later buyer receipts exist, system blocks return until those entries are reversed first.</div>
    </div>
</div>
<?php endif; ?>

<!-- Car Timeline -->
<div class="card">
    <div class="card-header"><h3><i class="ri-book-2-line"></i> Car Timeline</h3></div>
    <div class="card-body card-body-flush">
        <div class="table-container">
        <table>
            <thead><tr><th>Date / Time</th><th>Ref</th><th>Type</th><th>Source / Narration</th><th>Status</th><th class="text-right flow-in">Cash / Bank In</th><th class="text-right flow-out">Cash / Bank Out</th></tr></thead>
            <tbody>
                <?php if (empty($ledger)): ?>
                    <tr><td colspan="7" class="text-center text-muted empty-table-cell">No ledger entries</td></tr>
                <?php else: ?>
                    <?php foreach ($ledger as $l):
                        $displayMoneyIn = '';
                        $displayMoneyOut = '';
                        $flow = transactionBusinessFlow($l['transaction_type'], $l);
                        $eventAmount = round(floatval($l['entry_amount'] ?? 0), 2);

                        $cashFlowOnly = in_array($l['transaction_type'], ['CAR_SALE', 'CAR_PURCHASE', 'PURCHASE_PAYMENT_REPAIR', 'CAR_TOKEN_RECEIVED', 'LOAN_RECEIVED', 'LOAN_REPAID', 'CAR_EXPENSE', 'RTO_EXPENSE', 'RTO_RECOVERY'], true);
                        if ($cashFlowOnly && (floatval($l['cash_in_amount'] ?? 0) > 0 || floatval($l['cash_out_amount'] ?? 0) > 0)) {
                            $eventAmount = max(floatval($l['cash_in_amount'] ?? 0), floatval($l['cash_out_amount'] ?? 0));
                            $flow = floatval($l['cash_in_amount'] ?? 0) > 0 ? 'in' : 'out';
                        } elseif (!empty($l['voucher_id']) && floatval($l['voucher_allocation_amount'] ?? 0) > 0) {
                            $eventAmount = round(floatval($l['voucher_allocation_amount']), 2);
                            $flow = ($l['voucher_primary_entry_type'] ?? 'CR') === 'DR' ? 'in' : 'out';
                        } elseif ($eventAmount <= 0) {
                            $eventAmount = max(
                                floatval($l['cash_in_amount'] ?? 0),
                                floatval($l['cash_out_amount'] ?? 0),
                                floatval($l['car_line_amount'] ?? 0)
                            );
                        }

                        if (!empty($l['is_reversal'])) {
                            $flow = $flow === 'in' ? 'out' : ($flow === 'out' ? 'in' : $flow);
                        }

                        if ($flow === 'in' && $eventAmount > 0) {
                            $displayMoneyIn = formatAmount($eventAmount);
                        } elseif ($flow === 'out' && $eventAmount > 0) {
                            $displayMoneyOut = formatAmount($eventAmount);
                        } elseif (floatval($l['cash_in_amount'] ?? 0) > 0) {
                            $displayMoneyIn = formatAmount($l['cash_in_amount']);
                        } elseif (floatval($l['cash_out_amount'] ?? 0) > 0) {
                            $displayMoneyOut = formatAmount($l['cash_out_amount']);
                        } elseif (!empty($l['car_line_type']) && $eventAmount > 0) {
                            if ($l['car_line_type'] === 'CR') {
                                $displayMoneyIn = formatAmount($eventAmount);
                            } else {
                                $displayMoneyOut = formatAmount($eventAmount);
                            }
                        }
                    ?>
                    <tr>
                        <td><?= renderDateTimeStack($l['entry_date'], $l['created_at']) ?></td>
                        <td><a href="../transactions/view.php?id=<?= urlencode($l['entry_id']) ?>"><?= clean($l['reference_no']) ?></a></td>
                        <td><span class="badge badge-blue"><?= clean(transactionTypeLabel($l['transaction_type'], $l)) ?></span><?php if ($l['transaction_type'] === 'CAR_PURCHASE'): ?><div class="table-note table-note-compact"><?php if ($isPaymentBasedPurchase): ?>Purchase amount started at <?= formatAmount($purchasePaidAtPurchase) ?> from the first owner payment<?php else: ?>Purchase <?= formatAmount($car['purchase_price']) ?> · paid now <?= formatAmount($purchasePaidAtPurchase) ?> · balance then <?= formatAmount($purchaseBalanceAtBuying) ?><?php endif; ?></div><?php endif; ?></td>
                        <td>
                            <div><?= clean(mb_substr($l['narration'] ?? '', 0, 90)) ?></div>
                            <?php if (!empty($l['voucher_id'])): ?>
                                <div class="table-note">
                                    <i class="ri-bill-line"></i>
                                    <strong><?= clean($l['voucher_reference_no']) ?></strong>
                                    &middot; This car: <?= formatAmount($l['voucher_allocation_amount']) ?>
                                    of <?= formatAmount($l['voucher_total']) ?> bill
                                    <?php if (intval($l['allocation_line_count'] ?? 0) > 1): ?>
                                        &middot; <?= intval($l['allocation_line_count']) ?> lines
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($l['voucher_allocation_note'])): ?>
                                    <div class="table-note table-note-compact"><?= clean($l['voucher_allocation_note']) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($l['is_reversal'])): ?>
                                <span class="badge badge-yellow">Reversal</span>
                            <?php elseif ($l['status'] === 'REVERSED'): ?>
                                <span class="badge badge-red">Reversed</span>
                            <?php else: ?>
                                <span class="badge badge-green">Posted</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right amount flow-in"><?= $displayMoneyIn ?></td>
                        <td class="text-right amount flow-out"><?= $displayMoneyOut ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
