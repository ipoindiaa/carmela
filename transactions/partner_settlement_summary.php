<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/accounting_engine.php';

Auth::check();
Auth::requireAnyBookAccess(Auth::getPrimaryBookKeys(), 'write');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $engine = new AccountingEngine(Auth::user('business_id'), Auth::user('user_id'));
    echo json_encode($engine->getPartnerSettlementBreakdown((string) get('partner_id'), (string) get('date')), JSON_THROW_ON_ERROR);
} catch (Exception $e) {
    http_response_code(422);
    echo json_encode(['error' => 'Select a valid partner and accounting date to view the breakdown.']);
}
