<?php
require_once '../../includes/auth.php';
require_once '../../includes/functions.php';
require_once __DIR__ . '/deletion_approval.php';

if (!hasPermission('manufacturing.view')) {
    setAlert('danger', 'Access denied.');
    redirect('../../dashboard.php');
}

require_once 'lib.php';

// Drivers enter the grouped delivery view from the existing Manufacturing menu.
$otherVisibleSteps = array_filter(array_keys(manufacturing_get_step_definitions()), function ($key) {
    return $key !== 'delivering' && canAccessManufacturingStep($key);
});
if (canAccessManufacturingStep('delivering') && !$otherVisibleSteps && ($_GET['view'] ?? '') !== 'manufacturing') {
    redirect('delivery.php');
    exit;
}

$page_title = 'Manufacturing Control Center';
require_once '../../includes/header.php';

$statusFilter = sanitize($_GET['status'] ?? '');
$providerFilter = isset($_GET['provider_id']) ? (int)$_GET['provider_id'] : 0;
$productFilter = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;
$hasPackagingProductColumn = $conn->query("SHOW COLUMNS FROM packaging_options LIKE 'product_id'")->num_rows > 0;
$customerScope = getCustomerChannelScopeSql('c', 'customer_factory');
$productScope = getProductChannelScopeSql('p', 'product_customer', 'product_factory');

$customers = [];
$customerResult = $conn->query("SELECT c.id, c.name FROM customers c LEFT JOIN factories customer_factory ON customer_factory.id = c.factory_id WHERE $customerScope ORDER BY c.name");
if ($customerResult) {
    while ($customerRow = $customerResult->fetch_assoc()) {
        $customers[] = $customerRow;
    }
}

$allProducts = [];
$productResult = $conn->query("SELECT p.id, p.name, p.sku FROM products p LEFT JOIN customers product_customer ON product_customer.id = p.customer_id LEFT JOIN factories product_factory ON product_factory.id = product_customer.factory_id WHERE p.type = 'final' AND " . getActiveProductSql('p') . " AND $productScope ORDER BY p.name");
if ($productResult) {
    while ($pRow = $productResult->fetch_assoc()) {
        $allProducts[] = $pRow;
    }
}

$whereClauses = [$customerScope, getLocationReferenceScopeSql('mo.location_id')];

if ($statusFilter) {
    $whereClauses[] = "mo.status = '" . $conn->real_escape_string($statusFilter) . "'";
}
if ($providerFilter > 0) {
    $whereClauses[] = "mo.customer_id = " . (int)$providerFilter;
}
if ($productFilter > 0) {
    $whereClauses[] = $hasPackagingProductColumn
        ? "(mo.product_id = " . (int)$productFilter . " OR po.product_id = " . (int)$productFilter . ")"
        : "mo.product_id = " . (int)$productFilter;
}

$packagingProductSelect = $hasPackagingProductColumn ? ", pp.name AS packaging_product_name" : ", NULL AS packaging_product_name";
$packagingProductJoin = $hasPackagingProductColumn ? "
    LEFT JOIN packaging_options po ON po.id = mo.packaging_option_id
    LEFT JOIN products pp ON pp.id = po.product_id
" : "";

$ordersQuery = "
    SELECT mo.*, c.name AS customer_name, f.name AS formula_name, p.name AS product_name{$packagingProductSelect}
    FROM manufacturing_orders mo
    JOIN customers c ON c.id = mo.customer_id
    LEFT JOIN factories customer_factory ON customer_factory.id = c.factory_id
    JOIN manufacturing_formulas f ON f.id = mo.formula_id
    LEFT JOIN products p ON p.id = mo.product_id
    {$packagingProductJoin}
";
if (!empty($whereClauses)) {
    $ordersQuery .= ' WHERE ' . implode(' AND ', $whereClauses);
}
$ordersQuery .= ' ORDER BY mo.created_at DESC';

$orders = [];
$orderResult = $conn->query($ordersQuery);
if ($orderResult) {
    while ($orderRow = $orderResult->fetch_assoc()) {
        $orders[] = $orderRow;
    }
}

$stepsByOrder = [];
$stepToOrder = [];
$stepIds = [];
if (!empty($orders)) {
    $orderIds = array_map('intval', array_column($orders, 'id'));
    if (!empty($orderIds)) {
        $orderIdsList = implode(',', $orderIds);
        $stepsSql = "SELECT * FROM manufacturing_order_steps WHERE manufacturing_order_id IN ({$orderIdsList})";
        $stepsResult = $conn->query($stepsSql);
        if ($stepsResult) {
            while ($stepRow = $stepsResult->fetch_assoc()) {
                $stepsByOrder[$stepRow['manufacturing_order_id']][] = $stepRow;
                $stepToOrder[$stepRow['id']] = $stepRow['manufacturing_order_id'];
                $stepIds[] = $stepRow['id'];
            }
        }
    }
}

