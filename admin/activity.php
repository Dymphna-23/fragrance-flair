<?php
/** CRM workspace for recording customer conversations and managing follow-up tasks. */
declare(strict_types=1);

require_once __DIR__ . '/../backend/includes/bootstrap.php';
$admin = require_admin();
$pdo = db();
$isManager = in_array($admin['role'], ['admin', 'manager'], true);
$adminId = (int) $admin['id'];
$interactionTypes = [
    'call' => 'Phone call',
    'email' => 'Email',
    'whatsapp' => 'WhatsApp',
    'in_person' => 'In person',
    'social_media' => 'Social media',
    'enquiry' => 'Enquiry',
    'other' => 'Other',
];
$followupStatuses = ['pending', 'completed', 'cancelled'];
$message = '';
$error = '';

/** Confirm that a staff member only works with customers in their assigned CRM queue. */
$customerPermissionSql = $isManager
    ? ''
    : " AND (EXISTS (SELECT 1 FROM orders o WHERE o.customer_id=c.id AND o.assigned_to=:order_staff)
        OR EXISTS (SELECT 1 FROM inquiries q WHERE q.customer_id=c.id AND q.assigned_to=:inquiry_staff)
        OR EXISTS (SELECT 1 FROM follow_ups f WHERE f.customer_id=c.id AND f.assigned_to=:followup_staff))";
