<?php
require_once '../../includes/auth.php';
require_once '../../includes/location_assignments.php';

$locationId = (int)($_GET['id'] ?? 0);
if (!hasPermission('locations.view') || !canAccessLocation($locationId)) {
    setAlert('danger', 'Location unavailable.');
    redirect('index.php');
}
$stmt = $conn->prepare('SELECT id, name, address, description, is_active FROM locations WHERE id = ?');
$stmt->bind_param('i', $locationId);
$stmt->execute();
$location = $stmt->get_result()->fetch_assoc();
if (!$location) redirect('index.php');

$canAssign = hasPermission('locations.edit') && hasPermission('users.manage');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['location_assignment_token'] ?? '';
    if (!$canAssign || !is_string($token) || $token === ''
        || !hash_equals($_SESSION['location_assignment_token'] ?? '', $token)) {
        http_response_code(403);
        exit('Invalid location assignment request.');
    }

    try {
        $userIds = parseLocationAssignmentIds($_POST['user_ids'] ?? []);
        $conn->begin_transaction();
        $lock = $conn->prepare('SELECT id FROM locations WHERE id = ? FOR UPDATE');
        $lock->bind_param('i', $locationId);
        $lock->execute();
        if (!$lock->get_result()->fetch_assoc()) throw new DomainException('Location unavailable.');
        replaceLocationAssignments($locationId, $userIds, true);
        $conn->commit();
        logActivity("Updated users assigned to location ID: $locationId", ['user_ids' => $userIds], 'update', 'location', $locationId);
        setAlert('success', 'Assigned users updated.');
    } catch (DomainException $error) {
        $conn->rollback();
        setAlert('danger', $error->getMessage());
    } catch (mysqli_sql_exception $error) {
        $conn->rollback();
        error_log($error->getMessage());
        setAlert('danger', 'Unable to save assigned users. Try again.');
    }
    redirect(canAccessLocation($locationId) ? 'view.php?id=' . $locationId : 'index.php');
}

if ($canAssign) {
    $_SESSION['location_assignment_token'] ??= bin2hex(random_bytes(32));
    $stmt = $conn->prepare('SELECT u.id, u.name, u.username, u.is_active, ula.location_id AS assigned
        FROM users u LEFT JOIN user_location_assignments ula ON ula.user_id = u.id AND ula.location_id = ?
        ORDER BY u.is_active DESC, u.name, u.username');
    $stmt->bind_param('i', $locationId);
    $stmt->execute();
    $users = $stmt->get_result();
}

$page_title = 'Location Details';
require_once '../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2><?= e($location['name']) ?></h2>
    <a href="index.php" class="btn btn-secondary">Back to Locations</a>
</div>
<div class="card mb-4">
    <div class="card-body">
        <dl class="mb-0">
            <dt>Address</dt><dd><?= e($location['address'] ?: '—') ?></dd>
            <?php if ($location['description']): ?>
                <dt>Description</dt><dd><?= nl2br(e($location['description'])) ?></dd>
            <?php endif; ?>
            <dt>Status</dt><dd><?= $location['is_active'] ? 'Active' : 'Inactive' ?></dd>
        </dl>
    </div>
</div>

<?php if ($canAssign): ?>
<div class="card">
    <div class="card-body">
        <form method="post">
            <input type="hidden" name="location_assignment_token" value="<?= e($_SESSION['location_assignment_token']) ?>">
            <fieldset aria-describedby="assigned_users_help">
                <legend class="form-label fs-6 fw-semibold">Assigned Users</legend>
                <div class="border rounded p-2 mb-2 overflow-auto" style="max-height: 18rem">
                    <?php while ($user = $users->fetch_assoc()): ?>
                        <?php $userId = (int)$user['id']; ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="user_ids[]" value="<?= $userId ?>"
                                id="location-user-<?= $userId ?>" <?= $user['assigned'] ? 'checked' : '' ?>>
                            <label class="form-check-label" for="location-user-<?= $userId ?>">
                                <?= e($user['name'] . ' (' . $user['username'] . ')' . ($user['is_active'] ? '' : ' — Inactive')) ?>
                            </label>
                        </div>
                    <?php endwhile; ?>
                </div>
                <p id="assigned_users_help" class="text-muted small">Select the users who can access this location. Administrators have access across their login channel.</p>
            </fieldset>
            <button class="btn btn-primary" type="submit">Save Assigned Users</button>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require_once '../../includes/footer.php'; ?>
