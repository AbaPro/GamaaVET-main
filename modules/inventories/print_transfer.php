<?php
require_once '../../includes/auth.php';
require_once '../../includes/functions.php';

if (!hasPermission('inventories.transfer')
    && !hasPermission('inventories.transfer.receive')
    && !hasPermission('inventories.transfer.verify')) {
    http_response_code(403);
    setAlert('danger', 'You do not have permission to access this page.');
    redirect('../../dashboard.php');
}

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    setAlert('danger', 'Invalid transfer.');
    redirect('transfers_list.php');
}

$transfer_id = (int)$_GET['id'];
if (!canAccessInventoryTransfer($transfer_id)) {
    setAlert('danger', 'Transfer not found in the currently selected region.');
    redirect('transfers_list.php');
}

$sourceScope = getInventoryChannelScopeSql('i1');
$destinationScope = getInventoryChannelScopeSql('i2');

$transfer_sql = "SELECT it.*,
                        i1.name AS from_inventory,
                        i2.name AS to_inventory,
                        u.name AS requested_by_name,
                        ru.name AS received_by_name,
                        COALESCE(items.item_count, 0) AS item_count,
                        COALESCE(items.total_quantity, 0) AS total_quantity
                 FROM inventory_transfers it
                 JOIN inventories i1 ON it.from_inventory_id = i1.id
                 JOIN inventories i2 ON it.to_inventory_id = i2.id
                 LEFT JOIN users u ON it.requested_by = u.id
                 LEFT JOIN users ru ON it.received_by = ru.id
                 LEFT JOIN (
                     SELECT transfer_id, COUNT(*) AS item_count, SUM(quantity) AS total_quantity
                     FROM transfer_items
                     GROUP BY transfer_id
                 ) items ON items.transfer_id = it.id
                 WHERE it.id = ? AND $sourceScope AND $destinationScope";
$transfer_stmt = $conn->prepare($transfer_sql);
$transfer_stmt->bind_param('i', $transfer_id);
$transfer_stmt->execute();
$transfer = $transfer_stmt->get_result()->fetch_assoc();
$transfer_stmt->close();

if (!$transfer) {
    setAlert('danger', 'Transfer not found.');
    redirect('transfers_list.php');
}

$items_sql = "SELECT ti.*, p.name AS product_name, p.sku, p.barcode, p.type, p.unit,
                     c.name AS category_name, sc.name AS subcategory_name
              FROM transfer_items ti
              JOIN products p ON ti.product_id = p.id
              LEFT JOIN categories c ON p.category_id = c.id
              LEFT JOIN categories sc ON p.subcategory_id = sc.id
              WHERE ti.transfer_id = ?
              ORDER BY p.name";
$items_stmt = $conn->prepare($items_sql);
$items_stmt->bind_param('i', $transfer_id);
$items_stmt->execute();
$items = $items_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$items_stmt->close();

