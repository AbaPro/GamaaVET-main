<?php
require_once __DIR__ . '/functions.php';

function formulaPasswordStorageAvailable() {
    global $pdo;
    static $available = null;
    if ($available === null) {
        $stmt = $pdo->query("SHOW TABLES LIKE 'manufacturing_formula_password'");
        $available = (bool)$stmt->fetchColumn();
    }
    return $available;
}

function getFormulaPasswordHash() {
    global $pdo;
    static $loaded = false;
    static $hash = null;
    if (!$loaded) {
        if (formulaPasswordStorageAvailable()) {
            $hash = $pdo->query('SELECT password_hash FROM manufacturing_formula_password WHERE id = 1')->fetchColumn() ?: null;
        }
        $loaded = true;
    }
    return $hash;
}

function formulaPasswordVersion() {
    return hash('sha256', getFormulaPasswordHash() ?? 'legacy-formula-password');
}

function unlockFormulas($password) {
    if (!hasPermission('manufacturing.formula.view_all') || !is_string($password)) {
        return false;
    }
    $hash = getFormulaPasswordHash();
    $valid = $hash !== null ? password_verify($password, $hash) : hash_equals('123456', $password);
    if ($valid) {
        $_SESSION['formula_unlocked'] = true;
        $_SESSION['formula_password_version'] = formulaPasswordVersion();
    }
    return $valid;
}

function areFormulasUnlocked() {
    $version = $_SESSION['formula_password_version'] ?? '';
    if (empty($_SESSION['formula_unlocked']) || !is_string($version)
        || !hash_equals(formulaPasswordVersion(), $version)) {
        unset($_SESSION['formula_unlocked'], $_SESSION['formula_password_version']);
        return false;
    }
    return true;
}

// Use the same policy for HTML, JSON, media and generated handoff documents.
function canViewManufacturingFormula() {
    return hasPermission('manufacturing.formula.view_all') && areFormulasUnlocked();
}

function canViewManufacturingTechnicalDetails() {
    return hasPermission('manufacturing.orders.technical_details.view');
}

function canViewManufacturingMaterialNames($source = 'formula') {
    if ($source === 'packaging') {
        return true;
    }
    return hasPermission('manufacturing.component.name.view') && canViewManufacturingFormula();
}

function canViewManufacturingAudit() {
    return hasPermission('manufacturing.audit.view') && canViewManufacturingTechnicalDetails()
        && canViewManufacturingFormula();
}

function canAccessManufacturingStep($step) {
    if (!hasPermission('manufacturing.view_step_' . $step)) return false;
    if (in_array($step, ['sourcing', 'receipt', 'preparation'], true)) {
        return canViewManufacturingTechnicalDetails();
    }
    return !in_array($step, ['quality', 'packaging'], true) || canViewManufacturingTechnicalDetails();
}

function manufacturingCsrfToken() {
    if (empty($_SESSION['manufacturing_csrf'])) $_SESSION['manufacturing_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['manufacturing_csrf'];
}

function manufacturingValidateCsrf() {
    $token = $_POST['manufacturing_csrf'] ?? '';
    if (!is_string($token) || !hash_equals(manufacturingCsrfToken(), $token)) {
        http_response_code(403);
        exit('Invalid request token. Refresh the page and try again.');
    }
}

function manufacturingFormulaSampleUrl($formulaId, $path) {
    return rtrim(BASE_URL, '/') . '/modules/manufacturing/formula_sample.php?id=' . (int)$formulaId
        . '&image=' . hash('sha256', (string)$path);
}

// --- Separate password for Manufacturing > Sourcing & Procurement ---

function sourcingPasswordStorageAvailable() {
    global $pdo;
    $stmt = $pdo->query("SHOW TABLES LIKE 'manufacturing_sourcing_password'");
    return (bool)$stmt->fetchColumn();
}

function getSourcingPasswordHash() {
    global $pdo;
    if (!sourcingPasswordStorageAvailable()) {
        return null;
    }
    return $pdo->query('SELECT password_hash FROM manufacturing_sourcing_password WHERE id = 1')->fetchColumn() ?: null;
}

function sourcingPasswordVersion() {
    return hash('sha256', (string)getSourcingPasswordHash());
}

function setSourcingPassword($password) {
    global $pdo;
    $stmt = $pdo->prepare('INSERT INTO manufacturing_sourcing_password (id, password_hash, updated_by)
        VALUES (1, ?, ?) ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), updated_by = VALUES(updated_by), updated_at = CURRENT_TIMESTAMP');
    $stmt->execute([password_hash($password, PASSWORD_DEFAULT), (int)$_SESSION['user_id']]);
}

function canAccessSourcingList() {
    return ($_SESSION['login_region'] ?? 'factory') === 'factory'
        && hasPermission('manufacturing.view')
        && hasPermission('manufacturing.view_step_sourcing')
        && canViewManufacturingTechnicalDetails();
}

function unlockSourcing($password) {
    if (!canAccessSourcingList() || !is_string($password)) {
        return false;
    }
    $hash = getSourcingPasswordHash();
    if ($hash === null || !password_verify($password, $hash)) {
        return false;
    }
    $_SESSION['sourcing_unlocked'] = true;
    $_SESSION['sourcing_password_version'] = sourcingPasswordVersion();
    return true;
}

function isSourcingUnlocked() {
    $version = $_SESSION['sourcing_password_version'] ?? '';
    if (getSourcingPasswordHash() === null || empty($_SESSION['sourcing_unlocked']) || !is_string($version)
        || !hash_equals(sourcingPasswordVersion(), $version)) {
        unset($_SESSION['sourcing_unlocked'], $_SESSION['sourcing_password_version']);
        return false;
    }
    return true;
}
