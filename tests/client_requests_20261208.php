<?php
// Local HTTP integration checks for:
// 1. Purchase Orders Print Receive Form
// 2. Separate Sourcing & Procurement password
// 3. Inventory Transfers pre-handover print, signed receipt photo upload, and reject/needs-edit workflow
// Run inside Docker app container:
//   docker compose exec -T -e GAMMAVET_MANUFACTURING_TEST=1 app php tests/client_requests_20261208.php

if (PHP_SAPI !== 'cli' || !getenv('GAMMAVET_MANUFACTURING_TEST')) {
    throw new RuntimeException('CLI checks only.');
}
ob_start();
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/formula_access.php';
if (DB_HOST !== 'db' || strpos(BASE_URL, 'http://localhost:8080/') !== 0) {
    throw new RuntimeException('Local Docker database only.');
}

function check(bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS $label\n";
}

function httpCall(string $sessionId, string $path, ?array $post = null, array $files = []): array {
    $ch = curl_init('http://127.0.0.1/' . ltrim($path, '/'));
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIE => session_name() . '=' . $sessionId,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($post !== null || !empty($files)) {
        $opts[CURLOPT_POST] = true;
        if (!empty($files)) {
            $payload = $post ?? [];
            foreach ($files as $field => $filePath) {
                $payload[$field] = new CURLFile($filePath, 'image/png', basename($filePath));
            }
            $opts[CURLOPT_POSTFIELDS] = $payload;
        } else {
            $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        }
    }
    curl_setopt_array($ch, $opts);
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [$status, substr($raw, $headerSize), substr($raw, 0, $headerSize)];
}

$tag = 'TEST-CREQ-' . bin2hex(random_bytes(5));
$created = [
    'roles' => [],
    'users' => [],
    'sessions' => [],
    'vendors' => [],
    'pos' => [],
    'locations' => [],
    'inventories' => [],
    'products' => [],
    'transfers' => [],
    'tmpFiles' => [],
];

$prevSourcingRow = sourcingPasswordStorageAvailable()
    ? ($pdo->query('SELECT password_hash, updated_by FROM manufacturing_sourcing_password WHERE id = 1')->fetch(PDO::FETCH_ASSOC) ?: null)
    : null;

$grantRole = function (int $roleId, array $permKeys) use ($pdo): void {
    $pdo->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$roleId]);
    $stmt = $pdo->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE `key` = ?');
    foreach ($permKeys as $key) {
        $stmt->execute([$roleId, $key]);
    }
};

$makeUser = function (string $suffix, array $permKeys) use ($pdo, $tag, &$created, $grantRole): array {
    $slug = strtolower($tag . '_' . $suffix);
    $pdo->prepare('INSERT INTO roles (name, slug, description) VALUES (?, ?, ?)')->execute([$tag . ' ' . $suffix, $slug, 'Test role']);
    $roleId = (int)$pdo->lastInsertId();
    $created['roles'][] = $roleId;
    $grantRole($roleId, $permKeys);

    $pdo->prepare("INSERT INTO users (username, email, password, name, role, role_id, is_active, session_version) VALUES (?, ?, ?, ?, 'user', ?, 1, 1)")
        ->execute([$slug, $slug . '@example.test', password_hash('Secret123!', PASSWORD_DEFAULT), 'Test ' . $suffix, $roleId]);
    $userId = (int)$pdo->lastInsertId();
    $created['users'][] = $userId;

    $sid = bin2hex(random_bytes(16));
    $created['sessions'][] = $sid;
    session_id($sid);
    session_start();
    $_SESSION = [
        'user_id' => $userId,
        'user_name' => 'Test ' . $suffix,
        'user_email' => $slug . '@example.test',
        'role_id' => $roleId,
        'role_slug' => $slug,
        'user_role' => $slug,
        'login_region' => 'factory',
        'session_version' => 1,
    ];
    session_write_close();
    $sessFile = (session_save_path() ?: sys_get_temp_dir()) . '/sess_' . $sid;
    if (is_file($sessFile)) chmod($sessFile, 0666);
    return ['user_id' => $userId, 'role_id' => $roleId, 'session' => $sid];
};