$customerPermissionParams = $isManager ? [] : [
    'order_staff' => $adminId,
    'inquiry_staff' => $adminId,
    'followup_staff' => $adminId,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'add_interaction') {
            $customerId = filter_var($_POST['customer_id'] ?? null, FILTER_VALIDATE_INT);
            $type = (string) ($_POST['interaction_type'] ?? 'other');
            $subject = trim((string) ($_POST['subject'] ?? ''));
            $details = trim((string) ($_POST['details'] ?? ''));
            $dateRaw = trim((string) ($_POST['occurred_at'] ?? ''));
            $date = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $dateRaw, new DateTimeZone('Africa/Lagos'));
            if ($customerId === false || $customerId < 1 || !isset($interactionTypes[$type])
                || mb_strlen($subject) < 2 || mb_strlen($subject) > 190 || mb_strlen($details) > 10000
                || !$date || $date->format('Y-m-d\\TH:i') !== $dateRaw) {
                throw new InvalidArgumentException('Enter a customer, interaction type, subject, and valid date and time.');
            }

            $customerCheck = $pdo->prepare('SELECT c.id FROM customers c WHERE c.id=:customer_id' . $customerPermissionSql . ' LIMIT 1');
            $customerCheck->execute(['customer_id' => $customerId] + $customerPermissionParams);
            if (!$customerCheck->fetchColumn()) {
                throw new InvalidArgumentException('Choose a customer record available to your CRM role.');
            }

            $save = $pdo->prepare('INSERT INTO interactions (customer_id, admin_user_id, interaction_type, subject, details, occurred_at) VALUES (:customer_id, :admin_id, :type, :subject, :details, :occurred_at)');
            $save->execute([
                'customer_id' => $customerId,
                'admin_id' => $adminId,
                'type' => $type,
                'subject' => $subject,
                'details' => $details !== '' ? $details : null,
                'occurred_at' => $date->format('Y-m-d H:i:s'),
            ]);
            $message = 'Customer interaction recorded.';
        } elseif ($action === 'add_followup') {
            $customerId = filter_var($_POST['customer_id'] ?? null, FILTER_VALIDATE_INT);
            $interactionRaw = trim((string) ($_POST['interaction_id'] ?? ''));
            $interactionId = $interactionRaw === '' ? null : filter_var($interactionRaw, FILTER_VALIDATE_INT);
            $title = trim((string) ($_POST['title'] ?? ''));
            $details = trim((string) ($_POST['details'] ?? ''));
            $dateRaw = trim((string) ($_POST['due_at'] ?? ''));
            $due = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $dateRaw, new DateTimeZone('Africa/Lagos'));
            $assignedRaw = trim((string) ($_POST['assigned_to'] ?? (string) $adminId));
            $assignedId = $isManager ? ($assignedRaw === '' ? null : filter_var($assignedRaw, FILTER_VALIDATE_INT)) : $adminId;

            if ($customerId === false || $customerId < 1 || mb_strlen($title) < 2 || mb_strlen($title) > 190
                || mb_strlen($details) > 10000 || !$due || $due->format('Y-m-d\\TH:i') !== $dateRaw
                || ($interactionRaw !== '' && ($interactionId === false || $interactionId < 1))
                || ($isManager && $assignedRaw !== '' && ($assignedId === false || $assignedId < 1))) {
                throw new InvalidArgumentException('Enter a customer, follow-up title, valid due date and time, and a valid assignee.');
            }

            $customerCheck = $pdo->prepare('SELECT c.id FROM customers c WHERE c.id=:customer_id' . $customerPermissionSql . ' LIMIT 1');
            $customerCheck->execute(['customer_id' => $customerId] + $customerPermissionParams);
            if (!$customerCheck->fetchColumn()) {
                throw new InvalidArgumentException('Choose a customer record available to your CRM role.');
            }
            if ($interactionId !== null) {
                $interactionCheck = $pdo->prepare('SELECT id FROM interactions WHERE id=:interaction_id AND customer_id=:customer_id LIMIT 1');
                $interactionCheck->execute(['interaction_id' => $interactionId, 'customer_id' => $customerId]);
                if (!$interactionCheck->fetchColumn()) {
                    throw new InvalidArgumentException('The selected conversation does not belong to this customer.');
                }
            }
            if ($assignedId !== null) {
                $assigneeCheck = $pdo->prepare('SELECT id FROM admin_users WHERE id=:id AND is_active=1 LIMIT 1');
                $assigneeCheck->execute(['id' => $assignedId]);
                if (!$assigneeCheck->fetchColumn()) {
                    throw new InvalidArgumentException('Choose an active CRM user for this follow-up.');
                }
            }

            $save = $pdo->prepare('INSERT INTO follow_ups (customer_id, interaction_id, assigned_to, title, details, due_at, status, created_by) VALUES (:customer_id, :interaction_id, :assigned_to, :title, :details, :due_at, \'pending\', :created_by)');
            $save->execute([
                'customer_id' => $customerId,
                'interaction_id' => $interactionId,
                'assigned_to' => $assignedId,
                'title' => $title,
                'details' => $details !== '' ? $details : null,
                'due_at' => $due->format('Y-m-d H:i:s'),
                'created_by' => $adminId,
            ]);
            $message = 'Follow-up scheduled.';
        } elseif ($action === 'update_followup') {
            $followupId = filter_var($_POST['followup_id'] ?? null, FILTER_VALIDATE_INT);
            $status = (string) ($_POST['status'] ?? '');
            if ($followupId === false || $followupId < 1 || !in_array($status, $followupStatuses, true)) {
                throw new InvalidArgumentException('Choose a valid follow-up and status.');
            }

            $existing = $pdo->prepare('SELECT id FROM follow_ups WHERE id=:id' . ($isManager ? '' : ' AND assigned_to=:staff_id') . ' LIMIT 1');
            $existingParams = ['id' => $followupId];
            if (!$isManager) $existingParams['staff_id'] = $adminId;
            $existing->execute($existingParams);
            if (!$existing->fetchColumn()) {
                throw new InvalidArgumentException('That follow-up is unavailable to your CRM role.');
            }

            if ($isManager) {
                $assignedRaw = trim((string) ($_POST['assigned_to'] ?? ''));
                $assignedId = $assignedRaw === '' ? null : filter_var($assignedRaw, FILTER_VALIDATE_INT);
                if ($assignedRaw !== '' && ($assignedId === false || $assignedId < 1)) {
                    throw new InvalidArgumentException('Choose an active CRM user or leave the follow-up unassigned.');
                }
                if ($assignedId !== null) {
                    $assigneeCheck = $pdo->prepare('SELECT id FROM admin_users WHERE id=:id AND is_active=1 LIMIT 1');
                    $assigneeCheck->execute(['id' => $assignedId]);
                    if (!$assigneeCheck->fetchColumn()) throw new InvalidArgumentException('Choose an active CRM user.');
                }
                $save = $pdo->prepare('UPDATE follow_ups SET status=:status, completed_at=:completed_at, assigned_to=:assigned_to WHERE id=:id');
                $save->execute([
                    'status' => $status,
                    'completed_at' => $status === 'completed' ? date('Y-m-d H:i:s') : null,
                    'assigned_to' => $assignedId,
                    'id' => $followupId,
                ]);
            } else {
                $save = $pdo->prepare('UPDATE follow_ups SET status=:status, completed_at=:completed_at WHERE id=:id AND assigned_to=:staff_id');
                $save->execute([
                    'status' => $status,
                    'completed_at' => $status === 'completed' ? date('Y-m-d H:i:s') : null,
                    'id' => $followupId,
                    'staff_id' => $adminId,
                ]);
            }
            $message = 'Follow-up status updated.';
        } else {
            throw new InvalidArgumentException('Unknown activity action.');
        }
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        $error = 'The CRM could not save this activity. Refresh and try again.';
        error_log('Fragrance Flair activity save failed: ' . $exception->getMessage());
    }
}

