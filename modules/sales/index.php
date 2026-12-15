<?php
require_once '../../includes/auth.php';
require_once '../../config/database.php';

$canViewDashboard = hasPermission('sales.dashboard.view');
$canViewThisMonth = hasPermission('sales.dashboard.this_month');
$canViewPendingOrders = hasPermission('sales.dashboard.orders_pending');
$canViewOverallOrders = hasPermission('sales.dashboard.overall_orders');
$canViewRecentOrders = hasPermission('sales.dashboard.recent_orders');
$canAccessDashboard = $canViewDashboard || $canViewThisMonth || $canViewPendingOrders || $canViewOverallOrders || $canViewRecentOrders;
$canCreateOrders = hasPermission('sales.orders.create');
$canViewAllOrders = hasPermission('sales.orders.view_all');
$canViewOrderDetails = hasPermission('sales.orders.view');
$canProcessPayments = hasPermission('finance.customer_payment.process');
$canViewPrices = hasPermission('sales.orders.price.view');

// Permission check
if (!$canAccessDashboard) {
    $_SESSION['error'] = "You don't have permission to access this page";
    header("Location: ../../dashboard.php");
    exit();
}

$page_title = 'Sales Dashboard';
require_once '../../includes/header.php';

// Get statistics for dashboard
$today = date('Y-m-d');
$month_start = date('Y-m-01');
$salesScopeJoins = ' JOIN customers scope_customer ON scope_customer.id = o.customer_id LEFT JOIN factories scope_factory ON scope_factory.id = scope_customer.factory_id ';
$salesScopeCondition = ' AND ' . getCustomerChannelScopeSql('scope_customer', 'scope_factory');

$stats = [
    'today_sales' => 0,
    'month_sales' => 0,
    'pending_orders' => 0,
    'overall_orders' => 0
];
$receivablesSummary = getCustomerReceivablesSummary();

/* Use $conn (MySQLi) instead of $pdo (PDO) */

// Today's sales grouped by currency
$stmt = $conn->prepare("SELECT o.currency, SUM(o.total_amount) as total FROM orders o $salesScopeJoins WHERE DATE(o.order_date) = ? $salesScopeCondition GROUP BY o.currency");
$stmt->bind_param("s", $today);
$stmt->execute();
$result = $stmt->get_result();
$today_by_currency = [];
while ($row = $result->fetch_assoc()) {
    $today_by_currency[$row['currency']] = $row['total'];
}
$stmt->close();

// Month's sales grouped by currency
$stmt = $conn->prepare("SELECT o.currency, SUM(o.total_amount) as total FROM orders o $salesScopeJoins WHERE DATE(o.order_date) BETWEEN ? AND ? $salesScopeCondition GROUP BY o.currency");
$stmt->bind_param("ss", $month_start, $today);
$stmt->execute();
$result = $stmt->get_result();
$month_by_currency = [];
while ($row = $result->fetch_assoc()) {
    $month_by_currency[$row['currency']] = $row['total'];
}
$stmt->close();

// All-time sales and received payments grouped by the order currency. These
// remain visible when there are no orders dated today or in the current month.
$stmt = $conn->prepare("SELECT o.currency, SUM(o.total_amount) AS total, SUM(o.paid_amount) AS paid FROM orders o $salesScopeJoins WHERE 1=1 $salesScopeCondition GROUP BY o.currency");
$stmt->execute();
$result = $stmt->get_result();
$all_time_by_currency = [];
$paid_by_currency = [];
while ($row = $result->fetch_assoc()) {
    $all_time_by_currency[$row['currency']] = $row['total'];
    $paid_by_currency[$row['currency']] = $row['paid'];
}
$stmt->close();

// Pending orders
$stmt = $conn->prepare("SELECT COUNT(*) FROM orders o $salesScopeJoins WHERE o.status IN ('new', 'in-production', 'in-packing', 'delivering') $salesScopeCondition");
$stmt->execute();
$stmt->bind_result($pending_orders);
$stmt->fetch();
$stats['pending_orders'] = $pending_orders ?: 0;
$stmt->close();

// Overall orders
$stmt = $conn->prepare("SELECT COUNT(*) FROM orders o $salesScopeJoins WHERE 1=1 $salesScopeCondition");
$stmt->execute();
$stmt->bind_result($overall_orders);
$stmt->fetch();
$stats['overall_orders'] = $overall_orders ?: 0;
$stmt->close();

?>