// Create a tiny valid PNG file in /tmp for receipt image upload tests.
$pngPath = '/tmp/' . $tag . '_receipt.png';
$pngData = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
file_put_contents($pngPath, $pngData);
$created['tmpFiles'][] = $pngPath;

try {
    // =========================================================================
    // 1. Purchase Orders — Print Receive Form
    // =========================================================================
    $categoryId = (int)$pdo->query('SELECT id FROM categories LIMIT 1')->fetchColumn();
    $pdo->prepare("INSERT INTO products (name, sku, category_id, type, unit) VALUES (?, ?, ?, 'material', 'each')")
        ->execute([$tag . ' عبوه ابيض 1 لتر', 'SKU-' . $tag, $categoryId]);
    $productId = (int)$pdo->lastInsertId();
    $created['products'][] = $productId;

    $pdo->prepare("INSERT INTO vendors (name) VALUES (?)")->execute([$tag . ' Vendor']);
    $vendorId = (int)$pdo->lastInsertId();
    $created['vendors'][] = $vendorId;

    $pdo->prepare("INSERT INTO vendor_contacts (vendor_id, name, phone, is_primary) VALUES (?, ?, '01000000000', 1)")
        ->execute([$vendorId, $tag . ' Contact']);
    $contactId = (int)$pdo->lastInsertId();

    $poViewer = $makeUser('po_recv', ['region.factory', 'purchases.receive']);
    $poBlocked = $makeUser('po_none', ['region.factory']);

    $pdo->prepare("INSERT INTO purchase_orders (vendor_id, contact_id, order_date, total_amount, paid_amount, status, warehouse_location, notes, created_by) VALUES (?, ?, CURDATE(), 9876.54, 0, 'ordered', 'Main Test WH', 'Handle carefully', ?)")
        ->execute([$vendorId, $contactId, $poViewer['user_id']]);
    $poId = (int)$pdo->lastInsertId();
    $created['pos'][] = $poId;

    $pdo->prepare("INSERT INTO purchase_order_items (purchase_order_id, product_id, quantity, received_quantity, unit, unit_price, total_price) VALUES (?, ?, 300, 0, 'each', 32.92, 9876.54)")
        ->execute([$poId, $productId]);

    [$stDenied, , $deniedHeaders] = httpCall($poBlocked['session'], 'modules/purchases/print_receive_form.php?id=' . $poId);
    check($stDenied === 302 && str_contains($deniedHeaders, 'dashboard.php'), 'PO Print Receive Form denies user without purchases.view or purchases.receive');

    [$stPo, $poBody] = httpCall($poViewer['session'], 'modules/purchases/print_receive_form.php?id=' . $poId);
    check($stPo === 200 && !str_contains($poBody, 'Fatal error'), 'PO Print Receive Form renders HTTP 200');
    check(
        str_contains($poBody, 'SKU-' . $tag)
        && str_contains($poBody, $tag . ' عبوه ابيض 1 لتر')
        && str_contains($poBody, '>300<')
        && str_contains($poBody, 'Qty Received')
        && str_contains($poBody, 'Comments')
        && str_contains($poBody, 'Driver Name'),
        'PO Print Receive Form includes SKU, product name, ordered qty, Qty Received, Comments, and Driver Name slots'
    );
    check(!str_contains($poBody, '9,876.54') && !str_contains($poBody, '9876.54') && !str_contains($poBody, '32.92'), 'PO Print Receive Form does not expose unit prices or financial totals');

    // =========================================================================
    // 2. Separate Sourcing & Procurement Password
    // =========================================================================
    check(sourcingPasswordStorageAvailable(), 'manufacturing_sourcing_password table exists');
    $sourcingPass = 'SourcingOnly!2026';
    $pdo->prepare('INSERT INTO manufacturing_sourcing_password (id, password_hash, updated_by) VALUES (1, ?, ?) ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), updated_by = VALUES(updated_by)')
        ->execute([password_hash($sourcingPass, PASSWORD_DEFAULT), $poViewer['user_id']]);

    // Procurement user WITHOUT manufacturing.formula.view_all!
    $procUser = $makeUser('proc', [
        'region.factory',
        'manufacturing.view',
        'manufacturing.view_step_sourcing',
        'manufacturing.orders.technical_details.view',
    ]);

    // Even if formula_unlocked were somehow set, sourcing_list must still stay locked.
    session_id($procUser['session']);
    session_start();
    $_SESSION['formula_unlocked'] = true;
    $_SESSION['formula_password_version'] = formulaPasswordVersion();
    session_write_close();
    $procSessFile = (session_save_path() ?: sys_get_temp_dir()) . '/sess_' . $procUser['session'];
    if (is_file($procSessFile)) chmod($procSessFile, 0666);

    [$stLock, $lockBody] = httpCall($procUser['session'], 'modules/manufacturing/sourcing_list.php');
    check($stLock === 200 && str_contains($lockBody, 'Unlock Sourcing &amp; Procurement') && str_contains($lockBody, 'name="unlock_sourcing_password"'),
        'Sourcing & Procurement stays locked even when formula_unlocked is set, and renders its own password prompt');

    preg_match('/name="manufacturing_csrf" value="([^"]+)"/', $lockBody, $csrfMatch);
    check(!empty($csrfMatch[1]), 'Sourcing unlock form includes CSRF token');

    // Formula password (wrong for sourcing) must be rejected.
    [$stWrong, $wrongBody] = httpCall($procUser['session'], 'modules/manufacturing/sourcing_list.php', [
        'manufacturing_csrf' => $csrfMatch[1],
        'unlock_sourcing_password' => '123456',
    ]);
    check($stWrong === 200 && str_contains($wrongBody, 'Incorrect password.'), 'Formula password does not unlock Sourcing & Procurement');

    // Correct Sourcing password unlocks sourcing_list.php cleanly.
    [$stUnlock, , $unlockHeaders] = httpCall($procUser['session'], 'modules/manufacturing/sourcing_list.php', [
        'manufacturing_csrf' => $csrfMatch[1],
        'unlock_sourcing_password' => $sourcingPass,
    ]);
    check($stUnlock === 302 && str_contains($unlockHeaders, 'sourcing_list.php'), 'Correct Sourcing password redirects into Sourcing & Procurement');

    [$stOpen, $openBody] = httpCall($procUser['session'], 'modules/manufacturing/sourcing_list.php');
    check($stOpen === 200 && str_contains($openBody, 'id="sourcingSummary"'), 'Procurement user without formula.view_all accesses Sourcing & Procurement after unlocking');

    // Verify unlocking Sourcing does NOT set formula_unlocked on a fresh session.
    $procFresh = $makeUser('proc_fresh', [
        'region.factory',
        'manufacturing.view',
        'manufacturing.view_step_sourcing',
        'manufacturing.orders.technical_details.view',
        'manufacturing.formula.view_all',
    ]);
    [, $freshLockBody] = httpCall($procFresh['session'], 'modules/manufacturing/sourcing_list.php');
    preg_match('/name="manufacturing_csrf" value="([^"]+)"/', $freshLockBody, $csrfFresh);
    httpCall($procFresh['session'], 'modules/manufacturing/sourcing_list.php', [
        'manufacturing_csrf' => $csrfFresh[1],
        'unlock_sourcing_password' => $sourcingPass,
    ]);
    [$stFormulas, $formulasBody] = httpCall($procFresh['session'], 'modules/manufacturing/formulas.php');
    check($stFormulas === 200 && str_contains($formulasBody, 'name="unlock_formula_password"'),
        'Unlocking Sourcing & Procurement does NOT unlock Formulas');

    // Changing the Sourcing password must immediately re-lock open sessions.
    $pdo->prepare('UPDATE manufacturing_sourcing_password SET password_hash = ? WHERE id = 1')
        ->execute([password_hash('NewSourcingPass!2026', PASSWORD_DEFAULT)]);
    [$stRelock, $relockBody] = httpCall($procUser['session'], 'modules/manufacturing/sourcing_list.php');
    check($stRelock === 200 && str_contains($relockBody, 'name="unlock_sourcing_password"'),
        'Changing Sourcing password immediately invalidates existing unlocked sessions');

    // =========================================================================
    // 3. Inventory Transfers — Print, Signed Receipt Upload, & Reject/Needs Edit
    // =========================================================================
    $locationStmt = $pdo->prepare('INSERT INTO locations (name, is_active) VALUES (?, 1)');
    foreach (['source', 'destination'] as $label) {
        $locationStmt->execute([$tag . ' ' . $label]);
        $created['locations'][] = (int)$pdo->lastInsertId();
    }
    [$sourceLocation, $destinationLocation] = $created['locations'];
    $warehouseStmt = $pdo->prepare('INSERT INTO inventories (name, location_id, is_active) VALUES (?, ?, 1)');
    $warehouseStmt->execute([$tag . ' Source WH', $sourceLocation]);
    $srcInv = (int)$pdo->lastInsertId();
    $created['inventories'][] = $srcInv;

    $warehouseStmt->execute([$tag . ' Dest WH', $destinationLocation]);
    $dstInv = (int)$pdo->lastInsertId();
    $created['inventories'][] = $dstInv;
    $warehouseStmt->execute([$tag . ' Local WH', $sourceLocation]);
    $sameLocationInv = (int)$pdo->lastInsertId();
    $created['inventories'][] = $sameLocationInv;

    $pdo->prepare("INSERT INTO inventory_products (inventory_id, product_id, quantity) VALUES (?, ?, 50)")
        ->execute([$srcInv, $productId]);

    $sender = $makeUser('tr_sender', ['region.factory', 'inventories.transfer', 'inventories.view', 'purchases.receive']);
    $receiver = $makeUser('tr_receiver', ['region.factory', 'inventories.transfer.receive', 'inventories.view', 'notifications.view', 'purchases.receive']);
    $manager = $makeUser('location_manager', ['region.factory', 'locations.view', 'locations.edit', 'users.manage']);
    $assign = $pdo->prepare('INSERT INTO user_location_assignments (user_id, location_id) VALUES (?, ?)');
    $assign->execute([$sender['user_id'], $sourceLocation]);
    $assign->execute([$manager['user_id'], $destinationLocation]);

    [$status, $inventoryList] = httpCall($receiver['session'], 'modules/inventories/index.php');
    check($status === 200 && !str_contains($inventoryList, $tag), 'Unassigned user sees no location inventory');
    $locationUrl = 'modules/locations/view.php?id=' . $destinationLocation;
    [$status, $locationPage] = httpCall($manager['session'], $locationUrl);
    preg_match('/name="location_assignment_token" value="([^"]+)"/', $locationPage, $locationToken);
    check($status === 200 && isset($locationToken[1]), 'Location details displays the user assignment form');
    [$status] = httpCall($manager['session'], $locationUrl, [
        'location_assignment_token' => $locationToken[1],
        'user_ids' => [$receiver['user_id'], $manager['user_id']],
    ]);
    check($status === 302, 'Location details saves several assigned users');
    [$status, $inventoryList] = httpCall($receiver['session'], 'modules/inventories/index.php');
    check($status === 200 && str_contains($inventoryList, $tag . ' Dest WH') && !str_contains($inventoryList, $tag . ' Source WH'),
        'Assignment updates the inventory list in an existing session');
    [$status] = httpCall($receiver['session'], 'modules/inventories/view.php?id=' . $srcInv);
    check($status === 302, 'Direct inventory URL requires the inventory location');

    $localReference = 'LOCAL-' . $tag;
    $pdo->prepare("INSERT INTO inventory_transfers (transfer_reference, from_inventory_id, to_inventory_id, status, requested_by)
        VALUES (?, ?, ?, 'pending', ?)")->execute([$localReference, $srcInv, $sameLocationInv, $sender['user_id']]);
    $localTransfer = (int)$pdo->lastInsertId();
    $created['transfers'][] = $localTransfer;
    $pdo->prepare("INSERT INTO notifications (type, title, message, module, entity_type, entity_id, created_for_user_id)
        VALUES ('inventory_transfer_pending', ?, '', 'inventories', 'inventory_transfer', ?, ?)")
        ->execute([$localReference, $localTransfer, $receiver['user_id']]);
    [, $listBody] = httpCall($receiver['session'], 'modules/inventories/transfers_list.php');
    check(!str_contains($listBody, $localReference), 'A transfer within another location is absent from the list');
    [$status] = httpCall($receiver['session'], 'modules/inventories/transfer_details.php?id=' . $localTransfer);
    check($status === 302, 'A transfer within another location is unavailable by direct URL');
    [$status] = httpCall($receiver['session'], 'modules/inventories/print_transfer.php?id=' . $localTransfer);
    check($status !== 200, 'Printing a transfer also requires an assigned endpoint');
    [, $notificationBody] = httpCall($receiver['session'], 'modules/notifications/index.php');
    check(!str_contains($notificationBody, $localReference), 'An unrelated transfer notification is hidden from its recipient');

    $getStock = function (int $invId) use ($pdo, $productId): float {
        $q = $pdo->prepare('SELECT COALESCE(quantity, 0) FROM inventory_products WHERE inventory_id = ? AND product_id = ?');
        $q->execute([$invId, $productId]);
        return (float)($q->fetchColumn() ?: 0);
    };

    // 3a. Sender creates transfer WITHOUT uploading an image.
    [$stCreate, $createBody, $createHeaders] = httpCall($sender['session'], 'modules/inventories/transfer.php', [
        'from_inventory_id' => $srcInv,
        'to_inventory_id' => $dstInv,
        'receiver_id' => $receiver['user_id'],
        'notes' => 'Pre-handover transfer test',
        'product_id' => [$productId],
        'quantity' => [12],
    ]);
    check(
        ($stCreate === 302 && str_contains($createHeaders, 'transfers_list.php'))
        || ($stCreate === 200 && str_contains($createBody, 'transfers_list.php')),
        'Sender creates transfer without uploading an image'
    );

    $trStmt = $pdo->prepare('SELECT * FROM inventory_transfers WHERE requested_by = ? ORDER BY id DESC LIMIT 1');
    $trStmt->execute([$sender['user_id']]);
    $tr1 = $trStmt->fetch(PDO::FETCH_ASSOC);
    check($tr1 && $tr1['status'] === 'pending', 'New transfer starts in pending status');
    $created['transfers'][] = (int)$tr1['id'];
    check($getStock($srcInv) === 50.0 && $getStock($dstInv) === 0.0, 'Creating transfer does not move stock');

    // 3b. Receiver (with ONLY inventories.transfer.receive) opens Manage Transfers, Details, Print, and Receive page.
    [$stList, $listBody] = httpCall($receiver['session'], 'modules/inventories/transfers_list.php');
    check($stList === 200 && str_contains($listBody, $tr1['transfer_reference']), 'Receiver without inventories.transfer can open Manage Transfers');

    [$stPrint, $printBody] = httpCall($receiver['session'], 'modules/inventories/print_transfer.php?id=' . $tr1['id']);
    check(
        $stPrint === 200
        && str_contains($printBody, $tr1['transfer_reference'])
        && str_contains($printBody, 'SKU-' . $tag)
        && str_contains($printBody, '>Notes<')
        && str_contains($printBody, 'Receiver Signature'),
        'Transfer Print Receive Form renders transfer data, items, Notes column, and Receiver Signature'
    );

    [$stRecvGet, $recvBody] = httpCall($receiver['session'], 'modules/inventories/receive_transfer.php?id=' . $tr1['id']);
    check($stRecvGet === 200 && str_contains($recvBody, 'Print Receive Form') && str_contains($recvBody, 'name="receipt_image[]"'),
        'GET receive_transfer.php renders Print button + upload form without moving stock');
    check(!str_contains($recvBody, 'Source Available'), 'Cross-location receiver cannot see the source stock balance');
    check($getStock($srcInv) === 50.0 && $getStock($dstInv) === 0.0, 'GET receive_transfer.php does NOT move stock');

    preg_match('/name="inventory_request_token" value="([^"]+)"/', $recvBody, $invTokenMatch);
    check(!empty($invTokenMatch[1]), 'Receive transfer page includes CSRF token');

    // 3c. POST receive without photo fails and moves no stock.
    [$stNoImg] = httpCall($receiver['session'], 'modules/inventories/receive_transfer.php', [
        'inventory_request_token' => $invTokenMatch[1],
        'transfer_id' => $tr1['id'],
        'receiver_notes' => 'Missing image attempt',
    ]);
    check($stNoImg === 302 && $getStock($srcInv) === 50.0 && $getStock($dstInv) === 0.0,
        'Confirming receipt without signed sheet image is blocked and moves no stock');

    // 3d. POST receive WITH photo succeeds, moves stock, records stage='receipt' and receiver_notes.
    [$stConfirm, , $confirmHeaders] = httpCall(
        $receiver['session'],
        'modules/inventories/receive_transfer.php',
        [
            'inventory_request_token' => $invTokenMatch[1],
            'transfer_id' => $tr1['id'],
            'receiver_notes' => 'All 12 units received in good condition',
        ],
        ['receipt_image[0]' => $pngPath]
    );
    check($stConfirm === 302 && str_contains($confirmHeaders, 'transfer_details.php?id=' . $tr1['id']),
        'Confirming receipt with signed form photo succeeds');
    check($getStock($srcInv) === 38.0 && $getStock($dstInv) === 12.0,
        'Confirming receipt atomically moves 12 units from source to destination');

    $tr1After = $pdo->query('SELECT status, receiver_notes FROM inventory_transfers WHERE id = ' . (int)$tr1['id'])->fetch(PDO::FETCH_ASSOC);
    check($tr1After['status'] === 'transferred' && $tr1After['receiver_notes'] === 'All 12 units received in good condition',
        'Transfer status updated to transferred and receiver_notes saved');

    $imgRow = $pdo->query('SELECT id, file_path, stage FROM inventory_transfer_images WHERE inventory_transfer_id = ' . (int)$tr1['id'])->fetch(PDO::FETCH_ASSOC);
    check($imgRow && $imgRow['stage'] === 'receipt' && is_file(__DIR__ . '/../' . $imgRow['file_path']),
        'Signed receipt image saved with stage=receipt');
    $imageUrl = 'modules/inventories/transfer_image.php?id=' . $imgRow['id'];
    check(httpCall($receiver['session'], $imageUrl)[0] === 200 && httpCall($receiver['session'], $imgRow['file_path'])[0] === 403,
        'Transfer images use the authorized route and block static links');

    // 3e. Second transfer -> Receiver marks as Needs Edit / Reject with mandatory reason.
    httpCall($sender['session'], 'modules/inventories/transfer.php', [
        'from_inventory_id' => $srcInv,
        'to_inventory_id' => $dstInv,
        'receiver_id' => $receiver['user_id'],
        'notes' => 'Wrong quantity transfer',
        'product_id' => [$productId],
        'quantity' => [10],
    ]);
    $trStmt->execute([$sender['user_id']]);
    $tr2 = $trStmt->fetch(PDO::FETCH_ASSOC);
    $created['transfers'][] = (int)$tr2['id'];

    [, $recvBody2] = httpCall($receiver['session'], 'modules/inventories/receive_transfer.php?id=' . $tr2['id']);
    preg_match('/name="inventory_request_token" value="([^"]+)"/', $recvBody2, $invToken2);

    [$stReject] = httpCall($receiver['session'], 'modules/inventories/reject_transfer.php', [
        'inventory_request_token' => $invToken2[1],
        'transfer_id' => $tr2['id'],
        'rejection_reason' => 'Quantity on paper was 8, not 10',
    ]);
    check($stReject === 302, 'Receiver rejects transfer with mandatory reason');
    check($getStock($srcInv) === 38.0 && $getStock($dstInv) === 12.0, 'Rejected transfer moves no stock');

    $tr2After = $pdo->query('SELECT status, rejection_reason FROM inventory_transfers WHERE id = ' . (int)$tr2['id'])->fetch(PDO::FETCH_ASSOC);
    check($tr2After['status'] === 'rejected' && $tr2After['rejection_reason'] === 'Quantity on paper was 8, not 10',
        'Transfer marked rejected with reason stored');

    $notif = $pdo->prepare("SELECT title, message FROM notifications WHERE entity_type = 'inventory_transfer' AND entity_id = ? AND type = 'inventory_transfer_rejected' AND created_for_user_id = ?");
    $notif->execute([$tr2['id'], $sender['user_id']]);
    $notifRow = $notif->fetch(PDO::FETCH_ASSOC);
    check($notifRow && str_contains($notifRow['message'], 'Quantity on paper was 8, not 10'),
        'Sender receives notification with rejection reason');

    [$stEditClosed, , $editClosedHeaders] = httpCall($sender['session'], 'modules/inventories/edit_transfer.php?id=' . $tr2['id']);
    check($stEditClosed === 302 && str_contains($editClosedHeaders, 'transfer_details.php?id=' . $tr2['id']),
        'Rejected transfer is closed and cannot be edited');

    $poItem = (int)$pdo->query("SELECT id FROM purchase_order_items WHERE purchase_order_id = $poId")->fetchColumn();
    $pdo->prepare("UPDATE purchase_order_items SET received_quantity = 3 WHERE id = ?")->execute([$poItem]);
    $pdo->prepare("UPDATE purchase_orders SET status = 'partially-received' WHERE id = ?")->execute([$poId]);
    $pdo->prepare('UPDATE inventory_products SET quantity = quantity + 1 WHERE inventory_id = ? AND product_id = ?')->execute([$srcInv, $productId]);
    $pdo->prepare('UPDATE inventory_products SET quantity = quantity + 2 WHERE inventory_id = ? AND product_id = ?')->execute([$dstInv, $productId]);
    logInventoryStockChange($srcInv, $productId, 1, 38, 39, 'purchase_receipt', $poItem);
    logInventoryStockChange($dstInv, $productId, 2, 12, 14, 'purchase_receipt', $poItem);
    $undoForm = ['po_id' => $poId, 'transaction_date' => date('Y-m-d')];
    httpCall($sender['session'], 'modules/purchases/undo_receipt.php', $undoForm);
    check($getStock($srcInv) === 39.0 && $getStock($dstInv) === 14.0, 'Receipt reversal rolls back when one receipt warehouse is outside the user’s assignment');

    $userUrl = 'modules/users/edit.php?id=' . $receiver['user_id'];
    [$status, $userPage] = httpCall($manager['session'], $userUrl);
    preg_match('/name="safe_access_token" value="([^"]+)"/', $userPage, $userToken);
    check($status === 200 && isset($userToken[1]) && str_contains($userPage, 'Factory Locations'),
        'User edit page displays the location assignment form');
    $receiverRecord = $pdo->query('SELECT * FROM users WHERE id = ' . $receiver['user_id'])->fetch(PDO::FETCH_ASSOC);
    $userForm = [
        'name' => $receiverRecord['name'],
        'username' => $receiverRecord['username'],
        'email' => $receiverRecord['email'],
        'role_id' => $receiverRecord['role_id'],
        'is_active' => 'on',
        'safe_access_token' => $userToken[1],
        'safe_access_mode' => 'all',
        'bank_access_mode' => 'all',
        'location_assignments_present' => 1,
    ];
    [$status] = httpCall($manager['session'], $userUrl, $userForm + [
        'location_ids' => [$sourceLocation, $destinationLocation],
    ]);
    check($status === 302 && httpCall($receiver['session'], 'modules/inventories/view.php?id=' . $srcInv)[0] === 200
        && httpCall($receiver['session'], 'modules/inventories/view.php?id=' . $dstInv)[0] === 200,
        'User edit grants access to several locations in the current session');
    httpCall($receiver['session'], 'modules/purchases/undo_receipt.php', $undoForm);
    check($getStock($srcInv) === 38.0 && $getStock($dstInv) === 12.0, 'Receipt reversal uses both original assigned warehouses');
    [$status] = httpCall($manager['session'], $userUrl, $userForm);
    $assignmentCheck = $pdo->query('SELECT COUNT(*) FROM user_location_assignments WHERE user_id = ' . $receiver['user_id']);
    check($status === 302 && (int)$assignmentCheck->fetchColumn() === 0, 'User edit clears the same assignment created from location details');
    check(httpCall($receiver['session'], $imageUrl)[0] === 404, 'Revoking location access also revokes transfer attachment access in the current session');

    echo "All client request checks passed.\n";
} finally {
    // Restore sourcing password row
    if (sourcingPasswordStorageAvailable()) {
        if ($prevSourcingRow) {
            $pdo->prepare('UPDATE manufacturing_sourcing_password SET password_hash = ?, updated_by = ? WHERE id = 1')
                ->execute([$prevSourcingRow['password_hash'], $prevSourcingRow['updated_by']]);
        } else {
            $pdo->exec('DELETE FROM manufacturing_sourcing_password WHERE id = 1');
        }
    }

    // Find any transfers tied to our test inventories so cleanup never hits FK errors.
    foreach ($created['inventories'] as $invId) {
        $qTr = $pdo->prepare('SELECT id FROM inventory_transfers WHERE from_inventory_id = ? OR to_inventory_id = ?');
        $qTr->execute([$invId, $invId]);
        foreach ($qTr->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            $created['transfers'][] = (int)$tid;
        }
    }
    foreach (array_unique($created['transfers']) as $tid) {
        $imgs = $pdo->prepare('SELECT file_path FROM inventory_transfer_images WHERE inventory_transfer_id = ?');
        $imgs->execute([$tid]);
        foreach ($imgs->fetchAll(PDO::FETCH_COLUMN) as $p) {
            $full = __DIR__ . '/../' . $p;
            if (is_file($full)) unlink($full);
        }
        $pdo->prepare('DELETE FROM inventory_transfer_images WHERE inventory_transfer_id = ?')->execute([$tid]);
        $pdo->prepare('DELETE FROM inventory_transfer_history WHERE inventory_transfer_id = ?')->execute([$tid]);
        $pdo->prepare('DELETE FROM transfer_items WHERE transfer_id = ?')->execute([$tid]);
        $pdo->prepare("DELETE FROM notifications WHERE entity_type = 'inventory_transfer' AND entity_id = ?")->execute([$tid]);
        $pdo->prepare('DELETE FROM inventory_transfers WHERE id = ?')->execute([$tid]);
    }
    foreach ($created['inventories'] as $invId) {
        $pdo->prepare('DELETE FROM inventory_stock_logs WHERE inventory_id = ?')->execute([$invId]);
        $pdo->prepare('DELETE FROM inventory_products WHERE inventory_id = ?')->execute([$invId]);
        $pdo->prepare('DELETE FROM inventories WHERE id = ?')->execute([$invId]);
    }
    foreach ($created['locations'] as $locationId) {
        $pdo->prepare('DELETE FROM inventories WHERE location_id = ?')->execute([$locationId]);
        $pdo->prepare('DELETE FROM locations WHERE id = ?')->execute([$locationId]);
    }
    foreach ($created['pos'] as $id) {
        $pdo->prepare("DELETE FROM vendor_wallet_transactions WHERE reference_type = 'purchase_order' AND reference_id = ?")->execute([$id]);
        $pdo->prepare('DELETE FROM purchase_order_items WHERE purchase_order_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM purchase_orders WHERE id = ?')->execute([$id]);
    }
    foreach ($created['vendors'] as $id) {
        $pdo->prepare('DELETE FROM vendor_contacts WHERE vendor_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM vendors WHERE id = ?')->execute([$id]);
    }
    foreach ($created['products'] as $id) {
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
    }
    foreach ($created['users'] as $uid) {
        $pdo->prepare('DELETE FROM activity_logs WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
    }
    foreach ($created['roles'] as $rid) {
        $pdo->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$rid]);
        $pdo->prepare('DELETE FROM roles WHERE id = ?')->execute([$rid]);
    }
    $sessDir = session_save_path() ?: sys_get_temp_dir();
    foreach ($created['sessions'] as $sid) {
        if (is_file($sessDir . '/sess_' . $sid)) unlink($sessDir . '/sess_' . $sid);
    }
    foreach ($created['tmpFiles'] as $tmp) {
        if (is_file($tmp)) unlink($tmp);
    }
}