// Customer options use the same assignment scope as interaction and follow-up actions.
$customerQuery = $pdo->prepare('SELECT c.id, c.first_name, c.last_name, c.phone FROM customers c WHERE 1=1' . $customerPermissionSql . ' ORDER BY c.last_name, c.first_name LIMIT 500');
$customerQuery->execute($customerPermissionParams);
$customers = $customerQuery->fetchAll();
$staffUsers = $pdo->query('SELECT id, display_name, role FROM admin_users WHERE is_active=1 ORDER BY FIELD(role, \'admin\', \'manager\', \'staff\'), display_name')->fetchAll();

// Recent interactions are read-only history; staff see only activity for their assigned customer work.
$interactionWhere = $isManager ? '' : ' WHERE i.customer_id IN (SELECT c.id FROM customers c WHERE 1=1' . $customerPermissionSql . ')';
$interactionParams = $isManager ? [] : $customerPermissionParams;
$interactionQuery = $pdo->prepare('SELECT i.id, i.interaction_type, i.subject, i.details, i.occurred_at, c.first_name, c.last_name, u.display_name AS logged_by FROM interactions i INNER JOIN customers c ON c.id=i.customer_id LEFT JOIN admin_users u ON u.id=i.admin_user_id' . $interactionWhere . ' ORDER BY i.occurred_at DESC, i.id DESC LIMIT 50');
$interactionQuery->execute($interactionParams);
$interactions = $interactionQuery->fetchAll();

// Staff see only their assigned reminders; managers can balance and reassign any reminder.
$followupQuery = $pdo->prepare('SELECT f.id, f.customer_id, f.interaction_id, f.title, f.details, f.due_at, f.status, f.completed_at, f.assigned_to, c.first_name, c.last_name, u.display_name AS assigned_name FROM follow_ups f INNER JOIN customers c ON c.id=f.customer_id LEFT JOIN admin_users u ON u.id=f.assigned_to' . ($isManager ? '' : ' WHERE f.assigned_to=:staff_id') . ' ORDER BY CASE WHEN f.status=\'pending\' AND f.due_at < NOW() THEN 0 WHEN f.status=\'pending\' THEN 1 ELSE 2 END, f.due_at ASC LIMIT 60');
$followupQuery->execute($isManager ? [] : ['staff_id' => $adminId]);
$followups = $followupQuery->fetchAll();

$linkedInteractions = [];
if ($isManager) {
    $linkedInteractions = $pdo->query('SELECT i.id, i.customer_id, i.subject, i.occurred_at, c.first_name, c.last_name FROM interactions i INNER JOIN customers c ON c.id=i.customer_id ORDER BY i.occurred_at DESC LIMIT 300')->fetchAll();
} elseif ($customers) {
    $ids = array_map(static fn(array $customer): int => (int) $customer['id'], $customers);
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $linked = $pdo->prepare("SELECT i.id, i.customer_id, i.subject, i.occurred_at, c.first_name, c.last_name FROM interactions i INNER JOIN customers c ON c.id=i.customer_id WHERE i.customer_id IN ($marks) ORDER BY i.occurred_at DESC LIMIT 300");
    $linked->execute($ids);
    $linkedInteractions = $linked->fetchAll();
}

