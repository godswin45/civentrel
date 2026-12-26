<?php
require_once __DIR__ . '/../../src/bootstrap.php';

// Auth check
if (empty($_SESSION['user_id']) && empty($_SESSION['employee_id'])) {
    header('Location: ../../login.php');
    exit;
}

$pageTitle = 'Treasury / Disbursement';
$activePage = 'treasury-disbursement';
$errorMsg = null;
$successMsg = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['action'] ?? '') === 'create_voucher') {
            $amount = (float) ($_POST['amount'] ?? 0);
            if ($amount <= 0) throw new Exception('Amount must be greater than zero.');
          $purposeDocument = $treasuryService->saveVoucherPurposeDocument($_FILES['purpose_document'] ?? []);
            $createdVoucher = $treasuryService->createVoucher([
                'payee'      => trim($_POST['payee'] ?? ''),
                'purpose'    => trim($_POST['purpose'] ?? ''),
            'purpose_document' => $purposeDocument,
                'fund_id'    => $_POST['fund_id'] ?? '',
                'amount'     => $amount,
                'created_by' => $headerUser['full_name'] ?? null,
            ]);

            // Log the transaction
            if ($auditService) {
                $auditService->logTransaction([
                    'user_id'    => $_SESSION['user_id'] ?? null,
                    'username'   => $headerUser['full_name'] ?? 'System',
                    'module'     => 'disbursement',
                    'action'     => 'create',
                    'table_name' => 'tr_disbursements',
                    'record_id'  => $createdVoucher['id'] ?? null,
                    'new_values' => json_encode($createdVoucher)
                ]);
            }

            // ── AI Anomaly Detection ───────────────────────────────────
            try {
                $allVouchersAI   = $treasuryService->getAllVouchers();
                $releasedAI      = array_filter($allVouchersAI, fn($v) => strtolower($v['status'] ?? '') === 'disbursed');
                if (count($releasedAI) >= 3) {
                    $amtsAI  = array_column(array_values($releasedAI), 'amount');
                    $avgAI   = array_sum($amtsAI) / count($amtsAI);
                    if ($amount > $avgAI * 3) {
                        require_once __DIR__ . '/../../config/mailer.php';
                        $payeeAI  = htmlspecialchars(trim($_POST['payee'] ?? 'Unknown'));
                        $riskAI   = round($amount / $avgAI, 1);
                        $purposeAI = htmlspecialchars(trim($_POST['purpose'] ?? 'N/A'));
                        $byAI     = htmlspecialchars($headerUser['full_name'] ?? 'Unknown');
                        $emailBodyAI = '
                        <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;border:1px solid #fecaca;border-radius:10px;overflow:hidden;">
                          <div style="background:linear-gradient(135deg,#7f1d1d,#1e293b);padding:28px 32px;text-align:center;">
                            <h1 style="color:#fef2f2;font-size:20px;margin:0;">&#9888;&#65039; AI SECURITY ALERT</h1>
                            <p style="color:#fca5a5;font-size:12px;margin:8px 0 0;">Civentral Anomaly Detection System</p>
                          </div>
                          <div style="padding:28px 32px;background:#fff;">
                            <p style="color:#1e293b;font-size:14px;">A disbursement voucher was flagged as <strong style="color:#dc2626;">SUSPICIOUS</strong>:</p>
                            <table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:13px;border:1px solid #fecaca;border-radius:8px;">
                              <tr style="background:#fef2f2;"><td style="padding:10px 14px;color:#64748b;font-weight:bold;width:40%;">Payee</td><td style="padding:10px 14px;font-weight:bold;">'.$payeeAI.'</td></tr>
                              <tr><td style="padding:10px 14px;color:#64748b;font-weight:bold;">Amount</td><td style="padding:10px 14px;color:#dc2626;font-weight:bold;font-size:18px;">&#8369;'.number_format($amount,2).'</td></tr>
                              <tr style="background:#fef2f2;"><td style="padding:10px 14px;color:#64748b;font-weight:bold;">Avg Disbursement</td><td style="padding:10px 14px;">&#8369;'.number_format($avgAI,2).'</td></tr>
                              <tr><td style="padding:10px 14px;color:#64748b;font-weight:bold;">Risk Level</td><td style="padding:10px 14px;"><span style="background:#dc2626;color:#fff;padding:3px 10px;border-radius:999px;font-weight:bold;">'.$riskAI.'x ABOVE AVERAGE</span></td></tr>
                              <tr style="background:#fef2f2;"><td style="padding:10px 14px;color:#64748b;font-weight:bold;">Submitted By</td><td style="padding:10px 14px;">'.$byAI.'</td></tr>
                              <tr><td style="padding:10px 14px;color:#64748b;font-weight:bold;">Purpose</td><td style="padding:10px 14px;">'.$purposeAI.'</td></tr>
                            </table>
                            <p style="color:#b91c1c;font-weight:bold;">&#128683; Do NOT release this voucher until verified by authorized personnel.</p>
                            <div style="text-align:center;margin:20px 0;">
                              <a href="https://civentral.tech/pages/treasury/disbursement.php" style="background:#dc2626;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:bold;">Review Voucher &rarr;</a>
                            </div>
                          </div>
                          <div style="background:#f8fafc;padding:14px;text-align:center;border-top:1px solid #e2e8f0;">
                            <p style="color:#94a3b8;font-size:11px;margin:0;">Civentral AI Anomaly Detection &bull; Caloocan City Treasury</p>
                          </div>
                        </div>';
                        sendSystemEmail(
                            'balcogodwin5@gmail.com',
                            'Head of Treasury',
                            '[AI ALERT] Suspicious Disbursement PHP '.number_format($amount,2).' - Immediate Review Required',
                            $emailBodyAI
                        );
                    }
                }
            } catch (\Throwable $aiEx) {
                error_log('AI anomaly check failed: ' . $aiEx->getMessage());
            }

            $successMsg = 'Voucher submitted.';

        } elseif (($_POST['action'] ?? '') === 'approve_voucher') {
            $treasuryService->updateVoucherStatus((int) $_POST['voucher_id'], 'approved');
            if ($auditService) {
                $auditService->logTransaction([
                    'user_id'    => $_SESSION['user_id'] ?? null,
                    'username'   => $headerUser['full_name'] ?? 'System',
                    'module'     => 'disbursement',
                    'action'     => 'approve',
                    'table_name' => 'tr_disbursements',
                    'record_id'  => $_POST['voucher_id'],
                    'new_values' => json_encode(['status' => 'approved'])
                ]);
            }
            $successMsg = 'Voucher approved. Ready for fund release.';

        } elseif (($_POST['action'] ?? '') === 'reject_voucher') {
            $reason = trim($_POST['rejection_reason'] ?? '');
            if ($reason === '') throw new Exception('Please provide a rejection reason.');
            // Store rejection reason in purpose column with prefix, or use extra column
            $treasuryService->updateVoucherStatus((int) $_POST['voucher_id'], 'rejected', [
                'rejection_reason' => $reason,
            ]);
            if ($auditService) {
                $auditService->logTransaction([
                    'user_id'    => $_SESSION['user_id'] ?? null,
                    'username'   => $headerUser['full_name'] ?? 'System',
                    'module'     => 'disbursement',
                    'action'     => 'reject',
                    'table_name' => 'tr_disbursements',
                    'record_id'  => $_POST['voucher_id'],
                    'new_values' => json_encode(['status' => 'rejected', 'reason' => $reason])
                ]);
            }
            $successMsg = 'Voucher rejected.';

        } elseif (($_POST['action'] ?? '') === 'release_voucher') {
            $treasuryService->releaseVoucher((int) $_POST['voucher_id'], $headerUser['full_name'] ?? 'Treasury Staff');
            
            // Log the transaction
            if ($auditService) {
                $auditService->logTransaction([
                    'user_id' => $_SESSION['user_id'] ?? null,
                    'username' => $headerUser['full_name'] ?? 'System',
                    'module' => 'disbursement',
                    'action' => 'disburse',
                    'table_name' => 'tr_disbursements',
                    'record_id' => $_POST['voucher_id'],
                    'new_values' => json_encode(['status' => 'disbursed'])
                ]);
            }
            
            $successMsg = 'Voucher released and fund debited.';
        }
        header('Location: disbursement.php?ok=1&msg=' . urlencode($successMsg));
        exit;
    } catch (Exception $e) {
        $errorMsg = $e->getMessage();
    }
}
if (isset($_GET['ok']) && isset($_GET['msg'])) {
    $successMsg = $_GET['msg'];
}

