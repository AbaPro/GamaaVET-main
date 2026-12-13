<?php
require_once '../../includes/auth.php';
require_once '../../config/database.php';
require_once '../../includes/functions.php';

if (!hasPermission('purchases.view') && !hasPermission('purchases.receive')) {
    $_SESSION['error'] = "You don't have permission to access this page";
    header('Location: ../../dashboard.php');
    exit();
}

$po_id = (int)($_GET['id'] ?? $_GET['po_id'] ?? 0);
if ($po_id <= 0) {
    $_SESSION['error'] = 'Invalid purchase order.';
    header('Location: po_list.php');
    exit();
}

$stmt = $pdo->prepare("
    SELECT po.id, po.order_date, po.status, po.notes, po.warehouse_location,
           v.name AS vendor_name, vc.name AS contact_name, vc.phone AS contact_phone,
           u.name AS created_by_name
    FROM purchase_orders po
    JOIN vendors v ON po.vendor_id = v.id
    LEFT JOIN vendor_contacts vc ON po.contact_id = vc.id
    LEFT JOIN users u ON po.created_by = u.id
    WHERE po.id = ?
");
$stmt->execute([$po_id]);
$po = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$po) {
    $_SESSION['error'] = 'Purchase order not found.';
    header('Location: po_list.php');
    exit();
}

