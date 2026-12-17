<?php
/**
 * GET /api/citizen/treasury/payments
 * GET /api/citizen/treasury/payments?transaction_id=TXN-2026-000001
 * 
 * Get payment history or details for authenticated citizen
 * 
 * Response (Payment History):
 * {
 *   "status": "success",
 *   "message": "Payment history retrieved",
 *   "data": [
 *     {
 *       "transaction_id": "TXN-2026-000001",
 *       "reference_no": "REF-20260905-000001",
 *       "receipt_no": "OR-2026-000001",
 *       "status": "Paid",
 *       "amount": 4200,
 *       "service_fee": 42,
 *       "total_amount": 4242,
 *       "payment_type": "Business Tax & Fees",
 *       "payment_method": "GCash",
 *       "created_at": "2026-09-05T10:30:00Z"
 *     }
 *   ]
 * }
 * 
 * Response (Single Payment):
 * {
 *   "status": "success",
 *   "message": "Payment details retrieved",
 *   "data": {
 *     "transaction_id": "TXN-2026-000001",
 *     "reference_no": "REF-20260905-000001",
 *     "receipt_no": "OR-2026-000001",
 *     "status": "Paid",
 *     "amount": 4200,
 *     "service_fee": 42,
 *     "total_amount": 4242,
 *     "payment_type": "Business Tax & Fees",
 *     "payment_method": "GCash",
 *     "taxpayer_name": "Maria Santos",
 *     "account_number": "T-20485",
 *     "email": "maria.santos@example.com",
 *     "created_at": "2026-09-05T10:30:00Z",
 *     "settled_at": "2026-09-05T10:35:00Z"
 *   }
 * }
 */

require_once __DIR__ . '/../../../src/bootstrap.php';

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-API-Key');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../../../src/Services/CitizenPaymentService.php';

if (!function_exists('respond')) {
    function respond(array $payload, int $statusCode = 200): void {
        http_response_code($statusCode);
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }
}

// Only allow GET
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond([
        'status' => 'error',
        'message' => 'Method not allowed. Use GET to retrieve payment information.'
    ], 405);
}

try {
    // Support cross-department queries via ?citizen_id= / ?citizen_user_id= / ?transaction_id=,
    // as well as logged-in browser sessions via $_SESSION['citizen_id']
    $citizenId = (int) ($_GET['citizen_id'] ?? $_GET['citizen_user_id'] ?? ($_SESSION['citizen_id'] ?? 0));
    $transactionId = trim((string) ($_GET['transaction_id'] ?? $_GET['payment_reference'] ?? $_GET['reference_no'] ?? ''));

    if ($citizenId <= 0 && $transactionId === '') {
        respond([
            'status' => 'error',
            'message' => 'Missing query parameter: provide citizen_id (e.g. ?citizen_id=88) or transaction_id.'
        ], 400);
    }
    
    // Initialize payment service
    $paymentService = new \App\Services\CitizenPaymentService($db ?? null);
    
    if ($transactionId !== '') {
        // Get single payment details (scoped to citizen if provided, else direct lookup by transaction/reference)
        $payment = $paymentService->getPaymentDetail($transactionId, $citizenId);
        
        if (!$payment) {
            respond([
                'status' => 'error',
                'message' => 'Payment not found or unauthorized access.'
            ], 404);
        }
        
        respond([
            'status' => 'success',
            'message' => 'Payment details retrieved',
            'data' => $payment
        ], 200);
    } else {
        // Get payment history
        $limit = min((int) ($_GET['limit'] ?? 50), 100);
        $offset = (int) ($_GET['offset'] ?? 0);
        
        $payments = $paymentService->getPaymentHistory($citizenId, $limit, $offset);
        
        respond([
            'status' => 'success',
            'message' => 'Payment history retrieved',
            'count' => count($payments),
            'data' => $payments
        ], 200);
    }
    
} catch (\Throwable $e) {
    respond([
        'status' => 'error',
        'message' => 'Internal server error: ' . $e->getMessage()
    ], 500);
}
?>
