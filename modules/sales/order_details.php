<?php
require_once '../../includes/auth.php';
require_once __DIR__ . '/../finance/deletion_approval.php';
require_once '../../config/database.php';
require_once __DIR__ . '/../manufacturing/primary.php';

// Permission check
if (!hasPermission('sales.orders.view')) {
    $_SESSION['error'] = "You don't have permission to access this page";
    header("Location: ../../dashboard.php");
    exit();
}

// Get order ID
$order_id = $_GET['id'] ?? 0;
if (!canAccessOrder($order_id)) {
    $_SESSION['error'] = 'You do not have permission to view this order.';
    header('Location: order_list.php');
    exit();
}

// Fetch order details
$stmt = $pdo->prepare("
    SELECT o.*, c.name AS customer_name, cc.name AS contact_name, 
           cc.phone AS contact_phone, u.name AS created_by_name,
           f.name AS factory_name
    FROM orders o
    JOIN customers c ON o.customer_id = c.id
    JOIN customer_contacts cc ON o.contact_id = cc.id
    JOIN users u ON o.created_by = u.id
    LEFT JOIN factories f ON o.factory_id = f.id
    WHERE o.id = ?
");
$stmt->execute([$order_id]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$order) {
    $_SESSION['error'] = "Order not found";
    header("Location: order_list.php");
    exit();
}

$isDelivered = $order['status'] === 'delivered';
$canViewOrderPrices = hasPermission('sales.orders.price.view');
$canViewPricingSummary = $canViewOrderPrices && hasPermission('sales.orders.pricing_summary.view');
$canPrintInvoice = hasPermission('sales.orders.print_invoice');
$canPrintStatement = hasPermission('sales.orders.print_statement');
$pricingCostColumns = $canViewPricingSummary ? ', p.unit AS product_unit, p.cost_price AS manual_cost_price' : '';

// Fetch order items
$stmt = $pdo->prepare("
    SELECT oi.*, p.name AS product_name, p.sku, p.barcode, p.type$pricingCostColumns,
           (SELECT COALESCE(SUM(ip.quantity), 0) FROM inventory_products ip JOIN inventories si ON si.id = ip.inventory_id WHERE ip.product_id = p.id AND (si.system_key IS NULL OR si.system_key <> 'manufacturing_waste') AND " . getInventoryScopeSql('si') . ") as current_stock
    FROM order_items oi
    JOIN products p ON oi.product_id = p.id
    WHERE oi.order_id = ?
");
$stmt->execute([$order_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);
$primaryStockByProduct = [];
if (($_SESSION['login_region'] ?? 'factory') === 'factory') {
    foreach ($items as $item) $primaryStockByProduct[(int)$item['product_id']] = manufacturing_primary_availability($pdo, (int)$item['product_id']);
}

$manufacturedProductIds = [];
$primaryUsedByProduct = [];
if (($_SESSION['login_region'] ?? 'factory') === 'factory') {
    // Manufacturing data belongs exclusively to the Factory channel.
    $locationScope = getLocationReferenceScopeSql('mo.location_id');
    $mfgStmt = $pdo->prepare("SELECT mo.product_id,
        SUM(CASE WHEN $locationScope THEN COALESCE(po.primary_used_quantity, 0) END) AS primary_used
        FROM manufacturing_orders mo LEFT JOIN manufacturing_packaging_output po ON po.manufacturing_order_id = mo.id
        WHERE mo.sales_order_id = ? GROUP BY mo.product_id");
    $mfgStmt->execute([$order_id]);
    foreach ($mfgStmt->fetchAll(PDO::FETCH_ASSOC) as $manufactured) {
        $manufacturedProductIds[(int)$manufactured['product_id']] = true;
        if ($manufactured['primary_used'] !== null) {
            $primaryUsedByProduct[(int)$manufactured['product_id']] = (int)$manufactured['primary_used'];
        }
    }
}

$canViewFinalPrices = $canViewOrderPrices;
$canDeletePayments = hasPermission('finance.payments.delete') && hasPermission('finance.deletions.request');
$canProcessPayments = hasPermission('finance.customer_payment.process');
$canViewPaymentHistory = $canViewOrderPrices && (hasPermission('sales.orders.payments.history') || $canProcessPayments || $canDeletePayments);
$canViewPhoneNumbers = hasPermission('contacts.phone.view');

// Fetch payments without exposing another brand's safe or bank name if legacy
// data contains a cross-brand reference.
$safeScope = getSafeScopeSql('s');
$bankScope = getBankScopeSql('b');
$safePaymentScope = getSafeReferenceScopeSql('op.safe_id') . ' AND ' . getBankReferenceScopeSql('op.bank_account_id');
$stmt = $pdo->prepare("
    SELECT op.*, u.name AS created_by_name,
           s.name AS safe_name, b.bank_name AS bank_name
    FROM order_payments op
    JOIN users u ON op.created_by = u.id
    LEFT JOIN safes s ON op.safe_id = s.id AND $safeScope
    LEFT JOIN bank_accounts b ON op.bank_account_id = b.id AND $bankScope
    WHERE op.order_id = ? AND $safePaymentScope
    ORDER BY op.transaction_date DESC, op.created_at DESC
");
$stmt->execute([$order_id]);
$payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

$customerPortalNotes = [];
if (tableExists('customer_order_notes')) {
    $portalNotesStmt = $pdo->prepare("
        SELECT id, note, created_at
        FROM customer_order_notes
        WHERE order_id = ? AND customer_id = ?
        ORDER BY created_at DESC, id DESC
    ");
    $portalNotesStmt->execute([$order_id, $order['customer_id']]);
    $customerPortalNotes = $portalNotesStmt->fetchAll(PDO::FETCH_ASSOC);
}

$returns = [];
$returnsByItem = [];

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['add_return'])) {
    try {
        $order_item_id = (int)($_POST['order_item_id'] ?? 0);
        $returned_quantity = max(0, (int)($_POST['returned_quantity'] ?? 0));
        $return_reason = trim($_POST['return_reason'] ?? '');

        if ($order_item_id <= 0 || $returned_quantity <= 0) {
            throw new Exception('Please provide a valid product and quantity to register a return.');
        }

        if ($return_reason === '') {
            throw new Exception('Please provide a reason for this refund.');
        }

        $itemStmt = $pdo->prepare("
            SELECT oi.*, p.name AS product_name
            FROM order_items oi
            JOIN products p ON oi.product_id = p.id
            WHERE oi.id = ? AND oi.order_id = ?
        ");
        $itemStmt->execute([$order_item_id, $order_id]);
        $returnItem = $itemStmt->fetch(PDO::FETCH_ASSOC);

        if (!$returnItem) {
            throw new Exception('Unable to locate the selected product for this order.');
        }

        $returnedStmt = $pdo->prepare("SELECT COALESCE(SUM(returned_quantity), 0) FROM order_returns WHERE order_item_id = ?");
        $returnedStmt->execute([$order_item_id]);
        $alreadyReturned = (int)$returnedStmt->fetchColumn();
        $availableQuantity = (int)$returnItem['quantity'] - $alreadyReturned;

        if ($availableQuantity <= 0) {
            throw new Exception('All available quantities for this product have already been returned.');
        }

        if ($returned_quantity > $availableQuantity) {
            throw new Exception('Return quantity cannot exceed what remains in the order.');
        }

        $insertReturn = $pdo->prepare("
            INSERT INTO order_returns (order_id, order_item_id, product_id, returned_quantity, reason, created_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $insertReturn->execute([
            $order_id,
            $order_item_id,
            $returnItem['product_id'],
            $returned_quantity,
            $return_reason,
            $_SESSION['user_id']
        ]);

        $_SESSION['success'] = 'Return registered successfully.';
        header("Location: order_details.php?id=" . $order_id);
        exit();
    } catch (Exception $e) {
        $_SESSION['error'] = $e->getMessage();
        header("Location: order_details.php?id=" . $order_id);
        exit();
    }
}

$stmt = $pdo->prepare("
    SELECT r.*, p.name AS product_name, u.name AS created_by_name
    FROM order_returns r
    JOIN products p ON r.product_id = p.id
    JOIN users u ON r.created_by = u.id
    WHERE r.order_id = ?
    ORDER BY r.created_at DESC
");
$stmt->execute([$order_id]);
$returns = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($returns as $returnItem) {
    $returnsByItem[$returnItem['order_item_id']] = ($returnsByItem[$returnItem['order_item_id']] ?? 0) + $returnItem['returned_quantity'];
}

$itemsSubtotal = array_reduce($items, function ($carry, $item) {
    return $carry + (float)$item['total_price'];
}, 0);
$shippingAmount = $order['shipping_cost_type'] === 'manual' ? (float)$order['shipping_cost'] : 0;
$discountAmount = (float)$order['discount_amount'];
$balance = $order['total_amount'] - $order['paid_amount'];
$discountBasisMap = [
    'none' => 'No Discount (لا يوجد)',
    'product_quantity' => 'Product Count (عدد منتجات)',
    'cash' => 'Cash Discount (خصم فلوس)',
    'free_sample' => 'Free Samples (عينات مجانية)',
    'mixed' => 'Mixed (مزيج)'
];
$discountBasisLabel = $discountBasisMap[$order['discount_basis']] ?? ucwords(str_replace('-', ' ', $order['discount_basis']));

// Handle status update
$canUpdateOrderStatus = hasPermission('sales.orders.update_status');

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_status'])) {
    if (!$canUpdateOrderStatus) {
        setAlert('danger', "You don't have permission to update the order status.");
        redirect('order_details.php?id=' . $order_id);
    }
    $new_status = $_POST['status'];
    $valid_statuses = ['new', 'in-production', 'in-packing', 'delivering', 'delivered', 'returned', 'returned-refunded', 'partially-returned', 'partially-returned-refunded'];

    if (!in_array($new_status, $valid_statuses, true)) {
        $_SESSION['error'] = "Invalid status value.";
        header("Location: order_details.php?id=" . $order_id);
        exit();
    }

    try {
        $stmt = $pdo->prepare("UPDATE orders SET status = ? WHERE id = ?");
        $stmt->execute([$new_status, $order_id]);

        $_SESSION['success'] = "Order status updated successfully!";
        header("Location: order_details.php?id=" . $order_id);
        exit();
    } catch (PDOException $e) {
        $_SESSION['error'] = "Error updating order status: " . $e->getMessage();
    }
}

// Handle shipping update
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_shipping'])) {
    try {
        if (!hasPermission('sales.orders.shipping.edit')) {
            throw new Exception('You are not allowed to update shipping.');
        }

        $newShippingType = $_POST['shipping_cost_type'] === 'manual' ? 'manual' : 'none';
        $newShippingAmount = $newShippingType === 'manual' ? max(0, (float)($_POST['shipping_cost'] ?? 0)) : 0;

        $currentStmt = $pdo->prepare("SELECT shipping_cost_type, shipping_cost, total_amount FROM orders WHERE id = ?");
        $currentStmt->execute([$order_id]);
        $currentSnapshot = $currentStmt->fetch(PDO::FETCH_ASSOC);

        if (!$currentSnapshot) {
            throw new Exception('Order snapshot missing, please refresh and try again.');
        }

        $oldShipping = $currentSnapshot['shipping_cost_type'] === 'manual'
            ? (float)$currentSnapshot['shipping_cost']
            : 0;
        $newTotal = max(0, ((float)$currentSnapshot['total_amount'] - $oldShipping) + $newShippingAmount);

        $updateStmt = $pdo->prepare("UPDATE orders SET shipping_cost_type = ?, shipping_cost = ?, total_amount = ? WHERE id = ?");
        $updateStmt->execute([$newShippingType, $newShippingAmount, $newTotal, $order_id]);

        logActivity('Updated order shipping', [
            'order_id' => $order_id,
            'shipping_cost_type' => $newShippingType,
            'shipping_cost' => $newShippingAmount
        ], 'update', 'sales_order', $order_id);

        $_SESSION['success'] = 'Shipping cost updated successfully.';
    } catch (Exception $e) {
        $_SESSION['error'] = $e->getMessage();
    }

    header("Location: order_details.php?id=" . $order_id);
    exit();
}

if ($canViewPricingSummary) {
    $pricingCurrency = $order['currency'] ?? 'EGP';
    $pricingExchangeRate = $pricingCurrency === 'EGP' ? 1.0 : (float)($order['exchange_rate'] ?? 0);
    $pricingIncludesDiscount = hasPermission('sales.orders.discount.view');
    $pricingDiscount = $pricingIncludesDiscount ? $discountAmount : 0.0;
    $productCosts = $pricingExchangeRate > 0
        ? getCalculatedProductCostDetails(array_column($items, 'product_id'))
        : [];
    $pricingRows = [];
    $pricingTotalRevenue = 0.0;
    $pricingTotalCost = 0.0;
    $pricingCostsComplete = true;
    $pricedSubtotal = 0.0;
    $allocatedDiscount = 0.0;

    foreach ($items as $item) {
        $quantity = (int)$item['quantity'];
        $lineSales = (float)$item['total_price'];
        $pricedSubtotal += $lineSales;
        $cumulativeDiscount = $itemsSubtotal > 0 ? round($pricingDiscount * $pricedSubtotal / $itemsSubtotal, 2) : 0.0;
        $lineRevenue = $lineSales - ($cumulativeDiscount - $allocatedDiscount);
        $allocatedDiscount = $cumulativeDiscount;
        $pricingTotalRevenue += $lineRevenue;

        $costDetail = $productCosts[$item['product_id']] ?? [];
        $unitCost = $costDetail['value'] ?? null;
        if ($unitCost !== null && $costDetail['source'] === 'formula') {
            $units = convertProductUnitQuantity(1, $item['product_unit'], $costDetail['basis_unit']);
            $unitCost = $units === null ? $item['manual_cost_price'] : $unitCost * $units;
        }

        $unitCost = $unitCost === null ? null : $unitCost / $pricingExchangeRate;
        $lineCost = $unitCost === null ? null : round($unitCost * $quantity, 2);
        $pricingCostsComplete = $pricingCostsComplete && $lineCost !== null;
        $pricingTotalCost += $lineCost ?? 0.0;
        $pricingRows[] = [
            'name' => $item['product_name'],
            'quantity' => $quantity,
            'revenue' => $lineRevenue,
            'unit_cost' => $unitCost,
            'cost' => $lineCost,
            'profit' => $lineCost === null ? null : $lineRevenue - $lineCost,
        ];
    }
}

require_once '../../includes/header.php';
?>

<div class="container mt-4">
    <h2>Order Details</h2>
    
    <?php include '../../includes/messages.php'; ?>
    
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h4>Order #<?= htmlspecialchars($order['internal_id']) ?></h4>
            <div>
                <a href="order_list.php" class="btn btn-sm btn-secondary">Back to List</a>
                <?php if (hasPermission('sales.orders.edit') && !in_array($order['status'], ['delivered', 'returned', 'returned-refunded', 'partially-returned', 'partially-returned-refunded'], true)): ?>
                    <a href="create_order.php?id=<?= (int)$order_id ?>" class="btn btn-sm btn-warning ms-2"><i class="fas fa-edit"></i> Edit Order</a>
                <?php endif; ?>
                <?php if ($canPrintInvoice): ?>
                    <a href="generate_invoice.php?id=<?= (int)$order_id ?>&amp;download=1" class="btn btn-sm btn-primary ms-2">Download Invoice PDF</a>
                <?php endif; ?>
                <?php if ($canPrintStatement): ?>
                    <a href="generate_invoice.php?id=<?= (int)$order_id ?>&amp;view=statement&amp;download=1" class="btn btn-sm btn-outline-primary ms-2">تنزيل البيان PDF</a>
                <?php endif; ?>
                <?php if ($canViewPricingSummary): ?>
                    <button type="button" class="btn btn-sm btn-outline-success ms-2"
                            data-bs-toggle="modal" data-bs-target="#orderPricingSummary">Pricing Summary</button>
                <?php endif; ?>
                <?php if (hasPermission('finance.pricing.view') || hasPermission('finance.pricing.manage')): ?>
                    <a href="../finance/pricing.php?order_id=<?= $order_id ?>" class="btn btn-sm btn-outline-success ms-2"><i class="fas fa-calculator"></i> Pricing</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-body">
            <div class="row mb-4">
                <div class="col-md-6">
                    <h5>Customer Information</h5>
                    <p><strong>Customer:</strong> <?= htmlspecialchars($order['customer_name']) ?></p>
                    <?php if (hasPermission('contacts.view')): ?>
                        <p><strong>Contact Person:</strong> <?= htmlspecialchars($order['contact_name']) ?></p>
                    <?php endif; ?>
                    <?php if ($canViewPhoneNumbers): ?>
                        <p><strong>Contact Phone:</strong> <?= htmlspecialchars($order['contact_phone']) ?></p>
                    <?php endif; ?>
                    <?php if (($_SESSION['login_region'] ?? 'factory') === 'factory'): ?>
                        <p><strong>Factory:</strong> <?= $order['factory_name'] ? htmlspecialchars($order['factory_name']) : 'Not assigned' ?></p>
                    <?php endif; ?>
                </div>
                <div class="col-md-6">
                    <h5>Order Information</h5>
                    <p><strong>Order Date:</strong> <?= date('M d, Y', strtotime($order['order_date'])) ?></p>
                    <p><strong>Currency:</strong> <span class="badge bg-secondary"><?= htmlspecialchars($order['currency'] ?? 'EGP') ?></span>
                        <?php if (!empty($order['exchange_rate']) && (float)$order['exchange_rate'] != 1.0): ?>
                            <small class="text-muted ms-1">Rate: <?= number_format($order['exchange_rate'], 4) ?></small>
                        <?php endif; ?>
                    </p>
                    <p><strong>Created By:</strong> <?= htmlspecialchars($order['created_by_name']) ?></p>
                    <?php if (hasPermission('sales.orders.discount.view')): ?>
                        <?php if ($order['discount_percentage'] > 0 || $discountAmount > 0 || $order['discount_product_count'] > 0 || $order['free_sample_count'] > 0): ?>
                            <?php if ($order['discount_percentage'] > 0): ?>
                                <p><strong>Discount %:</strong> <?= number_format($order['discount_percentage'], 2) ?>%</p>
                            <?php endif; ?>
	                            <?php if ($discountAmount > 0 || $order['discount_percentage'] > 0): ?>
	                                <p><strong>Discount Type:</strong> <?= htmlspecialchars($discountBasisLabel) ?></p>
                                    <?php if ($canViewOrderPrices): ?>
	                                <p><strong>Discount Amount:</strong> <?= number_format($discountAmount, 2) ?></p>
                                    <?php endif; ?>
	                            <?php endif; ?>
                            <?php if ((int)$order['discount_product_count'] > 0): ?>
                                <p><strong>Discounted Products:</strong> <?= (int)$order['discount_product_count'] ?></p>
                            <?php endif; ?>
                            <?php if ((int)$order['free_sample_count'] > 0): ?>
                                <p><strong>Free Samples:</strong> <?= (int)$order['free_sample_count'] ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>
	                    <?php if (hasPermission('sales.orders.shipping.view') && $canViewOrderPrices): ?>
	                        <p><strong>Shipping:</strong> <?= $order['shipping_cost_type'] === 'manual' ? number_format($shippingAmount, 2) . ' (Manual)' : 'No Shipping' ?></p>
	                    <?php endif; ?>
	                    <?php if (hasPermission('sales.orders.shipping.edit') && $canViewOrderPrices) : ?>
                        <form method="post" class="mt-3 border-top pt-3">
                            <div class="row g-2 align-items-end">
                                <div class="col-sm-6">
                                    <label for="shipping_cost_type_edit" class="form-label">Shipping Mode</label>
                                    <select class="form-select" id="shipping_cost_type_edit" name="shipping_cost_type">
                                        <option value="none" <?= $order['shipping_cost_type'] !== 'manual' ? 'selected' : '' ?>>No Shipping</option>
                                        <option value="manual" <?= $order['shipping_cost_type'] === 'manual' ? 'selected' : '' ?>>Manual Amount</option>
                                    </select>
                                </div>
                                <div class="col-sm-4">
                                    <label for="shipping_cost_edit" class="form-label">Amount</label>
                                    <input type="number" class="form-control" name="shipping_cost" id="shipping_cost_edit" min="0" step="0.01" value="<?= htmlspecialchars(number_format($shippingAmount, 2, '.', '')) ?>">
                                </div>
                                <div class="col-sm-2 d-grid">
                                    <input type="hidden" name="update_shipping" value="1">
                                    <button type="submit" class="btn btn-outline-primary mt-3 mt-sm-0">Save</button>
                                </div>
                            </div>
                            <small class="text-muted">Manual amount only applies when shipping mode is manual.</small>
                        </form>
                    <?php endif; ?>
                    <?php
                    $status_class = [
                        'new' => 'bg-primary',
                        'in-production' => 'bg-info',
                        'in-packing' => 'bg-info',
                        'delivering' => 'bg-warning',
                        'delivered' => 'bg-success',
                        'returned' => 'bg-danger',
                        'returned-refunded' => 'bg-secondary',
                        'partially-returned' => 'bg-danger',
                        'partially-returned-refunded' => 'bg-secondary'
                    ];
                    ?>
                    <?php if ($canUpdateOrderStatus): ?>
                        <form method="POST" class="row g-2 align-items-center mb-2">
                            <div class="col-auto">
                                <strong>Status:</strong>
                            </div>
                            <div class="col-auto">
                                <select class="form-select form-select-sm" name="status">
                                    <?php foreach ($status_class as $status_value => $status_badge_class): ?>
                                        <option value="<?= $status_value ?>" <?= $order['status'] === $status_value ? 'selected' : '' ?>>
                                            <?= ucwords(str_replace('-', ' ', $status_value)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-auto">
                                <input type="hidden" name="update_status" value="1">
                                <button type="submit" class="btn btn-sm btn-outline-primary">Update</button>
                            </div>
                        </form>
                    <?php else: ?>
                        <p>
                            <strong>Status:</strong>
                            <span class="badge <?= $status_class[$order['status']] ?>">
                                <?= ucwords(str_replace('-', ' ', $order['status'])) ?>
                            </span>
                        </p>
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="row mb-4">
                <div class="col-md-12">
                    <h5>Order Items</h5>
                    <table class="table js-datatable table-striped">
                        <thead>
                            <tr>
                                <th>SKU</th>
	                                <th>Product</th>
	                                <th>Quantity</th>
	                                <th>Stock</th>
                                    <?php if ($canViewOrderPrices): ?>
	                                <th>Selling Price</th>
	                                <th>Total</th>
                                    <?php endif; ?>
	                                <th>Actions</th>
	                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item) : ?>
                                <tr>
                                    <td><?= htmlspecialchars($item['sku']) ?></td>
                                    <td>
                                        <?= htmlspecialchars($item['product_name']) ?>
                                        <?php if (!empty($item['is_free_sample']) && hasPermission('sales.orders.discount.view')) : ?>
                                            <span class="badge bg-info ms-2">Free Sample</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= $item['quantity'] ?></td>
                                    <td>
                                        <span class="badge <?= $item['current_stock'] >= $item['quantity'] ? 'bg-success' : 'bg-danger' ?>">
                                            <?= number_format($item['current_stock']) ?>
                                        </span>
                                    </td>
                                        <?php if ($canViewOrderPrices): ?>
	                                    <td><?= number_format($item['unit_price'], 2) ?></td>
	                                    <td><?= number_format($item['total_price'], 2) ?></td>
                                        <?php endif; ?>
                                    <td>
                                        <?php if (($_SESSION['login_region'] ?? 'factory') === 'factory' && $item['type'] === 'final' && hasPermission('manufacturing.orders.create')) : ?>
                                            <?php if (isset($manufacturedProductIds[$item['product_id']])): ?>
                                                <span class="badge bg-success"><i class="fas fa-check me-1"></i> Manufactured</span>
                                                <?php if (isset($primaryUsedByProduct[$item['product_id']])): ?>
                                                    <div class="small mt-1">منتج اولي مستخدم: <?= $primaryUsedByProduct[$item['product_id']]; ?></div>
                                                <?php endif; ?>
                                            <?php elseif ($isDelivered): ?>
                                                <button type="button"
                                                        class="btn btn-sm btn-outline-secondary"
                                                        disabled
                                                        aria-disabled="true"
                                                        title="Manufacturing cannot be started for a delivered order.">
                                                    <i class="fas fa-hammer me-1"></i> Manufacture
                                                </button>
                                            <?php else: ?>
                                                <a class="btn btn-sm btn-outline-primary"
                                                   href="../manufacturing/create.php?sales_order_id=<?= (int)$order_id ?>&amp;sales_order_item_id=<?= (int)$item['id'] ?>">
                                                    <i class="fas fa-hammer me-1"></i> Manufacture
                                                </a>
                                                <?php if (!empty($primaryStockByProduct[$item['product_id']]['quantity'])): ?>
                                                <?php foreach ($primaryStockByProduct[$item['product_id']]['locations'] as $primaryLocation): ?>
                                                <div class="small mt-2"><?= htmlspecialchars($primaryLocation['location_name']); ?> — مخزن منتج اولي: <?= (int)$primaryLocation['quantity']; ?> available</div>
                                                <a class="btn btn-sm btn-outline-success mt-1" href="../manufacturing/create.php?sales_order_id=<?= (int)$order_id; ?>&amp;sales_order_item_id=<?= (int)$item['id']; ?>&amp;location_id=<?= (int)$primaryLocation['location_id']; ?>&amp;primary_stock_quantity=<?= min((int)$primaryLocation['quantity'], (int)$item['quantity']); ?>">Use existing primary stock at this location</a>
                                                <?php endforeach; ?>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
	                        <?php if ($canViewOrderPrices): ?>
	                        <tfoot>
                            <tr>
                                <td colspan="5" class="text-end"><strong>Items Subtotal:</strong></td>
	                                <td><?= number_format($itemsSubtotal, 2) ?></td>
                                <td></td>
                            </tr>
                            <?php if ($discountAmount > 0 && hasPermission('sales.orders.discount.view')): ?>
                            <tr>
                                <td colspan="5" class="text-end"><strong>Discount:</strong></td>
	                                <td class="text-danger">-<?= number_format($discountAmount, 2) ?></td>
                                <td></td>
                            </tr>
                            <?php endif; ?>
                            <?php if ($shippingAmount > 0 && hasPermission('sales.orders.shipping.view')): ?>
                            <tr>
                                <td colspan="5" class="text-end"><strong>Shipping:</strong></td>
                                <td>
	                                    <?= number_format($shippingAmount, 2) . ' (Manual)' ?>
                                </td>
                                <td></td>
                            </tr>
                            <?php endif; ?>
                            <tr>
                                <td colspan="5" class="text-end"><strong>Total:</strong></td>
                                <td>
	                                    <?= number_format($order['total_amount'], 2) ?>
                                    <span class="badge bg-secondary ms-1"><?= htmlspecialchars($order['currency'] ?? 'EGP') ?></span>
                                    <?php if (($order['currency'] ?? 'EGP') !== 'EGP' && (float)($order['exchange_rate'] ?? 0) > 0): ?>
                                        <div class="small text-muted">EGP equivalent: <?= e(formatCurrency((float)$order['total_amount'] * (float)$order['exchange_rate'], 'EGP')) ?> (recorded order rate)</div>
                                    <?php endif; ?>
                                </td>
                                <td></td>
                            </tr>
                            <tr>
                                <td colspan="5" class="text-end"><strong>Paid Amount:</strong></td>
	                                <td><?= number_format($order['paid_amount'], 2) ?></td>
                                <td></td>
                            </tr>
                            <tr>
                                <td colspan="5" class="text-end"><strong>Balance:</strong></td>
                                <td class="<?= $balance > 0 ? 'text-danger' : 'text-success' ?>">
	                                    <?= number_format($balance, 2) ?>
                                </td>
                                <td></td>
                            </tr>
	                        </tfoot>
	                        <?php endif; ?>
                    </table>
                </div>
            </div>

            <div class="row mb-4">
                <div class="col-md-12">
                    <h5>Returns</h5>
                    <?php if (empty($returns)) : ?>
                        <p class="text-muted">No returns recorded for this order.</p>
                    <?php else : ?>
                        <table class="table js-datatable table-sm table-bordered">
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>Quantity</th>
                                    <th>Reason</th>
                                    <th>Recorded By</th>
                                    <th>Date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($returns as $return) : ?>
                                    <tr>
                                        <td><?= htmlspecialchars($return['product_name']) ?></td>
                                        <td><?= (int)$return['returned_quantity'] ?></td>
                                        <td><?= htmlspecialchars($return['reason'] ?? '') ?></td>
                                        <td><?= htmlspecialchars($return['created_by_name']) ?></td>
                                        <td data-order="<?= dateSortValue($return['created_at']) ?>"><?= date('M d, Y H:i', strtotime($return['created_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                    <?php 
                    $returnableItems = array_filter($items, function ($item) use ($returnsByItem) {
                        $already = $returnsByItem[$item['id']] ?? 0;
                        return $item['quantity'] > $already;
                    });
                    ?>
                    <?php if (in_array($_SESSION['user_role'], ['admin', 'salesman', 'accountant'])) : ?>
                        <hr>
                        <h6>Add Return</h6>
                        <?php if (empty($returnableItems)) : ?>
                            <p class="text-muted">All line items have been fully returned.</p>
                        <?php else : ?>
                            <form method="post" class="row g-3 align-items-end">
                                <input type="hidden" name="add_return" value="1">
                                <div class="col-md-4">
                                    <label for="order_item_id" class="form-label">Product</label>
                                    <select class="form-select" id="order_item_id" name="order_item_id" required>
                                        <?php foreach ($returnableItems as $item) :
                                            $already = $returnsByItem[$item['id']] ?? 0;
                                            $available = $item['quantity'] - $already;
                                        ?>
                                            <option value="<?= $item['id'] ?>">
                                                <?= htmlspecialchars($item['product_name']) ?> (Available: <?= $available ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label for="returned_quantity" class="form-label">Qty</label>
                                    <input type="number" class="form-control" id="returned_quantity" name="returned_quantity" min="1" required>
                                </div>
                                <div class="col-md-4">
                                    <label for="return_reason" class="form-label">Reason <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="return_reason" name="return_reason" placeholder="Explain why the refund is needed" required>
                                </div>
                                <div class="col-md-2">
                                    <button type="submit" class="btn btn-danger w-100">Add Return</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="row">
                <?php if ($canViewPaymentHistory): ?>
                <div class="col-md-6">
                    <h5>Payment History</h5>
                    <?php if (empty($payments)) : ?>
                        <p>No payments recorded yet.</p>
                    <?php else : ?>
                        <table class="table js-datatable table-sm">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Amount</th>
                                    <th>Method</th>
                                    <th>Destination</th>
                                    <th>By</th>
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
                                        <td>
                                            <?php
                                            if ($payment['payment_method'] == 'cash') {
                                                echo htmlspecialchars($payment['safe_name'] ?? '-');
                                            } elseif ($payment['payment_method'] == 'transfer') {
                                                echo htmlspecialchars($payment['bank_name'] ?? '-');
                                            } else {
                                                echo 'Wallet';
                                            }
                                            ?>
                                        </td>
                                        <td><?= htmlspecialchars($payment['created_by_name']) ?></td>
                                        <?php if ($canDeletePayments): ?>
                                            <td class="text-end">
                                                <?php renderFinanceDeletionRequest('order_payment', $payment['id']); ?>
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
                    <h5>Order Notes</h5>
                    <p><?= nl2br(htmlspecialchars($order['notes'] ?? 'No notes available')) ?></p>
                    
	                    <?php if ($canProcessPayments && $canViewOrderPrices && ($order['total_amount'] - $order['paid_amount']) > 0) : ?>
                        <hr>
                        <a href="process_payment.php?order_id=<?= $order_id ?>" class="btn btn-success">Record Payment</a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (tableExists('customer_order_notes')): ?>
                <hr>
                <div class="mt-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div>
                            <h5 class="mb-1">Customer Portal Notes</h5>
                            <div class="text-muted small">Notes added by <?= htmlspecialchars($order['customer_name']); ?> from their portal.</div>
                        </div>
                        <span class="badge bg-primary"><?= count($customerPortalNotes); ?> note<?= count($customerPortalNotes) === 1 ? '' : 's'; ?></span>
                    </div>
                    <?php if ($customerPortalNotes): ?>
                        <div class="list-group">
                            <?php foreach ($customerPortalNotes as $portalNote): ?>
                                <div class="list-group-item">
                                    <div class="d-flex justify-content-between gap-3">
                                        <div><?= nl2br(htmlspecialchars($portalNote['note'], ENT_QUOTES, 'UTF-8')); ?></div>
                                        <small class="text-muted text-nowrap"><?= date('M d, Y H:i', strtotime($portalNote['created_at'])); ?></small>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="text-muted">The customer has not added any portal notes to this order.</div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($canViewPricingSummary): ?>
    <div class="modal fade" id="orderPricingSummary" tabindex="-1" aria-labelledby="orderPricingSummaryTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="orderPricingSummaryTitle">Pricing Summary</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if (!$pricingRows): ?>
                        <p class="mb-0">This order has no products.</p>
                    <?php else: ?>
                        <p class="text-muted small">
                            Estimated product profit in <?= e($pricingCurrency) ?> uses current catalog costs and ordered quantities.
                            It <?= $pricingIncludesDiscount ? 'includes order discounts and excludes shipping and returns' : 'excludes order discounts, shipping, and returns' ?>.
                        </p>
                        <?php if ($pricingExchangeRate <= 0): ?>
                            <p class="text-muted small">A recorded exchange rate is needed to convert costs to <?= e($pricingCurrency) ?>.</p>
                        <?php elseif (!$pricingCostsComplete): ?>
                            <p class="text-muted small">Total cost and profit are available when every product has a unit cost.</p>
                        <?php endif; ?>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Product</th>
                                        <th scope="col" class="text-end">Qty</th>
                                        <th scope="col" class="text-end">Revenue</th>
                                        <th scope="col" class="text-end">Unit Cost</th>
                                        <th scope="col" class="text-end">Total Cost</th>
                                        <th scope="col" class="text-end">Profit</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($pricingRows as $row): ?>
                                        <tr>
                                            <th scope="row"><?= e($row['name']) ?></th>
                                            <td class="text-end"><?= number_format($row['quantity']) ?></td>
                                            <td class="text-end"><?= number_format($row['revenue'], 2) ?></td>
                                            <td class="text-end"><?= $row['unit_cost'] === null ? 'Unavailable' : number_format($row['unit_cost'], 4) ?></td>
                                            <td class="text-end"><?= $row['cost'] === null ? 'Unavailable' : number_format($row['cost'], 2) ?></td>
                                            <td class="text-end"><?= $row['profit'] === null ? 'Unavailable' : number_format($row['profit'], 2) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot class="fw-bold">
                                    <tr>
                                        <th scope="row" colspan="2">Total</th>
                                        <td class="text-end"><?= number_format($pricingTotalRevenue, 2) ?></td>
                                        <td></td>
                                        <td class="text-end"><?= $pricingCostsComplete ? number_format($pricingTotalCost, 2) : 'Unavailable' ?></td>
                                        <td class="text-end"><?= $pricingCostsComplete ? number_format($pricingTotalRevenue - $pricingTotalCost, 2) : 'Unavailable' ?></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        const typeSelect = document.getElementById('shipping_cost_type_edit');
        const amountInput = document.getElementById('shipping_cost_edit');
        if (typeSelect && amountInput) {
            const toggleShippingAmount = () => {
                const manual = typeSelect.value === 'manual';
                amountInput.disabled = !manual;
                if (!manual) {
                    amountInput.value = '0.00';
                }
            };

            toggleShippingAmount();
            typeSelect.addEventListener('change', toggleShippingAmount);
        }

        // Delete payment logic - with jQuery for consistency with existing buttons
        $('.js-delete-payment').click(function() {
            const id = $(this).data('id');
            const amount = $(this).data('amount');
            if (confirm(`Request approval to delete this payment of ${amount}? This will restore the order balance and reverse financial impacts (safes, banks, or wallet).`)) {
                const form = $('<form>', {
                    'method': 'POST',
                    'action': 'delete_payment.php'
                });
                form.append($('<input>', {
                    'type': 'hidden',
                    'name': 'payment_id',
                    'value': id
                }));
                form.append($('<input>', {type: 'hidden', name: 'deletion_token', value: <?= json_encode(financeDeletionToken()) ?>}));
                $('body').append(form);
                form.submit();
            }
        });
    });
</script>

<?php require_once '../../includes/footer.php'; ?>
