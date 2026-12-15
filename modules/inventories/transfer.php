<?php
require_once '../../includes/auth.php';
require_once '../../includes/functions.php';
require_once __DIR__ . '/transfer_receivers.php';

if (!hasPermission('inventories.transfer')) {
    setAlert('danger', 'You do not have permission to access this page.');
    redirect('../../dashboard.php');
}

$sourceScope = getInventoryScopeSql('i');
$destinationScope = getInventoryChannelScopeSql('i');

// Handle transfer submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $from_inventory_id = (int)sanitize($_POST['from_inventory_id']);
    $to_inventory_id = (int)sanitize($_POST['to_inventory_id']);
    $receiver_id = (int)sanitize($_POST['receiver_id'] ?? 0);
    $notes = sanitize($_POST['notes']);
    $user_id = $_SESSION['user_id'];
    $uploadedTransferImages = [];

    if ($from_inventory_id === $to_inventory_id) {
        setAlert('danger', 'Source and destination inventories must be different.');
        redirect('transfer.php');
    }

    $route = $conn->prepare("SELECT 1 FROM inventories i JOIN inventories destination ON destination.id = ?
        WHERE i.id = ? AND i.is_active = 1 AND destination.is_active = 1 AND $sourceScope AND "
        . getInventoryChannelScopeSql('destination'));
    $route->bind_param('ii', $to_inventory_id, $from_inventory_id);
    $route->execute();
    if (!$route->get_result()->num_rows) {
        setAlert('danger', 'Choose an assigned source and a destination in the current login channel.');
        redirect('transfer.php');
    }

    // Never trust the posted receiver id: confirm the user really holds the
    // receive permission rather than relying on the rendered dropdown.
    if ($receiver_id <= 0) {
        setAlert('danger', 'Please select the user who will receive this transfer.');
        redirect('transfer.php');
    }

    if (!isset(inventoryTransferReceivers($to_inventory_id)[$receiver_id])) {
        setAlert('danger', 'The selected receiver needs access to the destination and permission to receive transfers.');
        redirect('transfer.php');
    }

    if (empty($_POST['product_id']) || !is_array($_POST['product_id'])) {
        setAlert('danger', 'Please add at least one item to transfer.');
        redirect('transfer.php');
    }

    // Generate transfer reference
    $transfer_reference = 'TR-' . date('Ymd') . '-' . generateRandomString(6);

    // Start transaction
    $conn->begin_transaction();

    try {
        $transferImageError = null;
        $uploadedTransferImages = uploadImageAttachments(
            'transfer_image',
            'assets/uploads/inventory_transfers',
            'inventory_transfer_' . $transfer_reference,
            0, // optional at creation; receiver uploads signed printed form on receipt
            $transferImageError
        );

        if ($transferImageError !== null) {
            throw new Exception($transferImageError);
        }

        // Created as 'pending': stock does NOT move here. The assigned receiver
        // moves it by confirming in receive_transfer.php.
        $transfer_sql = "INSERT INTO inventory_transfers
                         (transfer_reference, from_inventory_id, to_inventory_id, status, requested_by, received_by, notes)
                         VALUES (?, ?, ?, 'pending', ?, ?, ?)";
        $transfer_stmt = $conn->prepare($transfer_sql);
        $transfer_stmt->bind_param("siiiis", $transfer_reference, $from_inventory_id, $to_inventory_id, $user_id, $receiver_id, $notes);
        $transfer_stmt->execute();
        $transfer_id = $transfer_stmt->insert_id;
        $transfer_stmt->close();

        if (!empty($uploadedTransferImages)) {
            $imgStmt = $conn->prepare("INSERT INTO inventory_transfer_images (inventory_transfer_id, file_path, original_name, created_by) VALUES (?, ?, ?, ?)");
            foreach ($uploadedTransferImages as $file) {
                $imgStmt->bind_param("issi", $transfer_id, $file['path'], $file['original_name'], $user_id);
                $imgStmt->execute();
            }
            $imgStmt->close();
        }

        // Record the requested lines. Availability is checked again (and enforced)
        // when the receiver confirms, since stock can move in the meantime.
        $itemCount = 0;
        foreach ($_POST['product_id'] as $key => $product_id) {
            $product_id = (int)sanitize($product_id);
            $quantity = (float)sanitize($_POST['quantity'][$key]);

            if ($quantity > 0) {
                if (!canAddProductToInventory($from_inventory_id, $product_id)
                    || !isProductAllowedInInventory($to_inventory_id, $product_id)) {
                    throw new Exception('A selected product is outside the current channel.');
                }
                $item_sql = "INSERT INTO transfer_items (transfer_id, product_id, quantity) VALUES (?, ?, ?)";
                $item_stmt = $conn->prepare($item_sql);
                $item_stmt->bind_param("iid", $transfer_id, $product_id, $quantity);
                $item_stmt->execute();
                $item_stmt->close();
                $itemCount++;
            }
        }

        if ($itemCount === 0) {
            throw new Exception('Please add at least one item with a quantity greater than zero.');
        }

        // Commit transaction
        $conn->commit();

        logTransferHistory(
            $transfer_id,
            'created',
            null,
            null,
            null,
            'Transfer created with ' . $itemCount . ' item(s)' . (!empty($uploadedTransferImages) ? ' and ' . count($uploadedTransferImages) . ' image(s)' : '')
        );

        createNotification(
            'inventory_transfer_pending',
            'Transfer awaiting your confirmation',
            'Transfer ' . $transfer_reference . ' has been assigned to you. Confirm it once you receive the items.',
            'inventories',
            'inventory_transfer',
            $transfer_id,
            'info',
            null,
            $receiver_id,
            $user_id
        );

        setAlert('success', 'Transfer created and sent to the receiver for confirmation. Reference: ' . $transfer_reference);
        logActivity("Created inventory transfer: $transfer_reference (ID: $transfer_id) awaiting receiver ID $receiver_id", ['items' => $itemCount, 'from_inventory_id' => $from_inventory_id, 'to_inventory_id' => $to_inventory_id], 'create', 'inventory_transfer', $transfer_id);
        redirect('transfers_list.php');
    } catch (Exception $e) {
        // Rollback transaction on error
        $conn->rollback();
        foreach ($uploadedTransferImages as $file) {
            $full = ROOT_PATH . '/' . $file['path'];
            if (is_file($full)) {
                unlink($full);
            }
        }
        setAlert('danger', 'Error creating transfer: ' . $e->getMessage());
        redirect('transfer.php');
    }
}