$formatQty = static function ($value): string {
    $num = (float)$value;
    if (floor($num) == $num) {
        return number_format($num, 0);
    }
    return rtrim(rtrim(number_format($num, 4, '.', ','), '0'), '.');
};

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Transfer Receive Form — <?= htmlspecialchars($transfer['transfer_reference']) ?></title>
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: Arial, "Segoe UI", Tahoma, sans-serif;
            color: #1a1a1a;
            margin: 0;
            padding: 20px;
            background: #f5f6f8;
            font-size: 13px;
            line-height: 1.45;
        }
        .sheet {
            max-width: 900px;
            margin: 0 auto;
            background: #fff;
            padding: 24px 28px;
            border: 1px solid #d9dee3;
            border-radius: 6px;
        }
        .toolbar {
            max-width: 900px;
            margin: 0 auto 14px auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
        }
        .btn {
            display: inline-block;
            padding: 8px 16px;
            border-radius: 4px;
            border: 1px solid #6c757d;
            background: #fff;
            color: #212529;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }
        .btn-primary {
            background: #0d6efd;
            border-color: #0d6efd;
            color: #fff;
        }
        .doc-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 2px solid #222;
            padding-bottom: 12px;
            margin-bottom: 16px;
            gap: 16px;
        }
        .doc-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .doc-brand img {
            max-height: 46px;
            width: auto;
        }
        .doc-title h1 {
            margin: 0;
            font-size: 20px;
        }
        .doc-title p {
            margin: 2px 0 0 0;
            color: #555;
            font-size: 12px;
        }
        .doc-meta-right {
            text-align: right;
            font-size: 12px;
            color: #444;
        }
        .doc-meta-right strong {
            font-size: 15px;
            color: #111;
            display: block;
            margin-bottom: 2px;
        }
        .info-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
            margin-bottom: 16px;
        }
        .info-box {
            border: 1px solid #cfd6dd;
            border-radius: 4px;
            padding: 10px 12px;
        }
        .info-row {
            display: flex;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 4px;
        }
        .info-row:last-child {
            margin-bottom: 0;
        }
        .info-label {
            font-weight: 700;
            color: #333;
            white-space: nowrap;
        }
        .info-val {
            text-align: right;
        }
        .transfer-notes {
            border: 1px solid #cfd6dd;
            border-radius: 4px;
            padding: 8px 12px;
            margin-bottom: 16px;
            background: #fafbfc;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }
        th, td {
            border: 1px solid #666;
            padding: 8px 7px;
            vertical-align: middle;
        }
        thead th {
            background: #eef1f4;
            font-weight: 700;
            text-align: left;
            font-size: 12px;
        }
        .num {
            text-align: center;
            white-space: nowrap;
        }
        .sku-col {
            font-family: Consolas, Menlo, monospace;
            font-size: 12px;
            white-space: nowrap;
        }
        .notes-slot {
            height: 36px;
            background: #fff;
        }
        .signoff-section {
            margin-top: 20px;
            border: 1px solid #666;
            border-radius: 4px;
            padding: 14px 16px;
            page-break-inside: avoid;
        }
        .signoff-section h3 {
            margin: 0 0 12px 0;
            font-size: 13px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #333;
        }
        .field-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px 24px;
            margin-bottom: 14px;
        }
        .write-field {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .write-field label {
            font-weight: 700;
            font-size: 12px;
            color: #333;
        }
        .write-line {
            border-bottom: 1px solid #333;
            height: 26px;
        }
        .comments-box {
            margin-bottom: 16px;
        }
        .comments-box label {
            display: block;
            font-weight: 700;
            font-size: 12px;
            color: #333;
            margin-bottom: 6px;
        }
        .ruled-line {
            border-bottom: 1px dashed #666;
            height: 24px;
        }
        .doc-footer {
            margin-top: 12px;
            display: flex;
            justify-content: space-between;
            font-size: 11px;
            color: #666;
        }
        @media print {
            body {
                background: #fff;
                padding: 0;
            }
            .toolbar, .no-print {
                display: none !important;
            }
            .sheet {
                max-width: none;
                border: none;
                border-radius: 0;
                padding: 0;
            }
        }
    </style>
</head>
<body>
    <div class="toolbar no-print">
        <a href="transfer_details.php?id=<?= $transfer_id ?>" class="btn">&larr; Back to Transfer</a>
        <div>
            <button type="button" class="btn btn-primary" onclick="window.print()">Print Form</button>
            <button type="button" class="btn" onclick="window.close()">Close</button>
        </div>
    </div>

    <div class="sheet">
        <div class="doc-header">
            <div class="doc-brand">
                <?php if (is_file(__DIR__ . '/../../logo.png')): ?>
                    <img src="../../logo.png" alt="Logo">
                <?php endif; ?>
                <div class="doc-title">
                    <h1>Inventory Transfer Receive Form</h1>
                    <p>Print, verify items physically, sign below, and upload a photo to confirm receipt.</p>
                </div>
            </div>
            <div class="doc-meta-right">
                <strong><?= htmlspecialchars($transfer['transfer_reference']) ?></strong>
                <div>Status: <?= htmlspecialchars(ucfirst($transfer['status'])) ?></div>
                <div>Printed: <?= date('M d, Y H:i') ?></div>
            </div>
        </div>

        <div class="info-grid">
            <div class="info-box">
                <div class="info-row">
                    <span class="info-label">From Inventory:</span>
                    <span class="info-val" dir="auto"><?= htmlspecialchars($transfer['from_inventory']) ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">To Inventory:</span>
                    <span class="info-val" dir="auto"><?= htmlspecialchars($transfer['to_inventory']) ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Created At:</span>
                    <span class="info-val"><?= date('M d, Y H:i', strtotime($transfer['created_at'])) ?></span>
                </div>
            </div>
            <div class="info-box">
                <div class="info-row">
                    <span class="info-label">Sender:</span>
                    <span class="info-val" dir="auto"><?= htmlspecialchars($transfer['requested_by_name'] ?? 'System') ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Assigned Receiver:</span>
                    <span class="info-val" dir="auto"><?= htmlspecialchars($transfer['received_by_name'] ?? '-') ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Items / Total Qty:</span>
                    <span class="info-val"><?= (int)$transfer['item_count'] ?> item(s) / <?= $formatQty($transfer['total_quantity']) ?></span>
                </div>
            </div>
        </div>

        <?php if (!empty(trim((string)($transfer['notes'] ?? '')))): ?>
            <div class="transfer-notes">
                <strong>Sender Notes:</strong>
                <span dir="auto"><?= nl2br(htmlspecialchars($transfer['notes'])) ?></span>
            </div>
        <?php endif; ?>

        <table>
            <thead>
                <tr>
                    <th style="width: 32px;" class="num">#</th>
                    <th>Product</th>
                    <th style="width: 130px;">SKU</th>
                    <th style="width: 90px;">Type</th>
                    <th style="width: 72px;" class="num">Qty</th>
                    <th style="width: 64px;" class="num">Unit</th>
                    <th style="width: 210px;">Notes</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($items)): ?>
                    <tr>
                        <td colspan="7" class="num">No items in this transfer.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($items as $idx => $item): ?>
                        <tr>
                            <td class="num"><?= $idx + 1 ?></td>
                            <td dir="auto">
                                <?= htmlspecialchars($item['product_name']) ?>
                                <?php if (!empty($item['category_name'])): ?>
                                    <div style="font-size: 11px; color: #555;"><?= htmlspecialchars(trim($item['category_name'] . (!empty($item['subcategory_name']) ? ' / ' . $item['subcategory_name'] : ''))) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="sku-col"><?= htmlspecialchars($item['sku'] ?? '-') ?></td>
                            <td><?= htmlspecialchars(ucfirst($item['type'] ?? '-')) ?></td>
                            <td class="num"><strong><?= $formatQty($item['quantity']) ?></strong></td>
                            <td class="num"><?= htmlspecialchars($item['unit'] ?: '-') ?></td>
                            <td class="notes-slot"></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="signoff-section">
            <h3>Receiver Confirmation</h3>
            <div class="comments-box">
                <label>Additional Notes</label>
                <div class="ruled-line"></div>
                <div class="ruled-line"></div>
            </div>
            <div class="field-grid">
                <div class="write-field">
                    <label>Receiver Name</label>
                    <div class="write-line" style="padding-top: 4px; color: #333;" dir="auto"><?= htmlspecialchars($transfer['received_by_name'] ?? '') ?></div>
                </div>
                <div class="write-field">
                    <label>Receive Date &amp; Time</label>
                    <div class="write-line"></div>
                </div>
            </div>
            <div class="field-grid" style="margin-bottom: 0;">
                <div class="write-field">
                    <label>Receiver Signature</label>
                    <div class="write-line"></div>
                </div>
                <div class="write-field">
                    <label>Delivered By / Driver Signature (Optional)</label>
                    <div class="write-line"></div>
                </div>
            </div>
        </div>

        <div class="doc-footer">
            <span>Printed by: <?= htmlspecialchars($_SESSION['user_name'] ?? 'User') ?></span>
            <span>Transfer <?= htmlspecialchars($transfer['transfer_reference']) ?></span>
        </div>
    </div>
</body>
</html>
