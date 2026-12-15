<?php
require_once __DIR__ . '/../../includes/location_assignments.php';

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function getAllUsers() {
    global $conn;
    $sql = "SELECT u.*, COALESCE(r.slug, u.role) AS role_slug, r.name AS role_name, r.id AS role_id
            FROM users u
            LEFT JOIN roles r ON r.id = u.role_id
            ORDER BY u.name ASC";
    $result = $conn->query($sql);
    return $result->fetch_all(MYSQLI_ASSOC);
}

function getUserById($id) {
    global $conn;
    $stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    return $result->fetch_assoc();
}

function userSafeAccessFromForm($data) {
    global $conn;
    if (!isset($data['safe_access_mode'])) return null;
    $token = $data['safe_access_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['user_safe_access_token'] ?? '', $token) || $token === '') {
        throw new DomainException('Invalid safe access request. Refresh the page.');
    }
    if ($data['safe_access_mode'] === 'all') return null;
    if ($data['safe_access_mode'] !== 'selected' || (isset($data['safe_ids']) && !is_array($data['safe_ids']))) {
        throw new DomainException('Invalid safe selection.');
    }
    $ids = [];
    foreach ($data['safe_ids'] ?? [] as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) throw new DomainException('Invalid safe selection.');
        $ids[$id] = $id;
    }
    if ($ids) {
        $result = $conn->query('SELECT id FROM safes WHERE id IN (' . implode(',', $ids) . ')');
        if ($result->num_rows !== count($ids)) throw new DomainException('A selected safe no longer exists.');
    }
    return json_encode(array_values($ids));
}

function renderUserSafeAccessForm($user = []) {
    global $conn;
    if (empty($_SESSION['user_safe_access_token'])) $_SESSION['user_safe_access_token'] = bin2hex(random_bytes(32));
    $restricted = isset($user['safe_access_ids']);
    $selected = $restricted ? (json_decode($user['safe_access_ids'], true) ?: []) : [];
    $safes = $conn->query("SELECT s.id, s.name, s.currency, COALESCE(a.name, 'GammaVet') AS brand FROM safes s LEFT JOIN accounts a ON a.id = s.account_id ORDER BY brand, s.name")->fetch_all(MYSQLI_ASSOC);
    ?>
    <div class="mt-3 user-safe-access">
        <input type="hidden" name="safe_access_token" value="<?= e($_SESSION['user_safe_access_token']) ?>">
        <label class="form-label" for="safe_access_mode">Safe Access</label>
        <select class="form-select" id="safe_access_mode" name="safe_access_mode" onchange="this.closest('.user-safe-access').querySelector('.safe-selection').hidden = this.value === 'all'">
            <option value="all" <?= !$restricted ? 'selected' : '' ?>>All safes in permitted brands</option>
            <option value="selected" <?= $restricted ? 'selected' : '' ?>>Only selected safes</option>
        </select>
        <div class="safe-selection mt-2" <?= !$restricted ? 'hidden' : '' ?>>
            <label class="form-label" for="safe_ids">Allowed Safes</label>
            <select class="form-select" id="safe_ids" name="safe_ids[]" multiple size="6">
                <?php foreach ($safes as $safe): ?>
                    <option value="<?= (int)$safe['id'] ?>" <?= in_array((int)$safe['id'], $selected, true) ? 'selected' : '' ?>><?= e($safe['brand'] . ' — ' . $safe['name'] . ' (' . $safe['currency'] . ')') ?></option>
                <?php endforeach; ?>
            </select>
            <small class="text-muted">Select one safe to limit this user to it. Select none to deny access to all safes.</small>
        </div>
        <small class="text-muted">Role permissions still control which actions the user can perform. Brand permissions still apply.</small>
    </div>
    <?php
}

