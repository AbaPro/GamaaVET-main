<?php

function parseLocationAssignmentIds($values) {
    if (!is_array($values)) throw new DomainException('Invalid selection.');
    $ids = [];
    foreach ($values as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new DomainException('Invalid selection.');
        $ids[$id] = $id;
    }
    return array_values($ids);
}

// The caller owns the transaction and locks the user or location being edited.
function replaceLocationAssignments(int $id, array $selectedIds, bool $byLocation = false) {
    global $conn;
    $ownerColumn = $byLocation ? 'location_id' : 'user_id';
    $selectedColumn = $byLocation ? 'user_id' : 'location_id';
    $selectedTable = $byLocation ? 'users' : 'locations';
    $selectedSql = implode(',', $selectedIds);
    if ($selectedIds) {
        $valid = $conn->query("SELECT id FROM $selectedTable WHERE id IN ($selectedSql)");
        if ($valid->num_rows !== count($selectedIds)) {
            throw new DomainException('A selected record no longer exists. Refresh the page and try again.');
        }
    }
    $keep = $selectedIds ? " AND $selectedColumn NOT IN ($selectedSql)" : '';
    $delete = $conn->prepare("DELETE FROM user_location_assignments WHERE $ownerColumn = ?$keep");
    $delete->bind_param('i', $id);
    $delete->execute();
    if ($selectedIds) {
        $insert = $conn->prepare("INSERT INTO user_location_assignments ($ownerColumn, $selectedColumn)
            SELECT ?, id FROM $selectedTable WHERE id IN ($selectedSql)
            ON DUPLICATE KEY UPDATE $ownerColumn = VALUES($ownerColumn)");
        $insert->bind_param('i', $id);
        $insert->execute();
    }
}
