<?php
require_once '../../includes/auth.php';
require_once '../../config/database.php';
require_once '../../includes/functions.php';
require_once __DIR__ . '/../finance/deletion_approval.php';

// Permission check
if (!hasPermission('purchases.view')) {
    $_SESSION['error'] = "You don't have permission to access this page";
    header("Location: ../../dashboard.php");
    exit();
}

$canUpdatePOStatus = hasPermission('purchases.update_status');

// Get PO ID
$po_id = $_GET['id'] ?? 0;

// Fetch PO details
$stmt = $pdo->prepare("
    SELECT po.*, v.name AS vendor_name, vc.name AS contact_name, 
           vc.phone AS contact_phone, u.name AS created_by_name
    FROM purchase_orders po
    JOIN vendors v ON po.vendor_id = v.id
    LEFT JOIN vendor_contacts vc ON po.contact_id = vc.id
    LEFT JOIN users u ON po.created_by = u.id
    WHERE po.id = ?
");
$stmt->execute([$po_id]);
$po = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$po) {
    $_SESSION['error'] = "Purchase order not found";
    header("Location: po_list.php");
    exit();
}

$stmt = $pdo->prepare("
    SELECT file_path, original_name
    FROM purchase_order_images
    WHERE purchase_order_id = ?
    ORDER BY created_at ASC, id ASC
");
$stmt->execute([$po_id]);
$poImages = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch PO items
$stmt = $pdo->prepare("
    SELECT poi.*, p.name AS product_name, p.sku, p.barcode, p.type,
           (SELECT SUM(ip.quantity) FROM inventory_products ip
            JOIN inventories stock_inventory ON stock_inventory.id = ip.inventory_id
            WHERE ip.product_id = p.id AND " . getInventoryScopeSql('stock_inventory') . ") as current_stock
    FROM purchase_order_items poi
    JOIN products p ON poi.product_id = p.id
    WHERE poi.purchase_order_id = ?
");
$stmt->execute([$po_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);
$canViewPOPrices = hasPermission('purchases.po.price.view');
$canViewPhoneNumbers = hasPermission('contacts.phone.view');

// Fetch payments
$canDeletePayments = hasPermission('finance.purchase_payments.delete') && hasPermission('finance.deletions.request');
$canViewPaymentHistory = $canViewPOPrices && (hasPermission('finance.po_payment.process') || $canDeletePayments);
$payments = [];
$paymentAttachmentsByPayment = [];
if ($canViewPaymentHistory) {
    $safeScope = getSafeScopeSql('ps');
    $sourceSafeScope = getSafeReferenceScopeSql('pop.payment_source_id');
    // Standard PO payments use payment_source_id; some older installations
    // also have a safe_id reference. Only filter that column when it exists.
    $legacySafeScope = tableHasColumn('purchase_order_payments', 'safe_id')
        ? getSafeReferenceScopeSql('pop.safe_id') : '1=1';
    $sourceBankScope = getBankReferenceScopeSql('pop.payment_source_id');
    $stmt = $pdo->prepare("
        SELECT pop.*, u.name AS created_by_name, COALESCE(ps.name, pb.bank_name, pp.name) AS payment_source_name
        FROM purchase_order_payments pop
        JOIN users u ON pop.created_by = u.id
        LEFT JOIN safes ps ON pop.payment_source_type = 'safe' AND ps.id = pop.payment_source_id AND $safeScope
        LEFT JOIN bank_accounts pb ON pop.payment_source_type = 'bank' AND pb.id = pop.payment_source_id
        LEFT JOIN personal_accounts pp ON pop.payment_source_type = 'personal' AND pp.id = pop.payment_source_id
        WHERE pop.purchase_order_id = ? AND $legacySafeScope
          AND (pop.payment_source_type IS NULL OR pop.payment_source_type <> 'safe' OR $sourceSafeScope)
          AND (pop.payment_source_type IS NULL OR pop.payment_source_type <> 'bank' OR $sourceBankScope)
        ORDER BY pop.transaction_date DESC, pop.created_at DESC
    ");
    $stmt->execute([$po_id]);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($payments)) {
        $paymentIds = array_column($payments, 'id');
        $placeholders = implode(',', array_fill(0, count($paymentIds), '?'));
        $stmt = $pdo->prepare("SELECT purchase_order_payment_id, file_path, original_name FROM purchase_order_payment_attachments WHERE purchase_order_payment_id IN ($placeholders) ORDER BY created_at ASC");
        $stmt->execute($paymentIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $paymentAttachmentsByPayment[$row['purchase_order_payment_id']][] = $row;
        }
    }
}

$stmt = $pdo->prepare("
    SELECT por.*, u.name AS created_by_name
    FROM purchase_order_receipts por
    JOIN users u ON por.created_by = u.id
    WHERE por.purchase_order_id = ?
    ORDER BY por.created_at DESC
");
$stmt->execute([$po_id]);
$receipts = $stmt->fetchAll(PDO::FETCH_ASSOC);

$receiptImagesByReceipt = [];
if (!empty($receipts)) {
    $receiptIds = array_column($receipts, 'id');
    $placeholders = implode(',', array_fill(0, count($receiptIds), '?'));
    $stmt = $pdo->prepare("SELECT purchase_order_receipt_id, file_path, original_name FROM purchase_order_receipt_images WHERE purchase_order_receipt_id IN ($placeholders) ORDER BY created_at ASC");
    $stmt->execute($receiptIds);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $receiptImagesByReceipt[$row['purchase_order_receipt_id']][] = $row;
    }
}

// Handle status update
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_status'])) {
    if (!$canUpdatePOStatus) {
        setAlert('danger', "You don't have permission to update PO status.");
        redirect('po_details.php?id=' . $po_id);
    }
    $new_status = trim((string)($_POST['status'] ?? ''));
    $allowedTransitions = [
        'new' => ['new', 'ordered', 'cancelled'],
        'ordered' => ['ordered', 'cancelled'],
        'partially-received' => ['partially-received', 'cancelled'],
    ];
    
    // Validate status change
    if (!isset($allowedTransitions[$po['status']]) || !in_array($new_status, $allowedTransitions[$po['status']], true)) {
        $_SESSION['error'] = "That purchase order status change is not allowed.";
        header("Location: po_details.php?id=" . $po_id);
        exit();
    }

    try {
        $stmt = $pdo->prepare("UPDATE purchase_orders SET status = ? WHERE id = ?");
        $stmt->execute([$new_status, $po_id]);

        if ($new_status !== $po['status']) {
            logActivity(
                "Updated Purchase Order #$po_id status",
                ['status' => ['from' => $po['status'], 'to' => $new_status]],
                'update',
                'purchase_order',
                $po_id
            );
        }

        $_SESSION['success'] = "Purchase order status updated successfully!";
        header("Location: po_details.php?id=" . $po_id);
        exit();
    } catch (PDOException $e) {
        $_SESSION['error'] = "Error updating purchase order status: " . $e->getMessage();
    }
}

$page_title = 'Purchase Order Details';
require_once '../../includes/header.php';

?>

<div class="container mt-4">
    <h2>Purchase Order Details</h2>
    
    <?php include '../../includes/messages.php'; ?>
    
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h4>Purchase Order #<?= $po['id'] ?></h4>
            <div>
                <a href="po_list.php" class="btn btn-sm btn-secondary">Back to List</a>
                <?php if ($po['status'] !== 'cancelled') : ?>
                    <a href="print_receive_form.php?id=<?= $po_id ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-dark">
                        <i class="fas fa-print me-1"></i>Print Receive Form
                    </a>
                <?php endif; ?>
                <?php if ($po['status'] == 'new') : ?>
                    <a href="create_po.php?edit=<?= $po_id ?>" class="btn btn-sm btn-warning">Edit</a>
                <?php endif; ?>
                <?php if (in_array($po['status'], ['new', 'ordered', 'partially-received']) && hasPermission('purchases.receive')) : ?>
                    <a href="receive_items.php?po_id=<?= $po_id ?>" class="btn btn-sm btn-success">Receive Items</a>
                <?php endif; ?>
                <?php if (in_array($po['status'], ['received', 'partially-received']) && hasPermission('purchases.receive')) : ?>
                    <button type="button" class="btn btn-sm btn-danger js-undo-receipt" data-po-id="<?= $po_id ?>">Undo Receipt</button>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-body">
            <div class="row mb-4">
                <div class="col-md-6">
                    <h5>Vendor Information</h5>
                    <p><strong>Vendor:</strong> <?= htmlspecialchars($po['vendor_name']) ?></p>
                    <?php if (hasPermission('contacts.view')): ?>
                        <p><strong>Contact Person:</strong> <?= htmlspecialchars($po['contact_name'] ?? 'No contact') ?></p>
                    <?php endif; ?>
                    <?php if ($canViewPhoneNumbers): ?>
                        <p><strong>Contact Phone:</strong> <?= htmlspecialchars($po['contact_phone'] ?? 'N/A') ?></p>
                    <?php endif; ?>
                </div>
                <div class="col-md-6">
                    <h5>Order Information</h5>
                    <p><strong>Order Date:</strong> <?= date('M d, Y', strtotime($po['order_date'])) ?></p>
                    <p><strong>Created By:</strong> <?= htmlspecialchars($po['created_by_name'] ?? 'Unknown user') ?></p>
                    <p><strong>Warehouse Destination:</strong> <?= htmlspecialchars($po['warehouse_location'] ?? 'Not specified') ?></p>
                    <p>
                        <strong>Status:</strong> 
                        <?php 
                        $status_class = [
                            'new' => 'bg-secondary',
                            'ordered' => 'bg-primary',
                            'partially-received' => 'bg-info',
                            'received' => 'bg-success',
                            'cancelled' => 'bg-danger'
                        ];
                        ?>
                        <span class="badge <?= $status_class[$po['status']] ?>">
                            <?= ucwords(str_replace('-', ' ', $po['status'])) ?>
                        </span>
                    </p>
                </div>
            </div>
            
            <div class="row mb-4">
                <div class="col-md-12">
                    <h5>Purchase Order Items</h5>
                    <table class="table table-striped">
                        <thead>
                            <tr>
                                <th>SKU</th>
                                <th>Product</th>
                                <th>Unit</th>
	                                <th>Ordered Qty</th>
	                                <th>Received Qty</th>
	                                <th>Current Stock</th>
                                    <?php if ($canViewPOPrices): ?>
	                                <th>Unit Price</th>
	                                <th>Total</th>
                                    <?php endif; ?>
	                            </tr>
	                        </thead>
	                        <tbody>
	                            <?php foreach ($items as $item) : ?>
	                                <tr>
	                                    <td><?= htmlspecialchars($item['sku']) ?></td>
	                                    <td><?= htmlspecialchars($item['product_name']) ?></td>
	                                    <td><?= $item['unit'] ? '<span class="badge bg-secondary">' . htmlspecialchars($item['unit']) . '</span>' : '-' ?></td>
	                                    <td><?= $item['quantity'] ?></td>
	                                    <td><?= $item['received_quantity'] ?? 0 ?></td>
	                                    <td><?= number_format($item['current_stock'] ?? 0, 2) ?></td>
                                        <?php if ($canViewPOPrices): ?>
	                                    <td><?= number_format($item['unit_price'], 2) ?></td>
	                                    <td><?= number_format($item['total_price'], 2) ?></td>
                                        <?php endif; ?>
	                                </tr>
	                            <?php endforeach; ?>
	                        </tbody>
	                        <?php if ($canViewPOPrices): ?>
                        <tfoot>
                            <tr>
	                                <td colspan="7" class="text-end"><strong>Subtotal:</strong></td>
                                <td><?= number_format($po['total_amount'], 2) ?></td>
                            </tr>
                            <tr>
	                                <td colspan="7" class="text-end"><strong>Paid Amount:</strong></td>
                                <td><?= number_format($po['paid_amount'], 2) ?></td>
                            </tr>
                            <tr>
	                                <td colspan="7" class="text-end"><strong>Balance:</strong></td>
                                <td class="<?= ($po['total_amount'] - $po['paid_amount']) > 0 ? 'text-danger' : 'text-success' ?>">
                                    <?= number_format($po['total_amount'] - $po['paid_amount'], 2) ?>
                                </td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
            
            <div class="row">
	                <?php if ($canViewPaymentHistory): ?>
                <div class="col-md-6">
                    <h5>Payment History</h5>
                    <?php if (empty($payments)) : ?>
                        <p>No payments recorded yet.</p>
                    <?php else : ?>
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th data-date-sort>Date</th>
                                    <th>Amount</th>
                                    <th>Method</th>
                                    <th>Paid From</th>
                                    <th>By</th>
                                    <th>Screenshot</th>
                                    <?php if ($canDeletePayments): ?>
                                        <th class="text-end">Actions</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($payments as $payment) : ?>
                                    <tr>
                                        <td data-order="<?= dateSortValue($payment['transaction_date']) ?>"><?= date('M d, Y', strtotime($payment['transaction_date'])) ?></td>
                                        <td><?= number_format($payment['amount'], 2) ?></td>
                                        <td><?= ucfirst($payment['payment_method']) ?></td>
                                        <td><?= e($payment['payment_method'] === 'wallet' ? 'Vendor Wallet' : ($payment['payment_source_name'] ? ucfirst($payment['payment_source_type']) . ' — ' . $payment['payment_source_name'] : 'Not recorded')); ?></td>
                                        <td><?= htmlspecialchars($payment['created_by_name']) ?></td>
                                        <td>
                                            <?php echo renderAttachmentThumbnails($paymentAttachmentsByPayment[$payment['id']] ?? []); ?>
                                        </td>
                                        <?php if ($canDeletePayments): ?>
                                            <td class="text-end">
                                                <?php renderFinanceDeletionRequest('purchase_payment', $payment['id']); ?>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                
                <div class="col-md-6">
                    <h5>Receiving Images</h5>
                    <?php if (empty($receipts)) : ?>
                        <p>No receiving images uploaded yet.</p>
                    <?php else : ?>
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th data-date-sort aria-sort="descending">Date</th>
                                    <th>By</th>
                                    <th>Image</th>
                                    <th>Notes</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($receipts as $receiptIndex => $receipt) : ?>
                                    <?php $isLatestReceipt = ($receiptIndex === 0); ?>
                                    <tr class="<?= $isLatestReceipt ? 'table-success fw-semibold' : 'text-muted opacity-50' ?>">
                                        <td data-order="<?= dateSortValue($receipt['created_at']) ?>">
                                            <?= date('M d, Y H:i', strtotime($receipt['created_at'])) ?>
                                            <?php if ($isLatestReceipt) : ?>
                                                <span class="badge bg-success ms-1">Latest</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($receipt['created_by_name']) ?></td>
                                        <td>
                                            <?php echo renderAttachmentThumbnails($receiptImagesByReceipt[$receipt['id']] ?? []); ?>
                                        </td>
                                        <td><?= htmlspecialchars($receipt['notes'] ?? '') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                    <hr>
                    <h5>Order Notes</h5>
                    <p><?= nl2br(htmlspecialchars($po['notes'] ?? 'No notes available')) ?></p>

                    <h5>Purchase Order Images</h5>
                    <?php if (empty($poImages)): ?>
                        <p class="text-muted">No purchase order images uploaded.</p>
                    <?php else: ?>
                        <?= renderAttachmentThumbnails($poImages) ?>
                    <?php endif; ?>
                    
                    <?php if ($canUpdatePOStatus && !in_array($po['status'], ['received', 'cancelled'])) : ?>
                        <hr>
                        <h5>Update Status</h5>
                        <form method="post">
                            <div class="input-group mb-3">
                                <select class="form-select" name="status">
                                    <?php if ($po['status'] == 'new'): ?>
                                        <option value="new" selected>New (Draft)</option>
                                        <option value="ordered">Mark as Ordered</option>
                                    <?php elseif ($po['status'] == 'ordered'): ?>
                                        <option value="ordered" selected>Ordered</option>
                                    <?php elseif ($po['status'] == 'partially-received'): ?>
                                        <option value="partially-received" selected disabled>Partially Received</option>
                                    <?php endif; ?>
                                    <option value="cancelled" <?= $po['status'] == 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
                                </select>
                                <button type="submit" name="update_status" class="btn btn-primary">Update</button>
                            </div>
                        </form>
                    <?php endif; ?>

	                    <?php if ($canViewPOPrices && hasPermission('finance.po_payment.process') && $po['status'] != 'cancelled' && ($po['total_amount'] - $po['paid_amount']) > 0) : ?>
                        <a href="process_payment.php?po_id=<?= $po_id ?>" class="btn btn-success">Record Payment</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Delete payment logic
        const deleteButtons = document.querySelectorAll('.js-delete-payment');
        deleteButtons.forEach(btn => {
            btn.addEventListener('click', function() {
                const id = this.dataset.id;
                const amount = this.dataset.amount;
                if (confirm(`Request approval to delete this payment of ${amount}? This will restore the PO balance and reverse wallet impacts if any.`)) {
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = 'delete_payment.php';
                    
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'payment_id';
                    input.value = id;
                    
                    form.appendChild(input);
                    const token = document.createElement('input');
                    token.type = 'hidden'; token.name = 'deletion_token'; token.value = <?= json_encode(financeDeletionToken()) ?>;
                    form.appendChild(token);
                    document.body.appendChild(form);
                    form.submit();
                }
            });
        });

        // Undo receipt logic
        const undoBtn = document.querySelector('.js-undo-receipt');
        if (undoBtn) {
            undoBtn.addEventListener('click', function() {
                if (confirm('Are you sure you want to UNDO the receipt? This will subtract received quantities from inventory and reset the PO status to "Ordered". This cannot be reversed.')) {
                    const transactionDate = prompt('Transaction date (YYYY-MM-DD):', '<?= date('Y-m-d'); ?>');
                    if (!transactionDate) return;
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = 'undo_receipt.php';
                    
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'po_id';
                    input.value = this.dataset.poId;

                    const dateInput = document.createElement('input');
                    dateInput.type = 'hidden';
                    dateInput.name = 'transaction_date';
                    dateInput.value = transactionDate;
                    
                    form.appendChild(input);
                    form.appendChild(dateInput);
                    document.body.appendChild(form);
                    form.submit();
                }
            });
        }
    });
</script>

<?php require_once '../../includes/footer.php'; ?>