function userBankAccessFromForm($data) {
    global $conn;
    if (!isset($data['bank_access_mode'])) return null;
    // Shares the anti-forgery token rendered by renderUserSafeAccessForm().
    $token = $data['safe_access_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['user_safe_access_token'] ?? '', $token) || $token === '') {
        throw new DomainException('Invalid bank access request. Refresh the page.');
    }
    if ($data['bank_access_mode'] === 'all') return null;
    if ($data['bank_access_mode'] !== 'selected' || (isset($data['bank_ids']) && !is_array($data['bank_ids']))) {
        throw new DomainException('Invalid bank account selection.');
    }
    $ids = [];
    foreach ($data['bank_ids'] ?? [] as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) throw new DomainException('Invalid bank account selection.');
        $ids[$id] = $id;
    }
    if ($ids) {
        $result = $conn->query('SELECT id FROM bank_accounts WHERE id IN (' . implode(',', $ids) . ')');
        if ($result->num_rows !== count($ids)) throw new DomainException('A selected bank account no longer exists.');
    }
    return json_encode(array_values($ids));
}

function renderUserBankAccessForm($user = []) {
    global $conn;
    if (empty($_SESSION['user_safe_access_token'])) $_SESSION['user_safe_access_token'] = bin2hex(random_bytes(32));
    $restricted = isset($user['bank_access_ids']);
    $selected = $restricted ? (json_decode($user['bank_access_ids'], true) ?: []) : [];
    $banks = $conn->query("SELECT b.id, b.bank_name, b.account_number, b.currency, COALESCE(a.name, 'GammaVet') AS brand FROM bank_accounts b LEFT JOIN accounts a ON a.id = b.account_id ORDER BY brand, b.bank_name, b.account_number")->fetch_all(MYSQLI_ASSOC);
    ?>
    <div class="mt-3 user-bank-access">
        <label class="form-label" for="bank_access_mode">Bank Account Access</label>
        <select class="form-select" id="bank_access_mode" name="bank_access_mode" onchange="this.closest('.user-bank-access').querySelector('.bank-selection').hidden = this.value === 'all'">
            <option value="all" <?= !$restricted ? 'selected' : '' ?>>All bank accounts in permitted brands</option>
            <option value="selected" <?= $restricted ? 'selected' : '' ?>>Only selected bank accounts</option>
        </select>
        <div class="bank-selection mt-2" <?= !$restricted ? 'hidden' : '' ?>>
            <label class="form-label" for="bank_ids">Allowed Bank Accounts</label>
            <select class="form-select" id="bank_ids" name="bank_ids[]" multiple size="6">
                <?php foreach ($banks as $bank): ?>
                    <option value="<?= (int)$bank['id'] ?>" <?= in_array((int)$bank['id'], $selected, true) ? 'selected' : '' ?>><?= e($bank['brand'] . ' — ' . $bank['bank_name'] . ' ' . $bank['account_number'] . ' (' . $bank['currency'] . ')') ?></option>
                <?php endforeach; ?>
            </select>
            <small class="text-muted">Select the bank accounts this user may see and use. Select none to deny access to all bank accounts.</small>
        </div>
    </div>
    <?php
}

