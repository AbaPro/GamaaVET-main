<?php
require_once '../../includes/auth.php';
require_once '../../includes/functions.php';
require_once __DIR__ . '/request.php';

// The receiver confirming a transfer is what actually moves stock:
// source is deducted and destination credited atomically here (POST only), not at creation.
if (!hasPermission('inventories.transfer.receive')) {
    setAlert('danger', 'You do not have permission to receive transfers.');
    redirect('transfers_list.php');
}

$transfer_id = (int)($_POST['transfer_id'] ?? $_GET['id'] ?? 0);
if ($transfer_id <= 0) {
    setAlert('danger', 'Invalid transfer.');
    redirect('transfers_list.php');
}

if (!canAccessInventoryTransfer($transfer_id, 'destination')) {
    setAlert('danger', 'Transfer unavailable for receiving.');
    redirect('transfers_list.php');
}

$user_id = (int)($_SESSION['user_id'] ?? 0);
$isAdmin = isAdminUser();

// Handle receipt confirmation (POST only, requires signed form image upload).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    inventoryValidateRequest();

    $now = date('Y-m-d H:i:s');
    $receiverNotes = trim(sanitize($_POST['receiver_notes'] ?? ''));
    $uploadedReceiptImages = [];

    $conn->begin_transaction();

    try {
        $stmt = $conn->prepare("SELECT * FROM inventory_transfers WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $transfer_id);
        $stmt->execute();
        $transfer = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$transfer || !canAccessInventoryTransfer($transfer_id, 'destination')) {
            throw new Exception('Transfer not found.');
        }

        if ($transfer['status'] !== 'pending') {
            throw new Exception('Only pending transfers can be received.');
        }

        // Only the assigned receiver may confirm; admins may act on their behalf.
        if ((int)$transfer['received_by'] !== $user_id && !$isAdmin) {
            throw new Exception('This transfer is assigned to another user for receiving.');
        }

        $receiptImageError = null;
        $uploadedReceiptImages = uploadImageAttachments(
            'receipt_image',
            'assets/uploads/inventory_transfers',
            'inventory_transfer_receipt_' . $transfer['transfer_reference'],
            1, // required: receiver must photograph & upload the signed printed sheet
            $receiptImageError
        );

        if ($receiptImageError !== null) {
            throw new Exception($receiptImageError);
        }

        // Throws (and rolls the whole thing back) if any line is short, so a transfer
        // is never partially applied and stock never goes negative.
        $stockLogs = applyTransferStockMovement($transfer, 'out');

        $hasReceiverNotesCol = tableHasColumn('inventory_transfers', 'receiver_notes');
        if ($hasReceiverNotesCol) {
            $update_stmt = $conn->prepare("
                UPDATE inventory_transfers
                SET status = 'transferred',
                    received_by = ?,
                    received_at = ?,
                    transferred_by = ?,
                    transferred_at = ?,
                    receiver_notes = ?,
                    rejected_by = NULL,
                    rejected_at = NULL,
                    rejection_reason = NULL
                WHERE id = ?
            ");
            $notesParam = $receiverNotes !== '' ? $receiverNotes : null;
            $update_stmt->bind_param('isissi', $user_id, $now, $user_id, $now, $notesParam, $transfer_id);
        } else {
            $update_stmt = $conn->prepare("
                UPDATE inventory_transfers
                SET status = 'transferred',
                    received_by = ?,
                    received_at = ?,
                    transferred_by = ?,
                    transferred_at = ?,
                    rejected_by = NULL,
                    rejected_at = NULL,
                    rejection_reason = NULL
                WHERE id = ?
            ");
            $update_stmt->bind_param('isisi', $user_id, $now, $user_id, $now, $transfer_id);
        }
        $update_stmt->execute();
        $update_stmt->close();

        $hasStageCol = tableHasColumn('inventory_transfer_images', 'stage');
        if ($hasStageCol) {
            $imgStmt = $conn->prepare("INSERT INTO inventory_transfer_images (inventory_transfer_id, file_path, original_name, stage, created_by) VALUES (?, ?, ?, 'receipt', ?)");
        } else {
            $imgStmt = $conn->prepare("INSERT INTO inventory_transfer_images (inventory_transfer_id, file_path, original_name, created_by) VALUES (?, ?, ?, ?)");
        }
        foreach ($uploadedReceiptImages as $file) {
            $imgStmt->bind_param('issi', $transfer_id, $file['path'], $file['original_name'], $user_id);
            $imgStmt->execute();
        }
        $imgStmt->close();

        $conn->commit();

        writeTransferStockLogs($stockLogs, 'inventory_transfer', $transfer_id);

        $historyNote = 'Receiver confirmed the transfer with ' . count($uploadedReceiptImages) . ' signed receipt image(s); stock moved';
        if ($receiverNotes !== '') {
            $historyNote .= ' — Notes: ' . $receiverNotes;
        }
        logTransferHistory($transfer_id, 'transferred', 'status', 'pending', 'transferred', $historyNote);
        logActivity("Received inventory transfer #$transfer_id (Ref: {$transfer['transfer_reference']}) - stock moved");

        // Notify everyone who can verify, plus the original sender.
        foreach (getRoleIdsWithPermission('inventories.transfer.verify') as $roleId) {
            createNotification(
                'inventory_transfer_verify',
                'Transfer awaiting verification',
                'Transfer ' . $transfer['transfer_reference'] . ' has been received with signed form uploaded and needs verification.',
                'inventories',
                'inventory_transfer',
                $transfer_id,
                'info',
                $roleId,
                null,
                $user_id
            );
        }

        if (!empty($transfer['requested_by']) && (int)$transfer['requested_by'] !== $user_id) {
            createNotification(
                'inventory_transfer_received',
                'Your transfer was received',
                'Transfer ' . $transfer['transfer_reference'] . ' has been confirmed by the receiver and is awaiting verification.',
                'inventories',
                'inventory_transfer',
                $transfer_id,
                'info',
                null,
                (int)$transfer['requested_by'],
                $user_id
            );
        }

        setAlert('success', 'Transfer received and signed receipt image uploaded. Stock has been moved.');
        redirect('transfer_details.php?id=' . $transfer_id);
        exit;
    } catch (Exception $e) {
        $conn->rollback();
        foreach ($uploadedReceiptImages as $file) {
            $full = ROOT_PATH . '/' . $file['path'];
            if (is_file($full)) {
                unlink($full);
            }
        }
        setAlert('danger', 'Error receiving transfer: ' . $e->getMessage());
        redirect('receive_transfer.php?id=' . $transfer_id);
        exit;
    }
}

// --- GET: Render the Receive Transfer workspace (Print -> Verify -> Upload & Confirm or Needs Edit / Reject) ---
$transferScope = getInventoryTransferScopeSql('i1', 'i2', 'destination');
$transfer_sql = "SELECT it.*,
                        i1.name AS from_inventory,
                        i2.name AS to_inventory,
                        u.name AS requested_by_name,
                        ru.name AS received_by_name,
                        COALESCE(items.item_count, 0) AS item_count,
                        COALESCE(items.total_quantity, 0) AS total_quantity
                 FROM inventory_transfers it
                 JOIN inventories i1 ON it.from_inventory_id = i1.id
                 JOIN inventories i2 ON it.to_inventory_id = i2.id
                 LEFT JOIN users u ON it.requested_by = u.id
                 LEFT JOIN users ru ON it.received_by = ru.id
                 LEFT JOIN (
                     SELECT transfer_id, COUNT(*) AS item_count, SUM(quantity) AS total_quantity
                     FROM transfer_items
                     GROUP BY transfer_id
                 ) items ON items.transfer_id = it.id
                 WHERE it.id = ? AND $transferScope";
$transfer_stmt = $conn->prepare($transfer_sql);
$transfer_stmt->bind_param('i', $transfer_id);
$transfer_stmt->execute();
$transfer = $transfer_stmt->get_result()->fetch_assoc();
$transfer_stmt->close();

if (!$transfer) {
    setAlert('danger', 'Transfer not found.');
    redirect('transfers_list.php');
}

if ($transfer['status'] !== 'pending') {
    setAlert('info', 'This transfer is no longer pending receipt.');
    redirect('transfer_details.php?id=' . $transfer_id);
}

if ((int)$transfer['received_by'] !== $user_id && !$isAdmin) {
    setAlert('danger', 'This transfer is assigned to another user for receiving.');
    redirect('transfer_details.php?id=' . $transfer_id);
}

$items_sql = "SELECT ti.*, p.name AS product_name, p.sku, p.type, p.unit,
                     c.name AS category_name, sc.name AS subcategory_name,
                     source_stock.quantity AS source_quantity
              FROM transfer_items ti
              JOIN products p ON ti.product_id = p.id
              LEFT JOIN categories c ON p.category_id = c.id
              LEFT JOIN categories sc ON p.subcategory_id = sc.id
              LEFT JOIN inventory_products source_stock
                ON source_stock.product_id = ti.product_id AND source_stock.inventory_id = ?
              WHERE ti.transfer_id = ?
              ORDER BY p.name";
$items_stmt = $conn->prepare($items_sql);
$sourceAccess = canAccessInventory((int)$transfer['from_inventory_id']);
$sourceStockId = $sourceAccess ? $transfer['from_inventory_id'] : null;
$items_stmt->bind_param('ii', $sourceStockId, $transfer_id);
$items_stmt->execute();
$items = $items_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$items_stmt->close();

$page_title = 'Receive Transfer ' . $transfer['transfer_reference'];
require_once '../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h2 class="mb-1">Receive Transfer <?= htmlspecialchars($transfer['transfer_reference']) ?></h2>
        <span class="badge bg-warning text-dark">Pending Receipt</span>
        <span class="text-muted small ms-2">Stock moves only after you confirm receipt and upload the signed printed sheet.</span>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="print_transfer.php?id=<?= $transfer_id ?>" target="_blank" rel="noopener" class="btn btn-outline-dark">
            <i class="fas fa-print me-1"></i> Print Receive Form
        </a>
        <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#rejectModal">
            <i class="fas fa-times me-1"></i> Needs Edit / Reject
        </button>
        <a href="transfer_details.php?id=<?= $transfer_id ?>" class="btn btn-secondary">
            <i class="fas fa-arrow-left me-1"></i> Transfer Details
        </a>
    </div>
</div>

<div class="alert alert-info mb-4">
    <strong>Receiving Steps:</strong>
    1. Click <strong>Print Receive Form</strong> to print this transfer sheet (includes a Notes column and signature line).
    2. Physically inspect and receive the items, write any notes on the sheet, and sign it.
    3. If everything matches, photograph the signed sheet and upload it below to <strong>Confirm Receipt</strong>.
    If anything is incorrect or needs changes, click <strong>Needs Edit / Reject</strong> and enter the reason so the sender is notified to create a new transfer.
</div>

<div class="card mb-4">
    <div class="card-header">
        <h5 class="card-title mb-0">Transfer Information</h5>
    </div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-4">
                <div class="text-muted small">From Inventory</div>
                <div class="fw-semibold"><?= htmlspecialchars($transfer['from_inventory']) ?></div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small">To Inventory</div>
                <div class="fw-semibold"><?= htmlspecialchars($transfer['to_inventory']) ?></div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small">Created At</div>
                <div><?= date('M d, Y H:i', strtotime($transfer['created_at'])) ?></div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small">Sender</div>
                <div><?= htmlspecialchars($transfer['requested_by_name'] ?? 'System') ?></div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small">Assigned Receiver</div>
                <div><?= htmlspecialchars($transfer['received_by_name'] ?? '-') ?></div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small">Items / Total Qty</div>
                <div><?= (int)$transfer['item_count'] ?> item(s) / <?= (float)$transfer['total_quantity'] ?></div>
            </div>
            <?php if (!empty(trim((string)($transfer['notes'] ?? '')))): ?>
                <div class="col-12">
                    <div class="text-muted small">Sender Notes</div>
                    <div><?= nl2br(htmlspecialchars($transfer['notes'])) ?></div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0">Items to Receive</h5>
        <a href="print_transfer.php?id=<?= $transfer_id ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-dark">
            <i class="fas fa-print me-1"></i> Print Receive Form
        </a>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-striped align-middle mb-0">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Product</th>
                        <th>SKU</th>
                        <th>Type</th>
                        <th>Category</th>
                        <th>Quantity</th>
                        <th>Unit</th>
                        <?php if ($sourceAccess): ?><th>Source Available</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $idx => $item): ?>
                        <tr>
                            <td><?= $idx + 1 ?></td>
                            <td><?= htmlspecialchars($item['product_name']) ?></td>
                            <td><?= htmlspecialchars($item['sku'] ?? '-') ?></td>
                            <td><?= htmlspecialchars(ucfirst($item['type'] ?? '-')) ?></td>
                            <td><?= htmlspecialchars(trim(($item['category_name'] ?? '-') . (!empty($item['subcategory_name']) ? ' / ' . $item['subcategory_name'] : ''))) ?></td>
                            <td><strong><?= (float)$item['quantity'] ?></strong></td>
                            <td><?= htmlspecialchars($item['unit'] ?: '-') ?></td>
                            <?php if ($sourceAccess): ?><td><?= (float)($item['source_quantity'] ?? 0) ?></td><?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card mb-4 border-success">
    <div class="card-header bg-success bg-opacity-10">
        <h5 class="card-title mb-0 text-success"><i class="fas fa-check-circle me-1"></i> Confirm Receipt &amp; Upload Signed Form</h5>
    </div>
    <div class="card-body">
        <form action="receive_transfer.php" method="POST" enctype="multipart/form-data" id="receiveTransferForm">
            <input type="hidden" name="inventory_request_token" value="<?= htmlspecialchars(inventoryRequestToken()) ?>">
            <input type="hidden" name="transfer_id" value="<?= $transfer_id ?>">

            <div class="mb-3">
                <label for="receipt_image" class="form-label">Photo of Printed &amp; Signed Receive Form <span class="text-danger">*</span></label>
                <input type="file" class="form-control" id="receipt_image" name="receipt_image[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple required>
                <small class="text-muted">Upload a clear photo of the printed form with any handwritten notes and your signature. JPG, PNG, GIF, WEBP, max 5MB each.</small>
            </div>

            <div class="mb-3">
                <label for="receiver_notes" class="form-label">Receiver Notes <span class="text-muted fw-normal">(Optional)</span></label>
                <textarea class="form-control" id="receiver_notes" name="receiver_notes" rows="2" placeholder="Optional summary of any notes written on the printed form"></textarea>
            </div>

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#rejectModal">
                    <i class="fas fa-times me-1"></i> Needs Edit / Reject
                </button>
                <button type="submit" class="btn btn-success">
                    <i class="fas fa-check me-1"></i> Confirm Receipt &amp; Move Stock
                </button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="rejectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form action="reject_transfer.php" method="POST">
            <input type="hidden" name="inventory_request_token" value="<?= htmlspecialchars(inventoryRequestToken()) ?>">
            <input type="hidden" name="transfer_id" value="<?= $transfer_id ?>">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Needs Edit / Reject Transfer</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small">
                        No stock has been moved. Rejecting permanently closes this transfer and notifies the sender with your reason so they can create a new transfer.
                    </p>
                    <label for="rejection_reason" class="form-label">Reason <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="rejection_reason" name="rejection_reason" rows="3" required placeholder="Explain what is incorrect (e.g. wrong quantity or item)..."></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">Reject &amp; Notify Sender</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var form = document.getElementById('receiveTransferForm');
    if (!form) return;
    form.addEventListener('submit', function(e) {
        var input = document.getElementById('receipt_image');
        if (!input || !input.files || input.files.length === 0) {
            e.preventDefault();
            alert('Please upload a photo of the printed and signed receive form.');
            return;
        }
        if (!confirm('Confirm you received these items and uploaded the signed form? This will move stock from the source to the destination inventory.')) {
            e.preventDefault();
        }
    });
});
</script>

<?php require_once '../../includes/footer.php'; ?>
