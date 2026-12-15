<?php
require_once __DIR__ . '/../../includes/auth.php';

if (!hasPermission('products.view')) {
    setAlert('danger', 'You do not have permission to access this page.');
    redirect('../../dashboard.php');
}

if (!isset($_GET['id'])) {
    redirect('../products/');
}

$product_id = filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$product_id || !canAccessProduct($product_id)) {
    setAlert('danger', 'You do not have permission to view this product.');
    redirect('index.php?type=final');
}

$product = getProductById($product_id);
if (!$product) {
    redirect('../products/');
}

$customerName = null;
if (!empty($product['customer_id'])) {
    $customerStmt = $conn->prepare('SELECT name FROM customers WHERE id = ?');
    $customerStmt->bind_param('i', $product['customer_id']);
    $customerStmt->execute();
    $customerRow = $customerStmt->get_result()->fetch_assoc();
    $customerName = $customerRow['name'] ?? null;
    $customerStmt->close();
}

$canViewPackagingOptions = $product['type'] === 'final'
    && ($_SESSION['login_region'] ?? 'factory') === 'factory'
    && hasPermission('manufacturing.view')
    && hasPermission('manufacturing.packaging_options.view');
$packagingOptions = [];
if ($canViewPackagingOptions && !empty($product['customer_id']) && tableExists('packaging_options')) {
    require_once __DIR__ . '/../manufacturing/sourcing.php';
    $hasPackagingProductColumn = tableHasColumn('packaging_options', 'product_id');
    $productSelect = $hasPackagingProductColumn ? 'po.product_id' : 'NULL AS product_id';
    $productFilter = $hasPackagingProductColumn ? 'AND (po.product_id = ? OR po.product_id IS NULL)' : '';
    $productOrder = $hasPackagingProductColumn ? 'po.product_id IS NULL,' : '';
    $packagingStmt = $pdo->prepare("
        SELECT po.id, po.name, po.description, po.is_active, $productSelect
        FROM packaging_options po
        WHERE po.customer_id = ? $productFilter
        ORDER BY po.is_active DESC, $productOrder po.name, po.id
    ");
    $packagingParams = [(int)$product['customer_id']];
    if ($hasPackagingProductColumn) {
        $packagingParams[] = $product_id;
    }
    $packagingStmt->execute($packagingParams);
    $hasPackagingItems = tableExists('packaging_option_items');
    foreach ($packagingStmt->fetchAll(PDO::FETCH_ASSOC) as $option) {
        $option['items'] = $hasPackagingItems ? manufacturing_packaging_items((int)$option['id']) : [];
        $packagingOptions[] = $option;
    }
}

$normalizedDescription = str_replace(["\\r\\n", "\\n", "\\r"], "\n", $product['description'] ?? '');

$productImageName = $product['image'] ?? '';
$productImageUrl = $productImageName !== ''
    && is_file(__DIR__ . '/../../assets/uploads/products/' . $productImageName)
    ? '../../assets/uploads/products/' . rawurlencode($productImageName)
    : null;
