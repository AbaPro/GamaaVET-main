<?php
require_once '../../includes/auth.php';
require_once '../../includes/functions.php';
require_once __DIR__ . '/deletion_approval.php';
require_once 'transfer_helpers.php';

$canCreateTransfers = hasPermission('finance.transfers.create');
$canAcceptTransfers = canAcceptFinanceTransfers();
if (!$canAcceptTransfers && !canViewAllFinanceTransfers()) {
    setAlert('danger', 'Access denied.');
    redirect('../../dashboard.php');
}

$accountTypes = ['safe', 'bank', 'personal'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canCreateTransfers) {
        setAlert('danger', 'You do not have permission to create finance transfers.');
        redirect('transfers.php');
    }

    $fromType = (string)($_POST['from_type'] ?? '');
    $fromId = (int)($_POST['from_id'] ?? 0);
    $toType = (string)($_POST['to_type'] ?? '');
    $toId = (int)($_POST['to_id'] ?? 0);
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $transactionDate = normalizeTransactionDate($_POST['transaction_date'] ?? '');
    $reason = trim(strip_tags((string)($_POST['reason'] ?? '')));
    $notes = trim(strip_tags((string)($_POST['notes'] ?? '')));
    $purchaseOrderId = !empty($_POST['purchase_order_id']) ? (int)$_POST['purchase_order_id'] : null;
    $ticketId = !empty($_POST['ticket_id']) ? (int)$_POST['ticket_id'] : null;
    $assignedApproverId = (int)($_POST['assigned_approver_id'] ?? 0);
    $createdBy = (int)($_SESSION['user_id'] ?? 0);
    $uploadedImages = [];

    if (($_SESSION['login_region'] ?? 'factory') !== 'factory') {
        $purchaseOrderId = null;
        $ticketId = null;
    }

    // "external" is money entering or leaving the company: a cash deposit into,
    // or a cash withdrawal out of, a safe / bank / personal account.
    $fromExternal = $fromType === 'external';
    $toExternal = $toType === 'external';
    if ($fromExternal) [$fromType, $fromId] = ['personal', 0];
    if ($toExternal) [$toType, $toId] = ['personal', 0];
    if (!in_array($fromType, $accountTypes, true) || !in_array($toType, $accountTypes, true)) {
        setAlert('danger', 'Select valid sender and receiver account types.');
        redirect('transfers.php');
    }
    if ($fromExternal && $toExternal) {
        setAlert('danger', 'A deposit or withdrawal needs one real safe, bank or personal account.');
        redirect('transfers.php');
    }
    if (($fromExternal || $toExternal) && strpos($notes, 'Order Payment Reference:') === 0) {
        $notes = 'Note: ' . $notes; // that prefix is reserved for automatic order-payment mirrors
    }
    if ($transactionDate === null) {
        setAlert('danger', 'Enter a valid transaction date.');
        redirect('transfers.php');
    }
    $fromAccount = $fromId > 0 ? financeTransferGetAccount($fromType, $fromId) : null;
    $toAccount = $toId > 0 ? financeTransferGetAccount($toType, $toId) : null;
    if (!$fromAccount && !$fromExternal) {
        setAlert('danger', 'Select a valid sender account.');
        redirect('transfers.php');
    }
    if (!$toAccount && !$toExternal) {
        setAlert('danger', 'Select a valid receiver account.');
        redirect('transfers.php');
    }
    if ($fromType === $toType && $fromId === $toId) {
        setAlert('danger', 'Sender and receiver accounts must be different.');
        redirect('transfers.php');
    }
    // External money takes the currency of the real account it enters or leaves.
    $transferCurrency = $fromAccount['currency'] ?? $toAccount['currency'] ?? 'EGP';
    $receiverCurrency = $toAccount['currency'] ?? $transferCurrency;
    if ($amount <= 0) {
        setAlert('danger', 'Transfer amount must be greater than zero.');
        redirect('transfers.php');
    }
    // Different currencies = currency exchange: the receiver is credited
    // amount x rate in its own currency. The rate defaults to Settings and
    // may be overridden with the rate actually agreed for this exchange.
    $toAmount = null;
    $exchangeRate = null;
    if ($transferCurrency !== $receiverCurrency) {
        if (!financeTransferExchangeReady()) {
            setAlert('danger', 'Apply migration 20261031_finance_transfer_exchange.sql to enable currency exchange transfers.');
            redirect('transfers.php');
        }
        $exchangeRate = round((float)($_POST['exchange_rate'] ?? 0), 6);
        if ($exchangeRate <= 0) {
            try {
                $rates = getCurrencyRates();
                $exchangeRate = round(currencyRateToEgp($rates, $transferCurrency) / currencyRateToEgp($rates, $receiverCurrency), 6);
            } catch (InvalidArgumentException $e) {
                setAlert('danger', $e->getMessage() . ' Or enter the agreed exchange rate on the transfer.');
                redirect('transfers.php');
            }
        }
        $toAmount = round($amount * $exchangeRate, 2);
        if ($toAmount <= 0) {
            setAlert('danger', 'The converted amount must be greater than zero.');
            redirect('transfers.php');
        }
    }
    if ($reason === '') {
        setAlert('danger', 'Reason for transfer is required.');
        redirect('transfers.php');
    }
    $loginRegion = $_SESSION['login_region'] ?? 'factory';
    $approverCanAccessRegion = $loginRegion === 'factory'
        || userHasPermissionKey($assignedApproverId, 'region.' . $loginRegion);
    if ($assignedApproverId <= 0
        || (!userHasPermissionKey($assignedApproverId, 'finance.transfers.accept')
            && !userHasPermissionKey($assignedApproverId, 'finance.transfers.approve'))
        || !$approverCanAccessRegion) {
        setAlert('danger', 'Select a user who is allowed to approve finance transfers.');
        redirect('transfers.php');
    }
    if ($assignedApproverId === $createdBy && !isAdminUser()) {
        setAlert('danger', 'The requester cannot approve their own transfer. Select another approver.');
        redirect('transfers.php');
    }
    if ($purchaseOrderId) {
        $poStmt = $conn->prepare('SELECT id FROM purchase_orders WHERE id = ?');
        $poStmt->bind_param('i', $purchaseOrderId);
        $poStmt->execute();
        $validPo = $poStmt->get_result()->num_rows === 1;
        $poStmt->close();
        if (!$validPo) {
            setAlert('danger', 'Selected purchase order was not found.');
            redirect('transfers.php');
        }
    }
    if ($ticketId) {
        $ticketStmt = $conn->prepare('SELECT id FROM tickets WHERE id = ?');
        $ticketStmt->bind_param('i', $ticketId);
        $ticketStmt->execute();
        $validTicket = $ticketStmt->get_result()->num_rows === 1;
        $ticketStmt->close();
        if (!$validTicket) {
            setAlert('danger', 'Selected ticket was not found.');
            redirect('transfers.php');
        }
    }

    $reference = 'FT-' . date('Ymd', strtotime($transactionDate)) . '-' . strtoupper(generateRandomString(6));
    $conn->begin_transaction();

    try {
        $imageError = null;
        $uploadedImages = uploadImageAttachments(
            'transfer_image',
            'assets/uploads/finance_transfers',
            'finance_transfer_' . $reference,
            1,
            $imageError
        );
        if ($imageError !== null) {
            throw new Exception($imageError);
        }

        $stmt = $conn->prepare("
            INSERT INTO finance_transfers
                (transfer_reference, from_type, from_id, to_type, to_id, amount,
                 transaction_date, status, reason, notes, purchase_order_id, ticket_id,
                 assigned_approver_id, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param(
            'ssisidsssiiii',
            $reference,
            $fromType,
            $fromId,
            $toType,
            $toId,
            $amount,
            $transactionDate,
            $reason,
            $notes,
            $purchaseOrderId,
            $ticketId,
            $assignedApproverId,
            $createdBy
        );
        if (!$stmt->execute()) {
            throw new Exception('Unable to create transfer: ' . $stmt->error);
        }
        $transferId = $stmt->insert_id;
        $stmt->close();

        if ($toAmount !== null) {
            $exchangeStmt = $conn->prepare('UPDATE finance_transfers SET to_amount = ?, exchange_rate = ? WHERE id = ?');
            $exchangeStmt->bind_param('ddi', $toAmount, $exchangeRate, $transferId);
            if (!$exchangeStmt->execute()) {
                throw new Exception('Unable to save the exchange amount.');
            }
            $exchangeStmt->close();
        }

        $imageStmt = $conn->prepare("
            INSERT INTO finance_transfer_images
                (finance_transfer_id, file_path, original_name, created_by)
            VALUES (?, ?, ?, ?)
        ");
        foreach ($uploadedImages as $file) {
            $imageStmt->bind_param('issi', $transferId, $file['path'], $file['original_name'], $createdBy);
            if (!$imageStmt->execute()) {
                throw new Exception('Unable to save a transfer image.');
            }
        }
        $imageStmt->close();

        logFinanceTransferHistory(
            $transferId,
            'created',
            'Transfer requested and assigned for approval'
                . ($toAmount !== null
                    ? '; exchange ' . number_format($amount, 2) . ' ' . $transferCurrency . ' → '
                        . number_format($toAmount, 2) . ' ' . $receiverCurrency . ' at ' . $exchangeRate
                    : ''),
            $createdBy
        );
        $conn->commit();

        createNotification(
            'finance_transfer_approval',
            'Finance transfer awaiting your approval',
            $reference . ' for ' . number_format($amount, 2) . ' ' . $transferCurrency . ' requires approval.',
            'finance',
            'finance_transfer',
            $transferId,
            'warning',
            null,
            $assignedApproverId,
            $createdBy
        );
        logActivity('Created pending finance transfer', [
            'finance_transfer_id' => $transferId,
            'reference' => $reference,
            'amount' => $amount,
            'currency' => $transferCurrency,
            'to_amount' => $toAmount,
            'to_currency' => $receiverCurrency,
            'exchange_rate' => $exchangeRate,
            'assigned_approver_id' => $assignedApproverId,
        ], 'create', 'finance_transfer', $transferId);
        setAlert('success', 'Transfer submitted for approval. No balances have moved yet. Reference: ' . $reference);
    } catch (Throwable $e) {
        $conn->rollback();
        foreach ($uploadedImages as $file) {
            $fullPath = ROOT_PATH . '/' . $file['path'];
            if (is_file($fullPath)) unlink($fullPath);
        }
        setAlert('danger', $e->getMessage());
    }

    redirect('transfers.php');
}

$transferScope = financeTransferViewScopeSql();
$transferSql = financeTransferSelectSql() . " WHERE $transferScope ORDER BY f.transaction_date DESC, f.created_at DESC, f.id DESC";
$result = $conn->query($transferSql);

$transferImages = [];
$imageResult = $conn->query("
    SELECT finance_transfer_id, file_path, original_name
    FROM finance_transfer_images
    ORDER BY created_at, id
");
if ($imageResult) {
    while ($image = $imageResult->fetch_assoc()) {
        $transferImages[(int)$image['finance_transfer_id']][] = $image;
    }
}

$safeAccounts = [];
$accountScope = getAccountScopeSql();
$safeScope = getSafeScopeSql();
$safeResult = $conn->query("SELECT id, name, balance, currency FROM safes WHERE $safeScope ORDER BY name");
while ($row = $safeResult->fetch_assoc()) {
    $safeAccounts[] = ['id' => (int)$row['id'], 'currency' => $row['currency'] ?: 'EGP', 'label' => $row['name'] . ' — ' . number_format((float)$row['balance'], 2) . ' ' . ($row['currency'] ?: 'EGP')];
}

$bankAccounts = [];
$bankResult = $conn->query("SELECT id, bank_name, account_number, balance, currency FROM bank_accounts WHERE " . getBankScopeSql() . " ORDER BY bank_name");
while ($row = $bankResult->fetch_assoc()) {
    $bankAccounts[] = [
        'id' => (int)$row['id'],
        'currency' => $row['currency'] ?: 'EGP',
        'label' => $row['bank_name'] . ' (#' . $row['account_number'] . ') — ' . number_format((float)$row['balance'], 2) . ' ' . ($row['currency'] ?: 'EGP'),
    ];
}

$personalAccounts = [];
$personalResult = $conn->query("SELECT id, name, email, balance FROM personal_accounts WHERE is_active = 1 AND $accountScope ORDER BY name");
while ($row = $personalResult->fetch_assoc()) {
    $personalAccounts[] = [
        'id' => (int)$row['id'],
        'currency' => 'EGP',
        'label' => $row['name'] . ($row['email'] ? ' (' . $row['email'] . ')' : '') . ' — ' . number_format((float)$row['balance'], 2) . ' EGP',
    ];
}

$accountOptions = ['safe' => $safeAccounts, 'bank' => $bankAccounts, 'personal' => $personalAccounts];
// EGP per one unit, from Settings; used to pre-fill the exchange rate.
$currencyRates = [];
foreach (getCurrencyRates() as $code => $currencyRow) {
    if (is_numeric($currencyRow['rate_to_egp']) && (float)$currencyRow['rate_to_egp'] > 0) {
        $currencyRates[$code] = (float)$currencyRow['rate_to_egp'];
    }
}
$currencyRates['EGP'] = 1.0;
$approvers = array_column(array_merge(
    getUsersWithPermission('finance.transfers.approve'),
    getUsersWithPermission('finance.transfers.accept')
), null, 'id');
usort($approvers, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
$loginRegion = $_SESSION['login_region'] ?? 'factory';
if ($loginRegion !== 'factory') {
    $regionPermission = 'region.' . $loginRegion;
    $approvers = array_values(array_filter($approvers, static function ($approver) use ($regionPermission) {
        return userHasPermissionKey((int)$approver['id'], $regionPermission);
    }));
}
$purchaseOrders = $loginRegion === 'factory' ? $conn->query("
    SELECT po.id, po.status, v.name AS vendor_name
    FROM purchase_orders po
    JOIN vendors v ON v.id = po.vendor_id
    ORDER BY po.created_at DESC
")->fetch_all(MYSQLI_ASSOC) : [];
$tickets = $loginRegion === 'factory'
    ? $conn->query("SELECT id, title, status FROM tickets ORDER BY created_at DESC")->fetch_all(MYSQLI_ASSOC)
    : [];

$statusColors = ['pending' => 'warning text-dark', 'approved' => 'success', 'rejected' => 'danger', 'reversed' => 'secondary'];
$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$page_title = 'Finance Transfers';
require_once '../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1">Finance Transfers</h2>
        <div class="text-muted">Every movement is documented and approved before balances change.</div>
    </div>
    <?php if ($canCreateTransfers): ?>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#transferModal">
            <i class="fas fa-right-left me-1"></i>New Transfer
        </button>
    <?php endif; ?>
</div>

<?php displayAlert(); ?>

<div class="card border-0 shadow-sm">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table js-datatable table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Reference</th><th>Sender</th><th>Receiver</th><th>Amount</th><th>Status</th>
                        <th>Reason</th><th>PO / Ticket</th><th>Requested By</th><th>Approved By</th>
                        <th>Images</th><th>Date</th><th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($result && $row = $result->fetch_assoc()): ?>
                        <?php
                        $status = $row['status'] ?: 'approved';
                        $fromUrl = financeTransferAccountUrl($row['from_type'], $row['from_id']);
                        $toUrl = financeTransferAccountUrl($row['to_type'], $row['to_id']);
                        $approvalDisplay = $row['approved_by_name'] ?: (
                            $status === 'pending' && $row['assigned_approver_name']
                                ? 'Waiting: ' . $row['assigned_approver_name']
                                : '-'
                        );
                        $mayApprove = $status === 'pending' && $canAcceptTransfers
                            && ((int)$row['assigned_approver_id'] === $currentUserId || isAdminUser())
                            && ((int)$row['created_by'] !== $currentUserId || isAdminUser());
                        ?>
                        <tr>
                            <td class="fw-semibold"><?= e($row['transfer_reference']); ?></td>
                            <td>
                                <span class="badge bg-secondary"><?= e(financeTransferSideLabel($row, 'from')); ?></span>
                                <div>
                                    <?php if ($fromUrl): ?><a href="<?= e($fromUrl); ?>"><?= e(financeTransferAccountName($row, 'from')); ?></a>
                                    <?php else: ?><?= e(financeTransferAccountName($row, 'from')); ?><?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <span class="badge bg-secondary"><?= e(financeTransferSideLabel($row, 'to')); ?></span>
                                <div>
                                    <?php if ($toUrl): ?><a href="<?= e($toUrl); ?>"><?= e(financeTransferAccountName($row, 'to')); ?></a>
                                    <?php else: ?><?= e(financeTransferAccountName($row, 'to')); ?><?php endif; ?>
                                </div>
                            </td>
                            <td class="fw-bold">
                                <?= e(formatCurrency((float)$row['amount'], $row['currency'] ?? 'EGP')); ?>
                                <?php if (financeTransferIsExchange($row)): ?>
                                    <div class="small text-primary fw-normal" title="Currency exchange">→ <?= e(formatCurrency((float)$row['to_amount'], $row['to_currency'] ?? 'EGP')); ?></div>
                                    <div class="small text-muted fw-normal">@ <?= e(rtrim(rtrim(number_format((float)$row['exchange_rate'], 6, '.', ''), '0'), '.')); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge bg-<?= $statusColors[$status] ?? 'secondary'; ?>"><?= e(ucfirst($status)); ?></span></td>
                            <td><?= e($row['reason'] ?: $row['notes']); ?></td>
                            <td>
                                <?php if ($loginRegion === 'factory'): ?>
                                <?php if ($row['purchase_order_id']): ?>
                                    <a href="../purchases/po_details.php?id=<?= (int)$row['purchase_order_id']; ?>">PO #<?= (int)$row['purchase_order_id']; ?></a>
                                <?php endif; ?>
                                <?php if ($row['ticket_id']): ?>
                                    <div><a href="../tickets/view.php?id=<?= (int)$row['ticket_id']; ?>">Ticket #<?= (int)$row['ticket_id']; ?></a></div>
                                <?php endif; ?>
                                <?php if (!$row['purchase_order_id'] && !$row['ticket_id']): ?><span class="text-muted">-</span><?php endif; ?>
                                <?php else: ?><span class="text-muted">-</span><?php endif; ?>
                            </td>
                            <td><?= e($row['requested_by_name'] ?: 'System'); ?></td>
                            <td><?= e($approvalDisplay); ?></td>
                            <td><?= renderAttachmentThumbnails($transferImages[(int)$row['id']] ?? []); ?></td>
                            <td data-order="<?= dateSortValue($row['transaction_date']) ?>"><?= date('M d, Y', strtotime($row['transaction_date'])); ?></td>
                            <td>
                                <a href="transfer_details.php?id=<?= (int)$row['id']; ?>" class="btn btn-sm btn-outline-info mb-1">Details</a>
                                <?php renderFinanceDeletionRequest('transfer', $row['id']); ?>
                                <?php if ($mayApprove): ?>
                                    <form action="approve_transfer.php" method="post" class="d-inline" onsubmit="return confirm('Approve this transfer and move the money now?');">
                                        <input type="hidden" name="id" value="<?= (int)$row['id']; ?>">
                                        <button class="btn btn-sm btn-success mb-1">Approve</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($canCreateTransfers): ?>
<div class="modal fade" id="transferModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <form method="post" enctype="multipart/form-data" id="financeTransferForm">
                <div class="modal-header">
                    <h5 class="modal-title">New Finance Transfer</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label">Sender Type <span class="text-danger">*</span></label>
                            <select class="form-select js-account-type" name="from_type" data-target="from_id" required>
                                <option value="safe">Safe</option><option value="bank">Bank</option><option value="personal">Personal</option><option value="external">External cash (deposit / withdrawal)</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Sender Account <span class="text-danger">*</span></label>
                            <select class="form-select" name="from_id" id="from_id" required></select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Receiver Type <span class="text-danger">*</span></label>
                            <select class="form-select js-account-type" name="to_type" data-target="to_id" required>
                                <option value="safe">Safe</option><option value="bank">Bank</option><option value="personal">Personal</option><option value="external">External cash (deposit / withdrawal)</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Receiver Account <span class="text-danger">*</span></label>
                            <select class="form-select" name="to_id" id="to_id" required></select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Amount <span class="js-from-currency text-muted"></span> <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" name="amount" id="transfer_amount" min="0.01" step="0.01" required>
                        </div>
                        <div class="col-12 d-none" id="exchangeSection">
                            <div class="alert alert-info mb-0">
                                <div class="fw-semibold mb-2"><i class="fas fa-money-bill-transfer me-1"></i>Currency exchange: <span id="exchangePair"></span></div>
                                <div class="row g-3 align-items-end">
                                    <div class="col-md-4">
                                        <label class="form-label mb-1">Exchange rate (1 <span class="js-from-code"></span> = ? <span class="js-to-code"></span>) <span class="text-danger">*</span></label>
                                        <input type="number" class="form-control" name="exchange_rate" id="exchange_rate" min="0.000001" step="0.000001">
                                        <div class="form-text" id="exchangeRateHint"></div>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label mb-1">Receiver gets</label>
                                        <div class="form-control bg-light fw-bold" id="exchangeReceived">-</div>
                                    </div>
                                    <div class="col-md-4 small">
                                        The sender is debited the amount in its currency; the receiver is credited the converted amount in its own currency when the transfer is approved.
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Transaction Date <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="transaction_date" value="<?= date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Approver <span class="text-danger">*</span></label>
                            <select class="form-select" name="assigned_approver_id" required>
                                <option value="">-- Select Approver --</option>
                                <?php foreach ($approvers as $approver): ?>
                                    <option value="<?= (int)$approver['id']; ?>"><?= e($approver['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($loginRegion === 'factory'): ?><div class="col-md-3">
                            <label class="form-label">Link Purchase Order</label>
                            <select class="form-select js-searchable-select" name="purchase_order_id">
                                <option value="">-- No PO --</option>
                                <?php foreach ($purchaseOrders as $po): ?>
                                    <option value="<?= (int)$po['id']; ?>">PO #<?= (int)$po['id']; ?> — <?= e($po['vendor_name']); ?> (<?= e($po['status']); ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Link Ticket</label>
                            <select class="form-select js-searchable-select" name="ticket_id">
                                <option value="">-- No Ticket --</option>
                                <?php foreach ($tickets as $ticket): ?>
                                    <option value="<?= (int)$ticket['id']; ?>">#<?= (int)$ticket['id']; ?> — <?= e($ticket['title']); ?> (<?= e($ticket['status']); ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div><?php endif; ?>
                        <div class="col-md-6">
                            <label class="form-label">Reason for Transfer <span class="text-danger">*</span></label>
                            <textarea class="form-control" name="reason" rows="3" maxlength="2000" required></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Additional Notes</label>
                            <textarea class="form-control" name="notes" rows="3" maxlength="2000"></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Transfer Images / Receipts <span class="text-danger">*</span></label>
                            <input type="file" class="form-control" name="transfer_image[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple required>
                            <div class="form-text">At least one image is required. JPG, PNG, GIF or WEBP; maximum 5MB each.</div>
                        </div>
                    </div>
                    <div class="alert alert-warning mt-3 mb-0">
                        Submitting creates a pending request only. Balances move atomically when the assigned approver approves it.
                        <div class="small mt-1">Cash deposit: Sender = <em>External cash</em>. Cash withdrawal: Receiver = <em>External cash</em>. Different currencies (e.g. USD safe → EGP safe) are exchanged at the rate shown.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary">Submit for Approval</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const accountOptions = <?= json_encode($accountOptions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;

    const currencyRates = <?= json_encode($currencyRates); ?>;

    function populateAccountSelect(typeSelect) {
        const target = document.getElementById(typeSelect.dataset.target);
        if (!target) return;
        const external = typeSelect.value === 'external';
        target.innerHTML = external
            ? '<option value="0">Outside the company (cash)</option>'
            : '<option value="">-- Select Account --</option>';
        target.required = !external;
        (accountOptions[typeSelect.value] || []).forEach(function (account) {
            const option = document.createElement('option');
            option.value = account.id;
            option.textContent = account.label;
            option.dataset.currency = account.currency;
            target.appendChild(option);
        });
        updateExchange();
    }

    function selectedCurrency(id) {
        const select = document.getElementById(id);
        const option = select && select.options[select.selectedIndex];
        return option && option.dataset.currency ? option.dataset.currency : null;
    }

    let rateTouched = false;
    function updateExchange() {
        const section = document.getElementById('exchangeSection');
        const rateInput = document.getElementById('exchange_rate');
        if (!section || !rateInput) return;
        const from = selectedCurrency('from_id');
        const to = selectedCurrency('to_id');
        document.querySelectorAll('.js-from-currency').forEach(el => el.textContent = (from || to) ? '(' + (from || to) + ')' : '');
        const isExchange = !!(from && to && from !== to);
        section.classList.toggle('d-none', !isExchange);
        rateInput.required = isExchange;
        if (!isExchange) { rateInput.value = ''; rateTouched = false; return; }

        if (rateInput.dataset.pair !== from + to) rateTouched = false;
        document.getElementById('exchangePair').textContent = from + ' → ' + to;
        document.querySelectorAll('.js-from-code').forEach(el => el.textContent = from);
        document.querySelectorAll('.js-to-code').forEach(el => el.textContent = to);
        const hint = document.getElementById('exchangeRateHint');
        if (currencyRates[from] && currencyRates[to]) {
            const settingsRate = +(currencyRates[from] / currencyRates[to]).toFixed(6);
            hint.textContent = 'Settings rate: ' + settingsRate + '. Change it if a different rate was agreed.';
            if (!rateTouched) rateInput.value = settingsRate;
        } else {
            hint.textContent = 'No rate for ' + (currencyRates[from] ? to : from) + ' in Settings — enter the agreed rate.';
            if (!rateTouched) rateInput.value = '';
        }
        rateInput.dataset.pair = from + to;
        const amount = parseFloat(document.getElementById('transfer_amount').value);
        const rate = parseFloat(rateInput.value);
        document.getElementById('exchangeReceived').textContent = amount > 0 && rate > 0
            ? (Math.round(amount * rate * 100) / 100).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' ' + to
            : '-';
    }

    document.querySelectorAll('.js-account-type').forEach(function (select) {
        select.addEventListener('change', function () { populateAccountSelect(select); });
        populateAccountSelect(select);
    });
    ['from_id', 'to_id', 'transfer_amount'].forEach(function (id) {
        const el = document.getElementById(id);
        if (el) { el.addEventListener('change', updateExchange); el.addEventListener('input', updateExchange); }
    });
    const exchangeRateInput = document.getElementById('exchange_rate');
    if (exchangeRateInput) exchangeRateInput.addEventListener('input', function () { rateTouched = true; updateExchange(); });

    if (window.jQuery && jQuery.fn.select2) {
        jQuery('.js-searchable-select').select2({theme: 'bootstrap-5', dropdownParent: jQuery('#transferModal')});
    }

    // Quick transfer links from the finance dashboard: ?new=1[&from_type=safe&from_id=5]
    const params = new URLSearchParams(window.location.search);
    const transferModal = document.getElementById('transferModal');
    if (params.get('new') === '1' && transferModal && window.bootstrap) {
        const fromType = document.querySelector('.js-account-type[name="from_type"]');
        if (fromType && accountOptions[params.get('from_type')]) {
            fromType.value = params.get('from_type');
            populateAccountSelect(fromType);
            const fromId = document.getElementById(fromType.dataset.target);
            if (fromId && params.get('from_id')) fromId.value = params.get('from_id');
        }
        bootstrap.Modal.getOrCreateInstance(transferModal).show();
    }
});
</script>
<?php endif; ?>

<?php require_once '../../includes/footer.php'; ?>
