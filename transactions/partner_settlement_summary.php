<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/accounting_engine.php';

Auth::check();
Auth::requireAnyBookAccess(Auth::getPrimaryBookKeys(), 'write');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $engine = new AccountingEngine(Auth::user('business_id'), Auth::user('user_id'));
    $partnerId=(string)get('partner_id');
    $date=(string)get('date');
    $summary=$engine->getPartnerSettlementBreakdown($partnerId,$date);
    if ($_SERVER['REQUEST_METHOD']==='POST' && Auth::hasEntityAccess('car','write')) {
        verifyCsrf();
        $amount=parseDecimalInput(post('amount'));
        if ($amount>$summary['maximum'] && isSchemaEnsured('car_deal_terms','v1')) {
            require_once __DIR__.'/../cars/deal_math.php';
            $db=Database::getInstance();
            $business=Auth::user('business_id');
            foreach (draftSettlementCars($db,$business,$partnerId,$date) as $car) {
                try { $offer=settlementOffer($db,$engine,$business,$car['id'],$partnerId,$date,$amount); }
                catch (Exception $error) { continue; }
                if ($offer) $summary['offers'][]=$car+$offer;
            }
        }
    }
    echo json_encode($summary,JSON_THROW_ON_ERROR);
} catch (Exception $e) {
    http_response_code(422);
    echo json_encode(['error' => 'Select a valid partner and accounting date to view the breakdown.']);
}
