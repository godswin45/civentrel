<?php

namespace App\Services;

/**
 * CitizenPaymentService
 * Handles online treasury payments from citizen/mobile apps
 * Includes idempotency protection, amount validation, and gateway integration
 */
class CitizenPaymentService {
    
    private $db;
    private $treasuryRepo;
    
    // Service fee calculation: 1% of amount (will be made configurable)
    private const SERVICE_FEE_PERCENTAGE = 0.01;
    
    // We no longer strictly limit payment types because the API is now a Universal Gateway
    // Modules will send their source_module and we will map them dynamically.
    
    public function __construct($db = null) {
        $this->db = $db;
    }
    
    /**
     * Process online payment from citizen/mobile app
     * 
     * @param array $input Payment data from request
     * @return array [success => bool, data => array, error => string]
     */
    public function processPayment(array $input): array {
        try {
            // 1. Validate authentication
            if (empty($_SESSION['citizen_id']) && empty($input['citizen_user_id'])) {
                return [
                    'success' => false,
                    'error' => 'Unauthorized: Citizen authentication required'
                ];
            }
            
            $citizenId = $_SESSION['citizen_id'] ?? $input['citizen_user_id'];
            
            // 2. Validate required fields
            $validation = $this->validateInput($input);
            if (!$validation['valid']) {
                return [
                    'success' => false,
                    'error' => $validation['message']
                ];
            }
            
            // 3. Check for duplicate submission using idempotency key
            if (!empty($input['idempotency_key'])) {
                $existingPayment = $this->checkIdempotency($input['idempotency_key']);
                if ($existingPayment) {
                    // Return the existing payment result
                    return [
                        'success' => true,
                        'data' => $this->formatPaymentResponse($existingPayment),
                        'isDuplicate' => true
                    ];
                }
            }
            
            // 4. Removed strict payment_type validation. Accept any payment type from registered modules.
            
            // 5. Recalculate amounts on server (don't trust client)
            $amount = (float) $input['amount'];
            $serviceFee = round($amount * self::SERVICE_FEE_PERCENTAGE, 2);
            $totalAmount = $amount + $serviceFee;
            
            // 6. Generate transaction identifiers
            $transactionId = $this->generateTransactionId();
            $referenceNo = $this->generateReferenceNo();
            $receiptNo = $this->generateReceiptNo();
            
            // 7. Auto-classify originating department, purpose keyword, and target fund
            $rawDept = trim((string) ($input['source_module'] ?? $input['department'] ?? $input['department_name'] ?? ''));
            $rawNotes = trim((string) ($input['notes'] ?? ''));
            $rawKeyword = trim((string) ($input['keyword'] ?? $input['purpose_keyword'] ?? ''));
            $classification = self::classifyPaymentSource((string) $input['payment_type'], $rawDept, $rawNotes, $rawKeyword);
            $storedNotes = $rawNotes;
            if ($rawKeyword !== '' && stripos($storedNotes, $rawKeyword) === false) {
                $storedNotes = $storedNotes !== ''
                    ? "[Keyword: {$rawKeyword}] {$storedNotes}"
                    : "[Keyword: {$rawKeyword}]";
            }

            // 8. Prepare payment record
            $paymentData = [
                'payment_reference' => $this->generatePaymentReference(),
                'transaction_id' => $transactionId,
                'reference_no' => $referenceNo,
                'receipt_no' => $receiptNo,
                'citizen_id' => $citizenId,
                'citizen_name' => trim($input['taxpayer_name'] ?? ''),
                'taxpayer_name' => trim($input['taxpayer_name'] ?? ''),
                'account_number' => trim($input['account_number'] ?? ''),
                'email' => strtolower(trim($input['email'] ?? '')),
                'payment_type' => trim((string) $input['payment_type']),
                'payment_source' => trim((string) $input['payment_type']),
                'source_module' => $classification['department'],
                'application_id' => $input['application_id'] ?? null,
                'fund_id' => $classification['fund_id'],
                'fund_code' => $classification['fund_code'],
                'amount' => $amount,
                'service_fee' => $serviceFee,
                'total_amount' => $totalAmount,
                'payment_gateway' => strtolower($input['payment_method'] ?? 'gcash'),
                'payment_method' => strtolower($input['payment_method'] ?? 'gcash'),
                'notes' => $storedNotes,
                'source' => $input['source'] ?? 'civentral-apps',
                'municipality_code' => $input['municipality_code'] ?? 'CAL-2026',
                'idempotency_key' => $input['idempotency_key'] ?? null,
                'status' => 'processing',
                'created_at' => date('Y-m-d H:i:s')
            ];
            
            // 8. Start database transaction
            if ($this->db && method_exists($this->db, 'getPdo')) {
                $this->db->getPdo()->beginTransaction();
            }
            
            try {
                // 9. Insert payment record
                $paymentId = $this->db->insert('tr_online_payments', $paymentData);
                
                if (!$paymentId) {
                    throw new \Exception('Failed to create payment record');
                }
                
                // 10. Call payment gateway
                $gatewayResult = $this->callPaymentGateway($paymentData, (int) $paymentId);
                
                if (!$gatewayResult['success']) {
                    // Gateway call failed, mark as failed
                    $this->db->update('tr_online_payments', 
                        ['status' => 'failed', 'gateway_response' => json_encode($gatewayResult)],
                        ['id' => $paymentId]
                    );
                    
                    if ($this->db && method_exists($this->db, 'getPdo')) {
                        $this->db->getPdo()->rollBack();
                    }
                    
                    return [
                        'success' => false,
                        'error' => $gatewayResult['message'] ?? 'Payment gateway error'
                    ];
                }
                
                // 11. Update payment with gateway reference, but keep status as pending!
                $this->db->update('tr_online_payments',
                    [
                        'gateway_reference' => $gatewayResult['gateway_reference'] ?? null,
                        'gateway_response' => json_encode($gatewayResult)
                    ],
                    ['id' => $paymentId]
                );
                
                // 12. DO NOT record in tr_collections yet! That happens in the Webhook.
                
                // 13. Commit transaction
                if ($this->db && method_exists($this->db, 'getPdo')) {
                    $this->db->getPdo()->commit();
                }
                
                return [
                    'success' => true,
                    'data' => [
                        'transaction_id' => $transactionId,
                        'reference_no' => $referenceNo,
                        'receipt_no' => null, // No receipt yet until paid
                        'status' => 'Pending',
                        'department' => $classification['department'],
                        'department_code' => $classification['department_code'],
                        'purpose' => trim((string) $input['payment_type']),
                        'keyword' => $classification['keyword'],
                        'fund_code' => $classification['fund_code'],
                        'amount' => $amount,
                        'service_fee' => $serviceFee,
                        'total_amount' => $totalAmount,
                        'checkout_url' => $gatewayResult['checkout_url'] ?? null
                    ]
                ];
                
            } catch (\Throwable $e) {
                // Rollback on any error
                if ($this->db && method_exists($this->db, 'getPdo')) {
                    $this->db->getPdo()->rollBack();
                }
                
                return [
                    'success' => false,
                    'error' => 'Payment processing failed: ' . $e->getMessage()
                ];
            }
            
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error' => 'Unexpected error: ' . $e->getMessage()
            ];
        }
    }
    
    /**
     * Validate payment input
     */
    private function validateInput(array $input): array {
        $required = ['taxpayer_name', 'account_number', 'email', 'payment_type', 'amount', 'payment_method'];
        
        foreach ($required as $field) {
            if (empty($input[$field])) {
                return [
                    'valid' => false,
                    'message' => sprintf('Missing required field: %s', $field)
                ];
            }
        }
        
        // Validate amount is positive
        $amount = (float) ($input['amount'] ?? 0);
        if ($amount <= 0) {
            return [
                'valid' => false,
                'message' => 'Amount must be greater than zero'
            ];
        }
        
        // Validate email format
        if (!filter_var($input['email'], FILTER_VALIDATE_EMAIL)) {
            return [
                'valid' => false,
                'message' => 'Invalid email format'
            ];
        }
        
        return ['valid' => true];
    }
    
    /**
     * Check for duplicate submission using idempotency key
     */
    private function checkIdempotency(string $key): ?array {
        if (!$this->db) {
            return null;
        }
        
        $results = $this->db->select('tr_online_payments', 
            ['idempotency_key' => $key],
            '*',
            'created_at DESC LIMIT 1'
        );
        
        return $results[0] ?? null;
    }
    
    /**
     * Call payment gateway (PayMongo Checkout Session)
     */
    private function callPaymentGateway(array $paymentData, int $paymentId): array {
        $secretKey = getenv('PAYMONGO_SECRET_KEY');
        if (empty($secretKey)) {
            return ['success' => false, 'message' => 'Payment gateway keys are not configured.'];
        }

        // PayMongo accepts amounts in centavos (e.g. 100.00 PHP = 10000)
        $amountInCentavos = (int) round($paymentData['total_amount'] * 100);

        $payload = [
            'data' => [
                'attributes' => [
                    'billing' => [
                        'name' => $paymentData['taxpayer_name'],
                        'email' => $paymentData['email']
                    ],
                    'send_email_receipt' => true,
                    'show_description' => true,
                    'show_line_items' => true,
                    'description' => 'Civentral Govt Fee: ' . $paymentData['payment_type'],
                    'line_items' => [
                        [
                            'currency' => 'PHP',
                            'amount' => (int) round($paymentData['amount'] * 100),
                            'description' => $paymentData['payment_type'],
                            'name' => 'Government Fee',
                            'quantity' => 1
                        ]
                    ],
                    'payment_method_types' => ['gcash', 'paymaya', 'card'],
                    'reference_number' => $paymentData['payment_reference'],
                    'success_url' => getenv('APP_URL') ? rtrim(getenv('APP_URL'), '/') . '/pages/citizen/payment-callback.php?status=success&reference=' . $paymentData['payment_reference'] : 'http://localhost/civentrel/pages/citizen/payment-callback.php?status=success&reference=' . $paymentData['payment_reference'],
                    'cancel_url' => getenv('APP_URL') ? rtrim(getenv('APP_URL'), '/') . '/pages/citizen/payment-callback.php?status=failed&reference=' . $paymentData['payment_reference'] : 'http://localhost/civentrel/pages/citizen/payment-callback.php?status=failed&reference=' . $paymentData['payment_reference']
                ]
            ]
        ];

        // If there's a service fee, add it as a line item
        if ($paymentData['service_fee'] > 0) {
            $payload['data']['attributes']['line_items'][] = [
                'currency' => 'PHP',
                'amount' => (int) round($paymentData['service_fee'] * 100),
                'description' => 'System Service Fee',
                'name' => 'Service Fee',
                'quantity' => 1
            ];
        }

        $ch = curl_init('https://api.paymongo.com/v2/checkout_sessions');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode($secretKey . ':')
        ]);
        // Temporarily ignore SSL for local XAMPP issues if needed
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        
        $debugInfo = "Response: " . print_r($response, true) . "\nURL: " . curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) . "\nError: " . curl_error($ch);
        file_put_contents(__DIR__ . '/../../curl_dump.txt', $debugInfo);
        
        if ($response === false) {
            throw new \Exception("cURL error: " . curl_error($ch));
        }

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $responseData = json_decode($response, true);

        $this->logGatewayCall(
            $paymentId,
            'PayMongo',
            $payload,
            $responseData,
            $httpCode,
            $httpCode >= 400 ? ($responseData['errors'][0]['detail'] ?? 'Unknown API Error') : null
        );

        if ($httpCode >= 200 && $httpCode < 300 && isset($responseData['data']['attributes']['checkout_url'])) {
            // Keep status as pending, but return the checkout URL
            return [
                'success' => true,
                'checkout_url' => $responseData['data']['attributes']['checkout_url'],
                'gateway_reference' => $responseData['data']['id'],
                'message' => 'Checkout session created successfully'
            ];
        } else {
            return [
                'success' => false,
                'message' => 'Gateway error: ' . ($responseData['errors'][0]['detail'] ?? 'Failed to generate checkout link')
            ];
        }
    }
    
    /**
     * Log gateway call for audit trail
     */
    private function logGatewayCall(
        ?int $paymentId,
        string $gatewayName,
        array $request,
        ?array $response,
        ?int $responseCode,
        ?string $errorMessage
    ): void {
        if (!$this->db) {
            return;
        }
        
        $this->db->insert('tr_payment_gateway_log', [
            'payment_id' => $paymentId,
            'gateway_name' => $gatewayName,
            'request_payload' => json_encode($request),
            'response_payload' => json_encode($response ?? []),
            'response_code' => $responseCode,
            'status' => $response['status'] ?? null,
            'error_message' => $errorMessage,
            'created_at' => date('Y-m-d H:i:s')
        ]);
    }
    
    /**
     * Classify the originating department, purpose keyword, and target Treasury fund
     * from payment_type, source_module/department, notes, and explicit keyword.
     */
    public static function classifyPaymentSource(
        string $paymentType,
        string $sourceModule = '',
        string $notes = '',
        string $explicitKeyword = ''
    ): array {
        $deptInput = trim($sourceModule);
        if (strcasecmp($deptInput, 'Unknown Module') === 0) {
            $deptInput = '';
        }

        $haystack = strtolower(trim($deptInput . ' ' . $paymentType . ' ' . $explicitKeyword . ' ' . $notes));

        // Extract [Keyword: xxx] if previously embedded in notes
        $keyword = trim($explicitKeyword);
        if ($keyword === '' && preg_match('/\[Keyword:\s*([^\]]+)\]/i', $notes, $km)) {
            $keyword = trim($km[1]);
        }

        $rules = [
            [
                'patterns' => ['real property', 'rpt', 'amilyar', 'assessor', 'tax dec', 'property tax', 'land tax', 'zoning', 'ptf'],
                'department' => 'Assessor / Real Property',
                'department_code' => 'ASSESSOR',
                'keyword' => 'Real Property Tax',
                'fund_id' => 'property_tax',
                'fund_code' => 'PTF',
            ],
            [
                'patterns' => ['market', 'stall', 'vendor', 'palengke', 'pwesto', 'msf'],
                'department' => 'Public Market Administration',
                'department_code' => 'MARKET',
                'keyword' => 'Market Stall Rental',
                'fund_id' => 'market',
                'fund_code' => 'MSF',
            ],
            [
                'patterns' => ['transport', 'traffic', 'tricycle', 'toda', 'parking', 'towing', 'citation', 'violation', 'terminal', 'roads', 'drainage', 'rdf'],
                'department' => 'Transport & Traffic',
                'department_code' => 'TRANSPORT',
                'keyword' => 'Transport & Traffic Fee',
                'fund_id' => 'roads_drainage',
                'fund_code' => 'RDF',
            ],
            [
                'patterns' => ['health', 'sanitary', 'clinic', 'hospital', 'medical', 'vaccination', 'cemetery', 'hlth'],
                'department' => 'Health & Sanitation',
                'department_code' => 'HEALTH',
                'keyword' => 'Health & Sanitary Fee',
                'fund_id' => 'health',
                'fund_code' => 'HLTH',
            ],
            [
                'patterns' => ['building', 'engineering', 'engg', 'electrical', 'plumbing', 'occupancy', 'excavation', 'infrastructure', 'infra'],
                'department' => 'Engineering & Building',
                'department_code' => 'ENGG',
                'keyword' => 'Building & Engineering Fee',
                'fund_id' => 'infrastructure',
                'fund_code' => 'INFRA',
            ],
            [
                'patterns' => ['education', 'educ', 'school', 'scholarship', 'tuition', 'library', 'sef', 'edu'],
                'department' => 'Education Office',
                'department_code' => 'EDU',
                'keyword' => 'Education / School Fee',
                'fund_id' => 'education',
                'fund_code' => 'EDU',
            ],
            [
                'patterns' => ['civil', 'registry', 'birth', 'marriage', 'death certificate', 'lcr'],
                'department' => 'Civil Registry',
                'department_code' => 'CIVIL_REG',
                'keyword' => 'Civil Registry Fee',
                'fund_id' => 'general',
                'fund_code' => 'GF',
            ],
            [
                'patterns' => ['business', 'bplo', 'mayor', 'franchise', 'renewal', 'retirement', 'gross sales', 'bsf', 'permit'],
                'department' => 'Business Permits (BPLO)',
                'department_code' => 'BPLO',
                'keyword' => 'Business Tax & Permit',
                'fund_id' => 'business',
                'fund_code' => 'BSF',
            ],
            [
                'patterns' => ['cedula', 'community tax', 'ctc', 'clearance', 'certification', 'treasury', 'general'],
                'department' => 'City Treasury',
                'department_code' => 'TREASURY',
                'keyword' => 'Treasury / Cedula Fee',
                'fund_id' => 'general',
                'fund_code' => 'GF',
            ],
        ];

        $matchedRule = null;
        foreach ($rules as $rule) {
            foreach ($rule['patterns'] as $pat) {
                if (strpos($haystack, $pat) !== false) {
                    $matchedRule = $rule;
                    break 2;
                }
            }
        }

        if ($matchedRule) {
            // Preserve custom department label if caller explicitly sent a non-generic one
            $finalDept = $matchedRule['department'];
            $finalCode = $matchedRule['department_code'];
            if ($deptInput !== '' && strlen($deptInput) > 2 && !in_array(strtolower($deptInput), ['civentral-apps', 'online', 'web', 'mobile', 'unknown'], true)) {
                $normalized = ucwords(str_replace(['_', '-'], ' ', strtolower($deptInput)));
                // Use matched standard department if it matches closely, otherwise keep caller's clean department name
                if (stripos($finalDept, $normalized) === false && stripos($normalized, $finalCode) === false) {
                    $finalDept = $normalized;
                    $finalCode = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $deptInput));
                }
            }

            return [
                'department'      => $finalDept,
                'department_code' => $finalCode,
                'keyword'         => $keyword !== '' ? $keyword : $matchedRule['keyword'],
                'fund_id'         => $matchedRule['fund_id'],
                'fund_code'       => $matchedRule['fund_code'],
            ];
        }

        $fallbackDept = ($deptInput !== '' && !in_array(strtolower($deptInput), ['civentral-apps', 'online', 'web', 'mobile'], true))
            ? ucwords(str_replace(['_', '-'], ' ', strtolower($deptInput)))
            : 'City Treasury';

        return [
            'department'      => $fallbackDept,
            'department_code' => strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $fallbackDept)),
            'keyword'         => $keyword !== '' ? $keyword : (trim($paymentType) !== '' ? trim($paymentType) : 'General Fee'),
            'fund_id'         => 'general',
            'fund_code'       => 'GF',
        ];
    }

    /**
     * Resolve fund ID from payment type and source module
     */
    private function resolveFundId(string $paymentType, string $sourceModule = ''): string {
        return self::classifyPaymentSource($paymentType, $sourceModule)['fund_id'];
    }
    
    /**
     * Resolve fund code from payment type and source module
     */
    private function resolveFundCode(string $paymentType, string $sourceModule = ''): string {
        return self::classifyPaymentSource($paymentType, $sourceModule)['fund_code'];
    }
    
    /**
     * Generate unique transaction ID
     */
    private function generateTransactionId(): string {
        return 'TXN-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(6)), 0, 6));
    }
    
    /**
     * Generate unique reference number
     */
    private function generateReferenceNo(): string {
        return 'REF-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    }
    
    /**
     * Generate receipt (OR) number
     */
    private function generateReceiptNo(): string {
        return 'OR-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    }
    
    /**
     * Generate payment reference
     */
    private function generatePaymentReference(): string {
        return 'PAY-' . time() . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
    }
    
    /**
     * Format payment response
     */
    private function formatPaymentResponse(array $payment): array {
        $classified = self::classifyPaymentSource(
            (string) ($payment['payment_type'] ?? $payment['payment_source'] ?? ''),
            (string) ($payment['source_module'] ?? ''),
            (string) ($payment['notes'] ?? '')
        );
        return [
            'id' => isset($payment['id']) ? (int) $payment['id'] : null,
            'transaction_id' => $payment['transaction_id'] ?? null,
            'payment_reference' => $payment['payment_reference'] ?? null,
            'reference_no' => $payment['reference_no'] ?? null,
            'receipt_no' => $payment['receipt_no'] ?? null,
            'department' => $classified['department'],
            'department_code' => $classified['department_code'],
            'purpose' => $payment['payment_type'] ?? ($payment['payment_source'] ?? null),
            'keyword' => $classified['keyword'],
            'fund_code' => $payment['fund_code'] ?? $classified['fund_code'],
            'payment_type' => $payment['payment_type'] ?? null,
            'payment_method' => $payment['payment_method'] ?? null,
            'status' => ($payment['status'] ?? '') === 'completed' ? 'Paid' : ucfirst((string) ($payment['status'] ?? 'processing')),
            'amount' => (float) ($payment['amount'] ?? 0),
            'service_fee' => (float) ($payment['service_fee'] ?? 0),
            'total_amount' => (float) ($payment['total_amount'] ?? 0),
            'created_at' => $payment['created_at'] ?? null,
            'settled_at' => $payment['settled_at'] ?? null,
        ];
    }
    
    /**
     * Get payment history for citizen
     */
    public function getPaymentHistory(int $citizenId, int $limit = 50, int $offset = 0): array {
        if (!$this->db) {
            return [];
        }
        
        $results = $this->db->select('tr_online_payments',
            ['citizen_id' => $citizenId],
            '*',
            'created_at DESC LIMIT ' . intval($limit) . ' OFFSET ' . intval($offset)
        );
        
        return array_map(fn($p) => $this->formatPaymentResponse($p), $results);
    }
    
    /**
     * Get payment detail by transaction ID or payment reference
     */
    public function getPaymentDetail(string $transactionId, int $citizenId = 0): ?array {
        if (!$this->db) {
            return null;
        }

        $where = ['transaction_id' => $transactionId];
        if ($citizenId > 0) {
            $where['citizen_id'] = $citizenId;
        }
        $results = $this->db->select('tr_online_payments', $where, '*');

        // Fallback lookup by payment_reference or reference_no for cross-module verification
        if (empty($results)) {
            $whereRef = ['payment_reference' => $transactionId];
            if ($citizenId > 0) {
                $whereRef['citizen_id'] = $citizenId;
            }
            $results = $this->db->select('tr_online_payments', $whereRef, '*');
        }
        
        if (empty($results)) {
            return null;
        }
        
        $payment = $results[0];
        $classified = self::classifyPaymentSource(
            (string) ($payment['payment_type'] ?? $payment['payment_source'] ?? ''),
            (string) ($payment['source_module'] ?? ''),
            (string) ($payment['notes'] ?? '')
        );
        return [
            'id' => (int) ($payment['id'] ?? 0),
            'transaction_id' => $payment['transaction_id'],
            'payment_reference' => $payment['payment_reference'] ?? null,
            'reference_no' => $payment['reference_no'],
            'receipt_no' => $payment['receipt_no'],
            'department' => $classified['department'],
            'department_code' => $classified['department_code'],
            'purpose' => $payment['payment_type'] ?? ($payment['payment_source'] ?? null),
            'keyword' => $classified['keyword'],
            'fund_code' => $payment['fund_code'] ?? $classified['fund_code'],
            'status' => $payment['status'] === 'completed' ? 'Paid' : ucfirst($payment['status']),
            'amount' => (float) $payment['amount'],
            'service_fee' => (float) $payment['service_fee'],
            'total_amount' => (float) $payment['total_amount'],
            'payment_type' => $payment['payment_type'],
            'payment_method' => $payment['payment_method'],
            'taxpayer_name' => $payment['taxpayer_name'],
            'account_number' => $payment['account_number'],
            'email' => $payment['email'],
            'citizen_id' => isset($payment['citizen_id']) ? (int) $payment['citizen_id'] : null,
            'created_at' => $payment['created_at'],
            'settled_at' => $payment['settled_at']
        ];
    }
}
