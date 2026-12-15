<?php
require_once '../../includes/auth.php';
require_once '../../includes/functions.php';

if (!hasPermission('locations.create')) {
    setAlert('danger', 'You do not have permission to access this page.');
    redirect('../../dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['location_edit_token'] ?? '';
    if (!is_string($token) || $token === '' || !hash_equals($_SESSION['location_edit_token'] ?? '', $token)) {
        http_response_code(403);
        exit('Invalid location request.');
    }
    $name = sanitize($_POST['name']);
    $address = sanitize($_POST['address']);
    $description = sanitize($_POST['description']);
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    if (!isLocationNameAllowedInCurrentChannel($_POST['name'])) {
        setAlert('danger', 'Location unavailable in this channel.');
        redirect('index.php');
    }
    
    // Check if location already exists
    $check_sql = "SELECT id FROM locations WHERE name = ?";
    $check_stmt = $conn->prepare($check_sql);
    $check_stmt->bind_param("s", $name);
    $check_stmt->execute();
    $check_result = $check_stmt->get_result();
    
    if ($check_result->num_rows > 0) {
        setAlert('danger', 'Location with this name already exists.');
        $check_stmt->close();
        redirect('index.php');
    }
    $check_stmt->close();
    
    // Insert new location
    $insert_sql = "INSERT INTO locations (name, address, description, is_active) VALUES (?, ?, ?, ?)";
    $insert_stmt = $conn->prepare($insert_sql);
    $insert_stmt->bind_param("sssi", $name, $address, $description, $is_active);
    
    $conn->begin_transaction();
    try {
        $insert_stmt->execute();
        $location_id = $insert_stmt->insert_id;
        if (!isAdminUser()) {
            $creator = (int)$_SESSION['user_id'];
            $assignment = $conn->prepare('INSERT INTO user_location_assignments (user_id, location_id) VALUES (?, ?)');
            $assignment->bind_param('ii', $creator, $location_id);
            $assignment->execute();
        }
        $conn->commit();
        setAlert('success', 'Location added successfully.');
        logActivity("Added new location: $name (ID: $location_id)");
    } catch (mysqli_sql_exception $error) {
        $conn->rollback();
        error_log($error->getMessage());
        setAlert('danger', 'Error adding location. Try again.');
    }
    $insert_stmt->close();
}

redirect('index.php');
?>
