<?php
if (PHP_SAPI !== 'cli') exit("CLI only.\n");

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/accounting_engine.php';

if (!APP_IS_TESTING || stripos(DB_NAME, 'test') === false) exit("Refusing non-testing database.\n");

function assertUll($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: $message\n";
}

$db = Database::getInstance();
$business = $db->fetch("SELECT * FROM businesses ORDER BY created_at LIMIT 1");
$user = $db->fetch("SELECT * FROM users WHERE business_id = ? ORDER BY created_at LIMIT 1", [$business['id']]);
$cash = $db->fetch("SELECT * FROM accounts WHERE business_id = ? AND code = 'CASH-001'", [$business['id']]);
assertUll($business && $user && $cash, 'Testing business, user, and cash account are available');

Auth::init();
$_SESSION = [
    'user_id' => $user['id'],
    'business_id' => $business['id'],
    'username' => $user['username'],
    'full_name' => $user['full_name'],
    'role' => $user['role'],
    'business_name' => $business['name'],
];

$engine = new AccountingEngine($business['id'], $user['id']);
$suffix = strtoupper(substr(str_replace('-', '', Database::uuid()), 0, 7));
$date = date('Y-m-d');
$reportBaseline = $engine->getProfitAndLoss($date, $date);
$reportDelta = static function (array $report, string $key) use ($reportBaseline): float {
    return round((float) $report[$key] - (float) $reportBaseline[$key], 2);
};
$cogsAmount = static fn(array $report): float => (float) array_sum(array_column(array_filter(
    $report['expenses'], static fn(array $row): bool => ($row['code'] ?? '') === 'COGS'
), 'amount'));

