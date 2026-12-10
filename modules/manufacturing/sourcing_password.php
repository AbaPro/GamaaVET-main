<?php
require_once '../../includes/auth.php';
require_once '../../includes/formula_access.php';

if (!isAdminUser()) {
    setAlert('danger', 'Access denied. Only admins can change the Sourcing & Procurement password.');
    redirect('../../dashboard.php');
}

if (empty($_SESSION['sourcing_password_reset_token'])) {
    $_SESSION['sourcing_password_reset_token'] = bin2hex(random_bytes(32));
}
$storageAvailable = sourcingPasswordStorageAvailable();
$isFirstSet = $storageAvailable && getSourcingPasswordHash() === null;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $password = $_POST['new_password'] ?? '';
    $confirmation = $_POST['confirm_password'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['sourcing_password_reset_token'], $token)) {
        $error = 'Invalid request. Please try again.';
    } elseif (!$storageAvailable) {
        $error = 'Apply migration 20261208_add_sourcing_password.sql before setting the password.';
    } elseif (!is_string($password) || strlen($password) < 6 || strlen($password) > 72) {
        $error = 'Use a password between 6 and 72 bytes.';
    } elseif (!is_string($confirmation) || $password !== $confirmation) {
        $error = 'Passwords do not match.';
    } else {
        try {
            setSourcingPassword($password);
        } catch (Exception $e) {
            error_log('Sourcing password reset failed: ' . $e->getMessage());
            $error = 'Unable to save the Sourcing & Procurement password. Please try again.';
        }
        if ($error === '') {
            unset($_SESSION['sourcing_unlocked'], $_SESSION['sourcing_password_version'], $_SESSION['sourcing_password_reset_token']);
            logActivity(
                $isFirstSet ? 'Set sourcing & procurement password' : 'Reset sourcing & procurement password',
                null,
                'update',
                'sourcing_password',
                1
            );
            setAlert('success', 'Sourcing & Procurement password saved. Use the new password to unlock Sourcing & Procurement.');
            redirect('sourcing_list.php');
        }
    }
}

$page_title = $isFirstSet ? 'Set Sourcing & Procurement Password' : 'Reset Sourcing & Procurement Password';
require_once '../../includes/header.php';
?>
<div class="row justify-content-center mt-4">
    <div class="col-md-6">
        <div class="card">
            <div class="card-header"><h5 class="mb-0"><?= e($page_title); ?></h5></div>
            <div class="card-body">
                <p class="text-muted">
                    This password locks Manufacturing &gt; Sourcing &amp; Procurement only. It is separate from the Formula password.
                    <?php if (!$isFirstSet): ?>Everyone must unlock Sourcing &amp; Procurement again after a reset.<?php endif; ?>
                </p>
                <?php if (!$storageAvailable): ?>
                    <div class="alert alert-warning">Apply migration 20261208_add_sourcing_password.sql before setting the password.</div>
                <?php endif; ?>
                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger"><?= e($error); ?></div>
                <?php endif; ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['sourcing_password_reset_token']); ?>">
                    <div class="mb-3">
                        <label for="new_password" class="form-label">New password</label>
                        <input id="new_password" type="password" name="new_password" class="form-control" minlength="6" maxlength="72" autocomplete="new-password" required>
                    </div>
                    <div class="mb-3">
                        <label for="confirm_password" class="form-label">Confirm new password</label>
                        <input id="confirm_password" type="password" name="confirm_password" class="form-control" minlength="6" maxlength="72" autocomplete="new-password" required>
                    </div>
                    <button type="submit" class="btn btn-primary" <?= !$storageAvailable ? 'disabled' : ''; ?>>Save Password</button>
                    <a href="sourcing_list.php" class="btn btn-outline-secondary">Back to Sourcing &amp; Procurement</a>
                </form>
            </div>
        </div>
    </div>
</div>
<?php require_once '../../includes/footer.php'; ?>