$inventories_result = $conn->query("SELECT i.id, i.name FROM inventories i WHERE i.is_active = 1 AND $sourceScope ORDER BY i.name");
$destinations = $conn->query("SELECT i.id, i.name, i.location_id FROM inventories i WHERE i.is_active = 1 AND $destinationScope ORDER BY i.name");

// Only users who can actually act on the transfer may be assigned as receiver.
$receiverCandidates = inventoryTransferReceivers();
$page_title = 'Transfer Items Between Inventories';
require_once '../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2>Transfer Items Between Inventories</h2>
    <a href="index.php" class="btn btn-secondary">Back to Inventories</a>
</div>

<div class="card">
    <div class="card-body">
        <form action="transfer.php" method="POST" id="transferForm" enctype="multipart/form-data">
            <div class="row mb-3">
                <div class="col-md-6">
                    <label for="from_inventory_id" class="form-label">From Inventory</label>
                    <select class="form-select" id="from_inventory_id" name="from_inventory_id" required>
                        <option value="">-- Select Source Inventory --</option>
                        <?php while ($inventory = $inventories_result->fetch_assoc()): ?>
                            <option value="<?php echo $inventory['id']; ?>"><?php echo htmlspecialchars($inventory['name']); ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label for="to_inventory_id" class="form-label">To Inventory</label>
                    <select class="form-select" id="to_inventory_id" name="to_inventory_id" required>
                        <option value="">-- Select Destination Inventory --</option>
                        <?php while ($inventory = $destinations->fetch_assoc()): ?>
                            <option value="<?= (int)$inventory['id'] ?>" data-location="<?= (int)$inventory['location_id'] ?>"><?= e($inventory['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
            </div>
            
            <div class="row mb-3">
                <div class="col-md-6">
                    <label for="receiver_id" class="form-label">Receiver <span class="text-danger">*</span></label>
                    <select class="form-select" id="receiver_id" name="receiver_id" required>
                        <option value="">-- Select Receiving User --</option>
                        <?php foreach ($receiverCandidates as $candidate): ?>
                            <option value="<?= $candidate['id'] ?>" data-admin="<?= (int)$candidate['is_admin'] ?>" data-locations="<?= e(implode(',', $candidate['locations'])) ?>"><?= e($candidate['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted">Choose a destination to see eligible receivers. Stock moves after the receiver confirms.</small>
                    <?php if (empty($receiverCandidates)): ?>
                        <div class="text-danger small mt-1">No users hold the "Receive Transfers" permission yet. Grant it in Roles &amp; Permissions first.</div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="mb-3">
                <label for="notes" class="form-label">Notes</label>
                <textarea class="form-control" id="notes" name="notes" rows="2"></textarea>
            </div>

            <div class="mb-3">
                <label for="transfer_image" class="form-label">Transfer Image <span class="text-muted fw-normal">(Optional)</span></label>
                <input type="file" class="form-control" id="transfer_image" name="transfer_image[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple>
                <small class="text-muted">Optional at creation. The receiver will print the receive form, sign it, and upload its photo upon receipt. JPG, PNG, GIF, WEBP, max 5MB.</small>
            </div>
            
            <div class="table-responsive mb-3">
                <table class="table" id="transferItemsTable">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>Unit</th>
                            <th>Available <?= helpTip('Current stock in the source inventory. Stock does not move until the receiver confirms the transfer.'); ?></th>
                            <th>Quantity</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="transferItemsBody">
                        <!-- Items will be added dynamically -->
                    </tbody>
                    <tbody id="transferItemsEmpty">
                        <tr>
                            <td colspan="5" class="text-center text-muted py-3">
                                No items yet. Choose the source inventory, then click <strong>Add Items</strong>. You can tick several items at once.
                            </td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="5">
                                <button type="button" class="btn btn-sm btn-primary" id="addTransferItem">
                                    <i class="fas fa-plus"></i> Add Items
                                </button>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            
            <div class="text-end">
                <button type="submit" class="btn btn-primary">Submit Transfer</button>
            </div>
        </form>
    </div>
</div>

<!-- Product Select Modal -->
<div class="modal fade" id="productSelectModal" tabindex="-1" aria-labelledby="productSelectModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="productSelectModalLabel">Select Items</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label for="productSearch" class="form-label">Search Products</label>
                    <input type="text" class="form-control" id="productSearch" placeholder="Search by product name or SKU">
                    <div class="form-text">Tick the items you need and click <strong>Add Selected</strong>, or click <strong>Select</strong> to add a single item. Greyed-out items are already on this transfer.</div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover" id="productSelectTable">
                        <thead>
                            <tr>
                                <th style="width: 40px;">
                                    <input type="checkbox" class="form-check-input" id="selectAllProducts" data-bs-toggle="tooltip" title="Select every item shown by the current search">
                                </th>
                                <th>Name</th>
                                <th>Type</th>
                                <th>SKU</th>
                                <th>Unit</th>
                                <th>Available</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="productSelectBody">
                            <!-- Products will be loaded dynamically -->
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-primary" id="addSelectedProducts" disabled>
                    <i class="fas fa-plus"></i> Add Selected (<span id="selectedProductsCount">0</span>)
                </button>
            </div>
        </div>
    </div>
</div>

<?php require_once '../../includes/footer.php'; ?>

<script>
const transferDestination = document.getElementById('to_inventory_id');
const transferReceiver = document.getElementById('receiver_id');
function updateTransferReceivers() {
    const location = transferDestination.selectedOptions[0]?.dataset.location;
    for (const option of transferReceiver.options) {
        if (!option.value) continue;
        const eligible = Boolean(location) && (option.dataset.admin === '1' || option.dataset.locations.split(',').includes(location));
        option.disabled = !eligible;
        option.hidden = !eligible;
    }
    if (transferReceiver.selectedOptions[0]?.disabled) transferReceiver.value = '';
}
transferDestination.addEventListener('change', updateTransferReceivers);
updateTransferReceivers();

function escapeHtml(value) {
    return $('<div>').text(value == null ? '' : String(value)).html();
}

function isProductAdded(productId) {
    return $('#transferItemsBody tr[data-id="' + productId + '"]').length > 0;
}

function addTransferRow(product) {
    if (isProductAdded(product.id)) {
        return false;
    }

    var row = '<tr data-id="' + product.id + '">' +
              '<td>' + escapeHtml(product.name) + '<input type="hidden" name="product_id[]" value="' + product.id + '"></td>' +
              '<td>' + escapeHtml(product.unit || '-') + '</td>' +
              '<td><span class="available-quantity">' + escapeHtml(product.quantity) + '</span></td>' +
              '<td><input type="number" class="form-control form-control-sm quantity" name="quantity[]" min="0" max="' + escapeHtml(product.quantity) + '" step="0.01" required></td>' +
              '<td><button type="button" class="btn btn-sm btn-danger remove-item"><i class="fas fa-trash"></i></button></td>' +
              '</tr>';

    $('#transferItemsBody').append(row);
    refreshTransferEmptyState();
    return true;
}

// Disable items already on the transfer so they can't be picked twice, and
// keep the select-all checkbox and "Add Selected" counter in sync.
function refreshTransferEmptyState() {
    $('#transferItemsEmpty').toggle($('#transferItemsBody tr').length === 0);
}

function refreshProductSelection() {
    $('#productSelectBody tr[data-id]').each(function() {
        var added = isProductAdded($(this).data('id'));
        $(this).find('.product-checkbox').prop('disabled', added).prop('checked', function(i, checked) {
            return added ? false : checked;
        });
        $(this).toggleClass('table-secondary', added)
            .attr('title', added ? 'Already on this transfer' : null);
    });

    var selected = $('#productSelectBody .product-checkbox:checked').length;
    var visible = $('#productSelectBody tr[data-id]:visible .product-checkbox:not(:disabled)');
    $('#selectedProductsCount').text(selected);
    $('#addSelectedProducts').prop('disabled', selected === 0);
    $('#selectAllProducts').prop('checked', visible.length > 0 && visible.filter(':checked').length === visible.length);
}

$(document).ready(function() {
    // Get products for selected inventory
    // Items belong to the source inventory, so switching it clears the list (after confirming).
    var previousSourceInventory = $('#from_inventory_id').val();
    $('#from_inventory_id').change(function() {
        if ($('#transferItemsBody tr').length > 0) {
            if (!confirm('Changing the source inventory removes the items already added. Continue?')) {
                $(this).val(previousSourceInventory);
                return;
            }
            $('#transferItemsBody').empty();
            refreshTransferEmptyState();
        }
        previousSourceInventory = $(this).val();
        $('#productSelectBody').empty();
        var inventory_id = $(this).val();
        if (inventory_id) {
            $.ajax({
                url: '../../ajax/get_inventory_products.php',
                type: 'GET',
                data: { inventory_id: inventory_id },
                dataType: 'json',
                success: function(response) {
                    var products = response.products;
                    var html = '';

                    if (products.length > 0) {
                        $.each(products, function(index, product) {
                            var unit = product.type === 'material' ? (product.unit || '') : '';
                            html += '<tr data-id="' + product.id + '" ' +
                                    'data-name="' + escapeHtml(product.name) + '" ' +
                                    'data-unit="' + escapeHtml(unit) + '" ' +
                                    'data-quantity="' + escapeHtml(product.quantity) + '">' +
                                    '<td><input type="checkbox" class="form-check-input product-checkbox"></td>' +
                                    '<td>' + escapeHtml(product.name) + '</td>' +
                                    '<td>' + (product.type === 'material' ? 'Raw Material' : 'Final Product') + '</td>' +
                                    '<td>' + escapeHtml(product.sku) + '</td>' +
                                    '<td>' + (product.type === 'material' ? escapeHtml(product.unit || 'Not set') : '-') + '</td>' +
                                    '<td>' + escapeHtml(product.quantity) + '</td>' +
                                    '<td><button type="button" class="btn btn-sm btn-primary select-product">Select</button></td>' +
                                    '</tr>';
                        });
                    } else {
                        html = '<tr><td colspan="7" class="text-center">No items found in this inventory</td></tr>';
                    }

                    $('#productSelectBody').html(html);
                    refreshProductSelection();
                }
            });
        }
    });

    // Add item button
    $('#addTransferItem').click(function() {
        if (!$('#from_inventory_id').val()) {
            alert('Please choose the source inventory first.');
            $('#from_inventory_id').focus();
            return;
        }
        refreshProductSelection();
        $('#productSelectModal').modal('show');
    });

    // Product search
    $('#productSearch').keyup(function() {
        var search = $(this).val().toLowerCase();
        $('#productSelectBody tr').filter(function() {
            $(this).toggle($(this).text().toLowerCase().indexOf(search) > -1);
        });
        refreshProductSelection();
    });

    function productFromRow(tr) {
        return {
            id: tr.data('id'),
            name: tr.data('name'),
            unit: tr.data('unit'),
            quantity: tr.data('quantity')
        };
    }

    // Select a single product
    $(document).on('click', '.select-product', function() {
        if (!addTransferRow(productFromRow($(this).closest('tr')))) {
            alert('This product is already added to the transfer.');
            return;
        }
        $('#productSelectModal').modal('hide');
    });

    // Clicking anywhere on a row toggles its checkbox
    $(document).on('click', '#productSelectBody tr[data-id] td', function(e) {
        if ($(e.target).is('input, button, .btn, i')) {
            return;
        }
        var checkbox = $(this).closest('tr').find('.product-checkbox');
        if (!checkbox.prop('disabled')) {
            checkbox.prop('checked', !checkbox.prop('checked'));
            refreshProductSelection();
        }
    });

    $(document).on('change', '.product-checkbox', refreshProductSelection);

    // Select all only affects rows visible under the current search
    $('#selectAllProducts').change(function() {
        $('#productSelectBody tr[data-id]:visible .product-checkbox:not(:disabled)').prop('checked', this.checked);
        refreshProductSelection();
    });

    // Add every checked product at once
    $('#addSelectedProducts').click(function() {
        $('#productSelectBody .product-checkbox:checked').each(function() {
            addTransferRow(productFromRow($(this).closest('tr')));
        });
        $('#productSelectBody .product-checkbox').prop('checked', false);
        refreshProductSelection();
        $('#productSelectModal').modal('hide');
        $('#transferItemsBody .quantity').filter(function() { return !this.value; }).first().focus();
    });

    // Remove item
    $(document).on('click', '.remove-item', function() {
        $(this).closest('tr').remove();
        refreshTransferEmptyState();
    });
    
    // Form submission validation
    $('#transferForm').submit(function(e) {
        if ($('#transferItemsBody tr').length === 0) {
            e.preventDefault();
            alert('Please add at least one item to transfer.');
            return;
        }

        if (!$('#receiver_id').val()) {
            e.preventDefault();
            alert('Please select the user who will receive this transfer.');
            return;
        }
    });
});
</script>
