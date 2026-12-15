<?php
require_once __DIR__ . '/product_details_data.php';

$details = [
    'Name' => $product['name'],
    'SKU' => $product['sku'],
    'Barcode' => $product['barcode'],
    'Customer' => $customerName ?? 'All Customers',
    'Type' => ucfirst($product['type'] ?? ''),
];

$barcodeImage = null;
if (preg_match('/\A[\x20-\x7E]+\z/', $details['Barcode'] ?? '') && trim($details['Barcode']) !== '') {
    require_once __DIR__ . '/../../tcpdf/tcpdf_barcodes_1d.php';
    $barcode = new TCPDFBarcode($details['Barcode'], 'C128');
    $barcodeImage = 'data:image/svg+xml;base64,' . base64_encode($barcode->getBarcodeSVGcode(1, 44));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Product Card — <?= htmlspecialchars($product['name']) ?></title>
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            padding: 20px;
            background: #f5f6f8;
            color: #1a1a1a;
            font: 14px/1.45 Arial, "Segoe UI", Tahoma, sans-serif;
            overflow-wrap: anywhere;
        }
        .toolbar, .sheet {
            max-width: 900px;
            margin: 0 auto;
        }
        .toolbar {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 14px;
        }
        .btn {
            padding: 8px 16px;
            border: 1px solid #6c757d;
            border-radius: 4px;
            background: #fff;
            color: #212529;
            font: inherit;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }
        .btn-primary {
            background: #0d6efd;
            border-color: #0d6efd;
            color: #fff;
        }
        .sheet {
            padding: 24px 28px;
            border: 1px solid #d9dee3;
            border-radius: 6px;
            background: #fff;
        }
        .doc-header {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 18px;
            padding-bottom: 12px;
            border-bottom: 2px solid #222;
        }
        .doc-header img {
            max-height: 46px;
            max-width: 120px;
        }
        h1, h2, h3, p, dl, dd {
            margin: 0;
        }
        h1 {
            font-size: 22px;
        }
        h2 {
            margin-bottom: 6px;
            font-size: 16px;
        }
        h3 {
            font-size: 14px;
        }
        .product-overview {
            display: grid;
            grid-template-columns: minmax(0, 3fr) minmax(0, 2fr);
            gap: 16px;
        }
        .product-details > div, .material-list li {
            display: flex;
            align-items: baseline;
            gap: 12px;
            padding: 6px 0;
            border-bottom: 1px solid #e2e5e9;
        }
        dt {
            flex: 0 0 72px;
            font-weight: 700;
        }
        .product-image {
            display: grid;
            place-items: center;
            min-height: 96px;
            padding: 8px;
            border: 1px solid #e2e5e9;
            border-radius: 4px;
        }
        .product-image img {
            display: block;
            max-width: 100%;
            max-height: 200px;
            object-fit: contain;
        }
        .barcode {
            display: block;
            max-width: calc(100% - 24px);
            height: auto;
            margin: 12px 12px 0;
        }
        section {
            margin-top: 18px;
        }
        .description {
            white-space: pre-line;
        }
        .packaging-option {
            margin-top: 10px;
            padding: 10px 12px;
            border: 1px solid #cfd6dd;
            border-radius: 4px;
        }
        .packaging-option p {
            margin-top: 4px;
        }
        .muted {
            color: #555;
        }
        .material-list {
            padding: 0;
            margin: 4px 0 0;
            list-style: none;
        }
        .material-list li {
            justify-content: space-between;
        }
        .material-list li:last-child {
            padding-bottom: 0;
            border: 0;
        }
        @media screen and (max-width: 540px) {
            .product-overview {
                grid-template-columns: 1fr;
            }
            .sheet {
                padding: 16px;
            }
        }
        @media print {
            body, .sheet {
                padding: 0;
                background: #fff;
            }
            .sheet {
                max-width: none;
                border: 0;
            }
            .toolbar {
                display: none;
            }
            .product-overview, .barcode, .material-list li {
                break-inside: avoid;
            }
            h2, .option-heading {
                break-after: avoid;
            }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <a href="view.php?id=<?= $product_id ?>" class="btn">&larr; Back to Product</a>
        <button type="button" class="btn btn-primary" onclick="window.print()">Print Product Card</button>
    </div>

    <main class="sheet">
        <header class="doc-header">
            <?php if (is_file(__DIR__ . '/../../logo.png')): ?>
                <img src="../../logo.png" alt="GamaaVET">
            <?php endif; ?>
            <h1>Product Card</h1>
        </header>

        <div class="product-overview">
            <dl class="product-details">
                <?php foreach ($details as $label => $value): ?>
                    <div>
                        <dt><?= $label ?></dt>
                        <dd dir="auto"><?= trim($value ?? '') !== '' ? htmlspecialchars($value) : 'N/A' ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
            <div class="product-image">
                <?php if ($productImageUrl): ?>
                    <img src="<?= htmlspecialchars($productImageUrl) ?>" alt="<?= htmlspecialchars($product['name']) ?>">
                <?php else: ?>
                    <p class="muted">No image uploaded.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($barcodeImage): ?>
            <img class="barcode" src="<?= $barcodeImage ?>" alt="">
        <?php endif; ?>

        <section aria-labelledby="description-heading">
            <h2 id="description-heading">Description</h2>
            <p class="description" dir="auto"><?= trim($normalizedDescription) !== '' ? htmlspecialchars($normalizedDescription) : 'No description provided.' ?></p>
        </section>

        <?php if ($canViewPackagingOptions): ?>
            <section aria-labelledby="packaging-heading">
                <h2 id="packaging-heading">Packaging Options</h2>
                <?php if (!$packagingOptions): ?>
                    <p class="muted">No packaging options found for this product.</p>
                <?php endif; ?>
                <?php foreach ($packagingOptions as $option): ?>
                    <article class="packaging-option">
                        <div class="option-heading">
                            <h3 dir="auto"><?= htmlspecialchars($option['name']) ?></h3>
                            <p class="muted">
                                <?= $option['product_id'] === null ? 'Shared by customer' : 'Product-specific' ?>
                                &middot; <?= $option['is_active'] ? 'Active' : 'Inactive' ?>
                            </p>
                        </div>
                        <?php if (trim($option['description'] ?? '') !== ''): ?>
                            <p class="description" dir="auto"><?= htmlspecialchars($option['description']) ?></p>
                        <?php endif; ?>
                        <?php if ($option['items']): ?>
                            <ul class="material-list">
                                <?php foreach ($option['items'] as $item): ?>
                                    <li>
                                        <span dir="auto"><?= htmlspecialchars($item['name']) ?></span>
                                        <span dir="auto">
                                            <?= rtrim(rtrim(number_format((float)$item['quantity'], 3, '.', ''), '0'), '.') ?>
                                            <?= htmlspecialchars($item['unit'] ?? '') ?>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p class="muted">No materials listed.</p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    </main>
</body>
</html>