$stmt = $pdo->prepare("
    SELECT poi.id, poi.quantity, poi.received_quantity, poi.unit,
           p.name AS product_name, p.sku, p.barcode,
           c.name AS customer_name
    FROM purchase_order_items poi
    JOIN products p ON poi.product_id = p.id
    LEFT JOIN customers c ON p.customer_id = c.id
    WHERE poi.purchase_order_id = ?
    ORDER BY poi.id ASC
");
$stmt->execute([$po_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

$canViewContacts = hasPermission('contacts.view');
$canViewPhoneNumbers = hasPermission('contacts.phone.view');
$hasPreviouslyReceived = false;
foreach ($items as $item) {
    if ((float)($item['received_quantity'] ?? 0) > 0) {
        $hasPreviouslyReceived = true;
        break;
    }
}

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
    <title>Purchase Order Receive Form — PO #<?= (int)$po['id'] ?></title>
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
            letter-spacing: 0.2px;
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
        .info-box h2 {
            margin: 0 0 8px 0;
            font-size: 13px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #495057;
            border-bottom: 1px solid #e9ecef;
            padding-bottom: 4px;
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
        .po-notes {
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
        tbody td {
            min-height: 36px;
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
        .write-slot {
            height: 34px;
            background: #fff;
        }
        .signoff-section {
            margin-top: 18px;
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
            height: 24px;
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
        .signature-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 24px;
            margin-top: 14px;
            padding-top: 8px;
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
        <a href="po_details.php?id=<?= (int)$po['id'] ?>" class="btn">&larr; Back to PO #<?= (int)$po['id'] ?></a>
        <div>
            <button type="button" class="btn btn-primary" onclick="window.print()">Print Receive Form</button>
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
                    <h1>Purchase Order Receive Form</h1>
                    <p>Warehouse Receiving &amp; Inspection Sheet</p>
                </div>
            </div>
            <div class="doc-meta-right">
                <strong>PO #<?= (int)$po['id'] ?></strong>
                <div>Status: <?= htmlspecialchars(ucwords(str_replace('-', ' ', $po['status']))) ?></div>
                <div>Printed: <?= date('M d, Y H:i') ?></div>
            </div>
        </div>

        <div class="info-grid">
            <div class="info-box">
                <h2>Vendor Information</h2>
                <div class="info-row">
                    <span class="info-label">Vendor:</span>
                    <span class="info-val" dir="auto"><?= htmlspecialchars($po['vendor_name']) ?></span>
                </div>
                <?php if ($canViewContacts): ?>
                    <div class="info-row">
                        <span class="info-label">Contact Person:</span>
                        <span class="info-val" dir="auto"><?= htmlspecialchars($po['contact_name'] ?? 'N/A') ?></span>
                    </div>
                <?php endif; ?>
                <?php if ($canViewPhoneNumbers): ?>
                    <div class="info-row">
                        <span class="info-label">Contact Phone:</span>
                        <span class="info-val"><?= htmlspecialchars($po['contact_phone'] ?? 'N/A') ?></span>
                    </div>
                <?php endif; ?>
            </div>
            <div class="info-box">
                <h2>Order Information</h2>
                <div class="info-row">
                    <span class="info-label">Order Date:</span>
                    <span class="info-val"><?= date('M d, Y', strtotime($po['order_date'])) ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Created By:</span>
                    <span class="info-val" dir="auto"><?= htmlspecialchars($po['created_by_name'] ?? 'Unknown user') ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Warehouse Destination:</span>
                    <span class="info-val" dir="auto"><?= htmlspecialchars($po['warehouse_location'] ?? 'Not specified') ?></span>
                </div>
            </div>
        </div>

        <?php if (!empty(trim((string)($po['notes'] ?? '')))): ?>
            <div class="po-notes">
                <strong>Order Notes:</strong>
                <span dir="auto"><?= nl2br(htmlspecialchars($po['notes'])) ?></span>
            </div>
        <?php endif; ?>

        <table>
            <thead>
                <tr>
                    <th style="width: 30px;" class="num">#</th>
                    <th style="width: 128px;">SKU</th>
                    <th>Product Name</th>
                    <th style="width: 120px;">Customer Name</th>
                    <th style="width: 54px;" class="num">Unit</th>
                    <th style="width: 74px;" class="num">Ordered Qty</th>
                    <?php if ($hasPreviouslyReceived): ?>
                        <th style="width: 74px;" class="num">Prev. Recv</th>
                    <?php endif; ?>
                    <th style="width: 92px;" class="num">Qty Received</th>
                    <th style="width: 130px;">Comments</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($items)): ?>
                    <tr>
                        <td colspan="<?= $hasPreviouslyReceived ? 9 : 8 ?>" class="num">No items in this purchase order.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($items as $idx => $item): ?>
                        <tr>
                            <td class="num"><?= $idx + 1 ?></td>
                            <td class="sku-col"><?= htmlspecialchars($item['sku'] ?? '-') ?></td>
                            <td dir="auto"><?= htmlspecialchars($item['product_name']) ?></td>
                            <td dir="auto"><?= htmlspecialchars(($item['customer_name'] ?? '') !== '' ? $item['customer_name'] : '-') ?></td>
                            <td class="num"><?= htmlspecialchars($item['unit'] ?: '-') ?></td>
                            <td class="num"><strong><?= $formatQty($item['quantity']) ?></strong></td>
                            <?php if ($hasPreviouslyReceived): ?>
                                <td class="num"><?= $formatQty($item['received_quantity'] ?? 0) ?></td>
                            <?php endif; ?>
                            <td class="write-slot"></td>
                            <td class="write-slot"></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="signoff-section">
            <h3>Receiving &amp; Delivery Details</h3>
            <div class="field-grid">
                <div class="write-field">
                    <label>Driver Name</label>
                    <div class="write-line"></div>
                </div>
                <div class="write-field">
                    <label>Receive Date &amp; Time</label>
                    <div class="write-line"></div>
                </div>
            </div>

            <div class="comments-box">
                <label>General Comments</label>
                <div class="ruled-line"></div>
                <div class="ruled-line"></div>
            </div>

            <div class="signature-grid">
                <div class="write-field">
                    <label>Received By (Name &amp; Signature)</label>
                    <div class="write-line"></div>
                </div>
                <div class="write-field">
                    <label>Driver Signature</label>
                    <div class="write-line"></div>
                </div>
            </div>
        </div>

        <div class="doc-footer">
            <span>Printed by: <?= htmlspecialchars($_SESSION['user_name'] ?? 'User') ?></span>
            <span>PO #<?= (int)$po['id'] ?> — Receive Form</span>
        </div>
    </div>
</body>
</html>
