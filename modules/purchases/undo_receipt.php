<?php
require_once '../../includes/auth.php';
require_once '../../config/database.php';
require_once '../../includes/functions.php';

// Permission check
if (!hasPermission('purchases.receive')) {
    setAlert('danger', "You don't have permission to undo receipts.");
    header("Location: po_list.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['po_id'])) {
    $po_id = (int)$_POST['po_id'];
    $transactionDate = normalizeTransactionDate($_POST['transaction_date'] ?? '');

    if ($transactionDate === null) {
        setAlert('danger', 'Enter a valid transaction date.');
        redirect('po_details.php?id=' . $po_id);
    }
    
    try {
        $pdo->beginTransaction();

        // 1. Fetch PO details
        $stmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
        $stmt->execute([$po_id]);
        $po = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$po) {
            throw new Exception("Purchase Order not found.");
        }

        if ($po['status'] === 'new' || $po['status'] === 'cancelled') {
            throw new Exception("Cannot undo receipt for a PO in status: " . $po['status']);
        }

        $stmt = $pdo->prepare("SELECT * FROM purchase_order_items WHERE purchase_order_id = ? AND received_quantity > 0 FOR UPDATE");
        $stmt->execute([$po_id]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $movements = tableExists('inventory_stock_logs')
            ? $pdo->prepare("SELECT inventory_id, SUM(change_quantity) AS received
                FROM inventory_stock_logs WHERE source_id = ? AND product_id = ?
                AND source_type IN ('purchase_receipt', 'purchase_receipt_undo')
                GROUP BY inventory_id HAVING SUM(change_quantity) <> 0 ORDER BY inventory_id")
            : null;
        $legacyWarehouse = $pdo->prepare('SELECT id FROM inventories WHERE name = ? LIMIT 1');
        $readStock = $pdo->prepare("SELECT quantity FROM inventory_products WHERE inventory_id = ? AND product_id = ? FOR UPDATE");
        $deductStock = $pdo->prepare("UPDATE inventory_products SET quantity = quantity - ? WHERE inventory_id = ? AND product_id = ?");
        $recordMovement = $movements
            ? $pdo->prepare("INSERT INTO inventory_stock_logs
                (inventory_id, product_id, change_quantity, quantity_before, quantity_after, source_type, source_id, unit_price, notes, created_by)
                VALUES (?, ?, ?, ?, ?, 'purchase_receipt_undo', ?, ?, ?, ?)")
            : null;
        $reversed_value = 0.0;

        foreach ($items as $item) {
            $received_qty = (float)$item['received_quantity'];
            $product_id = (int)$item['product_id'];
            $reversed_value += $received_qty * (float)$item['unit_price'];
            $allocations = [];
            if ($movements) {
                $movements->execute([$item['id'], $product_id]);
                $allocations = $movements->fetchAll(PDO::FETCH_ASSOC);
            }
            if (!$allocations && isAdminUser()) {
                // Retain the legacy fallback for receipts created before stock logging.
                $legacyWarehouse->execute([$po['warehouse_location']]);
                $allocations[] = ['inventory_id' => $legacyWarehouse->fetchColumn() ?: 1, 'received' => $received_qty];
            }
            if (!$allocations || abs(array_sum(array_column($allocations, 'received')) - $received_qty) >= 0.005) {
                throw new DomainException('This receipt requires inventory reconciliation before it can be undone.');
            }
            foreach ($allocations as $allocation) {
                $inventoryId = (int)$allocation['inventory_id'];
                $quantity = (float)$allocation['received'];
                if (!canAccessInventory($inventoryId)) {
                    throw new DomainException('A receipt inventory is outside your assigned locations.');
                }
                $readStock->execute([$inventoryId, $product_id]);
                $quantityBefore = $readStock->fetchColumn();
                if ($quantity <= 0 || $quantityBefore === false || (float)$quantityBefore < $quantity) {
                    throw new DomainException('The original receipt stock is unavailable. Reconcile the inventory before undoing the receipt.');
                }
                $deductStock->execute([$quantity, $inventoryId, $product_id]);
                $recordMovement?->execute([
                    $inventoryId, $product_id, -$quantity, $quantityBefore, (float)$quantityBefore - $quantity,
                    $item['id'], $item['unit_price'], 'Undo receipt for Purchase Order #' . $po_id, $_SESSION['user_id'],
                ]);
            }

            // Reset item received quantity and total_price
            $stmt = $pdo->prepare("UPDATE purchase_order_items SET received_quantity = 0, total_price = 0 WHERE id = ?");
            $stmt->execute([$item['id']]);
        }

        // 4. Update PO status and total_amount
        $stmt = $pdo->prepare("UPDATE purchase_orders SET status = 'ordered', total_amount = 0 WHERE id = ?");
        $stmt->execute([$po_id]);

        // 5. Reverse the wallet draw-down recorded when the goods were received
        if ($reversed_value > 0) {
            $stmt = $pdo->prepare("UPDATE vendors SET wallet_balance = wallet_balance + ? WHERE id = ?");
            $stmt->execute([$reversed_value, $po['vendor_id']]);

            $stmt = $pdo->prepare("
                INSERT INTO vendor_wallet_transactions
                (vendor_id, amount, type, reference_id, reference_type, notes, transaction_date, created_by)
                VALUES (?, ?, 'refund', ?, 'purchase_order', ?, ?, ?)
            ");
            $stmt->execute([
                $po['vendor_id'],
                $reversed_value,
                $po_id,
                'Reversal of goods received against PO #' . $po_id,
                $transactionDate,
                $_SESSION['user_id']
            ]);
        }

        $pdo->commit();
        logActivity("Undid receipt for Purchase Order #$po_id. Inventory stock reversed and PO status reset to 'ordered'.");
        setAlert('success', "Receipt reversed successfully. Inventory stock has been updated, and the PO is now back to 'Ordered' status.");

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        setAlert('danger', "System error undoing receipt: " . $e->getMessage());
    }
}

$redirect = $_SERVER['HTTP_REFERER'] ?: 'po_list.php';
header("Location: $redirect");
exit();
