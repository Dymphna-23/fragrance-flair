<?php
/** Shared least-open-work assignment helpers for staff order and enquiry queues. */
declare(strict_types=1);

function lock_active_staff(PDO $pdo): array
{
    $rows = $pdo->query("SELECT id FROM admin_users WHERE role='staff' AND is_active=1 ORDER BY id FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
    return array_map('intval', $rows);
}

function workload_counts(PDO $pdo, array $staffIds, string $kind): array
{
    $counts = array_fill_keys($staffIds, 0);
    if (!$staffIds) return $counts;
    if ($kind === 'orders') {
        $statement = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE assigned_to=:staff_id AND order_status NOT IN ('delivered','cancelled')");
    } else {
        $statement = $pdo->prepare("SELECT COUNT(*) FROM inquiries WHERE assigned_to=:staff_id AND status IN ('new','in_progress')");
    }
    foreach ($staffIds as $staffId) {
        $statement->execute(['staff_id' => $staffId]);
        $counts[$staffId] = (int) $statement->fetchColumn();
    }
    return $counts;
}

function least_loaded_staff(array $counts): ?int
{
    if (!$counts) return null;
    asort($counts, SORT_NUMERIC);
    return (int) array_key_first($counts);
}

function choose_staff_for_new_order(PDO $pdo): ?int
{
    $staffIds = lock_active_staff($pdo);
    return least_loaded_staff(workload_counts($pdo, $staffIds, 'orders'));
}

function choose_staff_for_new_inquiry(PDO $pdo): ?int
{
    $staffIds = lock_active_staff($pdo);
    return least_loaded_staff(workload_counts($pdo, $staffIds, 'inquiries'));
}

function balance_unassigned_orders(PDO $pdo, int $assignedBy): int
{
    $staffIds = lock_active_staff($pdo);
    if (!$staffIds) return 0;
    $counts = workload_counts($pdo, $staffIds, 'orders');
    $unassigned = $pdo->query("SELECT id FROM orders WHERE assigned_to IS NULL AND order_status NOT IN ('delivered','cancelled') ORDER BY created_at,id FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
    $update = $pdo->prepare('UPDATE orders SET assigned_to=:staff_id, assigned_by=:assigned_by, assigned_at=NOW() WHERE id=:id AND assigned_to IS NULL');
    foreach ($unassigned as $id) {
        $staffId = least_loaded_staff($counts);
        if ($staffId === null) break;
        $update->execute(['staff_id' => $staffId, 'assigned_by' => $assignedBy, 'id' => $id]);
        if ($update->rowCount() > 0) $counts[$staffId]++;
    }
    return count($unassigned);
}

function balance_unassigned_inquiries(PDO $pdo, int $assignedBy): int
{
    $staffIds = lock_active_staff($pdo);
    if (!$staffIds) return 0;
    $counts = workload_counts($pdo, $staffIds, 'inquiries');
    $unassigned = $pdo->query("SELECT id FROM inquiries WHERE assigned_to IS NULL AND status IN ('new','in_progress') ORDER BY received_at,id FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
    $update = $pdo->prepare('UPDATE inquiries SET assigned_to=:staff_id, assigned_by=:assigned_by, assigned_at=NOW() WHERE id=:id AND assigned_to IS NULL');
    foreach ($unassigned as $id) {
        $staffId = least_loaded_staff($counts);
        if ($staffId === null) break;
        $update->execute(['staff_id' => $staffId, 'assigned_by' => $assignedBy, 'id' => $id]);
        if ($update->rowCount() > 0) $counts[$staffId]++;
    }
    return count($unassigned);
}
