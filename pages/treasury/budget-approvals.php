<?php
require_once __DIR__ . '/../../src/bootstrap.php';

// Auth check
if (empty($_SESSION['user_id']) && empty($_SESSION['employee_id'])) {
    header('Location: ../../login.php');
    exit;
}

$pageTitle = 'Budget Approvals';
$activePage = 'budget-approvals';
$errorMsg = null;
$successMsg = null;

// Permission Check: Only Superadmin or users with 'budget' or 'approval' resource access can view this page
$isSuperAdmin = !empty($headerUser['is_superadmin']) || !empty($headerUser['is_global_access']);
$userGrantedRes = $headerUser['granted_resources'] ?? [];

$hasResourceAccess = function($keywords) use ($isSuperAdmin, $userGrantedRes) {
    if ($isSuperAdmin) return true;
    if (empty($userGrantedRes)) return false;
    if (is_string($keywords)) $keywords = [$keywords];
    foreach ($userGrantedRes as $resName) {
        $resLower = strtolower($resName);
        foreach ($keywords as $kw) {
            if (strpos($resLower, strtolower($kw)) !== false) return true;
        }
    }
    return false;
};

if (!$hasResourceAccess(['budget', 'approval', 'treasury'])) {
    header('Location: index.php?error=Unauthorized+Access');
    exit;
}

// Handle approve/reject actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    try {
        if ($_POST['action'] === 'approve') {
            $request = $treasuryService->approveBudgetRequest((int)$_POST['request_id'], $headerUser['full_name'] ?? 'Treasury Admin');
            $successMsg = 'Budget request approved successfully!';
            
            // Log the transaction
            if ($auditService) {
                $auditService->logTransaction([
                    'user_id' => $_SESSION['user_id'] ?? null,
                    'username' => $headerUser['full_name'] ?? 'System',
                    'module' => 'budget',
                    'action' => 'approve',
                    'table_name' => 'tr_budget_requests',
                    'record_id' => $_POST['request_id'],
                    'new_values' => json_encode(['status' => 'approved', 'approved_by' => $headerUser['full_name']])
                ]);
            }
        } elseif ($_POST['action'] === 'reject') {
            $treasuryService->updateBudgetRequestStatus((int)$_POST['request_id'], 'Rejected', [
                'rejection_reason' => trim($_POST['justification'] ?? '')
            ]);
            $successMsg = 'Budget request rejected.';
            
            // Log the transaction
            if ($auditService) {
                $auditService->logTransaction([
                    'user_id' => $_SESSION['user_id'] ?? null,
                    'username' => $headerUser['full_name'] ?? 'System',
                    'module' => 'budget',
                    'action' => 'reject',
                    'table_name' => 'tr_budget_requests',
                    'record_id' => $_POST['request_id'],
                    'new_values' => json_encode(['status' => 'rejected', 'rejection_reason' => trim($_POST['justification'] ?? '')])
                ]);
            }
        } elseif ($_POST['action'] === 'release') {
            $releasedRequest = $treasuryService->releaseBudget((int)$_POST['request_id'], $headerUser['full_name'] ?? 'Treasury Admin');
            $isVoucherCeiling = $treasuryService->isVoucherCeilingRequest($releasedRequest);
            $successMsg = $isVoucherCeiling
                ? 'Budget ceiling marked released (EDU balance is not debited here; cash leaves EDU strictly per Disbursement Voucher).'
                : 'Budget released successfully!';
            
            // Log the transaction
            if ($auditService) {
                $auditService->logTransaction([
                    'user_id' => $_SESSION['user_id'] ?? null,
                    'username' => $headerUser['full_name'] ?? 'System',
                    'module' => 'budget',
                    'action' => 'disburse',
                    'table_name' => 'tr_budget_requests',
                    'record_id' => $_POST['request_id'],
                    'new_values' => json_encode(['status' => 'released'])
                ]);
            }
        } elseif ($_POST['action'] === 'resend_callback') {
            $req = $treasuryService->getBudgetRequestById((int)$_POST['request_id']);
            $event = 'budget.' . str_replace(' ', '_', strtolower((string)($req['status'] ?? 'pending')));
            $delivery = $treasuryService->notifyBudgetRequester($req, $event);
            if ($delivery['delivered']) {
                $successMsg = 'Decision re-sent to the requesting module.';
            } else {
                $errorMsg = 'Could not notify the requesting module: ' . ($delivery['reason'] ?? 'unknown error');
            }
        }
    } catch (Exception $e) {
        $errorMsg = $e->getMessage();
    }
}

