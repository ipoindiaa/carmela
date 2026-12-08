<?php
if (PHP_SAPI !== 'cli') exit("CLI only.\n");

function assertOptionalCarFieldContract(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: {$message}\n";
}

$root = dirname(__DIR__);
$addCar = file_get_contents($root . '/cars/add.php');
$engine = file_get_contents($root . '/includes/accounting_engine.php');

assertOptionalCarFieldContract(
    str_contains($addCar, '$purchaseDate = trim((string) post(\'purchase_date\'));')
        && str_contains($addCar, "throw new Exception('Purchase date is required.');")
        && str_contains($addCar, 'name="purchase_date" class="form-control" value="<?= clean(post(\'purchase_date\') ?: date(\'Y-m-d\')) ?>" required'),
    'Purchase date is required in both the browser form and the server handler'
);
assertOptionalCarFieldContract(
    str_contains($addCar, 'Purchase Price (₹) <span class="section-optional">(Optional)</span>')
        && preg_match('/<input\b[^\n]*name="agreed_purchase_price"[^\n]*/', $addCar, $priceInput)
        && !preg_match('/\brequired\b/', $priceInput[0]),
    'Purchase price is visibly optional and has no browser required rule'
);
assertOptionalCarFieldContract(
    str_contains($addCar, "'PAYMENTS'") && str_contains($addCar, "post('agreed_purchase_price', '')"),
    'A blank agreed price uses payment-based costing'
);
assertOptionalCarFieldContract(
    !str_contains($addCar, 'throw new Exception(\'Select the vehicle owner / seller for this purchase.\');')
        && str_contains($addCar, 'if ($sellerPartyId === \'\' && $sellerName !== \'\') {')
        && str_contains($addCar, 'No owner / seller recorded yet'),
    'A fully paid car can be added before its owner or seller is known'
);
assertOptionalCarFieldContract(
    str_contains($engine, 'Owner not recorded - ')
        && !str_contains($engine, 'Seller name is required when purchase payment is pending.'),
    'An unnamed owner does not block a car-specific payable'
);

echo "Add-car optional-field contract completed.\n";