$db->beginTransaction();
try {
    $equityId = $engine->createAccount('ULL-EQ-' . $suffix, 'ULL Test Funding', 'EQUITY', 'Owner Capital', 'GENERAL');
    $engine->postJournalEntry('OPENING_BALANCE', $date, 'ULL test working capital', [
        ['account_id' => $cash['id'], 'amount' => 1000000, 'type' => 'DR'],
        ['account_id' => $equityId, 'amount' => 1000000, 'type' => 'CR'],
    ]);

    $carId = Database::uuid();
    $registration = 'GJ99UL' . random_int(1000, 9999);
    $carAccountId = $engine->createAccount('ULL-CAR-' . $suffix, "ULL Car - $registration", 'ASSET', 'Inventory', 'CAR', $carId);
    $db->insert('cars', [
        'id' => $carId,
        'business_id' => $business['id'],
        'registration_no' => $registration,
        'make' => 'ULL',
        'model' => 'Regression',
        'purchase_date' => $date,
        'purchase_price' => 450000,
        'status' => 'IN_STOCK',
        'account_id' => $carAccountId,
    ]);

    $profitPartnerId = $engine->createPartner('ULL Profit Partner ' . $suffix, 'CARWISE', '', '', '', 0, $date);
    $purchaseId = $engine->carPurchase($carId, 450000, $date, $cash['id'], 'ULL purchase with paid and payable seller amounts', [
        ['partner_id' => $profitPartnerId, 'amount' => 0, 'profit_share_pct' => 40],
    ], 'ULL Seller ' . $suffix, 300000, [
        'name' => 'ULL Purchase Dealer ' . $suffix,
        'commission' => 15000,
        'paid_now' => 5000,
        'payment_account' => $cash['id'],
    ]);
    $car = $db->fetch("SELECT seller_party_id, purchase_dealer_party_id FROM cars WHERE id = ?", [$carId]);
    $seller = $db->fetch("SELECT account_id FROM debtors_creditors WHERE id = ?", [$car['seller_party_id']]);
    $sellerLines = $db->fetchAll(
        "SELECT entry_type, amount FROM journal_lines WHERE journal_entry_id = ? AND account_id = ? ORDER BY CASE WHEN entry_type = 'DR' THEN 0 ELSE 1 END, amount",
        [$purchaseId, $seller['account_id']]
    );
    assertUll(count($sellerLines) === 2, 'Purchase posts both seller liability and immediate seller payment to the source ledger');
    assertUll(
        floatval($sellerLines[0]['amount']) === 300000.0 && floatval($sellerLines[1]['amount']) === 450000.0,
        'Seller ledger preserves the ₹3,00,000 payment and ₹4,50,000 purchase obligation'
    );
    $purchase = $db->fetch("SELECT car_id, party_id FROM journal_entries WHERE id = ?", [$purchaseId]);
    assertUll($purchase['car_id'] === $carId && $purchase['party_id'] === $car['seller_party_id'], 'Purchase journal carries both car and seller dimensions');

    $dealer = $db->fetch("SELECT account_id FROM debtors_creditors WHERE id = ?", [$car['purchase_dealer_party_id']]);
    $dealerSettlement = $engine->getCarDealerSettlement($carId);
    assertUll($car['purchase_dealer_party_id'] !== null && $dealerSettlement['dealer']['id'] === $car['purchase_dealer_party_id'], 'Purchase dealer is linked to the car as a separate party from the owner');
    assertUll(
        abs(floatval($dealerSettlement['commission_total']) - 15000.0) < 0.01
        && abs(floatval($dealerSettlement['paid_total']) - 5000.0) < 0.01
        && abs(floatval($dealerSettlement['pending']) - 10000.0) < 0.01,
        'Dealer commission tracks the payable, immediate payment, and remaining balance separately from the purchase price'
    );
    $dealerPayableLine = $db->fetch(
        "SELECT amount FROM journal_lines jl JOIN journal_entries je ON je.id = jl.journal_entry_id
         WHERE je.business_id = ? AND je.car_id = ? AND jl.account_id = ? AND je.transaction_type = 'DEALER_COMMISSION' AND jl.entry_type = 'CR'
         LIMIT 1",
        [$business['id'], $carId, $dealer['account_id']]
    );
    assertUll(abs(floatval($dealerPayableLine['amount'] ?? 0) - 15000.0) < 0.01, 'Dealer ledger receives only the commission payable, never the owner purchase amount');

    // Simulate a legacy car whose journal has the seller payable but whose
    // seller link was never backfilled. The first installment must repair only
    // that missing relationship, then every later installment stays available.
    $db->query("UPDATE cars SET seller_party_id = NULL WHERE id = ?", [$carId]);
    $firstSellerClearId = $engine->loanRepaid($car['seller_party_id'], 50000, $date, $cash['id'], 'ULL first purchase balance payment', $carId);
    $firstPurchasePending = $engine->getCarPendingAmounts($carId);
    $firstSellerClear = $db->fetch("SELECT car_id, party_id FROM journal_entries WHERE id = ?", [$firstSellerClearId]);
    $relinkedCar = $db->fetch("SELECT seller_party_id FROM cars WHERE id = ?", [$carId]);
    assertUll(abs(floatval($firstPurchasePending['purchase_pending']) - 100000.0) < 0.01, 'First partial purchase payment leaves the correct remaining amount on the bought car');
    assertUll($firstSellerClear['car_id'] === $carId && $firstSellerClear['party_id'] === $car['seller_party_id'] && $relinkedCar['seller_party_id'] === $car['seller_party_id'], 'First purchase installment stays linked to and repairs the car seller relationship');

    $engine->loanRepaid($car['seller_party_id'], 25000, $date, $cash['id'], 'ULL second purchase balance payment', $carId);
    $secondPurchasePending = $engine->getCarPendingAmounts($carId);
    assertUll(abs(floatval($secondPurchasePending['purchase_pending']) - 75000.0) < 0.01, 'Second purchase installment remains available against the same car');
    $engine->loanRepaid($car['seller_party_id'], 75000, $date, $cash['id'], 'ULL final purchase balance payment', $carId);
    $finalPurchasePending = $engine->getCarPendingAmounts($carId);
    assertUll($finalPurchasePending['purchase_pending'] < 0.01, 'Final purchase balance payment clears the bought car payable');

    $dealerPaymentId = $engine->payPurchaseDealerCommission($carId, 8000, $date, $cash['id'], 'ULL dealer commission payment');
    $dealerPaymentId = $engine->correctEntry($dealerPaymentId, $date, 'ULL corrected dealer payment', [], '', 10000);
    $finalDealerPending = $engine->getCarPendingAmounts($carId);
    $dealerPayment = $db->fetch("SELECT car_id, party_id FROM journal_entries WHERE id = ?", [$dealerPaymentId]);
    $costAfterDealerCommission = $engine->getCarProfitability($carId);
    assertUll($finalDealerPending['dealer_pending'] < 0.01, 'Final dealer commission payment clears only the dealer payable for this car');
    assertUll($dealerPayment['car_id'] === $carId && $dealerPayment['party_id'] === $car['purchase_dealer_party_id'], 'Dealer commission payment stays linked to its car and dealer ledger');
    assertUll(abs(floatval($costAfterDealerCommission['total_cost']) - 465000.0) < 0.01, 'Dealer commission is capitalized into the bought car total cost once, not treated as an owner payment');

    $profitabilityBeforeReferencePrice = $engine->getCarProfitability($carId);
    $db->query("UPDATE cars SET expected_sale_price = ? WHERE id = ?", [9999999, $carId]);
    $profitabilityAfterReferencePrice = $engine->getCarProfitability($carId);
    assertUll(
        abs(floatval($profitabilityBeforeReferencePrice['total_cost']) - floatval($profitabilityAfterReferencePrice['total_cost'])) < 0.01
        && abs(floatval($profitabilityBeforeReferencePrice['profit']) - floatval($profitabilityAfterReferencePrice['profit'])) < 0.01,
        'Reference selling price is excluded from car cost and profit calculations'
    );

    $increaseCorrectionId = $engine->correctCarPurchaseAmount($carId, 475000, $date, 'Purchase deal was entered ₹25,000 too low.');
    $increasedCar = $db->fetch("SELECT purchase_price FROM cars WHERE id = ?", [$carId]);
    $increasedPending = $engine->getCarPendingAmounts($carId);
    $increaseLines = $db->fetchAll("SELECT account_id, entry_type, amount FROM journal_lines WHERE journal_entry_id = ? ORDER BY entry_type", [$increaseCorrectionId]);
    assertUll(abs(floatval($increasedCar['purchase_price']) - 475000.0) < 0.01 && abs(floatval($increasedPending['purchase_pending']) - 25000.0) < 0.01, 'Increasing a car purchase amount updates the car price and creates only the additional seller payable');
    assertUll(count($increaseLines) === 2 && in_array('DR', array_column($increaseLines, 'entry_type'), true) && in_array('CR', array_column($increaseLines, 'entry_type'), true), 'Purchase amount increase is a balanced car-and-seller journal correction with no cash line');
    $engine->loanRepaid($car['seller_party_id'], 25000, $date, $cash['id'], 'ULL corrected purchase balance payment', $carId);

    $decreaseCorrectionId = $engine->correctCarPurchaseAmount($carId, 450000, $date, 'Purchase deal was entered ₹25,000 too high.');
    $decreasedCar = $db->fetch("SELECT purchase_price FROM cars WHERE id = ?", [$carId]);
    $decreasedPending = $engine->getCarPendingAmounts($carId);
    $decreaseLines = $db->fetchAll("SELECT account_id, entry_type, amount FROM journal_lines WHERE journal_entry_id = ? ORDER BY entry_type", [$decreaseCorrectionId]);
    $costAfterPurchaseCorrection = $engine->getCarProfitability($carId);
    assertUll(abs(floatval($decreasedCar['purchase_price']) - 450000.0) < 0.01 && $decreasedPending['purchase_pending'] < 0.01, 'Reducing a fully paid purchase value records the seller refund / advance without creating a false payable');
    assertUll(count($decreaseLines) === 2 && in_array('DR', array_column($decreaseLines, 'entry_type'), true) && in_array('CR', array_column($decreaseLines, 'entry_type'), true), 'Purchase amount decrease is a balanced seller-and-car journal correction with no cash line');
    assertUll(abs(floatval($costAfterPurchaseCorrection['total_cost']) - 465000.0) < 0.01, 'Car profitability uses the corrected signed vehicle cost after purchase amount changes');

    $paymentBasedCarId = Database::uuid();
    $paymentBasedRegistration = 'GJ99PB' . random_int(1000, 9999);
    $paymentBasedCarAccountId = $engine->createAccount('ULL-PB-' . $suffix, "ULL Payment-Based Car - $paymentBasedRegistration", 'ASSET', 'Inventory', 'CAR', $paymentBasedCarId);
    $db->insert('cars', [
        'id' => $paymentBasedCarId,
        'business_id' => $business['id'],
        'registration_no' => $paymentBasedRegistration,
        'make' => 'ULL',
        'model' => 'Payment based purchase',
        'purchase_date' => $date,
        'purchase_price' => 30000,
        'purchase_paid_amount' => 30000,
        'purchase_amount_mode' => 'PAYMENTS',
        'status' => 'IN_STOCK',
        'account_id' => $paymentBasedCarAccountId,
    ]);
    $engine->carPurchase($paymentBasedCarId, 30000, $date, $cash['id'], 'ULL first payment-based car purchase', [], 'ULL Payment-Based Seller ' . $suffix, 30000);
    $paymentBasedCar = $db->fetch("SELECT * FROM cars WHERE id = ?", [$paymentBasedCarId]);
    $paymentBasedSellerId = $paymentBasedCar['seller_party_id'];
    $paymentBasedEntryId = $engine->loanRepaid($paymentBasedSellerId, 12000, $date, $cash['id'], 'ULL second payment increases purchase amount', $paymentBasedCarId);
    $paymentBasedCar = $db->fetch("SELECT purchase_price, purchase_paid_amount, seller_party_id FROM cars WHERE id = ?", [$paymentBasedCarId]);
    $paymentBasedPending = $engine->getCarPendingAmounts($paymentBasedCarId);
    $paymentBasedLines = $db->fetchAll("SELECT entry_type, amount FROM journal_lines WHERE journal_entry_id = ? ORDER BY entry_type, amount", [$paymentBasedEntryId]);
    assertUll(
        abs(floatval($paymentBasedCar['purchase_price']) - 42000.0) < 0.01
        && abs(floatval($paymentBasedCar['purchase_paid_amount']) - 42000.0) < 0.01
        && $paymentBasedCar['seller_party_id'] === $paymentBasedSellerId,
        'A later car purchase payment increases the payment-based purchase amount instead of requiring a fixed pending balance'
    );
    assertUll($paymentBasedPending['purchase_pending'] < 0.01 && count($paymentBasedLines) === 4, 'Payment-based purchase payment keeps the seller ledger settled and posts a four-line balanced voucher');
    $engine->reverseEntry($paymentBasedEntryId, 'ULL reverse payment-based purchase payment', $date);
    $paymentBasedCarAfterReversal = $db->fetch("SELECT purchase_price, purchase_paid_amount FROM cars WHERE id = ?", [$paymentBasedCarId]);
    assertUll(
        abs(floatval($paymentBasedCarAfterReversal['purchase_price']) - 30000.0) < 0.01
        && abs(floatval($paymentBasedCarAfterReversal['purchase_paid_amount']) - 30000.0) < 0.01,
        'Reversing a payment-based purchase payment removes it from the car purchase amount'
    );
    $engine->correctCarPurchaseAmount($paymentBasedCarId, 50000, $date, 'Final agreed price confirmed by the seller.');
    assertUll(abs($engine->getCarPendingAmounts($paymentBasedCarId)['purchase_pending'] - 20000.0) < 0.01, 'Setting an agreed price credits the previously recorded owner payment');
    $fixedInstallment = $engine->loanRepaid($paymentBasedSellerId, 12000, $date, $cash['id'], 'ULL installment against agreed price', $paymentBasedCarId);
    $fixedCar = $db->fetch("SELECT purchase_price, purchase_amount_mode FROM cars WHERE id = ?", [$paymentBasedCarId]);
    assertUll($fixedCar['purchase_amount_mode'] === 'FIXED' && abs(floatval($fixedCar['purchase_price']) - 50000.0) < 0.01
        && abs($engine->getCarPendingAmounts($paymentBasedCarId)['purchase_pending'] - 8000.0) < 0.01,
        'After setting an agreed price, installments reduce the payable without increasing car cost');
    $fixedInstallment = $engine->correctEntry($fixedInstallment, $date, 'Corrected agreed-price installment', [], '', 10000);
    assertUll(abs(floatval($engine->getCarPendingAmounts($paymentBasedCarId)['purchase_pending']) - 10000) < 0.01, 'Editing an installment updates only the remaining seller payable');
    $engine->reverseEntry($fixedInstallment, 'ULL reverse installment against agreed price', $date);
    assertUll(abs($engine->getCarPendingAmounts($paymentBasedCarId)['purchase_pending'] - 20000.0) < 0.01, 'Reversing an installment restores the payable on an agreed-price car');

    // Dealer-type ledgers are valid owner/seller relationships for a purchased
    // car too; only dealer commission payable itself belongs to its dedicated
    // settlement workflow.
    $dealerOwnerId = $engine->getOrCreateParty('ULL Dealer-Type Seller ' . $suffix, 'DEALER');
    $dealerOwner = $engine->getVehicleOwnerParty($dealerOwnerId);
    assertUll($dealerOwner['type'] === 'DEALER', 'Dealer-type party can be selected as a vehicle owner / seller');
    $dealerOwnedCarId = Database::uuid();
    $dealerOwnedRegistration = 'GJ99DO' . random_int(1000, 9999);
    $dealerOwnedAccountId = $engine->createAccount('ULL-DO-' . $suffix, "ULL Dealer-Owned Car - $dealerOwnedRegistration", 'ASSET', 'Inventory', 'CAR', $dealerOwnedCarId);
    $db->insert('cars', [
        'id' => $dealerOwnedCarId,
        'business_id' => $business['id'],
        'registration_no' => $dealerOwnedRegistration,
        'make' => 'ULL',
        'model' => 'Dealer-type seller',
        'purchase_date' => $date,
        'purchase_price' => 20000,
        'purchase_paid_amount' => 20000,
        'purchase_amount_mode' => 'PAYMENTS',
        'seller_party_id' => $dealerOwnerId,
        'status' => 'IN_STOCK',
        'account_id' => $dealerOwnedAccountId,
    ]);
    $dealerOwnerPaymentId = $engine->loanRepaid($dealerOwnerId, 5000, $date, $cash['id'], 'ULL dealer-type car owner installment', $dealerOwnedCarId);
    $dealerOwnerCar = $db->fetch("SELECT purchase_price, purchase_paid_amount FROM cars WHERE id = ?", [$dealerOwnedCarId]);
    $dealerOwnerPaymentLines = $db->fetchAll("SELECT entry_type, amount FROM journal_lines WHERE journal_entry_id = ?", [$dealerOwnerPaymentId]);
    assertUll(
        abs(floatval($dealerOwnerCar['purchase_price']) - 25000.0) < 0.01
        && abs(floatval($dealerOwnerCar['purchase_paid_amount']) - 25000.0) < 0.01
        && count($dealerOwnerPaymentLines) === 4,
        'Payment Clearing Paid accepts a Dealer-type party linked as the purchased car seller and adds the installment to cost'
    );

    $ownerOptionalCarId = Database::uuid();
    $ownerOptionalRegistration = 'GJ99OP' . random_int(1000, 9999);
    $ownerOptionalCarAccountId = $engine->createAccount('ULL-OP-' . $suffix, "ULL Owner Optional Car - $ownerOptionalRegistration", 'ASSET', 'Inventory', 'CAR', $ownerOptionalCarId);
    $db->insert('cars', [
        'id' => $ownerOptionalCarId,
        'business_id' => $business['id'],
        'registration_no' => $ownerOptionalRegistration,
        'make' => 'ULL',
        'model' => 'Owner optional purchase',
        'purchase_date' => $date,
        'purchase_price' => 18000,
        'purchase_paid_amount' => 18000,
        'purchase_amount_mode' => 'PAYMENTS',
        'status' => 'IN_STOCK',
        'account_id' => $ownerOptionalCarAccountId,
    ]);
    $ownerOptionalEntryId = $engine->carPurchase($ownerOptionalCarId, 18000, $date, $cash['id'], 'ULL direct car purchase while owner is unknown', [], null, 18000);
    $ownerOptionalCar = $db->fetch("SELECT seller_party_id, purchase_price, purchase_paid_amount FROM cars WHERE id = ?", [$ownerOptionalCarId]);
    $ownerOptionalLines = $db->fetchAll("SELECT entry_type, amount FROM journal_lines WHERE journal_entry_id = ? ORDER BY entry_type, amount", [$ownerOptionalEntryId]);
    assertUll(
        empty($ownerOptionalCar['seller_party_id'])
        && abs(floatval($ownerOptionalCar['purchase_price']) - 18000.0) < 0.01
        && abs(floatval($ownerOptionalCar['purchase_paid_amount']) - 18000.0) < 0.01
        && count($ownerOptionalLines) === 2,
        'A first car payment can be recorded without an owner while keeping a balanced car-and-cash voucher'
    );

    $legacyCarId = Database::uuid();
    $legacyRegistration = 'GJ99LH' . random_int(1000, 9999);
    $legacyCarAccountId = $engine->createAccount('ULL-LEG-' . $suffix, "ULL Legacy Car - $legacyRegistration", 'ASSET', 'Inventory', 'CAR', $legacyCarId);
    $db->insert('cars', [
        'id' => $legacyCarId,
        'business_id' => $business['id'],
        'registration_no' => $legacyRegistration,
        'make' => 'ULL',
        'model' => 'Legacy repair',
        'purchase_date' => $date,
        'purchase_price' => 105000,
        'purchase_paid_amount' => 105000,
        'status' => 'IN_STOCK',
        'account_id' => $legacyCarAccountId,
    ]);
    $engine->postJournalEntry('CAR_PURCHASE', $date, 'Legacy purchase incorrectly entered as fully paid', [
        ['account_id' => $legacyCarAccountId, 'amount' => 105000, 'type' => 'DR'],
        ['account_id' => $cash['id'], 'amount' => 105000, 'type' => 'CR'],
    ], ['car_id' => $legacyCarId]);
    $legacySellerId = $engine->getOrCreateParty('ULL Legacy Seller ' . $suffix, 'SELLER');
    $repairId = $engine->repairHistoricalCarPurchasePayment($legacyCarId, $legacySellerId, 55000, $cash['id'], $date, '₹55,000 of the original purchase was not actually paid.');
    $legacyCar = $db->fetch("SELECT seller_party_id, purchase_paid_amount FROM cars WHERE id = ?", [$legacyCarId]);
    $legacyPending = $engine->getCarPendingAmounts($legacyCarId);
    $legacySeller = $db->fetch("SELECT account_id FROM debtors_creditors WHERE id = ?", [$legacySellerId]);
    $legacyRepairLines = $db->fetchAll(
        "SELECT entry_type, amount FROM journal_lines WHERE journal_entry_id = ? AND account_id = ? ORDER BY entry_type, amount",
        [$repairId, $legacySeller['account_id']]
    );
    assertUll($legacyCar['seller_party_id'] === $legacySellerId && abs(floatval($legacyCar['purchase_paid_amount']) - 50000.0) < 0.01, 'Historical repair links the seller and preserves only the amount actually paid at purchase');
    assertUll(abs(floatval($legacyPending['purchase_pending']) - 55000.0) < 0.01, 'Historical repair creates the correct car-linked seller balance pending');
    $legacyRepairPayable = array_values(array_filter($legacyRepairLines, static fn($line) => $line['entry_type'] === 'CR'));
    $legacyRepairPaid = array_values(array_filter($legacyRepairLines, static fn($line) => $line['entry_type'] === 'DR'));
    assertUll(count($legacyRepairPayable) === 1 && count($legacyRepairPaid) === 1 && floatval($legacyRepairPayable[0]['amount']) === 105000.0 && floatval($legacyRepairPaid[0]['amount']) === 50000.0, 'Historical repair reconstructs both the seller payable and the original direct seller payment');

    $saleId = $engine->carSale($carId, 575000, $date, $cash['id'], 'ULL sale with buyer receivable', 'ULL Buyer ' . $suffix, 200000);
    $timeline = $engine->getCarTimeline($carId);
    $saleTimeline = array_values(array_filter($timeline, static fn($row) => $row['entry_id'] === $saleId));
    assertUll(count($saleTimeline) === 1 && floatval($saleTimeline[0]['cash_in_amount']) === 200000.0, 'Car timeline keeps the ₹2,00,000 actual sale receipt distinct from the buyer receivable');

    $pnl = $engine->getProfitAndLoss($date, $date);
    $buyerId = $engine->getCarPendingAmounts($carId)['buyer_party_id'];
    $receipt = $engine->loanReceived($buyerId, 455000, $date, $cash['id'], 'Receipt with excess', $carId);
    assertUll($engine->getCarPendingAmounts($carId)['sale_pending'] === 0.0, 'Overpayment clears the car receivable');
    $refund = $engine->postCarBuyerPayment($carId, $buyerId, 80000, $date, $cash['id'], 'Refund excess', true);
    assertUll($engine->getCarPendingAmounts($carId)['sale_pending'] === 0.0 && $engine->getProfitAndLoss($date, $date) === $pnl, 'Refund leaves car pending and P&L unchanged');
    $blocked = false;
    try {
        $engine->postCarBuyerPayment($carId, $buyerId, 1, $date, $cash['id'], 'Duplicate refund', true);
    } catch (Exception $e) {
        $blocked = str_contains($e->getMessage(), 'Refund exceeds');
    }
    assertUll($blocked, 'Refund cannot exceed the remaining excess');
    $correctedRefund = $engine->correctEntry($refund, $date, 'Corrected refund', [], '', 30000);
    assertUll($engine->getProfitAndLoss($date, $date) === $pnl, 'Editing a refund leaves profit unchanged');
    $engine->reverseEntry($correctedRefund, 'Undo test refund');
    $correctedReceipt = $engine->correctEntry($receipt, $date, 'Corrected receipt', [], '', 350000);
    assertUll($engine->getCarPendingAmounts($carId)['sale_pending'] === 25000.0, 'Editing a receipt recalculates the car balance');
    assertUll($engine->getProfitAndLoss($date, $date) === $pnl, 'Editing a receipt leaves profit unchanged');
    $engine->reverseEntry($correctedReceipt, 'Undo test receipt');
    $laterClearing = $engine->loanReceived($buyerId, 375000, $date, $cash['id'], 'Clear sale before price correction', $carId);
    $db->query("UPDATE journal_entries SET created_at = DATE_ADD(created_at, INTERVAL 1 SECOND) WHERE id = ?", [$laterClearing]);
    $saleId = $engine->correctEntry($saleId, date('Y-m-d', strtotime($date . ' +1 day')), 'Correct sale price', [], '', 580000);
    assertUll($engine->getCarPendingAmounts($carId)['sale_pending'] === 5000.0, 'Sale price correction retains later same-day clearing');
    $saleId = $engine->correctEntry($saleId, $date, 'Restore sale price', [], '', 575000);
    assertUll($engine->getCarPendingAmounts($carId)['sale_pending'] === 0.0, 'Repeated sale correction preserves the clearing balance');
    $engine->reverseEntry($laterClearing, 'Undo later clearing fixture');
    assertUll(round($cogsAmount($pnl) - $cogsAmount($reportBaseline), 2) === 465000.0, 'Profit and Loss includes the purchase price plus dealer commission as Cost of Cars Sold');
    assertUll($reportDelta($pnl, 'net_profit') === 110000.0, 'Profit and Loss reports sale revenue less the complete car cost');
    assertUll($reportDelta($pnl, 'partner_profit') === 50000.0 && $reportDelta($pnl, 'tiranga_profit') === 60000.0
        && in_array($profitPartnerId, array_column($pnl['partner_shares'], 'id'), true),
        'Profit views reconcile the posted partner share to combined profit and Tiranga retained profit');
    try {
        $engine->correctCarPartnerFunding($carId, [
            ['partner_id' => $profitPartnerId, 'amount' => 0, 'profit_share_pct' => 25],
        ], date('Y-m-d', strtotime($date . ' +1 day')), 'Later save must not move the original sale profit month');
        throw new RuntimeException('A sold-car correction changed the accounting period');
    } catch (Exception $e) {
        assertUll(str_contains($e->getMessage(), 'sale accounting date'), 'Sold-car funding corrections stay in the sale accounting period');
    }
    $engine->correctCarPartnerFunding($carId, [
        ['partner_id' => $profitPartnerId, 'amount' => 0, 'profit_share_pct' => 25],
    ], $date, 'ULL correct profit share after sale posting');
    $correctedPnl = $engine->getProfitAndLoss($date, $date);
    assertUll($reportDelta($correctedPnl, 'net_profit') === 110000.0 && $reportDelta($correctedPnl, 'partner_profit') === 31250.0
        && $reportDelta($correctedPnl, 'tiranga_profit') === 78750.0, 'Correcting sold-car partner terms replaces the allocation without changing the sale or car cost');

    $buyerPendingBeforeCostCorrection = $engine->getCarPendingAmounts($carId)['sale_pending'];
    $inventoryBeforeCostCorrection = $db->fetch("SELECT current_balance FROM accounts WHERE id = ?", [$carAccountId]);
    $cashBeforeCostCorrection = $db->fetch("SELECT current_balance FROM accounts WHERE id = ?", [$cash['id']]);
    $priceCorrection = $engine->correctCarPurchaseAmount($carId, 455000, $date, 'Correct sold-car purchase cost');
    $correctedCar = $engine->getCarProfitability($carId);
    $costCorrectionPnl = $engine->getProfitAndLoss($date, $date);
    assertUll((float) $correctedCar['total_cost'] === 470000.0 && $reportDelta($costCorrectionPnl, 'net_profit') === 105000.0
        && $reportDelta($costCorrectionPnl, 'partner_profit') === 30000.0, 'Sold purchase correction updates COGS, car cost and unsettled partner profit');
    assertUll($engine->getCarPendingAmounts($carId)['sale_pending'] === $buyerPendingBeforeCostCorrection
        && $db->fetch("SELECT current_balance FROM accounts WHERE id = ?", [$carAccountId]) === $inventoryBeforeCostCorrection,
        'Sold purchase correction preserves buyer pending and closed inventory');
    $sellerCorrection = $db->fetch(
        "SELECT jl.amount, jl.entry_type FROM journal_lines jl JOIN debtors_creditors p ON p.account_id = jl.account_id
         WHERE p.id = ? AND jl.journal_entry_id = ?",
        [$car['seller_party_id'], $priceCorrection]
    );
    assertUll((float) $sellerCorrection['amount'] === 5000.0 && $sellerCorrection['entry_type'] === 'CR'
        && $db->fetch("SELECT current_balance FROM accounts WHERE id = ?", [$cash['id']]) === $cashBeforeCostCorrection,
        'Sold purchase correction updates the seller ledger without moving cash');
    $engine->reverseEntry($saleId, 'ULL regression reversal', $date);
    $reversedPnl = $engine->getProfitAndLoss($date, $date);
    assertUll(round($cogsAmount($reversedPnl) - $cogsAmount($reportBaseline), 2) === 0.0 && $reportDelta($reversedPnl, 'net_profit') === 0.0, 'Reversing the sale also removes its Cost of Cars Sold from Profit and Loss');
    assertUll($reportDelta($reversedPnl, 'partner_profit') === 0.0 && $reportDelta($reversedPnl, 'tiranga_profit') === 0.0
        && !in_array($profitPartnerId, array_column($reversedPnl['partner_shares'], 'id'), true), 'Reversing the sale also reverses the recorded partner allocation in all views');

    $engine->carSale($carId, 400000, $date, $cash['id'], 'ULL sale at a shared loss', 'ULL Loss Buyer ' . $suffix, 400000);
    $lossPnl = $engine->getProfitAndLoss($date, $date);
    assertUll($reportDelta($lossPnl, 'net_profit') === -70000.0 && $reportDelta($lossPnl, 'partner_profit') === -13750.0
        && $reportDelta($lossPnl, 'tiranga_profit') === -56250.0, 'Resale uses corrected inventory cost and partner loss');

    $unfundedCar = Database::uuid();
    $unfundedAccount = $engine->createAccount('UF-' . $suffix, 'Unfunded car inventory', 'ASSET', 'Inventory', 'CAR', $unfundedCar);
    $db->insert('cars', [
        'id' => $unfundedCar, 'business_id' => $business['id'], 'registration_no' => 'GJ99UF' . substr($suffix, 0, 4),
        'purchase_date' => date('Y-m-d'), 'purchase_price' => 0, 'status' => 'IN_STOCK', 'account_id' => $unfundedAccount,
    ]);
    $engine->correctCarPartnerFunding($unfundedCar, [
        ['partner_id' => $profitPartnerId, 'amount' => 500000, 'profit_share_pct' => 50],
    ], date('Y-m-d'), 'Record first partner funding after saving the car');
    $firstFunding = $db->fetch("SELECT current_balance, current_balance_type FROM accounts WHERE id = ?", [$unfundedAccount]);
    assertUll((float) $firstFunding['current_balance'] === 500000.0 && $firstFunding['current_balance_type'] === 'DR',
        'First ₹5,00,000 partner funding creates an equal car inventory debit');
    $engine->correctCarPartnerFunding($unfundedCar, [
        ['partner_id' => $profitPartnerId, 'amount' => 499999.99, 'profit_share_pct' => 50],
    ], $date, 'Correct funding by one paisa');
    assertUll($engine->getCarTotalCost($unfundedCar) === 499999.99, 'Funding decrease remains balanced to the paisa');
    $fundingOnly = $engine->getCarProfitability($unfundedCar);
    assertUll((float) $fundingOnly['total_expenses'] === 0.0 && (float) $fundingOnly['total_cost'] === 0.0,
        'Saved and edited partner funding alone is excluded from expenses and deal cost');
    $engine->carExpense($unfundedCar, 1950, $date, $cash['id'], 'Actual repair expense');
    $withRepair = $engine->getCarProfitability($unfundedCar);
    assertUll((float) $withRepair['total_expenses'] === 1950.0 && (float) $withRepair['total_cost'] === 1950.0,
        'Actual repairs remain in expenses and deal cost after funding corrections');


    $db->rollBack();
    echo "Universal ledger linking regression checks completed and test data rolled back.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
}
