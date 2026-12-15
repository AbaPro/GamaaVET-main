<?php
require_once '../../includes/auth.php';
require_once '../../includes/functions.php';
require_once __DIR__ . '/request.php';

if (!hasPermission('inventories.view')) {
    setAlert('danger', 'You do not have permission to access this page.');
    redirect('../../dashboard.php');
}

$page_title = 'Inventory Management';


// Handle delete request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete'])) {
    inventoryValidateRequest();
    if (!hasPermission('inventories.delete')) { http_response_code(403); exit('Inventory deletion permission required.'); }
    $id = (int)$_POST['delete'];

    if (!canAccessInventory($id)) {
        setAlert('danger', 'Inventory not found in the currently selected region.');
        redirect('index.php');
    }

    $fixed = $pdo->prepare('SELECT system_key FROM inventories WHERE id = ?');
    $fixed->execute([$id]);
    if ($fixed->fetchColumn()) {
        setAlert('danger', 'This fixed system inventory cannot be deleted.');
        redirect('index.php');
    }
    
    // Check if inventory has products
    $check_sql = "SELECT COUNT(*) as count FROM inventory_products WHERE inventory_id = ?";
    $check_stmt = $conn->prepare($check_sql);
    $check_stmt->bind_param("i", $id);
    $check_stmt->execute();
    $check_result = $check_stmt->get_result();
    $has_products = $check_result->fetch_assoc()['count'] > 0;
    $check_stmt->close();
    
    if ($has_products) {
        setAlert('danger', 'Cannot delete inventory as it contains products. Remove products first.');
    } else {
        $delete_sql = "DELETE FROM inventories WHERE id = ?";
        $delete_stmt = $conn->prepare($delete_sql);
        $delete_stmt->bind_param("i", $id);
        
        if ($delete_stmt->execute()) {
            setAlert('success', 'Inventory deleted successfully.');
            logActivity("Deleted inventory ID: $id");
        } else {
            setAlert('danger', 'Error deleting inventory: ' . $conn->error);
        }
        $delete_stmt->close();
    }
    redirect('index.php');
}