<div class="container mt-4">
    <h2>Sales Dashboard</h2>

    <?php include '../../includes/messages.php'; ?>

    <!-- Per-currency sales cards -->
    <?php
    $all_currencies = array_unique(array_merge(
        array_keys($today_by_currency),
        array_keys($month_by_currency),
        array_keys($all_time_by_currency),
        array_keys($paid_by_currency)
    ));
    if (empty($all_currencies)) $all_currencies = ['EGP'];
    $cur_symbols = ['EGP' => 'ج.م', 'USD' => '$', 'EUR' => '€', 'SAR' => 'ر.س'];
    ?>
    <?php if ($canViewThisMonth && $canViewPrices): ?>
    <?php foreach ($all_currencies as $cur):
        $sym = $cur_symbols[$cur] ?? $cur;
        $today_val = $today_by_currency[$cur] ?? 0;
        $month_val = $month_by_currency[$cur] ?? 0;
        $all_time_val = $all_time_by_currency[$cur] ?? 0;
        $paid_val = $paid_by_currency[$cur] ?? 0;
    ?>
    <div class="row mb-2">
        <div class="col-12"><h6 class="text-muted text-uppercase fw-bold mb-2"><i class="fas fa-coins me-1"></i> <?= htmlspecialchars($cur) ?></h6></div>
        <div class="col-md-3">
            <div class="card text-white bg-primary mb-3">
                <div class="card-body">
                    <h5 class="card-title">Today's Sales</h5>
                    <p class="card-text h4"><?= $sym ?> <?= number_format($today_val, 2) ?></p>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-white bg-success mb-3">
                <div class="card-body">
                    <h5 class="card-title">Month's Sales</h5>
                    <p class="card-text h4"><?= $sym ?> <?= number_format($month_val, 2) ?></p>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-white bg-secondary mb-3">
                <div class="card-body">
                    <h5 class="card-title">All-time Sales</h5>
                    <p class="card-text h4"><?= $sym ?> <?= number_format($all_time_val, 2) ?></p>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card text-white bg-info mb-3">
                <div class="card-body">
                    <h5 class="card-title">Total Received</h5>
                    <p class="card-text h4"><?= $sym ?> <?= number_format($paid_val, 2) ?></p>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
    <div class="row mb-4">
        <?php if ($canViewPendingOrders): ?>
        <div class="col-md-3">
            <div class="card text-white bg-warning">
                <div class="card-body">
                    <h5 class="card-title">Pending Orders</h5>
                    <p class="card-text h4"><?= $stats['pending_orders'] ?></p>
                </div>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($canViewOverallOrders): ?>
        <div class="col-md-3">
            <div class="card text-white bg-danger">
                <div class="card-body">
                    <h5 class="card-title">Overall Orders</h5>
                    <p class="card-text h4"><?= $stats['overall_orders'] ?></p>
                </div>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($canViewPrices && ($canViewDashboard || $canProcessPayments)): ?>
        <div class="col-md-3">
            <a href="<?= hasPermission('finance.customer_wallet.view') ? '../finance/customers.php' : ($canProcessPayments ? '../finance/bills.php' : 'order_list.php') ?>" class="text-decoration-none">
                <div class="card text-white bg-dark">
                    <div class="card-body">
                        <h5 class="card-title">Accounts Receivable</h5>
                        <p class="card-text h4 mb-0">EGP <?= number_format($receivablesSummary['total'], 2) ?></p>
                        <small><?= (int)$receivablesSummary['customer_count'] ?> customer<?= $receivablesSummary['customer_count'] === 1 ? '' : 's' ?></small>
                    </div>
                </div>
            </a>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($canViewRecentOrders): ?>
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h4>Recent Orders</h4>
            <div>
                <?php if ($canCreateOrders): ?>
                <a href="create_order.php" class="btn btn-primary btn-sm">New Order</a>
                <?php endif; ?>
                <?php if ($canViewAllOrders): ?>
                <a href="order_list.php" class="btn btn-secondary btn-sm">View All</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-body">
            <table class="table js-datatable table-striped table-hover" data-table-page-length="10" data-empty-message="No recent orders.">
                <thead>
                    <tr>
	                        <th>Order ID</th>
	                        <th>Customer</th>
	                        <th>Date</th>
                            <?php if ($canViewPrices): ?>
	                        <th>Amount</th>
	                        <th>Balance</th>
                            <?php endif; ?>
	                        <th>Status</th>
	                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php

                    $query = "
    SELECT o.id, o.internal_id, o.order_date, o.total_amount, o.paid_amount, o.status, c.name AS customer_name 
    FROM orders o
    JOIN customers c ON o.customer_id = c.id
    $salesScopeJoins
    WHERE 1=1 $salesScopeCondition
    ORDER BY o.order_date DESC, o.id DESC
    LIMIT 500
";

                    $stmt = $conn->prepare($query);
                    if ($stmt) {
                        $stmt->execute();
                        $result = $stmt->get_result();

                        while ($order = $result->fetch_assoc()) {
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
                            <tr>
	                                <td><?= htmlspecialchars($order['internal_id']) ?></td>
	                                <td><?= htmlspecialchars($order['customer_name']) ?></td>
	                                <td data-order="<?= dateSortValue($order['order_date']) ?>"><?= date('M d, Y', strtotime($order['order_date'])) ?></td>
                                    <?php if ($canViewPrices): ?>
	                                <td><?= number_format($order['total_amount'], 2) ?></td>
	                                <td><?= number_format($order['total_amount'] - $order['paid_amount'], 2) ?></td>
                                    <?php endif; ?>
                                <td>
                                    <span class="badge <?= $status_class[$order['status']] ?? 'bg-secondary' ?>">
                                        <?= ucwords(str_replace('-', ' ', $order['status'])) ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($canViewOrderDetails): ?>
                                    <a href="order_details.php?id=<?= $order['id'] ?>" class="btn btn-sm btn-info">View</a>
                                    <?php endif; ?>
                                    <?php if ($canProcessPayments && $order['status'] == 'new') : ?>
                                        <a href="process_payment.php?order_id=<?= $order['id'] ?>" class="btn btn-sm btn-success">Payment</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                    <?php
                        }

                        $stmt->close();
                    } else {
	                        echo "<tr><td colspan='" . ($canViewPrices ? "7" : "5") . "'>Error preparing statement: " . $conn->error . "</td></tr>";
                    }
                    ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php require_once '../../includes/footer.php'; ?>