$orderDocumentCounts = [];
if (!empty($stepIds)) {
    $stepIdsList = implode(',', array_map('intval', $stepIds));
    $docsSql = "
        SELECT manufacturing_order_step_id, COUNT(*) AS total_docs
        FROM manufacturing_step_documents
        WHERE manufacturing_order_step_id IN ({$stepIdsList})
        GROUP BY manufacturing_order_step_id
    ";
    $docsResult = $conn->query($docsSql);
    if ($docsResult) {
        while ($docRow = $docsResult->fetch_assoc()) {
            $orderId = $stepToOrder[$docRow['manufacturing_order_step_id']] ?? null;
            if ($orderId) {
                $orderDocumentCounts[$orderId] = ($orderDocumentCounts[$orderId] ?? 0) + (int)$docRow['total_docs'];
            }
        }
    }
}

?>

<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-3">
    <div>
        <h2>Manufacturing Control</h2>
        <p class="text-muted mb-0">Track every staged order from getting materials through preparation and delivery, with automatic Excel/PDF handoffs at each transition.</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if (canAccessManufacturingStep('delivering')): ?>
        <a href="delivery.php" class="btn btn-outline-primary"><i class="fas fa-truck me-1"></i> Delivery by Sales Order</a>
        <?php endif; ?>
        <?= activityLogLink('manufacturing_order'); ?>
        <?php if (hasPermission('manufacturing.view_step_sourcing') && canViewManufacturingTechnicalDetails()): ?>
        <a href="sourcing_list.php" class="btn btn-outline-primary"><i class="fas fa-boxes-stacked me-1"></i> Sourcing &amp; Procurement</a>
        <?php endif; ?>
        <?php if (hasPermission('manufacturing.formula.view_all')): ?><a href="formulas.php" class="btn btn-outline-primary">
            <i class="fas fa-flask me-2"></i> Manage Formulas
        </a><?php endif; ?>
        <?php if (hasPermission('manufacturing.orders.create')): ?><a href="create.php" class="btn btn-primary">
            <i class="fas fa-plus me-2"></i> New Manufacturing Order
        </a><?php endif; ?>
        <a href="instructions.html" class="btn btn-outline-secondary" target="_blank">
            <i class="fas fa-book me-1"></i> Workflow instructions
        </a>
    </div>
</div>

