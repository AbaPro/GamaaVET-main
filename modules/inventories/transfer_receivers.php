<?php

function inventoryTransferReceivers(?int $inventoryId = null): array {
    global $conn;
    $destination = $inventoryId === null ? '' : " AND EXISTS (
        SELECT 1 FROM inventories i WHERE i.id = $inventoryId AND i.location_id = ula.location_id)";
    $channelPermission = 'region.' . ($_SESSION['login_region'] ?? 'factory');
    $stmt = $conn->prepare("SELECT DISTINCT u.id, u.name, COALESCE(r.slug, u.role) = 'admin' AS is_admin, ula.location_id
        FROM users u
        LEFT JOIN roles r ON r.id = u.role_id
        LEFT JOIN user_location_assignments ula ON ula.user_id = u.id$destination
        WHERE u.is_active = 1 AND (COALESCE(r.slug, u.role) = 'admin' OR (ula.location_id IS NOT NULL
            AND EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                WHERE rp.role_id = r.id AND p.`key` = 'inventories.transfer.receive')
            AND EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                WHERE rp.role_id = r.id AND p.`key` = ?)))
        ORDER BY u.name, u.id");
    $stmt->bind_param('s', $channelPermission);
    $stmt->execute();
    $rows = $stmt->get_result();
    $receivers = [];
    while ($row = $rows->fetch_assoc()) {
        $id = (int)$row['id'];
        $receivers[$id] ??= ['id' => $id, 'name' => $row['name'], 'is_admin' => (bool)$row['is_admin'], 'locations' => []];
        if ($row['location_id'] !== null) $receivers[$id]['locations'][] = (int)$row['location_id'];
    }
    return $receivers;
}
