<?php
require_once '../../includes/auth.php';
require_once __DIR__ . '/lib.php';

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$step = $_GET['step'] ?? '';
$imageKey = $_GET['image'] ?? '';
$queries = [
    'preparation' => 'SELECT file_path FROM manufacturing_preparation_images WHERE manufacturing_order_id = ?',
    'packaging' => 'SELECT file_path FROM manufacturing_packaging_images WHERE manufacturing_order_id = ?',
    'dispatch' => "SELECT item_value FROM manufacturing_dispatch_checklist WHERE manufacturing_order_id = ? AND item_type = 'image'",
    'delivering' => 'SELECT photo_path FROM manufacturing_delivery_info WHERE manufacturing_order_id = ?',
];
if (($_SESSION['login_region'] ?? 'factory') !== 'factory' || !hasPermission('manufacturing.view')
    || !is_string($step) || !isset($queries[$step]) || !canAccessManufacturingStep($step)) {
    http_response_code(403);
    exit;
}

$orderId = (int)($_GET['id'] ?? 0);
$scope = getLocationReferenceScopeSql('mo.location_id');
$stmt = $pdo->prepare("SELECT customer_id, order_number FROM manufacturing_orders mo WHERE id = ? AND $scope");
$stmt->execute([$orderId]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$order || !canAccessCustomer((int)$order['customer_id']) || !is_string($imageKey)) {
    http_response_code(404);
    exit;
}

$stmt = $pdo->prepare($queries[$step]);
$stmt->execute([$orderId]);
$orderDirectory = '/assets/uploads/manufacturing/' . manufacturing_slugify($order['order_number'] ?: 'order');
$directory = realpath(ROOT_PATH . match ($step) {
    'dispatch' => '/assets/uploads/manufacturing/dispatch_photos',
    'delivering' => '/assets/uploads/delivery',
    default => $orderDirectory . '/' . $step . '_images',
});
foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $value) {
    $paths = $step === 'dispatch' ? array_column(manufacturing_decode_dispatch_photos($value), 'path') : [$value];
    foreach ($paths as $path) {
        if (!$path || !hash_equals(hash('sha256', $path), $imageKey)) continue;
        $file = realpath(ROOT_PATH . '/' . $path);
        if (!$directory || !$file || !str_starts_with($file, $directory . DIRECTORY_SEPARATOR) || !is_file($file)) break;
        $mime = mime_content_type($file);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) break;
        header('Content-Type: ' . $mime);
        readfile($file);
        exit;
    }
}
http_response_code(404);
