<?php
if (!isset($order, $viewMode)) {
    http_response_code(404);
    exit;
}

$isStatement = $viewMode === 'statement';
$title = $isStatement ? 'بيان الطلب' : 'Invoice';
$brandSlug = $_SESSION['login_region'] ?? 'factory';
$logoFile = getBrandLogoFile($brandSlug);
$escape = static fn ($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="<?= $isStatement ? 'ar' : 'en' ?>" dir="<?= $isStatement ? 'rtl' : 'ltr' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $title ?> - <?= $escape($order['internal_id']) ?></title>
    <style>
        body { margin: 0; color: #192433; background: #f2f4f7; font: 1rem/1.45 system-ui, sans-serif; }
        main, .actions { max-width: 48rem; margin-inline: auto; padding: 1rem; }
        main { background: #fff; }
        .actions { display: flex; flex-wrap: wrap; gap: .5rem; }
        .actions > * { border: 1px solid #164c8a; border-radius: .35rem; padding: .6rem .9rem; font: inherit; }
        .actions button { background: #164c8a; color: #fff; cursor: pointer; }
        .actions a { color: #164c8a; background: #fff; }
        header { display: flex; align-items: center; gap: 1rem; margin-bottom: 1rem; }
        header img { width: 3rem; height: auto; }
        h1 { font-size: 1.6rem; margin: 0; }
        h2 { font-size: 1.1rem; margin: 1.25rem 0 .5rem; }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: .35rem 1rem; }
        dt, th { font-weight: 600; }
        dd { margin: 0; text-align: match-parent; overflow-wrap: anywhere; white-space: pre-line; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: .35rem; border: 1px solid #a4adba; text-align: start; vertical-align: top; overflow-wrap: anywhere; }
        thead th { background: #f2f4f7; }
        .number { text-align: end; font-variant-numeric: tabular-nums; }
        .summary { max-width: 24rem; margin: 1rem 0 0 auto; }
        .dispatch dd { border-bottom: 1px solid #a4adba; min-width: 6rem; }
        small { display: block; }
        footer { margin-top: 1rem; }
        @media (max-width: 32rem) {
            th, td { font-size: .85rem; }
        }
        @page { size: A4; margin: 14mm; }
        @media print {
            body { background: #fff; color: #000; font-size: 10pt; }
            main { max-width: none; padding: 0; }
            .actions { display: none; }
            thead { display: table-header-group; }
            h2 { break-after: avoid; }
            header, tr, .dispatch, .summary { break-inside: avoid; }
        }
    </style>
</head>
<body>
    <div class="actions">
        <button type="button" onclick="window.print()"><?= $isStatement ? 'طباعة' : 'Print' ?></button>
        <a href="generate_invoice.php?id=<?= (int)$order_id ?>&amp;view=<?= $viewMode ?>&amp;download=1">
            <?= $isStatement ? 'تنزيل PDF' : 'Download PDF' ?>
        </a>
    </div>
    <main>
        <header>
            <?php if (!$isStatement && is_file(ROOT_PATH . '/' . $logoFile)): ?>
                <img src="<?= $escape(BASE_URL . $logoFile) ?>" alt="">
            <?php endif; ?>
            <div>
                <h1><?= $title ?></h1>
                <?php if (!$isStatement): ?>
                    <div><?= $escape(getBrandName($brandSlug)) ?></div>
                <?php endif; ?>
            </div>
        </header>

        <dl>
            <dt><?= $isStatement ? 'رقم الطلب' : 'Invoice Number' ?></dt>
            <dd dir="auto"><?= $escape($order['internal_id']) ?></dd>
            <dt><?= $isStatement ? 'تاريخ الطلب' : 'Invoice Date' ?></dt>
            <dd dir="ltr"><?= $escape($order['order_date']) ?></dd>
            <dt><?= $isStatement ? 'اسم العميل' : 'Customer' ?></dt>
            <dd dir="auto"><?= $escape($order['customer_name']) ?></dd>
            <?php if (!$isStatement): ?>
                <dt>Address</dt><dd dir="auto"><?= $escape($order['address'] ?? '') ?></dd>
                <dt>Contact</dt><dd dir="auto"><?= $escape($contactLine) ?></dd>
                <dt>Currency</dt><dd><?= $escape($order['currency'] ?? 'EGP') ?></dd>
            <?php endif; ?>
        </dl>

        <table>
            <thead>
                <tr>
                    <?php if (!$isStatement): ?><th scope="col">#</th><?php endif; ?>
                    <th scope="col"><?= $isStatement ? 'المنتج' : 'Product' ?></th>
                    <th scope="col" class="number"><?= $isStatement ? 'الكمية' : 'Qty' ?></th>
                    <?php if (!$isStatement): ?>
                        <th scope="col" class="number">Unit Price</th>
                        <th scope="col" class="number">Line Total</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $index => $item): ?>
                    <tr>
                        <?php if (!$isStatement): ?><td><?= $index + 1 ?></td><?php endif; ?>
                        <td>
                            <bdi><?= $escape($item['product_name']) ?></bdi>
                            <?php if (!empty($item['is_free_sample'])): ?>
                                <small><?= $isStatement ? 'عينة مجانية' : 'Free Sample' ?></small>
                            <?php endif; ?>
                            <?php if (!empty($item['sku'])): ?>
                                <small><bdi dir="ltr">SKU: <?= $escape($item['sku']) ?></bdi></small>
                            <?php endif; ?>
                            <?php if (!$isStatement && !empty($item['barcode'])): ?>
                                <small>Barcode: <?= $escape($item['barcode']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td class="number"><?= $escape($item['quantity']) ?></td>
                        <?php if (!$isStatement): ?>
                            <td class="number"><?= number_format($item['unit_price'], 2) ?></td>
                            <td class="number"><?= number_format($item['total_price'], 2) ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($isStatement): ?>
            <section class="dispatch">
                <h2>تجهيز الشحن</h2>
                <dl>
                    <dt>عدد المنتج النهائي</dt><dd></dd>
                    <dt>عدد الكراتين</dt><dd></dd>
                    <dt>وحدات/كرتونة</dt><dd></dd>
                </dl>
            </section>
        <?php else: ?>
            <?php if ($hasDiscountSection): ?>
                <h2>Discount Details</h2>
                <dl>
                    <dt>Discount</dt><dd><?= number_format($order['discount_percentage'], 2) ?>%</dd>
                    <dt>Discount Type</dt><dd><?= $escape($discountBasisLabel) ?></dd>
                    <dt>Discount Amount</dt><dd><?= number_format($order['discount_amount'], 2) ?></dd>
                    <dt>Discounted Products</dt><dd><?= (int)$order['discount_product_count'] ?></dd>
                    <dt>Free Samples</dt><dd><?= $freeSampleCount ?></dd>
                </dl>
            <?php endif; ?>

            <table class="summary" aria-label="Invoice totals">
                <tbody>
                    <tr><th scope="row">Items Subtotal</th><td class="number"><?= number_format($itemsSubtotal, 2) ?></td></tr>
                    <?php if ((float)$order['discount_amount'] > 0): ?>
                        <tr><th scope="row">Discount Amount</th><td class="number">-<?= number_format($order['discount_amount'], 2) ?></td></tr>
                    <?php endif; ?>
                    <tr><th scope="row">Shipping</th><td class="number"><?= number_format($shippingAmount, 2) ?></td></tr>
                    <tr><th scope="row">Total</th><td class="number"><?= number_format($order['total_amount'], 2) ?></td></tr>
                    <tr><th scope="row">Paid Amount</th><td class="number"><?= number_format($order['paid_amount'], 2) ?></td></tr>
                    <tr><th scope="row">Balance Due</th><td class="number"><?= number_format($balance, 2) ?></td></tr>
                </tbody>
            </table>

            <?php if ($returns): ?>
                <h2>Return Details</h2>
                <table>
                    <thead><tr><th scope="col">Product</th><th scope="col">Qty</th><th scope="col">Reason</th></tr></thead>
                    <tbody>
                        <?php foreach ($returns as $return): ?>
                            <tr>
                                <td dir="auto"><?= $escape($return['product_name']) ?></td>
                                <td class="number"><?= $escape($return['returned_quantity']) ?></td>
                                <td dir="auto"><?= nl2br($escape($return['reason'] ?? '')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <?php if (!empty($order['notes'])): ?>
                <h2>Notes</h2>
                <div dir="auto"><?= nl2br($escape($order['notes'])) ?></div>
            <?php endif; ?>
            <footer>
                <small>Generated by <bdi><?= $escape($order['created_by_name'] ?? '') ?></bdi> on <?= date('Y-m-d H:i:s') ?></small>
            </footer>
        <?php endif; ?>
    </main>
</body>
</html>
