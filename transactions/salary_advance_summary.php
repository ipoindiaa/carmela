<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/accounting_engine.php';

Auth::check();
Auth::requireAnyBookAccess(Auth::getPrimaryBookKeys(), 'write');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $employeeId = $_GET['employee_id'] ?? '';
    $date = $_GET['date'] ?? '';
    if (!is_string($employeeId) || $employeeId === '' || !is_string($date)) throw new InvalidArgumentException();
    $engine = new AccountingEngine(Auth::user('business_id'), Auth::user('user_id'));
    echo json_encode(['available' => $engine->getSalaryAdvanceAvailable($employeeId, $date)], JSON_THROW_ON_ERROR);
} catch (Exception $e) {
    http_response_code(422);
    echo json_encode(['error' => 'Select a valid employee and accounting date.']);
}