// Keep validation feedback and controls understandable on the small shared CRM screens.
$defaultOccurredAt = date('Y-m-d\\TH:i');
$defaultDueAt = date('Y-m-d\\TH:i', time() + 86400);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Customer Activity | Fragrance Flair CRM</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link rel="stylesheet" href="assets/admin.css">
</head>
<body class="admin-dashboard-page">
  <!-- The activity workspace follows the existing role-aware CRM sidebar. -->
  <?php require __DIR__ . '/partials/sidebar.php'; ?>
  <main class="container-fluid px-lg-5 py-4">
    <header class="mb-4"><p class="admin-kicker mb-1">CUSTOMER RELATIONSHIP MANAGEMENT</p><h1 class="h2 mb-1">Customer activity</h1><p class="text-secondary mb-0">Log conversations, plan the next contact, and keep follow-up status visible.</p></header>
    <?php if ($message): ?><div class="alert alert-success" role="status"><?= h($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif; ?>

    <!-- Separate forms keep recorded conversations distinct from future tasks. -->
    <div class="row g-4 mb-4">
      <section class="col-12 col-xl-6" aria-labelledby="interaction-form-title"><div class="card h-100"><div class="card-body p-4">
        <h2 class="h5 mb-3" id="interaction-form-title">Log an interaction</h2>
        <?php if ($customers): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add_interaction">
          <div class="row g-3"><div class="col-12"><label class="form-label" for="interaction-customer">Customer</label><select class="form-select" id="interaction-customer" name="customer_id" required><option value="">Choose a customer</option><?php foreach ($customers as $customer): ?><option value="<?= (int) $customer['id'] ?>"><?= h($customer['first_name'] . ' ' . $customer['last_name'] . ' · ' . $customer['phone']) ?></option><?php endforeach; ?></select></div>
          <div class="col-sm-6"><label class="form-label" for="interaction-type">Contact method</label><select class="form-select" id="interaction-type" name="interaction_type" required><?php foreach ($interactionTypes as $type => $label): ?><option value="<?= h($type) ?>"><?= h($label) ?></option><?php endforeach; ?></select></div>
          <div class="col-sm-6"><label class="form-label" for="interaction-occurred">Date and time</label><input class="form-control" id="interaction-occurred" name="occurred_at" type="datetime-local" value="<?= h($defaultOccurredAt) ?>" required></div>
          <div class="col-12"><label class="form-label" for="interaction-subject">Subject</label><input class="form-control" id="interaction-subject" name="subject" maxlength="190" required placeholder="e.g. Asked about a fragrance"></div>
          <div class="col-12"><label class="form-label" for="interaction-details">Conversation notes <span class="text-secondary">(optional)</span></label><textarea class="form-control" id="interaction-details" name="details" rows="3" maxlength="10000"></textarea></div>
          <div class="col-12"><button class="btn btn-dark" type="submit">Save interaction</button></div></div>
        </form><?php else: ?><p class="text-secondary mb-0">No customer records are available to this account yet.</p><?php endif; ?>
      </div></div></section>

      <section class="col-12 col-xl-6" aria-labelledby="followup-form-title"><div class="card h-100"><div class="card-body p-4">
        <h2 class="h5 mb-3" id="followup-form-title">Schedule a follow-up</h2>
        <?php if ($customers): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add_followup">
          <div class="row g-3"><div class="col-12"><label class="form-label" for="followup-customer">Customer</label><select class="form-select" id="followup-customer" name="customer_id" required><option value="">Choose a customer</option><?php foreach ($customers as $customer): ?><option value="<?= (int) $customer['id'] ?>"><?= h($customer['first_name'] . ' ' . $customer['last_name'] . ' · ' . $customer['phone']) ?></option><?php endforeach; ?></select></div>
          <div class="col-sm-6"><label class="form-label" for="followup-due">Due date and time</label><input class="form-control" id="followup-due" name="due_at" type="datetime-local" value="<?= h($defaultDueAt) ?>" required></div>
          <?php if ($isManager): ?><div class="col-sm-6"><label class="form-label" for="followup-assignee">Assign to</label><select class="form-select" id="followup-assignee" name="assigned_to"><option value="<?= $adminId ?>">Me — <?= h($admin['name']) ?></option><?php foreach ($staffUsers as $person): if ((int) $person['id'] === $adminId) continue; ?><option value="<?= (int) $person['id'] ?>"><?= h($person['display_name'] . ' · ' . ucfirst($person['role'])) ?></option><?php endforeach; ?><option value="">Unassigned</option></select></div><?php endif; ?>
          <div class="col-12"><label class="form-label" for="followup-title">Follow-up task</label><input class="form-control" id="followup-title" name="title" maxlength="190" required placeholder="e.g. Check whether the customer wants a sample"></div>
          <div class="col-12"><label class="form-label" for="followup-details">Notes <span class="text-secondary">(optional)</span></label><textarea class="form-control" id="followup-details" name="details" rows="2" maxlength="10000"></textarea></div>
          <div class="col-12"><label class="form-label" for="followup-interaction">Related conversation <span class="text-secondary">(optional)</span></label><select class="form-select" id="followup-interaction" name="interaction_id"><option value="">No linked conversation</option><?php foreach ($linkedInteractions as $interaction): ?><option value="<?= (int) $interaction['id'] ?>"><?= h($interaction['first_name'] . ' ' . $interaction['last_name'] . ' · ' . $interaction['subject'] . ' · ' . $interaction['occurred_at']) ?></option><?php endforeach; ?></select></div>
          <div class="col-12"><button class="btn btn-dark" type="submit">Create follow-up</button></div></div>
        </form><?php else: ?><p class="text-secondary mb-0">No customer records are available to this account yet.</p><?php endif; ?>
      </div></div></section>
    </div>

    <!-- Tables make past conversations and pending actions easy to scan. -->
    <div class="row g-4">
      <section class="col-12 col-xl-7" aria-labelledby="interactions-title"><div class="card"><div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between gap-2 mb-3"><h2 class="h5 mb-0" id="interactions-title">Recent interactions</h2><span class="small text-secondary">Latest <?= count($interactions) ?></span></div>
        <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Customer</th><th>Contact</th><th>Summary</th><th>Date</th><th>Logged by</th></tr></thead><tbody>
        <?php foreach ($interactions as $interaction): ?><tr><td><?= h($interaction['first_name'] . ' ' . $interaction['last_name']) ?></td><td><?= h($interactionTypes[$interaction['interaction_type']] ?? 'Other') ?></td><td><strong><?= h($interaction['subject']) ?></strong><?php if ($interaction['details']): ?><div class="small text-secondary"><?= nl2br(h($interaction['details'])) ?></div><?php endif; ?></td><td class="text-nowrap"><?= h($interaction['occurred_at']) ?></td><td><?= h($interaction['logged_by'] ?: 'Former user') ?></td></tr><?php endforeach; ?>
        <?php if (!$interactions): ?><tr><td colspan="5" class="text-center text-secondary py-4">No conversations logged yet.</td></tr><?php endif; ?>
        </tbody></table></div>
      </div></div></section>

      <section class="col-12 col-xl-5" aria-labelledby="followups-title"><div class="card"><div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between gap-2 mb-3"><h2 class="h5 mb-0" id="followups-title">Follow-ups</h2><span class="small text-secondary"><?= count($followups) ?> shown</span></div>
        <div class="d-grid gap-3">
        <?php foreach ($followups as $followup): $overdue = $followup['status'] === 'pending' && strtotime((string) $followup['due_at']) < time(); ?>
          <article class="border rounded-3 p-3"><div class="d-flex justify-content-between gap-2"><div><strong><?= h($followup['title']) ?></strong><div class="small text-secondary"><?= h($followup['first_name'] . ' ' . $followup['last_name']) ?></div></div><span class="badge <?= $overdue ? 'text-bg-danger' : ($followup['status'] === 'completed' ? 'text-bg-success' : ($followup['status'] === 'cancelled' ? 'text-bg-secondary' : 'text-bg-light')) ?>"><?= $overdue ? 'Overdue' : h(ucfirst($followup['status'])) ?></span></div>
            <p class="small mt-2 mb-2">Due <?= h($followup['due_at']) ?><?php if ($isManager): ?> · Assigned to <?= h($followup['assigned_name'] ?: 'No one') ?><?php endif; ?></p><?php if ($followup['details']): ?><p class="small text-secondary mb-2"><?= nl2br(h($followup['details'])) ?></p><?php endif; ?>
            <form method="post" class="row g-2 align-items-end"><?= csrf_field() ?><input type="hidden" name="action" value="update_followup"><input type="hidden" name="followup_id" value="<?= (int) $followup['id'] ?>">
              <div class="col"><label class="visually-hidden" for="followup-status-<?= (int) $followup['id'] ?>">Status</label><select class="form-select form-select-sm" id="followup-status-<?= (int) $followup['id'] ?>" name="status"><?php foreach ($followupStatuses as $status): ?><option value="<?= h($status) ?>" <?= $followup['status'] === $status ? 'selected' : '' ?>><?= h(ucfirst($status)) ?></option><?php endforeach; ?></select></div>
              <?php if ($isManager): ?><div class="col"><label class="visually-hidden" for="followup-owner-<?= (int) $followup['id'] ?>">Assignee</label><select class="form-select form-select-sm" id="followup-owner-<?= (int) $followup['id'] ?>" name="assigned_to"><option value="">Unassigned</option><?php foreach ($staffUsers as $person): ?><option value="<?= (int) $person['id'] ?>" <?= (int) ($followup['assigned_to'] ?? 0) === (int) $person['id'] ? 'selected' : '' ?>><?= h($person['display_name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
              <div class="col-auto"><button class="btn btn-sm btn-outline-dark" type="submit">Update</button></div>
            </form>
          </article>
        <?php endforeach; ?>
        <?php if (!$followups): ?><p class="text-center text-secondary py-4 mb-0">No follow-ups are scheduled.</p><?php endif; ?>
        </div>
      </div></div></section>
    </div>
  </main>
</div>
</body>
</html>