try {
    $funds = $treasuryService->getFundCashflowSummary();
    $vouchers = $treasuryService->getAllVouchers();
    $auditService = $auditService ?? null;
} catch (Exception $e) {
    $errorMsg = $errorMsg ?? $e->getMessage();
    $funds = []; $vouchers = [];
}

$basePath = '../../';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
    <main class="flex-1 p-6 md:p-8 w-full space-y-6 overflow-y-auto">

      <!-- Header + Primary Action -->
      <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 border-b border-slate-200/60 pb-5">
        <div class="space-y-1">
          <div class="flex items-center space-x-2 text-xs font-bold uppercase tracking-wider text-slate-400">
            <span>Revenue Collection & Treasury</span>
            <i class="fa-solid fa-chevron-right text-[8px] opacity-60"></i>
            <span class="text-brand-dark">Disbursement</span>
          </div>
          <h1 class="text-2xl font-black text-slate-900 tracking-tight flex items-center gap-2 mt-4">
            <i class="fa-solid fa-money-bill-transfer text-brand-dark"></i>
            Treasury / Disbursement
          </h1>
          <p class="text-xs text-slate-500 max-w-2xl leading-relaxed">
            Review, approve, and release disbursement vouchers against municipal funds.
          </p>
        </div>
        <div class="flex items-center gap-2 shrink-0">
          <button type="button" onclick="openCreateVoucherModal()" class="inline-flex items-center gap-2 px-4 py-2.5 bg-[#176B87] hover:bg-[#12556b] text-white text-xs font-bold tracking-wide rounded-lg shadow-xs transition cursor-pointer">
            <i class="fa-solid fa-plus text-[11px]"></i>
            <span>Create Disbursement Voucher</span>
          </button>
        </div>
      </div>

      <?php if ($errorMsg): ?>
      <div class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-4 text-xs font-medium flex items-start space-x-2">
        <i class="fa-solid fa-circle-exclamation mt-0.5"></i><span><?= htmlspecialchars($errorMsg) ?></span>
      </div>
      <?php endif; ?>
      <?php if ($successMsg): ?>
      <div class="bg-emerald-50 border border-emerald-200 text-emerald-700 rounded-xl p-4 text-xs font-medium flex items-start space-x-2">
        <i class="fa-solid fa-circle-check mt-0.5"></i><span><?= htmlspecialchars($successMsg) ?></span>
      </div>
      <?php endif; ?>
      <?php if (!empty($_GET['imported'])): ?>
      <div class="bg-sky-50 border border-sky-200 text-sky-700 rounded-xl p-4 text-xs font-medium flex items-start space-x-2">
        <i class="fa-solid fa-file-import mt-0.5"></i><span><?= htmlspecialchars($_GET['imported']) ?></span>
      </div>
      <?php endif; ?>

      <!-- Compact Collapsible Fund Position & Cashflow Summary -->
      <?php
        $totalFundBalance = 0.0;
        foreach ($funds as $fItem) {
          $totalFundBalance += (float) ($fItem['balance'] ?? 0);
        }
      ?>
      <div class="bg-white border border-slate-200 rounded-xl shadow-xs overflow-hidden">
        <div class="px-5 py-3 flex flex-wrap items-center justify-between gap-3">
          <div class="flex flex-wrap items-center gap-4 text-xs">
            <div class="flex items-center gap-2">
              <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Fund Position</span>
              <span class="font-mono font-black text-sm text-[#176B87]"><?= $treasuryService->formatPeso($totalFundBalance) ?></span>
              <span class="text-[11px] text-slate-400">(<?= count($funds) ?> funds)</span>
            </div>
          </div>
          <div class="flex items-center gap-3">
            <a href="index.php#fund-ledger-card" class="text-[11px] font-bold text-[#176B87] hover:underline">Full Ledger &rarr;</a>
            <button type="button" onclick="toggleFundCashflowPanel()" class="inline-flex items-center gap-1.5 px-2.5 py-1 text-[11px] font-bold text-slate-600 hover:text-slate-900 bg-slate-50 hover:bg-slate-100 border border-slate-200 rounded-lg transition cursor-pointer">
              <span id="fundCashflowToggleLabel">Show Cashflow</span>
              <i id="fundCashflowChevron" class="fa-solid fa-chevron-down text-[9px] transition-transform duration-200"></i>
            </button>
          </div>
        </div>

        <div id="fundCashflowPanel" class="hidden border-t border-slate-200 p-4 bg-slate-50/50 overflow-hidden" style="transition: max-height 240ms cubic-bezier(0.22, 1, 0.36, 1), opacity 220ms cubic-bezier(0.22, 1, 0.36, 1);">
          <?php if (!empty($funds)): ?>
          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <?php foreach ($funds as $f): ?>
            <div class="border border-slate-200 rounded-lg p-3 bg-white space-y-1.5">
              <div class="flex justify-between items-center gap-2">
                <span class="text-xs font-bold text-slate-700 truncate"><?= htmlspecialchars($f['name']) ?></span>
                <span class="text-[10px] font-mono font-bold px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 border border-slate-200"><?= htmlspecialchars($f['code']) ?></span>
              </div>
              <div class="text-base font-mono font-black text-[#176B87]"><?= $treasuryService->formatPeso($f['balance']) ?></div>
              <div class="flex items-center justify-between pt-1.5 border-t border-slate-100 text-[10px] font-mono">
                <span class="text-emerald-600 font-bold">+<?= $treasuryService->formatPeso($f['money_in'] ?? 0) ?></span>
                <span class="text-rose-600 font-bold">-<?= $treasuryService->formatPeso($f['money_out'] ?? 0) ?></span>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php else: ?>
            <p class="text-xs text-slate-400">No fund data available.</p>
          <?php endif; ?>
        </div>
      </div>

      <!-- Primary Focal Point: Disbursement Vouchers Table -->
      <div class="bg-white border border-slate-200 rounded-xl shadow-xs overflow-hidden">
        <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
          <div>
            <h2 class="text-sm font-extrabold text-slate-800">Disbursement Vouchers</h2>
            <p class="text-[11px] text-slate-400">Approve pending vouchers and release funds to post ledger outflows.</p>
          </div>
          <span class="text-[11px] text-slate-500 font-semibold tabular-nums"><?= count($vouchers) ?> voucher<?= count($vouchers) === 1 ? '' : 's' ?></span>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full text-xs">
            <thead>
              <tr class="text-left text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50 border-b border-slate-200">
                <th class="px-5 py-3 font-bold">DV No.</th>
                <th class="px-5 py-3 font-bold">Payee</th>
                <th class="px-5 py-3 font-bold">Purpose</th>
                <th class="px-5 py-3 font-bold">Fund</th>
                <th class="px-5 py-3 font-bold text-right">Amount</th>
                <th class="px-5 py-3 font-bold">Status</th>
                <th class="px-5 py-3 font-bold text-right">Action</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <?php foreach ($vouchers as $v): ?>
              <?php
                $vstatus = strtolower($v['status']);
                $vId = (int) $v['id'];
                $vDvNo = (string) ($v['dv_number'] ?? $v['voucher_no'] ?? '');
                $vExtRef = (string) ($v['external_reference'] ?? '');
                $vPayee = (string) ($v['payee'] ?? '');
                $vPurpose = (string) ($v['purpose'] ?? '');
                $vDoc = (string) ($v['purpose_document'] ?? '');
                $vFund = strtoupper((string) ($v['fund_code'] ?? ($v['fund_id'] ?? '')));
                $vAmtFormatted = $treasuryService->formatPeso($v['amount']);
                $voucherMetaJson = htmlspecialchars((string) json_encode([
                  'id' => $vId,
                  'dv_number' => $vDvNo,
                  'external_reference' => $vExtRef,
                  'payee' => $vPayee,
                  'purpose' => $vPurpose,
                  'purpose_document' => $vDoc,
                  'fund_code' => $vFund,
                  'amount' => $vAmtFormatted,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES);
              ?>
              <tr class="hover:bg-brand-light/40 transition align-middle">
                <td class="px-5 py-3 font-mono text-slate-700 whitespace-nowrap align-middle">
                  <div class="font-bold"><?= htmlspecialchars($vDvNo) ?></div>
                  <?php if ($vExtRef !== ''): ?>
                  <div class="text-[10px] text-[#176B87] font-semibold"><?= htmlspecialchars($vExtRef) ?></div>
                  <?php endif; ?>
                </td>
                <td class="px-5 py-3 font-semibold text-slate-700 align-middle"><?= htmlspecialchars($vPayee) ?></td>
                <td class="px-5 py-3 text-slate-500 align-middle">
                  <div><?= htmlspecialchars($vPurpose) ?></div>
                  <?php if ($vDoc !== ''): ?>
                    <a href="<?= htmlspecialchars($vDoc) ?>" target="_blank" rel="noopener" class="inline-flex items-center gap-1 px-2 py-0.5 mt-1.5 rounded-sm border border-slate-200 bg-slate-50 hover:bg-slate-100 text-[10px] font-semibold text-[#176B87] transition whitespace-nowrap">
                      <i class="fa-solid fa-paperclip text-[9px]" aria-hidden="true"></i>
                      <span>View attachment</span>
                    </a>
                  <?php endif; ?>
                </td>
                <td class="px-5 py-3 font-mono font-bold text-slate-600 align-middle whitespace-nowrap"><?= htmlspecialchars($vFund) ?></td>
                <td class="px-5 py-3 text-right font-mono font-bold text-slate-800 tabular-nums whitespace-nowrap align-middle"><?= htmlspecialchars($vAmtFormatted) ?></td>
                <td class="px-5 py-3 whitespace-nowrap align-middle">
                  <?php
                    $badgeClass = match($vstatus) {
                      'pending'   => 'bg-amber-50 text-amber-700 border-amber-200',
                      'approved'  => 'bg-sky-50 text-sky-700 border-sky-200',
                      'disbursed' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                      'rejected'  => 'bg-red-50 text-red-700 border-red-200',
                      default     => 'bg-slate-100 text-slate-600 border-slate-200',
                    };
                  ?>
                  <span class="text-[10px] font-bold uppercase tracking-wider px-2.5 py-0.5 border rounded-full <?= $badgeClass ?>"><?= htmlspecialchars($v['status']) ?></span>
                  <?php if ($vstatus === 'rejected' && !empty($v['rejection_reason'])): ?>
                  <p class="text-[10px] text-red-400 mt-1 max-w-[160px] leading-tight" title="<?= htmlspecialchars($v['rejection_reason']) ?>"><?= htmlspecialchars(mb_strimwidth($v['rejection_reason'], 0, 40, '…')) ?></p>
                  <?php endif; ?>
                </td>
                <td class="px-5 py-3 text-right whitespace-nowrap align-middle">
                  <?php if ($vstatus === 'pending'): ?>
                  <div class="inline-flex items-center justify-end gap-1.5 whitespace-nowrap">
                    <button type="button" data-voucher="<?= $voucherMetaJson ?>" onclick="openVoucherActionModal('approve', this)" title="Approve Voucher" class="h-7 px-2.5 inline-flex items-center gap-1 rounded-sm border border-[#176B87] bg-[#176B87] hover:bg-[#12556b] text-white text-[11px] font-semibold transition cursor-pointer whitespace-nowrap">
                      <i class="fa-solid fa-check text-[10px]" aria-hidden="true"></i><span>Approve</span>
                    </button>
                    <button type="button" data-voucher="<?= $voucherMetaJson ?>" onclick="openVoucherActionModal('reject', this)" title="Reject Voucher" class="h-7 px-2.5 inline-flex items-center gap-1 rounded-sm border border-slate-300 bg-white hover:bg-rose-50 hover:border-rose-300 text-rose-600 text-[11px] font-semibold transition cursor-pointer whitespace-nowrap">
                      <i class="fa-solid fa-xmark text-[10px]" aria-hidden="true"></i><span>Reject</span>
                    </button>
                  </div>
                  <?php elseif ($vstatus === 'approved'): ?>
                  <div class="inline-flex items-center justify-end gap-1.5 whitespace-nowrap">
                    <button type="button" data-voucher="<?= $voucherMetaJson ?>" onclick="openVoucherActionModal('release', this)" title="Release Funds" class="h-7 px-2.5 inline-flex items-center gap-1 rounded-sm border border-[#176B87] bg-[#176B87] hover:bg-[#12556b] text-white text-[11px] font-semibold transition cursor-pointer whitespace-nowrap">
                      <i class="fa-solid fa-paper-plane text-[10px]" aria-hidden="true"></i><span>Release</span>
                    </button>
                    <button type="button" data-voucher="<?= $voucherMetaJson ?>" onclick="openVoucherActionModal('reject', this)" title="Reject Voucher" class="h-7 px-2.5 inline-flex items-center gap-1 rounded-sm border border-slate-300 bg-white hover:bg-rose-50 hover:border-rose-300 text-rose-600 text-[11px] font-semibold transition cursor-pointer whitespace-nowrap">
                      <i class="fa-solid fa-xmark text-[10px]" aria-hidden="true"></i><span>Reject</span>
                    </button>
                  </div>
                  <?php elseif ($vstatus === 'disbursed'): ?>
                  <span class="inline-flex items-center px-2.5 py-1 rounded-sm border border-slate-200 bg-slate-50 text-[10px] font-semibold text-slate-500 whitespace-nowrap">Released<?= $v['disbursement_date'] ? ' · ' . date('M j, Y', strtotime($v['disbursement_date'])) : '' ?></span>
                  <?php elseif ($vstatus === 'rejected'): ?>
                  <span class="inline-flex items-center px-2.5 py-1 rounded-sm border border-slate-200 bg-slate-50 text-[10px] font-semibold text-slate-500 whitespace-nowrap" <?= !empty($v['rejection_reason']) ? 'title="' . htmlspecialchars($v['rejection_reason']) . '"' : '' ?>>Closed · Rejected</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php if (empty($vouchers)): ?>
              <tr><td colspan="7" class="px-5 py-10 text-center text-slate-400">No vouchers yet.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </main>

    <!-- Create Disbursement Voucher Modal -->
    <div id="createVoucherModal" class="fixed inset-0 z-[110] hidden items-center justify-center bg-slate-950/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="createVoucherTitle">
      <div class="w-full max-w-lg rounded-2xl border border-slate-200 bg-white shadow-2xl overflow-hidden">
        <div class="flex items-center justify-between gap-4 border-b border-slate-200 px-6 py-4">
          <div>
            <p class="text-[10px] font-extrabold uppercase tracking-widest text-[#176B87]">Treasury Disbursement</p>
            <h3 id="createVoucherTitle" class="mt-0.5 text-base font-black text-slate-900">Create Disbursement Voucher</h3>
          </div>
          <button type="button" onclick="closeCreateVoucherModal()" class="text-slate-400 hover:text-slate-700 cursor-pointer" aria-label="Close modal">
            <i class="fa-solid fa-xmark text-lg"></i>
          </button>
        </div>

        <form method="post" enctype="multipart/form-data" id="createVoucherForm" class="p-6 space-y-4">
          <input type="hidden" name="action" value="create_voucher">

          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-gray-600">Payee <span class="text-red-500">*</span></label>
            <input type="text" name="payee" id="createVoucherPayee" required placeholder="e.g. ABC Construction Supply"
              class="w-full px-3.5 py-2 bg-white border border-slate-300 rounded-lg text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:border-[#176B87] transition">
          </div>

          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-gray-600">Purpose</label>
            <textarea name="purpose" rows="3" placeholder="e.g. Barangay road repair, materials"
              class="w-full px-3.5 py-2 bg-white border border-slate-300 rounded-lg text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:border-[#176B87] transition"></textarea>
            <p class="text-[11px] text-slate-400">Type the purpose, or attach a supporting purpose document below.</p>
          </div>

          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-gray-600">Purpose document <span class="font-normal text-slate-400">(optional)</span></label>
            <input type="file" name="purpose_document" id="purposeDocumentInput" accept=".pdf,.xlsx,.xls,.csv,.doc,.docx,.jpg,.jpeg,.png"
              class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs text-slate-600 focus:outline-none focus:border-[#176B87] transition">
            <div id="purposeDocPreview" class="hidden items-center justify-between gap-2 px-3 py-1.5 bg-slate-50 border border-slate-200 rounded-lg text-[11px] text-slate-700">
              <span id="purposeDocFilename" class="truncate font-medium"></span>
              <button type="button" id="btnClearPurposeDoc" onclick="clearPurposeDocument()" class="text-rose-600 hover:underline font-bold shrink-0 cursor-pointer whitespace-nowrap">Clear</button>
            </div>
            <p class="text-[11px] text-slate-400">PDF, XLSX, XLS, CSV, DOC, DOCX, JPG, or PNG up to 10 MB.</p>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div class="space-y-1.5">
              <label class="text-xs font-semibold text-gray-600">Fund source</label>
              <select name="fund_id" class="w-full px-3.5 py-2 bg-white border border-slate-300 rounded-lg text-sm text-slate-800 focus:outline-none focus:border-[#176B87] transition">
                <?php foreach ($funds as $f): ?>
                  <option value="<?= htmlspecialchars($f['code']) ?>"><?= htmlspecialchars($f['name']) ?> (<?= htmlspecialchars($f['code']) ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="space-y-1.5">
              <label class="text-xs font-semibold text-gray-600">Amount (₱) <span class="text-red-500">*</span></label>
              <input type="number" name="amount" min="1" step="0.01" required placeholder="0.00"
                class="w-full px-3.5 py-2 bg-white border border-slate-300 rounded-lg text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:border-[#176B87] transition font-mono">
            </div>
          </div>

          <div class="flex items-center justify-between gap-3 pt-2 border-t border-slate-200">
            <span class="text-[11px] text-slate-400">Starts as <strong>Pending</strong> until approved &amp; released.</span>
            <div class="flex items-center gap-2 shrink-0">
              <button type="button" onclick="closeCreateVoucherModal()" class="px-4 py-2 text-xs font-bold text-slate-700 bg-white hover:bg-slate-50 border border-slate-300 rounded-lg transition cursor-pointer whitespace-nowrap">Cancel</button>
              <button type="submit" id="btnSubmitCreateVoucher" class="px-4 py-2 bg-[#176B87] hover:bg-[#12556b] disabled:opacity-60 disabled:cursor-not-allowed text-white font-bold rounded-lg text-xs transition shadow-xs cursor-pointer whitespace-nowrap inline-flex items-center gap-1.5">Submit Voucher</button>
            </div>
          </div>
        </form>
      </div>
    </div>

    <!-- Unified Voucher Action Confirmation Modal (Approve / Reject / Release) -->
    <div id="voucherActionModal" class="fixed inset-0 z-[110] hidden items-center justify-center bg-slate-950/60 p-4 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="vaModalTitle">
      <div class="w-full max-w-lg rounded-md border border-slate-200 bg-white shadow-2xl overflow-hidden">
        <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-5 py-4 bg-slate-50/70">
          <div>
            <p id="vaModalEyebrow" class="text-[10px] font-extrabold uppercase tracking-widest text-[#176B87]">Treasury Action</p>
            <h3 id="vaModalTitle" class="mt-0.5 text-base font-black text-slate-900">Confirm Voucher Action</h3>
          </div>
          <button type="button" onclick="closeVoucherActionModal()" class="text-slate-400 hover:text-slate-700 cursor-pointer" aria-label="Close modal">
            <i class="fa-solid fa-xmark text-lg" aria-hidden="true"></i>
          </button>
        </div>

        <form method="post" id="voucherActionForm" class="p-5 space-y-4">
          <input type="hidden" name="action" id="vaActionInput" value="">
          <input type="hidden" name="voucher_id" id="vaVoucherIdInput" value="">

          <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 text-xs">
            <div class="rounded-sm border border-slate-200 bg-slate-50/70 p-2.5 min-w-0">
              <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">DV No.</div>
              <div id="vaDvNo" class="font-mono font-bold text-slate-900 truncate mt-0.5">--</div>
            </div>
            <div class="rounded-sm border border-slate-200 bg-slate-50/70 p-2.5 min-w-0">
              <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">External Ref</div>
              <div id="vaExtRef" class="font-mono font-semibold text-[#176B87] truncate mt-0.5">--</div>
            </div>
            <div class="rounded-sm border border-slate-200 bg-slate-50/70 p-2.5 min-w-0">
              <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Fund</div>
              <div id="vaFund" class="font-mono font-bold text-slate-800 truncate mt-0.5">--</div>
            </div>
            <div class="rounded-sm border border-slate-200 bg-slate-50/70 p-2.5 min-w-0">
              <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Amount</div>
              <div id="vaAmount" class="font-mono font-bold text-slate-900 tabular-nums truncate mt-0.5">₱0.00</div>
            </div>
          </div>

          <div class="rounded-sm border border-slate-200 bg-white p-3 text-xs space-y-1.5">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Purpose &amp; Attachment</span>
              <span id="vaAttachmentWrap" class="text-[11px]"></span>
            </div>
            <div id="vaPayee" class="font-semibold text-slate-800"></div>
            <div id="vaPurpose" class="text-slate-600 leading-relaxed"></div>
          </div>

          <div id="vaLedgerNotice" class="hidden rounded-sm border px-3.5 py-2.5 text-xs flex items-start gap-2">
            <i id="vaNoticeIcon" class="fa-solid fa-circle-info mt-0.5 shrink-0" aria-hidden="true"></i>
            <span id="vaNoticeText"></span>
          </div>

          <div id="vaReasonWrap" class="hidden space-y-1.5">
            <label for="vaReasonInput" class="block text-xs font-bold text-slate-700">Remarks / Rejection Reason <span class="text-red-500">*</span></label>
            <textarea name="rejection_reason" id="vaReasonInput" rows="3" placeholder="Enter concise reason for rejecting this voucher..."
              class="w-full rounded-sm border border-slate-300 px-3 py-2 text-xs text-slate-900 focus:border-rose-400 focus:outline-none focus:ring-2 focus:ring-rose-100 resize-none"></textarea>
          </div>

          <div class="flex items-center justify-end gap-2 pt-2 border-t border-slate-200">
            <button type="button" onclick="closeVoucherActionModal()" class="px-4 py-2 text-xs font-semibold rounded-sm border border-slate-300 bg-white hover:bg-slate-50 text-slate-700 transition cursor-pointer whitespace-nowrap">Cancel</button>
            <button type="submit" id="vaSubmitBtn" class="px-4 py-2 text-xs font-bold rounded-sm bg-[#176B87] hover:bg-[#12556b] disabled:opacity-60 disabled:cursor-not-allowed text-white transition cursor-pointer whitespace-nowrap inline-flex items-center gap-1.5">Confirm</button>
          </div>
        </form>
      </div>
    </div>
    <script>
      function clearPurposeDocument() {
        const input = document.getElementById('purposeDocumentInput');
        const preview = document.getElementById('purposeDocPreview');
        const nameEl = document.getElementById('purposeDocFilename');
        if (input) input.value = '';
        if (nameEl) nameEl.textContent = '';
        if (preview) {
          preview.classList.add('hidden');
          preview.classList.remove('flex');
        }
      }
      document.getElementById('purposeDocumentInput')?.addEventListener('change', function () {
        const preview = document.getElementById('purposeDocPreview');
        const nameEl = document.getElementById('purposeDocFilename');
        const file = this.files && this.files[0];
        if (!file) {
          clearPurposeDocument();
          return;
        }
        if (nameEl) nameEl.textContent = file.name;
        if (preview) {
          preview.classList.remove('hidden');
          preview.classList.add('flex');
        }
      });
      document.getElementById('createVoucherForm')?.addEventListener('submit', function () {
        const btn = document.getElementById('btnSubmitCreateVoucher');
        if (btn) {
          btn.disabled = true;
          btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i><span>Submitting...</span>';
        }
      });
      function openCreateVoucherModal() {
        const m = document.getElementById('createVoucherModal');
        if (!m || !m.classList) return;
        m.classList.remove('hidden', 'opacity-0', 'pointer-events-none');
        m.classList.add('flex');
        const payeeEl = document.getElementById('createVoucherPayee');
        if (payeeEl) payeeEl.focus();
      }
      function closeCreateVoucherModal() {
        const m = document.getElementById('createVoucherModal');
        if (!m || !m.classList || m.classList.contains('hidden')) return;
        m.classList.add('hidden');
        m.classList.remove('flex');
      }
      function toggleFundCashflowPanel() {
        const panel = document.getElementById('fundCashflowPanel');
        const label = document.getElementById('fundCashflowToggleLabel');
        const chevron = document.getElementById('fundCashflowChevron');
        if (!panel) return;

        const reduced = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const isCurrentlyHidden = panel.classList.contains('hidden') || panel.dataset.panelState === 'closed';

        if (isCurrentlyHidden) {
          if (label) label.textContent = 'Hide Cashflow';
          if (chevron) chevron.classList.add('rotate-180');
          if (reduced) {
            panel.classList.remove('hidden');
            return;
          }
          panel.dataset.panelState = 'open';
          panel.classList.remove('hidden');
          panel.style.maxHeight = '0px';
          panel.style.opacity = '0';
          void panel.offsetHeight;
          panel.style.maxHeight = panel.scrollHeight + 'px';
          panel.style.opacity = '1';
          const onOpenEnd = (e) => {
            if (e.propertyName !== 'max-height') return;
            panel.removeEventListener('transitionend', onOpenEnd);
            if (panel.dataset.panelState === 'open') panel.style.maxHeight = 'none';
          };
          panel.addEventListener('transitionend', onOpenEnd);
        } else {
          if (label) label.textContent = 'Show Cashflow';
          if (chevron) chevron.classList.remove('rotate-180');
          if (reduced) {
            panel.classList.add('hidden');
            return;
          }
          panel.dataset.panelState = 'closed';
          panel.style.maxHeight = panel.scrollHeight + 'px';
          panel.style.opacity = '1';
          void panel.offsetHeight;
          panel.style.maxHeight = '0px';
          panel.style.opacity = '0';
          const onCloseEnd = (e) => {
            if (e.propertyName !== 'max-height') return;
            panel.removeEventListener('transitionend', onCloseEnd);
            if (panel.dataset.panelState === 'closed') {
              panel.classList.add('hidden');
              panel.style.maxHeight = '';
              panel.style.opacity = '';
            }
          };
          panel.addEventListener('transitionend', onCloseEnd);
        }
      }
      function openVoucherActionModal(mode, btnEl) {
        const m = document.getElementById('voucherActionModal');
        if (!m || !btnEl) return;
        let data = {};
        try {
          data = JSON.parse(btnEl.getAttribute('data-voucher') || '{}');
        } catch (e) {
          return;
        }

        const actionMap = {
          approve: {
            action: 'approve_voucher',
            eyebrow: 'Treasury Approval',
            title: 'Approve Disbursement Voucher',
            noticeCls: 'border-sky-200 bg-sky-50/70 text-sky-900',
            iconCls: 'fa-solid fa-circle-info text-[#176B87]',
            notice: 'Approving marks this voucher ready for fund release. No fund balance is debited until Release is confirmed.',
            btnText: 'Approve Voucher',
            btnCls: 'bg-[#176B87] hover:bg-[#12556b] text-white',
            requireReason: false
          },
          release: {
            action: 'release_voucher',
            eyebrow: 'Fund Release & Ledger Posting',
            title: 'Release Funds & Debit Ledger',
            noticeCls: 'border-amber-200 bg-amber-50/80 text-amber-900',
            iconCls: 'fa-solid fa-triangle-exclamation text-amber-600',
            notice: 'Confirming release will immediately debit ' + (data.amount || '₱0.00') + ' from ' + (data.fund_code || 'EDU') + ' and post an immutable outflow to tr_fund_ledger.',
            btnText: 'Confirm & Release Funds',
            btnCls: 'bg-[#176B87] hover:bg-[#12556b] text-white',
            requireReason: false
          },
          reject: {
            action: 'reject_voucher',
            eyebrow: 'Action Required',
            title: 'Reject Disbursement Voucher',
            noticeCls: 'border-rose-200 bg-rose-50/80 text-rose-900',
            iconCls: 'fa-solid fa-circle-exclamation text-rose-600',
            notice: 'Rejecting closes this voucher permanently without debiting the fund ledger.',
            btnText: 'Confirm Rejection',
            btnCls: 'bg-rose-600 hover:bg-rose-700 text-white',
            requireReason: true
          }
        };

        const cfg = actionMap[mode] || actionMap.approve;
        document.getElementById('vaActionInput').value = cfg.action;
        document.getElementById('vaVoucherIdInput').value = data.id || '';
        document.getElementById('vaModalEyebrow').textContent = cfg.eyebrow;
        document.getElementById('vaModalTitle').textContent = cfg.title;
        document.getElementById('vaDvNo').textContent = data.dv_number || '--';
        document.getElementById('vaExtRef').textContent = data.external_reference || '—';
        document.getElementById('vaFund').textContent = data.fund_code || 'EDU';
        document.getElementById('vaAmount').textContent = data.amount || '₱0.00';
        document.getElementById('vaPayee').textContent = data.payee || '--';
        document.getElementById('vaPurpose').textContent = data.purpose || '--';

        const attWrap = document.getElementById('vaAttachmentWrap');
        if (attWrap) {
          attWrap.innerHTML = '';
          if (data.purpose_document) {
            const link = document.createElement('a');
            link.href = data.purpose_document;
            link.target = '_blank';
            link.rel = 'noopener';
            link.className = 'inline-flex items-center gap-1 px-2 py-0.5 rounded-sm border border-slate-200 bg-slate-50 hover:bg-slate-100 text-[10px] font-semibold text-[#176B87] whitespace-nowrap';
            link.innerHTML = '<i class="fa-solid fa-paperclip text-[9px]" aria-hidden="true"></i><span>Attached</span>';
            attWrap.appendChild(link);
          } else {
            attWrap.innerHTML = '<span class="text-[10px] text-slate-400">No attachment</span>';
          }
        }

        const noticeBox = document.getElementById('vaLedgerNotice');
        const noticeIcon = document.getElementById('vaNoticeIcon');
        const noticeText = document.getElementById('vaNoticeText');
        noticeBox.className = 'rounded-sm border px-3.5 py-2.5 text-xs flex items-start gap-2 ' + cfg.noticeCls;
        noticeIcon.className = cfg.iconCls + ' mt-0.5 shrink-0';
        noticeText.textContent = cfg.notice;

        const reasonWrap = document.getElementById('vaReasonWrap');
        const reasonInput = document.getElementById('vaReasonInput');
        reasonWrap.classList.toggle('hidden', !cfg.requireReason);
        reasonInput.required = !!cfg.requireReason;
        reasonInput.value = '';

        const submitBtn = document.getElementById('vaSubmitBtn');
        submitBtn.disabled = false;
        submitBtn.className = 'px-4 py-2 text-xs font-bold rounded-sm disabled:opacity-60 disabled:cursor-not-allowed transition cursor-pointer whitespace-nowrap inline-flex items-center gap-1.5 ' + cfg.btnCls;
        submitBtn.textContent = cfg.btnText;

        m.classList.remove('hidden', 'opacity-0', 'pointer-events-none');
        m.classList.add('flex');
        if (cfg.requireReason) reasonInput.focus();
      }
      function closeVoucherActionModal() {
        const m = document.getElementById('voucherActionModal');
        if (!m || !m.classList || m.classList.contains('hidden')) return;
        m.classList.add('hidden');
        m.classList.remove('flex');
      }
      document.getElementById('voucherActionForm')?.addEventListener('submit', function (e) {
        const btn = document.getElementById('vaSubmitBtn');
        if (btn && btn.disabled) {
          e.preventDefault();
          return;
        }
        if (btn) {
          btn.disabled = true;
          btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i><span>Processing...</span>';
        }
      });
      ['createVoucherModal', 'voucherActionModal'].forEach(function (modalId) {
        const modalEl = document.getElementById(modalId);
        if (!modalEl) return;
        modalEl.addEventListener('click', function (e) {
          if (e.target === modalEl) {
            if (modalId === 'createVoucherModal') closeCreateVoucherModal();
            else closeVoucherActionModal();
          }
        });
      });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
          closeCreateVoucherModal();
          closeVoucherActionModal();
        }
      });
    </script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>