// Fetch inventories belonging to the currently selected login channel.
$login_region = $_SESSION['login_region'] ?? 'factory';
$inventoryScope = getInventoryScopeSql('i');
$locations = [];
$filterLocations = [];
$locationRows = $pdo->query("SELECT DISTINCT l.id, l.name, l.address FROM locations l JOIN inventories i ON i.location_id = l.id WHERE $inventoryScope ORDER BY l.name");
foreach ($locationRows->fetchAll(PDO::FETCH_ASSOC) as $loc) $filterLocations[$loc['id']] = $loc;
foreach ($pdo->query('SELECT id, name, address FROM locations l WHERE ' . getLocationScopeSql('l') . ' ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $loc) $locations[$loc['id']] = $loc;
$locationFilter = $_GET['location_id'] ?? '';
if (!is_string($locationFilter) || ($locationFilter !== '' && $locationFilter !== 'shared' && (!ctype_digit($locationFilter) || !isset($filterLocations[(int)$locationFilter])))) {
    http_response_code(400); exit('Invalid location filter.');
}
$locationCondition = $locationFilter === 'shared' ? ' AND i.location_id IS NULL' : ($locationFilter !== '' ? ' AND i.location_id = ?' : '');
$sql = "
    SELECT i.*, COALESCE(ip.product_count, 0) AS product_count
    FROM inventories i
    LEFT JOIN (
        SELECT inventory_id, COUNT(*) AS product_count
        FROM inventory_products
        GROUP BY inventory_id
    ) ip ON ip.inventory_id = i.id
    WHERE $inventoryScope $locationCondition
    ORDER BY i.name
";

$stmt = $conn->prepare($sql);
if ($locationFilter !== '' && $locationFilter !== 'shared') {
    $locationId = (int)$locationFilter; $stmt->bind_param('i', $locationId);
}
$stmt->execute();
$result = $stmt->get_result();
require_once '../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2>Inventories</h2>
    <div>
        <?= activityLogLink('inventory'); ?>
        <a href="upload.php" class="btn btn-outline-primary">
            <i class="fas fa-file-upload"></i> Bulk Upload Products Quantity
        </a>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addInventoryModal">
            <i class="fas fa-plus"></i> Add Inventory
        </button>
        <a href="transfer.php" class="btn btn-success">
            <i class="fas fa-exchange-alt"></i> Transfer Items
        </a>
        <a href="transfers_list.php" class="btn btn-outline-success">
            <i class="fas fa-list"></i> Manage Transfers
        </a>
        <?php if (hasPermission('locations.view')): ?>
            <a href="../locations/" class="btn btn-info">
                <i class="fas fa-map-marker-alt"></i> Locations
            </a>
        <?php endif; ?>
    </div>
</div>

<form method="get" class="d-flex gap-2 align-items-center mb-3">
<label for="inventoryLocation">Location</label>
<select id="inventoryLocation" name="location_id" class="form-select w-auto">
<option value="">All locations</option>
<?php if (isAdminUser()): ?><option value="shared" <?= $locationFilter === 'shared' ? 'selected' : ''; ?>>Unassigned</option><?php endif; ?>
<?php foreach ($filterLocations as $loc): ?>
<option value="<?= (int)$loc['id']; ?>" <?= (string)$locationFilter === (string)$loc['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($loc['name']); ?></option>
<?php endforeach; ?>
</select><button class="btn btn-primary" type="submit">Apply</button><a href="index.php" class="btn btn-outline-secondary">Reset</a>
</form>
<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table js-datatable table-hover">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Name</th>
                        <th>Location</th>
                        <?php if ($login_region !== 'factory'): ?>
                            <th>Region</th>
                        <?php endif; ?>
                        <th>Products</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($result->num_rows > 0): ?>
                        <?php while ($row = $result->fetch_assoc()): ?>
                            <tr>
                                <td><?php echo $row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['name']); ?></td>
                                <td><?php echo isset($locations[$row['location_id']]) ? htmlspecialchars($locations[$row['location_id']]['name']) : (!empty($row['system_key']) ? 'Legacy / unassigned' : 'N/A'); ?></td>
                                <?php if ($login_region !== 'factory'): ?>
                                    <td><?php echo htmlspecialchars($row['region'] ?: 'N/A'); ?></td>
                                <?php endif; ?>
                                <td><?php echo (int) $row['product_count']; ?></td>
                                <td>
                                    <span class="badge bg-<?php echo $row['is_active'] ? 'success' : 'secondary'; ?>">
                                        <?php echo $row['is_active'] ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <a href="view.php?id=<?php echo $row['id']; ?>" class="btn btn-sm btn-outline-primary">
                                        <i class="fas fa-eye"></i> View
                                    </a>
                                    <?php if (empty($row['system_key'])): ?>
                                    <?php if (hasPermission('inventories.edit')): ?><button type="button" class="btn btn-sm btn-outline-warning edit-inventory"
                                            data-id="<?php echo $row['id']; ?>"
                                            data-name="<?php echo htmlspecialchars($row['name']); ?>"
                                            data-location-id="<?php echo $row['location_id']; ?>"
                                            data-description="<?php echo htmlspecialchars($row['description']); ?>"
                                            data-region="<?php echo htmlspecialchars($row['region'] ?? ''); ?>"
                                            data-direct_sale="<?php echo htmlspecialchars($row['direct_sale'] ?? ''); ?>"
                                            data-active="<?php echo $row['is_active']; ?>">
                                        <i class="fas fa-edit"></i> Edit
                                    </button>
                                    <?php endif; ?>
                                    <?php if (hasPermission('inventories.delete')): ?>
                                    <form action="index.php" method="post" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this inventory?')">
                                        <input type="hidden" name="inventory_request_token" value="<?= htmlspecialchars(inventoryRequestToken()); ?>">
                                        <input type="hidden" name="delete" value="<?= (int)$row['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i> Delete</button>
                                    </form>
                                    <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Fixed inventory</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="<?php echo $login_region !== 'factory' ? '7' : '6'; ?>" class="text-center">No inventories found</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add Inventory Modal -->
<div class="modal fade" id="addInventoryModal" tabindex="-1" aria-labelledby="addInventoryModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="create.php" method="POST">
                <div class="modal-header">
                    <h5 class="modal-title" id="addInventoryModalLabel">Add New Inventory</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="name" class="form-label">Inventory Name</label>
                        <input type="text" class="form-control" id="name" name="name" required>
                    </div>
                    <div class="mb-3">
                        <label for="location_id" class="form-label">Location</label>
                        <select class="form-select" id="location_id" name="location_id" required>
                            <option value="">Select location</option>
                            <?php foreach ($locations as $locId => $loc): ?>
                                <option value="<?php echo $locId; ?>"><?php echo htmlspecialchars($loc['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="description" class="form-label">Description</label>
                        <textarea class="form-control" id="description" name="description" rows="3"></textarea>
                    </div>
                    <?php if ($login_region !== 'factory'): ?>
                    <div class="mb-3">
                        <label for="region" class="form-label">Region</label>
                        <select class="form-select" id="region" name="region">
                            <option value="">-- None --</option>
                            <?php
                            $regions_query = $conn->query("SELECT name FROM regions ORDER BY name ASC");
                            while ($r = $regions_query->fetch_assoc()) {
                                echo '<option value="' . htmlspecialchars($r['name']) . '">' . htmlspecialchars($r['name']) . '</option>';
                            }
                            ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="mb-3">
                        <?php if ($login_region === 'factory'): ?>
                            <input type="hidden" name="direct_sale" value="">
                        <?php else: ?>
                            <label for="direct_sale" class="form-label">Direct Sale</label>
                            <input type="text" class="form-control" value="<?= getBrandName($login_region) ?>" readonly>
                            <input type="hidden" name="direct_sale" value="<?= $login_region ?>">
                        <?php endif; ?>
                    </div>
                    <div class="mb-3 form-check">
                        <input type="checkbox" class="form-check-input" id="is_active" name="is_active" checked>
                        <label class="form-check-label" for="is_active">Active</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary">Save Inventory</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Inventory Modal -->
<div class="modal fade" id="editInventoryModal" tabindex="-1" aria-labelledby="editInventoryModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="edit.php" method="POST">
                <input type="hidden" id="edit_id" name="id">
                <div class="modal-header">
                    <h5 class="modal-title" id="editInventoryModalLabel">Edit Inventory</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="edit_name" class="form-label">Inventory Name</label>
                        <input type="text" class="form-control" id="edit_name" name="name" required>
                    </div>
                    <div class="mb-3">
                        <label for="edit_location_id" class="form-label">Location</label>
                        <select class="form-select" id="edit_location_id" name="location_id" required>
                            <option value="">Select location</option>
                            <?php foreach ($locations as $locId => $loc): ?>
                                <option value="<?php echo $locId; ?>"><?php echo htmlspecialchars($loc['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="edit_description" class="form-label">Description</label>
                        <textarea class="form-control" id="edit_description" name="description" rows="3"></textarea>
                    </div>
                    <?php if ($login_region !== 'factory'): ?>
                    <div class="mb-3">
                        <label for="edit_region" class="form-label">Region</label>
                        <select class="form-select" id="edit_region" name="region">
                            <option value="">-- None --</option>
                            <?php
                            $regions_query = $conn->query("SELECT name FROM regions ORDER BY name ASC");
                            while ($r = $regions_query->fetch_assoc()) {
                                echo '<option value="' . htmlspecialchars($r['name']) . '">' . htmlspecialchars($r['name']) . '</option>';
                            }
                            ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="mb-3">
                        <?php if ($login_region === 'factory'): ?>
                            <input type="hidden" name="direct_sale" id="edit_direct_sale" value="">
                        <?php else: ?>
                            <label for="edit_direct_sale" class="form-label">Direct Sale</label>
                            <input type="text" class="form-control" value="<?= getBrandName($login_region) ?>" readonly>
                            <input type="hidden" name="direct_sale" id="edit_direct_sale" value="<?= $login_region ?>">
                        <?php endif; ?>
                    </div>
                    <div class="mb-3 form-check">
                        <input type="checkbox" class="form-check-input" id="edit_is_active" name="is_active">
                        <label class="form-check-label" for="edit_is_active">Active</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary">Update Inventory</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once '../../includes/footer.php'; ?>

<script>
$(document).ready(function() {
    // Handle edit button click
    $(document).on('click', '.edit-inventory', function(e) {
        e.preventDefault(); e.stopPropagation();
        var id = $(this).data('id');
        var name = $(this).data('name');
        var locationId = $(this).data('location-id');
        var description = $(this).data('description');
        var region = $(this).data('region');
        var direct_sale = $(this).data('direct_sale');
        var is_active = $(this).data('active');
        
        $('#edit_id').val(id);
        $('#edit_name').val(name);
        $('#edit_location_id').val(locationId);
        $('#edit_description').val(description);
        $('#edit_region').val(region);
        $('#edit_direct_sale').val(direct_sale);
        $('#edit_is_active').prop('checked', is_active == 1);
        
        bootstrap.Modal.getOrCreateInstance(document.getElementById('editInventoryModal')).show();
    });
});
</script>
