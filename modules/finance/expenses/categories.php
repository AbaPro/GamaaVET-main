<?php
require_once '../../../includes/auth.php';
require_once '../../../config/database.php';
require_once '../../../includes/functions.php';
require_once __DIR__ . '/../deletion_approval.php';

if (!hasPermission('finance.expenses.categories')) {
    setAlert('danger', 'Access denied.');
    redirect('../../../dashboard.php');
}

$page_title = 'Expense Categories';

// Handle Add Category
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_category'])) {
    $name = sanitize($_POST['name']);
    $description = sanitize($_POST['description']);
    
    try {
        $stmt = $pdo->prepare("INSERT INTO expense_categories (name, description) VALUES (?, ?)");
        $stmt->execute([$name, $description]);
        logActivity("Created expense category: $name", null, 'create', 'expense_category', (int)$pdo->lastInsertId());
        setAlert('success', 'Category added successfully.');
    } catch (PDOException $e) {
        setAlert('danger', 'Error adding category: ' . $e->getMessage());
    }
    redirect('categories.php');
}

// Handle Delete Category
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete'])) {
    $id = intval($_POST['delete']);
    try {
        $exists = $pdo->prepare('SELECT id FROM expense_categories WHERE id = ?');
        $exists->execute([$id]);
        if (!$exists->fetchColumn()) throw new DomainException('Category not found.');
        financeDeletionRequest('category', $id, false, 'categories.php');
        $pdo->beginTransaction();
        financeDeletionApprove($pdo, 'category', $id);
        $lock = $pdo->prepare('SELECT id FROM expense_categories WHERE id = ? FOR UPDATE');
        $lock->execute([$id]);
        if (!$lock->fetchColumn()) throw new DomainException('Category not found.');
        // Check if category is in use
        $check = $pdo->prepare("SELECT COUNT(*) FROM expenses WHERE category_id = ?");
        $check->execute([$id]);
        if ($check->fetchColumn() > 0) {
            throw new DomainException('Cannot delete category that is in use by expenses.');
        } else {
            $stmt = $pdo->prepare("DELETE FROM expense_categories WHERE id = ?");
            $stmt->execute([$id]);
            logActivity("Deleted expense category ID: $id", null, 'delete', 'expense_category', $id);
            setAlert('success', 'Category deleted successfully.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        setAlert('danger', 'Error deleting category: ' . $e->getMessage());
    }
    redirect('categories.php');
}

$stmt = $pdo->query("SELECT * FROM expense_categories ORDER BY name ASC");
$categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
require_once '../../../includes/header.php';
?>

<div class="container-fluid px-4">
    <div class="d-flex justify-content-between align-items-center mb-4 mt-4">
        <h1>Expense Categories</h1>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addCategoryModal">
            <i class="fas fa-plus me-1"></i> Add Category
        </button>
    </div>

    <?php include '../../../includes/messages.php'; ?>

    <div class="card shadow-sm">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover js-datatable">
                    <thead class="table-light">
                        <tr>
                            <th>ID</th>
                            <th>Name</th>
                            <th>Description</th>
                            <th>Created At</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($categories as $cat): ?>
                            <tr>
                                <td><?= $cat['id'] ?></td>
                                <td><strong><?= htmlspecialchars($cat['name']) ?></strong></td>
                                <td><?= htmlspecialchars($cat['description']) ?></td>
                                <td data-order="<?= dateSortValue($cat['created_at']) ?>"><?= date('M j, Y', strtotime($cat['created_at'])) ?></td>
                                <td class="text-end">
                                    <?php if (hasPermission('finance.deletions.request')): ?>
                                    <form method="post" class="d-inline" onsubmit="return confirm('Request approval to delete this category?');">
                                        <input type="hidden" name="deletion_token" value="<?= htmlspecialchars(financeDeletionToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                        <button name="delete" value="<?= (int)$cat['id'] ?>" class="btn btn-sm btn-outline-danger">Request Deletion</button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Add Category Modal -->
<div class="modal fade" id="addCategoryModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <div class="modal-header">
                    <h5 class="modal-title">Add Expense Category</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Category Name</label>
                        <input type="text" class="form-control" name="name" required placeholder="e.g. Rent, Salaries, Utilities">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Description (Optional)</label>
                        <textarea class="form-control" name="description" rows="3"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="add_category" class="btn btn-primary">Save Category</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once '../../../includes/footer.php'; ?>
