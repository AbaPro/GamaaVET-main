<?php
require_once '../../includes/auth.php';
require_once '../../config/database.php';

// Permission check
if (!hasPermission('purchases.receive')) {
    $_SESSION['error'] = "You don't have permission to access this page";
    header("Location: ../../dashboard.php");
    exit();
}

// Get PO ID
$po_id = $_GET['po_id'] ?? 0;

// Fetch PO details
$stmt = $pdo->prepare("
    SELECT po.*, v.name AS vendor_name
    FROM purchase_orders po
    JOIN vendors v ON po.vendor_id = v.id
    WHERE po.id = ? AND po.status IN ('new', 'ordered', 'partially-received')
");
$stmt->execute([$po_id]);
$po = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$po) {
    $_SESSION['error'] = "Purchase order not found or cannot receive items";
    header("Location: po_list.php");
    exit();
}

// Fetch PO items
$stmt = $pdo->prepare("
    SELECT poi.*, p.name AS product_name, p.sku, p.barcode
    FROM purchase_order_items poi
    JOIN products p ON poi.product_id = p.id
    WHERE poi.purchase_order_id = ?
");
$stmt->execute([$po_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch only inventories available in the currently selected login channel.
$inventoryScope = getInventoryChannelScopeSql('i');
$inventories = $pdo->query("
    SELECT i.id, i.name
    FROM inventories i
    WHERE i.is_active = 1 AND i.system_key IS NULL AND $inventoryScope
    ORDER BY i.name
")->fetchAll(PDO::FETCH_ASSOC);
$allowedInventoryIds = array_fill_keys(array_map('intval', array_column($inventories, 'id')), true);

// Handle item receipt
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $uploadedReceiptImages = [];
    $transactionDate = normalizeTransactionDate($_POST['transaction_date'] ?? '');

    if ($transactionDate === null) {
        $_SESSION['error'] = 'Enter a valid transaction date.';
        header("Location: receive_items.php?po_id=" . $po_id);
        exit();
    }

    try {
        $pdo->beginTransaction();

        $receiptImageError = null;
        $uploadedReceiptImages = uploadImageAttachments(
            'receipt_image',
            'assets/uploads/po_receipts',
            'po_receipt_' . (int)$po_id,
            1, // required: at least 1
            $receiptImageError
        );

        if ($receiptImageError !== null) {
            throw new Exception($receiptImageError);
        }

        $all_received = true;
        $some_received = false;
        $stockLogs = [];
        $priceLogs = [];
        $received_value = 0.0;

        // Update received quantities
        foreach ($items as $item) {
            $received_qty = (float)($_POST['received_qty'][$item['id']] ?? 0);
            $inventory_id = (int)($_POST['inventory_id'][$item['id']] ?? 1);
            $max_qty = $item['quantity'] - ($item['received_quantity'] ?? 0);
            
            if ($received_qty > 0 && $received_qty <= $max_qty) {
                if (!isset($allowedInventoryIds[$inventory_id]) || !canAddProductToInventory($inventory_id, (int)$item['product_id'])) {
                    throw new Exception("The selected inventory cannot receive this product.");
                }
                $some_received = true;
                $received_value += $received_qty * (float)$item['unit_price'];
                $beforeStmt = $pdo->prepare("SELECT quantity FROM inventory_products WHERE inventory_id = ? AND product_id = ? LIMIT 1");
                $beforeStmt->execute([$inventory_id, $item['product_id']]);
                $quantityBefore = (float)($beforeStmt->fetchColumn() ?: 0);
                
                // Update PO item received quantity
                // Update PO item received quantity and total price based on received quantity
                $stmt = $pdo->prepare("
                    UPDATE purchase_order_items 
                    SET received_quantity = received_quantity + ?,
                        total_price = (received_quantity) * unit_price
                    WHERE id = ?
                ");
                $stmt->execute([$received_qty, $item['id']]);
                
                // Update inventory
                $stmt = $pdo->prepare("
                    INSERT INTO inventory_products (inventory_id, product_id, quantity)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE quantity = quantity + ?
                ");
                $stmt->execute([$inventory_id, $item['product_id'], $received_qty, $received_qty]);
                $stockLogs[] = [
                    'inventory_id' => $inventory_id,
                    'product_id' => (int)$item['product_id'],
                    'change_quantity' => $received_qty,
                    'quantity_before' => $quantityBefore,
                    'quantity_after' => $quantityBefore + $received_qty,
                    'source_id' => (int)$item['id'],
                    'unit_price' => (float)$item['unit_price'],
                    'notes' => 'Purchase order receipt #' . $po_id,
                ];
                $priceLogs[] = [
                    'product_id' => (int)$item['product_id'],
                    'price' => (float)$item['unit_price'],
                    'quantity' => $received_qty,
                    'source_id' => (int)$item['id'],
                    'notes' => 'Purchase order receipt #' . $po_id,
                ];
            }
            
            // Check if this item is now fully received (considering the new quantity)
            if (($item['received_quantity'] + $received_qty) < $item['quantity']) {
                $all_received = false;
            }
        }
        
        if (!$some_received) {
            throw new Exception("No items were received. Please enter quantities.");
        }
        
        // Recalculate the entire PO total_amount based on what has actually been received
        $calcStmt = $pdo->prepare("
            SELECT COALESCE(SUM(received_quantity * unit_price), 0) 
            FROM purchase_order_items 
            WHERE purchase_order_id = ?
        ");
        $calcStmt->execute([$po_id]);
        $new_total_amount = (float)$calcStmt->fetchColumn();

        // Update PO status and total amount
        $new_status = $all_received ? 'received' : 'partially-received';
        $stmt = $pdo->prepare("UPDATE purchase_orders SET status = ?, total_amount = ? WHERE id = ?");
        $stmt->execute([$new_status, $new_total_amount, $po_id]);

        $notes = trim($_POST['notes'] ?? '');
        $stmt = $pdo->prepare("
            INSERT INTO purchase_order_receipts
            (purchase_order_id, notes, created_by)
            VALUES (?, ?, ?)
        ");
        $stmt->execute([
            $po_id,
            $notes !== '' ? $notes : null,
            $_SESSION['user_id']
        ]);
        $receipt_id = $pdo->lastInsertId();

        $imgStmt = $pdo->prepare("INSERT INTO purchase_order_receipt_images (purchase_order_receipt_id, file_path, original_name, created_by) VALUES (?, ?, ?, ?)");
        foreach ($uploadedReceiptImages as $file) {
            $imgStmt->execute([$receipt_id, $file['path'], $file['original_name'], $_SESSION['user_id']]);
        }

        // Receiving goods creates an amount owed to the vendor, which draws down
        // their credit balance (positive wallet_balance = credit we hold with them).
        if ($received_value > 0) {
            $stmt = $pdo->prepare("UPDATE vendors SET wallet_balance = wallet_balance - ? WHERE id = ?");
            $stmt->execute([$received_value, $po['vendor_id']]);

            $stmt = $pdo->prepare("
                INSERT INTO vendor_wallet_transactions
                (vendor_id, amount, type, reference_id, reference_type, notes, transaction_date, created_by)
                VALUES (?, ?, 'withdrawal', ?, 'purchase_order', ?, ?, ?)
            ");
            $stmt->execute([
                $po['vendor_id'],
                $received_value,
                $po_id,
                'Goods received against PO #' . $po_id . ($notes !== '' ? ' - ' . $notes : ''),
                $transactionDate,
                $_SESSION['user_id']
            ]);
        }

        $pdo->commit();
        foreach ($stockLogs as $stockLog) {
            logInventoryStockChange(
                $stockLog['inventory_id'],
                $stockLog['product_id'],
                $stockLog['change_quantity'],
                $stockLog['quantity_before'],
                $stockLog['quantity_after'],
                'purchase_receipt',
                $stockLog['source_id'],
                $stockLog['unit_price'],
                null,
                $stockLog['notes']
            );
        }
        foreach ($priceLogs as $priceLog) {
            logProductPrice($priceLog['product_id'], 'unit', $priceLog['price'], $priceLog['quantity'], 'purchase_receipt', $priceLog['source_id'], $priceLog['notes']);
        }
        
        logActivity("Received items for Purchase Order #$po_id", ['status' => $new_status, 'received_value' => $received_value], 'update', 'purchase_order', $po_id);
        $_SESSION['success'] = "Items received successfully! PO status updated to " . $new_status;
        header("Location: po_details.php?id=" . $po_id);
        exit();
    } catch (Exception $e) {
        $pdo->rollBack();
        foreach ($uploadedReceiptImages as $file) {
            $full = ROOT_PATH . '/' . $file['path'];
            if (is_file($full)) {
                unlink($full);
            }
        }
        $_SESSION['error'] = "Error receiving items: " . $e->getMessage();
    }
}

require_once '../../includes/header.php';
?>

<div class="container mt-4">
    <h2>Receive Items Against PO</h2>
    
    <?php include '../../includes/messages.php'; ?>
    
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h4 class="mb-0">Purchase Order #<?= $po['id'] ?></h4>
            <a href="print_receive_form.php?id=<?= (int)$po['id'] ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-dark">
                <i class="fas fa-print me-1"></i>Print Receive Form
            </a>
        </div>
        <div class="card-body">
            <div class="row mb-4">
                <div class="col-md-6">
                    <p><strong>Vendor:</strong> <?= htmlspecialchars($po['vendor_name']) ?></p>
                    <p><strong>Order Date:</strong> <?= date('M d, Y', strtotime($po['order_date'])) ?></p>
                </div>
                <div class="col-md-6">
                    <p><strong>Current Status:</strong> <?= ucwords(str_replace('-', ' ', $po['status'])) ?></p>
                    <p><strong>Total Amount:</strong> <?= number_format($po['total_amount'], 2) ?></p>
                </div>
            </div>
            
            <form method="post" enctype="multipart/form-data">
                <div class="table-responsive">
                    <table class="table table-striped">
                        <thead>
                            <tr>
                                <th>Product</th>
                                <th>Unit</th>
                                <th>Ordered Qty</th>
                                <th>Previously Received</th>
                                <th>Pending</th>
                                <th>Receiving Now</th>
                                <th>Inventory Location</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item) : 
                                $pending_qty = $item['quantity'] - ($item['received_quantity'] ?? 0);
                            ?>
                                <tr>
                                    <td>
                                        <?= htmlspecialchars($item['product_name']) ?>
                                        <input type="hidden" name="item_ids[]" value="<?= $item['id'] ?>">
                                    </td>
                                    <td><?= $item['unit'] ? '<span class="badge bg-secondary">' . htmlspecialchars($item['unit']) . '</span>' : '-' ?></td>
                                    <td><?= $item['quantity'] ?></td>
                                    <td><?= $item['received_quantity'] ?? 0 ?></td>
                                    <td><?= $pending_qty ?></td>
                                    <td>
                                        <input type="number" class="form-control"
                                               name="received_qty[<?= $item['id'] ?>]"
                                               min="0" max="<?= $pending_qty ?>" step="0.01" value="0">
                                    </td>
                                    <td>
                                        <select class="form-select" name="inventory_id[<?= $item['id'] ?>]">
                                            <?php foreach ($inventories as $inv) : ?>
                                                <option value="<?= $inv['id'] ?>" <?= ($inv['name'] == ($po['warehouse_location'] ?? '')) ? 'selected' : ($inv['id'] == 1 ? 'selected' : '') ?>>
                                                    <?= htmlspecialchars($inv['name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <div class="mt-4">
                    <div class="form-group mb-3">
                        <label for="transaction_date" class="form-label">Transaction Date</label>
                        <input type="date" class="form-control" id="transaction_date" name="transaction_date" value="<?= date('Y-m-d'); ?>" required>
                        <small class="text-muted">Used for the vendor wallet movement created by this receipt.</small>
                    </div>
                    <div class="form-group">
                        <label for="notes" class="form-label">Receiving Notes</label>
                        <textarea class="form-control" id="notes" name="notes" rows="2"></textarea>
                    </div>

                    <div class="form-group mt-3">
                        <label for="receipt_image" class="form-label">Receipt Image <span class="text-danger">*</span></label>
                        <input type="file" class="form-control" id="receipt_image" name="receipt_image[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple required>
                        <small class="text-muted">Attach the received items image or receipt. JPG, PNG, GIF, WEBP, max 5MB.</small>
                    </div>
                    
                    <div class="d-flex justify-content-between mt-3">
                        <a href="po_details.php?id=<?= $po_id ?>" class="btn btn-secondary">Cancel</a>
                        <button type="submit" class="btn btn-primary">Receive Items</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once '../../includes/footer.php'; ?>

<script>
$(document).ready(function() {
    $('form').on('submit', function(e) {
        let someReceived = false;
        $('input[name^="received_qty"]').each(function() {
            if (parseFloat($(this).val()) > 0) {
                someReceived = true;
            }
        });
        
        if (!someReceived) {
            e.preventDefault();
            alert('Please enter a quantity for at least one item.');
            return;
        }

        if (!$('#receipt_image').val()) {
            e.preventDefault();
            alert('Please upload a receipt image.');
        }
    });
});
</script>