<form class="row g-3 mb-4" method="get">
    <div class="col-md-3">
        <select class="form-select select2" name="provider_id">
            <option value="">Filter by provider</option>
            <?php foreach ($customers as $customer): ?>
                <option value="<?php echo $customer['id']; ?>" <?php echo $providerFilter === (int)$customer['id'] ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($customer['name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-3">
        <select class="form-select select2" name="product_id">
            <option value="">Filter by final product</option>
            <?php foreach ($allProducts as $p): ?>
                <option value="<?php echo $p['id']; ?>" <?php echo $productFilter === (int)$p['id'] ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($p['name']) . ($p['sku'] ? " ({$p['sku']})" : ""); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-2">
        <select class="form-select" name="status">
            <option value="">All statuses</option>
            <?php
            $statusOptions = ['pending' => 'Pending', 'in_progress' => 'In Progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
            foreach ($statusOptions as $code => $label):
            ?>
                <option value="<?php echo $code; ?>" <?php echo $statusFilter === $code ? 'selected' : ''; ?>>
                    <?php echo $label; ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-2">
        <input type="text" class="form-control" placeholder="Search orders..." id="searchOrder">
    </div>
    <div class="col-md-2 d-flex gap-2">
        <button type="submit" class="btn btn-outline-primary flex-grow-1">Apply</button>
        <a href="index.php" class="btn btn-outline-secondary flex-grow-1">Reset</a>
    </div>
</form>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0 js-datatable" id="manufacturingTable" data-table-order='[[0,"desc"]]' data-table-non-orderable='<?= canViewManufacturingAudit() ? '[7,8,9,10]' : '[7,8,9]'; ?>'>
                <thead class="table-light">
                    <tr>
                        <th>Order #</th>
                        <th>Provider</th>
                        <th>Product</th>
                        <th>Formula</th>
                        <th>Priority</th>
                        <th>Status</th>
                        <th>Next Step</th>
                        <?php if (canViewManufacturingAudit()): ?><th>Points to Check</th><?php endif; ?>
                        <th>Progress</th>
                        <th>Docs</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($orders)): ?>
                        <?php foreach ($orders as $order): ?>
                            <?php
                            $orderSteps = $stepsByOrder[$order['id']] ?? [];
                            $totalSteps = max(1, count(manufacturing_get_step_definitions()));
                            $completedSteps = 0;
                            foreach ($orderSteps as $step) {
                                if ($step['status'] === 'completed') {
                                    $completedSteps++;
                                }
                            }
                            $progressPercent = (int)(($completedSteps / $totalSteps) * 100);
                            $nextStepLabel = manufacturing_get_next_step_label($orderSteps);
                            $docCount = $orderDocumentCounts[$order['id']] ?? 0;
                            $badge = manufacturing_order_status_badge($order['status']);
                            $auditNotes = manufacturing_detect_order_audit_notes($conn, $order, $orderSteps);
                            $dangerCount = count(array_filter($auditNotes, function ($note) { return $note['severity'] === 'danger'; }));
                            ?>
                            <tr>
                                <td><?= htmlspecialchars($order['order_number']); ?></td>
                                <td><?= htmlspecialchars($order['customer_name']); ?></td>
                                <td><?= htmlspecialchars($order['product_name'] ?? $order['packaging_product_name'] ?? 'N/A'); ?></td>
                                <td><?= canViewManufacturingFormula() ? htmlspecialchars($order['formula_name']) : 'Protected formula'; ?></td>
                                <td><?= ucfirst(htmlspecialchars($order['priority'])); ?></td>
                                <td>
                                    <span class="badge <?= $badge['class']; ?> text-uppercase"><?= $badge['label']; ?></span>
                                </td>
                                <td><?= htmlspecialchars($nextStepLabel); ?></td>
                                <?php if (canViewManufacturingAudit()): ?><td>
                                    <?php if (!empty($auditNotes)): ?>
                                        <span class="badge <?= $dangerCount > 0 ? 'bg-danger' : 'bg-warning text-dark'; ?>">
                                            <?= count($auditNotes); ?> point<?= count($auditNotes) === 1 ? '' : 's'; ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-success">Clear</span>
                                    <?php endif; ?>
                                </td><?php endif; ?>
                                <td>
                                    <div class="progress" style="height:6px;">
                                        <div class="progress-bar" role="progressbar" style="width: <?= $progressPercent; ?>%;" aria-valuenow="<?= $progressPercent; ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                    </div>
                                    <small class="text-muted"><?= $completedSteps; ?>/<?= $totalSteps; ?> steps</small>
                                </td>
                                <td>
                                    <i class="fas fa-file-alt me-1"></i> <?= $docCount; ?>
                                </td>
                                <td>
                                    <div class="btn-group">
                                        <a href="order.php?id=<?= $order['id']; ?>" class="btn btn-sm btn-outline-primary">
                                            <i class="fas fa-eye me-1"></i> View
                                        </a>
                                        <?php if ($order['status'] !== 'completed' && hasPermission('manufacturing.edit') && canViewManufacturingTechnicalDetails()): ?>
                                            <a href="edit.php?id=<?= $order['id']; ?>" class="btn btn-sm btn-outline-warning">
                                                <i class="fas fa-edit me-1"></i> Edit
                                            </a>
                                        <?php endif; ?>
                                        <?php if (canRequestManufacturingDeletion()): ?>
                                            <a href="javascript:void(0)" class="btn btn-sm btn-outline-danger" 
                                               onclick="confirmDelete(<?= $order['id']; ?>, '<?= htmlspecialchars($order['order_number']); ?>')">
                                                <i class="fas fa-trash me-1"></i> Request Deletion
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once '../../includes/footer.php'; ?>

<script>
    $(document).ready(function () {
        if ($.fn.select2) {
            $('.select2').select2({
                width: '100%',
                placeholder: 'Click to select'
            });
        }

        if ($.fn.DataTable && !$.fn.DataTable.isDataTable('#manufacturingTable')) {
            $('#manufacturingTable').DataTable({
                responsive: true,
                pageLength: 25,
                lengthMenu: [10, 25, 50, 100],
                order: [[0, 'desc']],
                language: {
                    emptyTable: 'No manufacturing orders found.'
                },
                columnDefs: [
                    { orderable: false, targets: <?= canViewManufacturingAudit() ? '[7, 8, 9, 10]' : '[7, 8, 9]'; ?> }
                ]
            });
        }

        $('#searchOrder').on('input', function () {
            const table = $('#manufacturingTable').DataTable();
            table.search($(this).val()).draw();
        });
    });

    function confirmDelete(id, orderNumber) {
        if (confirm('Request approval to delete manufacturing order #' + orderNumber + '? The order and its related data will remain until another authorized user approves deletion.')) {
            const form = document.createElement('form');
            form.method = 'post';
            form.action = 'delete.php';
            const values = {id: id, deletion_token: <?= json_encode(manufacturingDeletionToken()) ?>};
            for (const [name, value] of Object.entries(values)) {
                const input = document.createElement('input');
                input.type = 'hidden'; input.name = name; input.value = value;
                form.appendChild(input);
            }
            document.body.appendChild(form);
            form.submit();
        }
    }
</script>
