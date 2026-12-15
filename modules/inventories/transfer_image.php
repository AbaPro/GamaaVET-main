<?php
require_once '../../includes/auth.php';

header('Cache-Control: private, no-store');
if (!hasPermission('inventories.transfer') && !hasPermission('inventories.transfer.receive')
    && !hasPermission('inventories.transfer.verify')) {
    http_response_code(403);
    exit;
}

$imageId = (int)($_GET['id'] ?? 0);
$scope = getInventoryTransferScopeSql('source_inventory', 'destination_inventory');
$stmt = $conn->prepare("SELECT images.file_path FROM inventory_transfer_images images
    JOIN inventory_transfers it ON it.id = images.inventory_transfer_id
    JOIN inventories source_inventory ON source_inventory.id = it.from_inventory_id
    JOIN inventories destination_inventory ON destination_inventory.id = it.to_inventory_id
    WHERE images.id = ? AND $scope");
$stmt->bind_param('i', $imageId);
$stmt->execute();
$image = $stmt->get_result()->fetch_assoc();
$directory = realpath(ROOT_PATH . '/assets/uploads/inventory_transfers');
$path = $image ? realpath(ROOT_PATH . '/' . $image['file_path']) : false;
if (!$directory || !$path || !str_starts_with($path, $directory . DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit;
}

$mime = mime_content_type($path);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
readfile($path);
