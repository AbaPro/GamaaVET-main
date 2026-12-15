<?php
require_once __DIR__ . '/product_details_data.php';

$costDetail = getCalculatedProductCostDetails([$product_id])[$product_id] ?? [
    'value' => $product['cost_price'] ?? null,
    'source' => 'manual',
];

// Fetch category and subcategory names
$category = getCategoryById($product['category_id']);
$subcategory = $product['subcategory_id'] ? getCategoryById($product['subcategory_id']) : null;

// Fetch inventory quantities
$inventoryQuantities = getInventoryQuantitiesForProduct($product_id);

// Fetch product components if this is a final product
$components = [];
if ($product['type'] == 'final' && !isSalesPersonUser() && ($_SESSION['login_region'] ?? 'factory') === 'factory') {
    $components = getProductComponents($product_id);
}

// Set page title
$pageTitle = "View Product: " . htmlspecialchars($product['name']);

// Include header
include '../../includes/header.php';
?>

<div class="container-fluid py-4">
    <div class="row">
        <div class="col-12">
            <div class="card mb-4">
                <div class="card-header pb-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h6>Product Details</h6>
                    <div>
                        <a href="print_product_card.php?id=<?= $product_id ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-dark">
                            <i class="fas fa-print me-1" aria-hidden="true"></i>Print Product Card
                        </a>
                        <a href="edit.php?id=<?= $product['id'] ?>" class="btn btn-primary btn-sm">Edit</a>
                        <a href="../products/" class="btn btn-secondary btn-sm">Back to List</a>
                    </div>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="table-responsive">
                                <table class="table table-striped table-bordered">
                                    <tbody>
                                        <tr>
                                            <th>Name</th>
                                            <td><?= htmlspecialchars($product['name']) ?></td>
                                        </tr>
                                        <tr>
                                            <th>SKU</th>
                                            <td><?= htmlspecialchars($product['sku'] ?? 'N/A') ?></td>
                                        </tr>
                                        <tr>
                                            <th>Barcode</th>
                                            <td><?= htmlspecialchars($product['barcode'] ?? 'N/A') ?></td>
                                        </tr>
                                        <tr>
                                            <th>Category</th>
                                            <td><?= htmlspecialchars($category['name']) ?></td>
                                        </tr>
                                        <tr>
                                            <th>Subcategory</th>
                                            <td><?= $subcategory ? htmlspecialchars($subcategory['name']) : 'N/A' ?></td>
                                        </tr>
                                        <tr>
                                            <th>Customer</th>
                                            <td><?= $customerName ? htmlspecialchars($customerName) : 'All Customers' ?></td>
                                        </tr>
                                        <tr>
                                            <th>Type</th>
                                            <td><?= ucfirst($product['type']) ?></td>
                                        </tr>
                                        <?php if ($product['type'] === 'material'): ?>
                                        <tr>
                                            <th>Unit</th>
                                            <td><?= htmlspecialchars(getProductUnitLabel($product['unit'] ?? '') ?: 'Not set') ?></td>
                                        </tr>
                                        <tr>
                                            <th>Conversion</th>
                                            <td><?= htmlspecialchars(getProductUnitConversionText($product['unit'] ?? '') ?: 'Not available') ?></td>
                                        </tr>
                                        <?php endif; ?>
                                        <?php if (canViewProductPrice($product['type'])): ?>
                                        <tr>
                                            <th>Selling Price</th>
                                            <td><?= formatCurrency($product['unit_price']) ?></td>
                                        </tr>
                                        <?php endif; ?>
                                        <?php if (canViewProductCost($product['type'])): ?>
                                        <tr>
                                            <th>Cost Price</th>
                                            <td>
                                                <?= $costDetail['value'] !== null ? formatCurrency($costDetail['value']) : 'N/A' ?>
                                                <?php if ($costDetail['source'] === 'received_average'): ?>
                                                    <div class="small text-muted">Weighted average of received purchases<?= !empty($costDetail['basis_unit']) ? ' per ' . htmlspecialchars($costDetail['basis_unit']) : '' ?></div>
                                                <?php elseif ($costDetail['source'] === 'formula'): ?>
                                                    <div class="small text-muted">Calculated from <?= htmlspecialchars($costDetail['formula_name'] ?? 'active formula') ?><?= !empty($costDetail['basis_unit']) ? ' per ' . htmlspecialchars($costDetail['basis_unit']) : '' ?></div>
                                                <?php elseif (!empty($costDetail['missing_components'])): ?>
                                                    <div class="small text-warning">Formula cost is incomplete. Missing: <?= htmlspecialchars(implode(', ', $costDetail['missing_components'])) ?></div>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endif; ?>
                                        <tr>
                                            <th>Min Stock Level</th>
                                            <td><?= $product['min_stock_level'] ?? 'Not set' ?></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <?php if ($productImageUrl): ?>
                                <div class="mb-4 text-center">
                                    <img src="<?php echo $productImageUrl; ?>"
                                         alt="<?php echo htmlspecialchars($product['name']); ?> image"
                                         class="img-fluid rounded"
                                         style="max-height: 320px; width: auto; object-fit: contain; border: 1px solid #dee2e6;">
                                </div>
                            <?php else: ?>
                                <div class="mb-4 text-center text-muted">
                                    <small>No image uploaded</small>
                                </div>
                            <?php endif; ?>
                            <h6>Description</h6>
                            <p><?= $normalizedDescription ? nl2br(htmlspecialchars($normalizedDescription)) : 'No description provided.' ?></p>
                            
                            <?php if ($product['type'] == 'final' && !empty($components)): ?>
                            <h6 class="mt-4">Product Components</h6>
                            <div class="table-responsive">
                                <table class="table table-sm">
                                    <thead>
                                        <tr>
                                            <th>Component</th>
                                            <th>Quantity</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($components as $component): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($component['component_name']) ?></td>
                                            <td><?= $component['quantity'] ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($canViewPackagingOptions): ?>
                        <section class="mt-4" aria-labelledby="productPackagingOptions">
                            <h6 class="mb-3" id="productPackagingOptions">Packaging Options</h6>
                            <?php if (!$packagingOptions): ?>
                                <p class="text-muted mb-0">No packaging options found for this product.</p>
                            <?php else: ?>
                                <div class="row g-3">
                                    <?php foreach ($packagingOptions as $option): ?>
                                        <div class="col-lg-6">
                                            <div class="border rounded p-3 h-100">
                                                <div class="d-flex justify-content-between align-items-start gap-2">
                                                    <div>
                                                        <h6 class="mb-1"><?= htmlspecialchars($option['name']) ?></h6>
                                                        <div class="text-muted small"><?= $option['product_id'] === null ? 'Shared by customer' : 'Product-specific' ?></div>
                                                    </div>
                                                    <span class="badge <?= $option['is_active'] ? 'bg-success' : 'bg-secondary' ?>">
                                                        <?= $option['is_active'] ? 'Active' : 'Inactive' ?>
                                                    </span>
                                                </div>
                                                <?php if (!empty($option['description'])): ?>
                                                    <p class="small mt-2 mb-0"><?= nl2br(htmlspecialchars($option['description'])) ?></p>
                                                <?php endif; ?>
                                                <?php if ($option['items']): ?>
                                                    <ul class="list-group list-group-flush mt-2">
                                                        <?php foreach ($option['items'] as $item): ?>
                                                            <li class="list-group-item px-0 d-flex justify-content-between gap-3">
                                                                <span><?= htmlspecialchars($item['name']) ?></span>
                                                                <span class="text-nowrap">
                                                                    <?= rtrim(rtrim(number_format((float)$item['quantity'], 3, '.', ''), '0'), '.') ?>
                                                                    <?= htmlspecialchars($item['unit'] ?? '') ?>
                                                                </span>
                                                            </li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                <?php else: ?>
                                                    <p class="text-muted small mt-2 mb-0">No materials listed.</p>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </section>
                    <?php endif; ?>

                    <div class="row mt-4">
                        <div class="col-12">
                            <h6>Inventory Quantities</h6>
                            <div class="table-responsive">
                                <table class="table table-sm">
                                    <thead>
                                        <tr>
                                            <th>Inventory</th>
                                            <th>Location</th>
                                            <th>Quantity</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (!empty($inventoryQuantities)): ?>
                                            <?php foreach ($inventoryQuantities as $item): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($item['inventory_name']) ?></td>
                                                <td><?= htmlspecialchars($item['location']) ?></td>
                                                <td>
                                                    <?= $item['quantity'] ?>
                                                    <?php if ($product['type'] === 'material' && getProductUnitLabel($product['unit'] ?? '') !== ''): ?>
                                                        <?= htmlspecialchars(getProductUnitLabel($product['unit'])) ?>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="3" class="text-center">No inventory records found</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>