try {
    $budgetRequests = $treasuryService->getAllBudgetRequests();
    $auditService = $auditService ?? null;
} catch (Exception $e) {
    $errorMsg = $errorMsg ?? $e->getMessage();
    $budgetRequests = [];
    $auditService = null;
}

$basePath = '../../';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
    <main class="flex-1 p-6 md:p-8 w-full space-y-6 overflow-y-auto">

      <!-- Breadcrumb -->
      <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 border-b border-slate-200/60 pb-5">
        <div class="space-y-1">
          <div class="flex items-center space-x-2 text-xs font-bold uppercase tracking-wider text-slate-400">
            <span>Budget Management</span>
            <i class="fa-solid fa-chevron-right text-[8px] opacity-60"></i>
            <span class="text-brand-dark">Approvals</span>
          </div>
          <h1 class="text-2xl font-black text-slate-900 tracking-tight flex items-center gap-2 mt-4">
            <i class="fa-solid fa-check-double text-brand-dark"></i>
            Budget Approvals
          </h1>
          <p class="text-xs text-slate-500 max-w-2xl leading-relaxed">
            Review, approve, and reject departmental budget requests.
          </p>
        </div>
      </div>

      <?php if ($errorMsg): ?>
      <div class="bg-red-50 border border-red-200 text-red-700 rounded-2xl p-4 text-xs font-medium flex items-start space-x-2">
        <i class="fa-solid fa-circle-exclamation mt-0.5"></i><span><?= htmlspecialchars($errorMsg) ?></span>
      </div>
      <?php endif; ?>

      <?php if ($successMsg): ?>
      <div class="bg-emerald-50 border border-emerald-200 text-emerald-700 rounded-2xl p-4 text-xs font-medium flex items-start space-x-2">
        <i class="fa-solid fa-circle-check mt-0.5"></i><span><?= htmlspecialchars($successMsg) ?></span>
      </div>
      <?php endif; ?>

      <!-- Budget Requests Table -->
      <div class="bg-white border border-slate-200/80 rounded-2xl shadow-sm overflow-hidden">
        <div class="p-5 md:p-6 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
          <div>
            <div class="flex items-center gap-2">
              <div class="h-8 w-8 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center">
                <i class="fa-solid fa-file-circle-check text-sm"></i>
              </div>
              <h2 class="text-sm font-extrabold text-slate-800">Budget Requests</h2>
            </div>
            <p class="text-[11px] text-slate-400 mt-2">Review, approve, or reject submitted department requests.</p>
          </div>
          <span class="inline-flex items-center gap-1.5 self-start sm:self-auto bg-amber-50 text-amber-700 text-[11px] font-bold px-3 py-1.5 rounded-full">
            <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>
            <?= count(array_filter($budgetRequests, fn($r) => strtolower((string) ($r['status'] ?? '')) === 'pending')) ?> pending
          </span>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full text-xs">
            <thead>
              <tr class="text-left text-[10px] uppercase tracking-wider text-slate-400 bg-slate-50">
                <th class="px-5 py-3 font-bold">Request No.</th>
                <th class="px-5 py-3 font-bold">Department</th>
                <th class="px-5 py-3 font-bold">Project</th>
                <th class="px-5 py-3 font-bold">Amount</th>
                <th class="px-5 py-3 font-bold">Justification</th>
                <th class="px-5 py-3 font-bold">Status</th>
                <th class="px-5 py-3 font-bold">Actions</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <?php foreach ($budgetRequests as $request): ?>
              <?php
                $status = strtolower((string) ($request['status'] ?? ''));
                $isVoucherCeiling = $treasuryService->isVoucherCeilingRequest($request);
              ?>
              <tr class="hover:bg-slate-50 transition-colors">
                <td class="px-5 py-4 font-mono text-[11px] font-semibold text-slate-500 whitespace-nowrap"><?= htmlspecialchars($request['request_number'] ?? $request['request_no'] ?? '') ?></td>
                <td class="px-5 py-4 font-semibold text-slate-700 whitespace-nowrap"><?= htmlspecialchars($request['department_name']) ?></td>
                <td class="px-5 py-4 text-slate-600 max-w-[220px] truncate" title="<?= htmlspecialchars($request['project_title'] ?? $request['description'] ?? '') ?>">
                  <?= htmlspecialchars($request['project_title'] ?? $request['description'] ?? '') ?>
                  <?php if (!empty($request['supporting_document'])): ?>
                    <a href="uploads/budget/<?= htmlspecialchars($request['supporting_document']) ?>" target="_blank" class="block text-[10px] text-brand-dark font-bold hover:underline mt-1"><i class="fa-solid fa-paperclip mr-1"></i>View attachment</a>
                  <?php endif; ?>
                </td>
                <td class="px-5 py-4 font-mono font-bold text-slate-800 whitespace-nowrap"><?= $treasuryService->formatPeso($request['requested_amount']) ?></td>
                <td class="px-5 py-4 text-slate-500 max-w-[220px] truncate" title="<?= htmlspecialchars($request['justification'] ?? '-') ?>"><?= htmlspecialchars($request['justification'] ?? '-') ?></td>
                <td class="px-5 py-3">
                  <span class="px-2 py-1 rounded-full text-[10px] font-bold uppercase
                      <?= $status === 'approved' ? 'bg-emerald-100 text-emerald-700' : 
                        ($status === 'pending' ? 'bg-amber-100 text-amber-700' : 
                        ($status === 'released' ? 'bg-teal-100 text-teal-700' : 
                        ($status === 'rejected' ? 'bg-red-100 text-red-700' : 'bg-slate-100 text-slate-700'))) ?>">
                    <?= htmlspecialchars($request['status']) ?>
                  </span>
                  <?php if (!empty($request['callback_url'])): ?>
                    <?php
                      $cb = strtolower((string)($request['callback_status'] ?? 'waiting'));
                      $cbClass = $cb === 'delivered' ? 'text-emerald-600' : ($cb === 'failed' ? 'text-red-600' : 'text-slate-400');
                      $cbIcon  = $cb === 'delivered' ? 'fa-circle-check' : ($cb === 'failed' ? 'fa-triangle-exclamation' : 'fa-clock');
                      $cbLabel = $cb === 'delivered' ? 'Module notified' : ($cb === 'failed' ? 'Notify failed' : 'Awaiting decision');
                      $cbHost  = parse_url($request['callback_url'], PHP_URL_HOST) ?: $request['callback_url'];
                    ?>
                    <div class="mt-1.5 flex items-center gap-1 text-[10px] font-semibold <?= $cbClass ?>"
                         title="<?= htmlspecialchars($cbHost . (!empty($request['callback_attempted_at']) ? ' · ' . $request['callback_attempted_at'] : '') . (!empty($request['callback_response']) ? "\n" . $request['callback_response'] : '')) ?>">
                      <i class="fa-solid <?= $cbIcon ?>"></i> <?= $cbLabel ?>
                    </div>
                    <?php if ($status !== 'pending'): ?>
                      <form method="post" class="mt-1">
                        <input type="hidden" name="action" value="resend_callback">
                        <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                        <button type="submit" class="text-[10px] font-bold text-brand-dark hover:underline"><i class="fa-solid fa-rotate-right mr-1"></i>Resend</button>
                      </form>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
                <td class="px-5 py-4 min-w-[260px]">
                  <div class="flex flex-wrap items-center gap-2">
                  <a href="download-budget-request.php?id=<?= (int) $request['id'] ?>" download title="Download request document" class="inline-flex items-center justify-center gap-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold px-3 py-2 rounded-lg text-[11px] transition">
                    <i class="fa-solid fa-download"></i> Document
                  </a>
                  <?php
                    $confirmRef  = htmlspecialchars($request['request_number'] ?? $request['request_no'] ?? '', ENT_QUOTES);
                    $confirmDept = htmlspecialchars($request['department_name'] ?? '', ENT_QUOTES);
                    $confirmAmt  = htmlspecialchars($treasuryService->formatPeso($request['requested_amount']), ENT_QUOTES);
                    $confirmFund = htmlspecialchars($request['fund_code'] ?? 'GF', ENT_QUOTES);
                    $releaseConfirmMsg = $isVoucherCeiling
                      ? "Mark voucher-ceiling request {$confirmRef} for {$confirmDept} ({$confirmAmt}) as released?&#10;&#10;Note: {$confirmFund} fund balance will NOT be debited here. Cash leaves {$confirmFund} strictly per Disbursement Voucher (DV-*)."
                      : "Release {$confirmAmt} to {$confirmDept} ({$confirmRef})?&#10;&#10;This will deduct the amount from the {$confirmFund} fund balance and cannot be undone.";
                    $releaseConfirmTitle = $isVoucherCeiling ? 'Mark voucher ceiling released' : 'Release funds';
                    $releaseConfirmOk = $isVoucherCeiling ? 'Yes, mark released' : 'Yes, release funds';
                    $releaseConfirmVariant = $isVoucherCeiling ? 'success' : 'danger';
                  ?>
                  <?php if ($status === 'pending'): ?>
                      <form method="post" class="inline"
                        data-confirm="Approve <?= $confirmRef ?> for <?= $confirmDept ?>?&#10;&#10;Amount: <?= $confirmAmt ?>&#10;Fund: <?= $confirmFund ?><?= $isVoucherCeiling ? ' (Voucher Ceiling — debited per DV)' : '' ?>&#10;&#10;The requesting module will be notified of this decision."
                        data-confirm-title="Approve budget request" data-confirm-ok="Yes, approve" data-confirm-variant="success">
                        <input type="hidden" name="action" value="approve">
                        <input type="hidden" name="request_id" value="<?= $request['id'] ?>">
                        <button type="submit" class="inline-flex items-center gap-1.5 bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-3 py-2 rounded-lg text-[11px] transition"><i class="fa-solid fa-check"></i> Approve</button>
                      </form>
                      <button onclick="showRejectModal(<?= $request['id'] ?>, '<?= htmlspecialchars($request['request_number'] ?? $request['request_no'] ?? '') ?>')" class="inline-flex items-center gap-1.5 bg-white hover:bg-red-50 text-red-600 border border-red-200 font-bold px-3 py-2 rounded-lg text-[11px] transition"><i class="fa-solid fa-xmark"></i> Reject</button>
                  <?php elseif ($status === 'approved'): ?>
                    <form method="post" class="inline"
                      data-confirm="<?= $releaseConfirmMsg ?>"
                      data-confirm-title="<?= $releaseConfirmTitle ?>" data-confirm-ok="<?= $releaseConfirmOk ?>" data-confirm-variant="<?= $releaseConfirmVariant ?>">
                      <input type="hidden" name="action" value="release">
                      <input type="hidden" name="request_id" value="<?= $request['id'] ?>">
                      <button type="submit" class="inline-flex items-center gap-1.5 bg-teal-600 hover:bg-teal-700 text-white font-bold px-3 py-2 rounded-lg text-[11px] transition"><i class="fa-solid fa-paper-plane"></i> <?= $isVoucherCeiling ? 'Mark Released (No Debit)' : 'Release' ?></button>
                    </form>
                  <?php else: ?>
                    <span class="text-slate-400 text-[11px]">No further action</span>
                  <?php endif; ?>
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php if (empty($budgetRequests)): ?>
              <tr><td colspan="8" class="px-5 py-10 text-center text-slate-400">No budget requests yet.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
      <!-- Transaction History -->
      <?php 
      $module = 'budget';
      $limit = 5;
      include __DIR__ . '/../../includes/transaction_history.php';
      ?>
    </main>

    <!-- Reject Modal -->
    <div id="rejectModal" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50 hidden">
      <div class="bg-white rounded-2xl p-6 max-w-md w-full mx-4">
        <h3 class="text-lg font-bold text-slate-900 mb-4">Reject Budget Request</h3>
        <p class="text-sm text-slate-500 mb-4">Please provide a reason for rejection:</p>
        <form method="post">
          <input type="hidden" name="action" value="reject">
          <input type="hidden" name="request_id" id="rejectRequestId">
          <textarea name="justification" rows="3" required placeholder="Reason for rejection" class="w-full px-4 py-2.5 bg-white border border-gray-300 rounded-lg text-sm text-gray-800 placeholder-gray-400 focus:outline-none focus:border-brand-medium focus:ring-1 focus:ring-brand-medium transition mb-4"></textarea>
          <div class="flex justify-end gap-3">
            <button type="button" onclick="hideRejectModal()" class="px-4 py-2 text-sm font-semibold text-slate-600 hover:text-slate-800 transition">Cancel</button>
            <button type="submit" class="px-4 py-2 text-sm font-semibold bg-red-600 hover:bg-red-700 text-white rounded-lg transition">Reject</button>
          </div>
        </form>
      </div>
    </div>

    <script>
    function showRejectModal(requestId, requestNumber) {
        document.getElementById('rejectRequestId').value = requestId;
        document.getElementById('rejectModal').classList.remove('hidden');
    }

    function hideRejectModal() {
        document.getElementById('rejectModal').classList.add('hidden');
    }
    </script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
