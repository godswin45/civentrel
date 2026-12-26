<?php
/**
 * CIVENTRAL Treasury Disbursement Voucher API
 * Mirrors api/treasury/budget.php CORS & optional internal-key auth.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key, X-Internal-Service-Key, X-Approved-By');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../../src/bootstrap.php';
date_default_timezone_set('Asia/Manila');

function apiRespond(array $payload, int $code = 200): void {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function formatDisbursementPayload(array $row): array {
    return [
        'id'                 => isset($row['id']) ? (int) $row['id'] : null,
        'dv_number'          => $row['dv_number'] ?? null,
        'voucher_no'         => $row['voucher_no'] ?? null,
        'external_reference' => $row['external_reference'] ?? null,
        'fund_code'          => $row['fund_code'] ?? ($row['fund_id'] ?? 'EDU'),
        'payee'              => $row['payee'] ?? null,
        'purpose'            => $row['purpose'] ?? null,
        'purpose_document'   => $row['purpose_document'] ?? null,
        'amount'             => number_format((float) ($row['amount'] ?? 0), 2, '.', ''),
        'status'             => $row['status'] ?? 'pending',
        'released_at'        => $row['disbursement_date'] ?? null,
        'rejection_reason'   => $row['rejection_reason'] ?? null,
        'created_at'         => $row['created_at'] ?? null,
    ];
}

// Optional internal service-key validation (open local XAMPP fallback when unset)
$expectedKey = trim((string) (getenv('TREASURY_INTERNAL_KEY') ?: (getenv('TREASURY_API_KEY') ?: '')));
if ($expectedKey !== '') {
    $providedKey = trim((string) ($_SERVER['HTTP_X_INTERNAL_SERVICE_KEY'] ?? $_SERVER['HTTP_X_API_KEY'] ?? ''));
    if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
        apiRespond(['status' => 'error', 'message' => 'Unauthorized: invalid service key.'], 401);
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($method === 'GET') {
        $dvNumber = trim((string) ($_GET['dv_number'] ?? ''));
        $externalRef = trim((string) ($_GET['external_reference'] ?? ''));

        if ($dvNumber === '' && $externalRef === '') {
            apiRespond(['status' => 'error', 'message' => 'Query parameter dv_number or external_reference is required.'], 400);
        }

        $voucher = $dvNumber !== ''
            ? $treasuryRepo->getVoucherByDvNumber($dvNumber)
            : $treasuryRepo->getVoucherByExternalReference($externalRef);

        if (!$voucher) {
            apiRespond(['status' => 'error', 'message' => 'Disbursement voucher not found.'], 404);
        }

        apiRespond([
            'status' => 'success',
            'data'   => formatDisbursementPayload($voucher),
        ]);
    }

    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input) || empty($input)) {
            $input = $_POST;
        }

        $externalRef = trim((string) ($input['external_reference'] ?? ''));
        if ($externalRef !== '') {
            $existing = $treasuryRepo->getVoucherByExternalReference($externalRef);
            if ($existing) {
                apiRespond([
                    'status'  => 'success',
                    'message' => 'Existing disbursement voucher returned.',
                    'data'    => formatDisbursementPayload($existing),
                ], 200);
            }
        }

        $payee = trim((string) ($input['payee'] ?? ''));
        $purpose = trim((string) ($input['purpose'] ?? ''));
        $amountRaw = $input['amount'] ?? null;
        $fundCode = strtoupper(trim((string) ($input['fund_code'] ?? $input['fund_id'] ?? 'EDU')));

        if ($payee === '' || $purpose === '') {
            apiRespond([
                'status'  => 'error',
                'message' => 'Fields payee and purpose are required.',
            ], 422);
        }

        if (!is_numeric($amountRaw) || (float) $amountRaw <= 0) {
            apiRespond([
                'status'  => 'error',
                'message' => 'Field amount must be a positive number.',
            ], 422);
        }

        try {
            $purposeDocument = null;
            if (!empty($_FILES['purpose_document']) && ($_FILES['purpose_document']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $purposeDocument = $treasuryService->saveVoucherPurposeDocument($_FILES['purpose_document']);
            }

            $voucher = $treasuryService->createVoucher([
                'fund_code'          => $fundCode,
                'fund_id'            => $fundCode,
                'external_reference' => $externalRef !== '' ? $externalRef : null,
                'payee'              => $payee,
                'amount'             => (float) $amountRaw,
                'purpose'            => $purpose,
                'purpose_document'   => $purposeDocument,
                'created_by'         => trim((string) ($input['created_by'] ?? 'External API')) ?: 'External API',
            ]);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $isValidation = ($e->getCode() === 422)
                || stripos($msg, 'Insufficient balance') !== false
                || stripos($msg, 'Unknown fund') !== false
                || stripos($msg, 'Enter a purpose') !== false;
            if ($isValidation) {
                apiRespond(['status' => 'error', 'message' => $msg], 422);
            }
            throw $e;
        }

        apiRespond([
            'status'  => 'success',
            'message' => 'Disbursement voucher created successfully.',
            'data'    => formatDisbursementPayload($voucher),
        ], 201);
    }

    apiRespond(['status' => 'error', 'message' => 'Method not allowed.'], 405);
} catch (\Throwable $e) {
    error_log('[Disbursements API Error] ' . $e->getMessage());
    apiRespond([
        'status'  => 'error',
        'message' => 'Internal server error. Please contact system administrator.',
    ], 500);
}
