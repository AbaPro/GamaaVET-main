<?php
require_once '../../includes/auth.php';
require_once '../../includes/header.php';
require_once '../../config/database.php';

// Permission check
if (!hasPermission('purchases.view_all')) {
    $_SESSION['error'] = "You don't have permission to access this page";
    header("Location: ../../dashboard.php");
    exit();
}

// Get statistics for dashboard
$today = date('Y-m-d');
$month_start = date('Y-m-01');

$stats = [
    'month_purchases' => 0,
    'pending_pos' => 0,
    'unpaid_pos' => 0,
    'partially_received' => 0
];

// Month's purchases
$stmt = $pdo->prepare("SELECT SUM(total_amount) FROM purchase_orders WHERE DATE(order_date) BETWEEN ? AND ?");
$stmt->execute([$month_start, $today]);
$stats['month_purchases'] = (float)($stmt->fetchColumn() ?? 0);

// Pending POs
$stmt = $pdo->prepare("SELECT COUNT(*) FROM purchase_orders WHERE status IN ('new', 'ordered', 'partially-received')");
$stmt->execute();
$stats['pending_pos'] = (int)($stmt->fetchColumn() ?? 0);

// Unpaid POs
$stmt = $pdo->prepare("SELECT COUNT(*) FROM purchase_orders WHERE paid_amount < total_amount");
$stmt->execute();
$stats['unpaid_pos'] = (int)($stmt->fetchColumn() ?? 0);

// Partially received
$stmt = $pdo->prepare("SELECT COUNT(*) FROM purchase_orders WHERE status = 'partially-received'");
$stmt->execute();
$stats['partially_received'] = (int)($stmt->fetchColumn() ?? 0);

$canViewPrices = hasPermission('purchases.po.price.view');
$canViewPODetails = hasPermission('purchases.view');
?>

<div class="container mt-4">
    <h2>Purchases Dashboard</h2>
    
    <?php include '../../includes/messages.php'; ?>
    
    <div class="row mb-4">
        <?php if ($canViewPrices): ?>
        <div class="col-md-3 mb-3">
            <a href="po_list.php?date_from=<?= urlencode($month_start); ?>&date_to=<?= urlencode($today); ?>" class="text-decoration-none d-block purchase-stat-link" aria-label="View this month's purchase orders">
            <div class="card text-white bg-primary h-100 shadow-sm purchase-stat-card">
                <div class="card-body">
                    <h5 class="card-title">Month's Purchases</h5>
                    <p class="card-text h4"><?= number_format($stats['month_purchases'], 2) ?> USD</p>
                </div>
            </div>
            </a>
        </div>
        <?php endif; ?>
        <div class="col-md-3 mb-3">
            <a href="po_list.php?status=pending" class="text-decoration-none d-block purchase-stat-link" aria-label="View pending purchase orders">
            <div class="card text-white bg-warning h-100 shadow-sm purchase-stat-card">
                <div class="card-body">
                    <h5 class="card-title">Pending POs</h5>
                    <p class="card-text h4"><?= $stats['pending_pos'] ?></p>
                </div>
            </div>
            </a>
        </div>
        <div class="col-md-3 mb-3">
            <a href="po_list.php?payment_status=unpaid" class="text-decoration-none d-block purchase-stat-link" aria-label="View unpaid purchase orders">
            <div class="card text-white bg-danger h-100 shadow-sm purchase-stat-card">
                <div class="card-body">
                    <h5 class="card-title">Unpaid POs</h5>
                    <p class="card-text h4"><?= $stats['unpaid_pos'] ?></p>
                </div>
            </div>
            </a>
        </div>
        <div class="col-md-3 mb-3">
            <a href="po_list.php?status=partially-received" class="text-decoration-none d-block purchase-stat-link" aria-label="View partially received purchase orders">
            <div class="card text-white bg-info h-100 shadow-sm purchase-stat-card">
                <div class="card-body">
                    <h5 class="card-title">Partially Received</h5>
                    <p class="card-text h4"><?= $stats['partially_received'] ?></p>
                </div>
            </div>
            </a>
        </div>
    </div>
    
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h4>Recent Purchase Orders</h4>
            <div>
                <a href="create_po.php" class="btn btn-primary btn-sm">New PO</a>
                <a href="po_list.php" class="btn btn-secondary btn-sm">View All</a>
            </div>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table js-datatable table-striped table-hover">
                    <thead>
                        <tr>
	                            <th>PO #</th>
	                            <th>Vendor</th>
	                            <th>Date</th>
                                <?php if ($canViewPrices): ?>
	                            <th>Amount</th>
                                <?php endif; ?>
	                            <th>Status</th>
	                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    $stmt = $pdo->prepare("
                        SELECT po.id, po.order_date, po.total_amount, po.paid_amount, 
                               po.status, v.name AS vendor_name 
                        FROM purchase_orders po
                        JOIN vendors v ON po.vendor_id = v.id
                        ORDER BY po.order_date DESC LIMIT 5
                    ");
                    $stmt->execute();
                    while ($po = $stmt->fetch(PDO::FETCH_ASSOC)) {
                        $status_class = [
                            'new' => 'bg-secondary',
                            'ordered' => 'bg-primary',
                            'partially-received' => 'bg-info',
                            'received' => 'bg-success',
                            'cancelled' => 'bg-danger'
                        ];
                        ?>
                        <tr>
	                            <td>PO-<?= $po['id'] ?></td>
	                            <td><?= htmlspecialchars($po['vendor_name']) ?></td>
	                            <td data-order="<?= dateSortValue($po['order_date']) ?>"><?= date('M d, Y', strtotime($po['order_date'])) ?></td>
                                <?php if ($canViewPrices): ?>
	                            <td><?= number_format($po['total_amount'], 2) ?></td>
                                <?php endif; ?>
	                            <td>
                                <span class="badge <?= $status_class[$po['status']] ?>">
                                    <?= ucwords(str_replace('-', ' ', $po['status'])) ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($canViewPODetails): ?>
                                    <a href="po_details.php?id=<?= $po['id'] ?>" class="btn btn-sm btn-info">View</a>
                                <?php endif; ?>
                                <?php if ($po['status'] == 'new' || $po['status'] == 'ordered') : ?>
                                    <a href="receive_items.php?po_id=<?= $po['id'] ?>" class="btn btn-sm btn-success">Receive</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>
</div>

<style>
.purchase-stat-card {
    transition: transform .15s ease, box-shadow .15s ease;
    cursor: pointer;
}
.purchase-stat-card:hover,
.purchase-stat-link:focus .purchase-stat-card {
    transform: translateY(-2px);
    box-shadow: 0 .5rem 1rem rgba(0, 0, 0, .18) !important;
}
</style>

<?php require_once '../../includes/footer.php'; ?>