function renderUserLocationAccessForm($user = []) {
    global $conn;
    $userId = (int)($user['id'] ?? 0);
    $locations = $conn->query("SELECT l.id, l.name, l.is_active, ula.user_id AS assigned
        FROM locations l LEFT JOIN user_location_assignments ula ON ula.location_id = l.id AND ula.user_id = $userId
        ORDER BY l.is_active DESC, l.name");
    ?>
    <fieldset class="mt-3" aria-describedby="location_access_help">
        <input type="hidden" name="location_assignments_present" value="1">
        <legend class="form-label fs-6">Factory Locations</legend>
        <div class="border rounded p-2 overflow-auto" style="max-height: 12rem">
            <?php while ($location = $locations->fetch_assoc()): ?>
                <?php $locationId = (int)$location['id']; ?>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="location_ids[]" value="<?= $locationId ?>"
                        id="user-location-<?= $locationId ?>" <?= $location['assigned'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="user-location-<?= $locationId ?>">
                    <?= e($location['name'] . ($location['is_active'] ? '' : ' (Inactive)')) ?>
                    </label>
                </div>
            <?php endwhile; ?>
            <?php if (!$locations->num_rows): ?><span class="text-muted">Create a location to assign it here.</span><?php endif; ?>
        </div>
        <small class="text-muted" id="location_access_help">Select each location this user can access. Administrators can access all locations in their login channel.</small>
    </fieldset>
    <?php
}

function userLocationAssignmentsFromForm($data) {
    if (!isset($data['location_assignments_present'])) return null;
    $token = $data['safe_access_token'] ?? '';
    if (!is_string($token) || $token === '' || !hash_equals($_SESSION['user_safe_access_token'] ?? '', $token)) {
        throw new DomainException('Invalid location assignment request. Refresh the page.');
    }
    return parseLocationAssignmentIds($data['location_ids'] ?? []);
}

function createUser($data) {
    global $conn;
    
    // Validate passwords match
    if ($data['password'] !== $data['confirm_password']) {
        return false;
    }
    
    $hashed_password = password_hash($data['password'], PASSWORD_DEFAULT);
    $is_active = !empty($data['is_active']) ? 1 : 0;

    $role_id = isset($data['role_id']) ? (int)$data['role_id'] : 0;
    $role_slug = null;
    if ($role_id > 0) {
        $rs = $conn->prepare("SELECT slug FROM roles WHERE id = ?");
        $rs->bind_param("i", $role_id);
        $rs->execute();
        $rres = $rs->get_result();
        if ($row = $rres->fetch_assoc()) { $role_slug = $row['slug']; }
        $rs->close();
    }
    if ($role_slug === null && !empty($data['role'])) {
        $role_slug = $data['role'];
    }
    if ($role_slug === null) { $role_slug = 'salesman'; }

    $region = !empty($data['region']) ? $data['region'] : NULL;
    try {
        $safeAccess = userSafeAccessFromForm($data);
        $bankAccess = userBankAccessFromForm($data);
    } catch (DomainException $e) { return false; }

    $locationIds = userLocationAssignmentsFromForm($data);
    $stmt = $conn->prepare("INSERT INTO users (username, password, name, email, role, role_id, is_active, region, safe_access_ids, bank_access_ids) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("sssssiisss",
        $data['username'],
        $hashed_password,
        $data['name'],
        $data['email'],
        $role_slug,
        $role_id,
        $is_active,
        $region,
        $safeAccess,
        $bankAccess
    );

    $conn->begin_transaction();
    try {
        if (!$stmt->execute()) {
            $conn->rollback();
            return false;
        }
        $userId = $stmt->insert_id;
        if ($locationIds !== null) replaceLocationAssignments($userId, $locationIds);
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
    logActivity("Created user: {$data['username']}", ['name' => $data['name'], 'role' => $role_slug, 'active' => (bool)$is_active, 'location_ids' => $locationIds], 'create', 'user', $userId);
    return true;
}

function updateUser($id, $data) {
    global $conn;
    
    $is_active = !empty($data['is_active']) ? 1 : 0;
    if (!$is_active && (int)$id === (int)($_SESSION['user_id'] ?? 0)) {
        throw new DomainException('You cannot deactivate your own account. Ask another administrator.');
    }
    
    // Resolve role
    $role_id = isset($data['role_id']) ? (int)$data['role_id'] : 0;
    $role_slug = null;
    if ($role_id > 0) {
        $rs = $conn->prepare("SELECT slug FROM roles WHERE id = ?");
        $rs->bind_param("i", $role_id);
        $rs->execute();
        $rres = $rs->get_result();
        if ($row = $rres->fetch_assoc()) { $role_slug = $row['slug']; }
        $rs->close();
    }
    if ($role_slug === null && !empty($data['role'])) {
        $role_slug = $data['role'];
    }

    $region = !empty($data['region']) ? $data['region'] : NULL;
    try {
        $safeAccess = userSafeAccessFromForm($data);
        $bankAccess = userBankAccessFromForm($data);
    } catch (DomainException $e) { return false; }

    if (!isset($data['safe_access_mode'])) $safeAccess = getUserById($id)['safe_access_ids'] ?? null;
    if (!isset($data['bank_access_mode'])) $bankAccess = getUserById($id)['bank_access_ids'] ?? null;

    $locationIds = userLocationAssignmentsFromForm($data);

    // Check if password is being updated
    if (!empty($data['password'])) {
        if ($data['password'] !== $data['confirm_password']) {
            return false;
        }
        $hashed_password = password_hash($data['password'], PASSWORD_DEFAULT);
        
        $stmt = $conn->prepare("UPDATE users SET username = ?, password = ?, name = ?, email = ?, role = ?, role_id = ?, is_active = ?, region = ?, safe_access_ids = ?, bank_access_ids = ?, session_version = session_version + 1 WHERE id = ?");
        $stmt->bind_param("sssssiisssi",
            $data['username'],
            $hashed_password,
            $data['name'],
            $data['email'],
            $role_slug,
            $role_id,
            $is_active,
            $region,
            $safeAccess,
            $bankAccess,
            $id
        );
    } else {
        $stmt = $conn->prepare("UPDATE users SET username = ?, name = ?, email = ?, role = ?, role_id = ?, is_active = ?, region = ?, safe_access_ids = ?, bank_access_ids = ?, session_version = session_version + IF(is_active = 0, 1, 0) WHERE id = ?");
        $stmt->bind_param("ssssiisssi",
            $data['username'],
            $data['name'],
            $data['email'],
            $role_slug,
            $role_id,
            $is_active,
            $region,
            $safeAccess,
            $bankAccess,
            $id
        );
    }
    
    $conn->begin_transaction();
    try {
        if (!$stmt->execute()) {
            $conn->rollback();
            return false;
        }
        if ($locationIds !== null) replaceLocationAssignments($id, $locationIds);
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
    $changes = ['username' => $data['username'], 'role' => $role_slug, 'active' => (bool)$is_active, 'safe_access_ids' => $safeAccess, 'bank_access_ids' => $bankAccess];
    if ($locationIds !== null) $changes['location_ids'] = $locationIds;
    if (!empty($data['password'])) {
        $changes['password'] = 'changed';
    }
    logActivity("Updated user ID: $id", $changes, 'update', 'user', $id);
    return true;
}

function forceLogoutUser($id) {
    global $conn;
    $stmt = $conn->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $changed = $stmt->affected_rows === 1;
    $stmt->close();
    if ($changed) logActivity("Forced logout for user ID: $id", null, 'logout', 'user', $id);
    return $changed;
}

function deleteUser($id) {
    global $conn;
    
    // Prevent deleting the last admin
    $checkAdmin = $conn->query("SELECT COUNT(*) as admin_count FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE COALESCE(r.slug, u.role) = 'admin'");
    $adminCount = $checkAdmin->fetch_assoc()['admin_count'];
    
    $user = getUserById($id);
    $effectiveRole = $user['role'] ?? null;
    if (!$effectiveRole && isset($user['role_id'])) {
        $rs = $conn->prepare("SELECT slug FROM roles WHERE id = ?");
        $rs->bind_param("i", $user['role_id']);
        $rs->execute();
        $roleRow = $rs->get_result()->fetch_assoc();
        $rs->close();
        $effectiveRole = $roleRow['slug'] ?? null;
    }
    if ($effectiveRole === 'admin' && $adminCount <= 1) {
        return false;
    }
    
    $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
    $stmt->bind_param("i", $id);
    if (!$stmt->execute()) {
        return false;
    }
    logActivity("Deleted user ID: $id", ['username' => $user['username'] ?? null, 'name' => $user['name'] ?? null], 'delete', 'user', $id);
    return true;
}

function getRoleColor($role)
{
    switch ($role) {
        case 'admin':
            return 'danger';

        case 'accountant':
            return 'info';

        case 'salesman':
            return 'success';

        case 'sales_manager':
            return 'primary';

        case 'inventory_manager':
            return 'warning';

        case 'inventory_supervisor':
            return 'secondary';

        case 'purchasing_supervisor':
            return 'dark';

        case 'operations_manager':
            return 'primary';

        case 'production_manager':
            return 'success';

        case 'production_supervisor':
            return 'warning';

        default:
            return 'secondary';
    }
}

function getAllRoles($include_inactive = false) {
    global $conn;
    $sql = "SELECT id, name, slug, is_active FROM roles" . ($include_inactive ? "" : " WHERE is_active = 1") . " ORDER BY name";
    $res = $conn->query($sql);
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

?>
