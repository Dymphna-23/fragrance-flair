<?php
/** CRM enquiry inbox with conversation history, outbound email replies, private notes, and ownership checks. */
declare(strict_types=1);
require_once __DIR__ . '/../backend/includes/bootstrap.php';
require_once __DIR__ . '/../backend/includes/team_assignments.php';
require_once __DIR__ . '/../backend/includes/inquiry_messaging.php';

$user = require_admin();
$isManager = in_array($user['role'], ['admin', 'manager'], true);
$pdo = db();
$message = '';
$error = '';
$validStatuses = ['new', 'in_progress', 'converted', 'closed'];
$emailAvailable = false;
try { $emailAvailable = !empty(ff_config()['brevo']['enabled']); } catch (Throwable) {}

// Keep the existing admin-only distribution and reassignment actions.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_valid_csrf();
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'balance' && $isManager) {
            $pdo->beginTransaction();
            $count = balance_unassigned_inquiries($pdo, (int) $user['id']);
            $pdo->commit();
            $message = "$count unassigned enquiry/complaint record(s) distributed across active staff.";
        } elseif ($action === 'reassign' && $isManager) {
            $id = filter_var($_POST['inquiry_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
            $staffId = filter_var($_POST['staff_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
            $check = $pdo->prepare("SELECT id FROM admin_users WHERE id=:id AND role='staff' AND is_active=1");
            $check->execute(['id' => $staffId]);
            if (!$check->fetchColumn() || $id < 1) throw new InvalidArgumentException('Choose an active staff account and enquiry.');
            $update = $pdo->prepare('UPDATE inquiries SET assigned_to=:staff,assigned_by=:by,assigned_at=NOW() WHERE id=:id');
            $update->execute(['staff' => $staffId, 'by' => $user['id'], 'id' => $id]);
            $message = 'Enquiry reassigned.';
        } else {
            throw new InvalidArgumentException('This enquiry action is not available here.');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'The enquiry action could not be completed.';
        if (!$exception instanceof InvalidArgumentException) error_log('Enquiry CRM page action failed: ' . $exception->getMessage());
    }
}

$staff = $isManager ? $pdo->query("SELECT id,display_name FROM admin_users WHERE role='staff' AND is_active=1 ORDER BY display_name")->fetchAll() : [];
$sql = 'SELECT i.*,u.display_name AS staff_name FROM inquiries i LEFT JOIN admin_users u ON u.id=i.assigned_to';
if (!$isManager) $sql .= ' WHERE i.assigned_to=:staff';
$sql .= ' ORDER BY FIELD(i.status,"new","in_progress","converted","closed"),i.received_at DESC LIMIT 300';
$query = $pdo->prepare($sql);
$query->execute($isManager ? [] : ['staff' => $user['id']]);
$items = $query->fetchAll();
$ids = array_map(static fn(array $item): int => (int) $item['id'], $items);
$byInquiry = [];
$auditByMessage = [];
if ($ids) {
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $notes = $pdo->prepare("SELECT r.id,r.inquiry_id,r.admin_user_id,r.response_message,r.created_at,u.display_name FROM inquiry_responses r LEFT JOIN admin_users u ON u.id=r.admin_user_id WHERE r.inquiry_id IN ($placeholders) ORDER BY r.created_at,r.id");
    $notes->execute($ids);
    foreach ($notes->fetchAll() as $row) $byInquiry[(int) $row['inquiry_id']][] = ['kind' => 'note', 'id' => (int) $row['id'], 'staff' => $row['display_name'] ?: 'Former staff', 'role' => 'CRM note', 'channel' => 'Manual note', 'body' => $row['response_message'], 'created_at' => $row['created_at'], 'status' => 'Internal only'];
    $emails = $pdo->prepare("SELECT m.id,m.inquiry_id,m.admin_user_id,m.sender_role,m.message_body,m.delivery_status,m.failure_code,m.provider_message_id,m.idempotency_key,m.created_at,u.display_name FROM inquiry_messages m LEFT JOIN admin_users u ON u.id=m.admin_user_id WHERE m.inquiry_id IN ($placeholders) ORDER BY m.created_at,m.id");
    $emails->execute($ids);
    $emailRows = $emails->fetchAll();
    $messageIds = array_map(static fn(array $row): int => (int) $row['id'], $emailRows);
    if ($messageIds) {
        $auditMarks = implode(',', array_fill(0, count($messageIds), '?'));
        $audit = $pdo->prepare("SELECT a.inquiry_message_id,a.action,a.provider_message_id,a.verification_note,a.created_at,u.display_name FROM inquiry_message_audit a LEFT JOIN admin_users u ON u.id=a.admin_user_id WHERE a.inquiry_message_id IN ($auditMarks) ORDER BY a.created_at,a.id");
        $audit->execute($messageIds);
        foreach ($audit->fetchAll() as $row) $auditByMessage[(int)$row['inquiry_message_id']][] = $row;
    }
    foreach ($emailRows as $row) {
        $displayStatus = match ($row['delivery_status']) {
            'accepted' => 'Accepted by Brevo; delivery not confirmed',
            'delivered' => 'Delivered',
            'failed' => 'Failed',
            'unknown', 'pending' => 'Outcome unknown; reconcile before retry',
            default => 'Unconfirmed',
        };
        $byInquiry[(int) $row['inquiry_id']][] = ['kind' => 'email', 'id' => (int) $row['id'], 'staff' => $row['display_name'] ?: 'Former staff', 'role' => ucfirst((string) $row['sender_role']), 'channel' => 'Email', 'body' => $row['message_body'], 'created_at' => $row['created_at'], 'status' => $displayStatus, 'reference' => $row['provider_message_id'], 'request_key' => in_array($row['delivery_status'], ['pending','unknown'], true) ? $row['idempotency_key'] : null, 'audit' => $auditByMessage[(int)$row['id']] ?? []];
    }
}
foreach ($byInquiry as &$timeline) usort($timeline, static fn(array $a, array $b): int => [$a['created_at'], $a['id']] <=> [$b['created_at'], $b['id']]);
unset($timeline);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?=$isManager ? 'Enquiry Inbox' : 'My Enquiries'?> | Fragrance Flair CRM</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link rel="stylesheet" href="assets/admin.css">
  <style>
    .enquiry-conversation{display:grid;gap:.75rem;margin:1.25rem 0}.enquiry-message{max-width:88%;padding:1rem 1.1rem;border-radius:1rem;background:#f5f1f7;border:1px solid #e8dced}.enquiry-message.is-customer{margin-right:auto;background:#f5f6f8;border-color:#e1e3e8}.enquiry-message.is-staff{margin-left:auto;background:#f4ebf6;border-color:#e6d3eb}.enquiry-message.is-note{margin-left:auto;border-style:dashed;background:#fffaf0;border-color:#e7d9b4}.enquiry-message-head{display:flex;flex-wrap:wrap;gap:.4rem .75rem;align-items:center;margin-bottom:.5rem;color:#63576a;font-size:.9rem}.enquiry-message-body{white-space:pre-wrap;overflow-wrap:anywhere;margin:0}.enquiry-compose{border-top:1px solid #e7dce9;padding-top:1rem}.enquiry-feedback{min-height:1.5rem}.enquiry-status-form{max-width:22rem}.enquiry-provider-note{font-size:.9rem;color:#6c6471}.enquiry-actions{display:flex;flex-wrap:wrap;gap:.5rem}
    @media(max-width:575.98px){.enquiry-message{max-width:100%}.enquiry-compose .btn{width:100%}.enquiry-status-form{max-width:none}}
  </style>
</head>
<body class="admin-dashboard-page">
<?php require __DIR__ . '/partials/sidebar.php'; ?>
<main class="container-fluid px-lg-5 py-4">
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div><p class="admin-kicker mb-1">CUSTOMER SUPPORT</p><h1 class="h2 mb-1"><?=$isManager ? 'Enquiries & complaints' : 'My enquiries'?></h1><p class="text-secondary mb-0">Reply by email to send a customer-visible message. Manual notes stay inside the CRM.</p></div>
    <?php if ($isManager): ?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="balance"><button class="btn btn-dark">Balance unassigned</button></form><?php endif; ?>
  </div>
  <?php if ($message): ?><div class="alert alert-success"><?=h($message)?></div><?php endif; ?>
  <?php if ($error): ?><div class="alert alert-danger"><?=h($error)?></div><?php endif; ?>
  <?php foreach ($items as $item): $id=(int)$item['id']; ?>
  <article class="card mb-3" id="enquiry-<?=$id?>"><div class="card-body p-4">
    <div class="d-flex flex-wrap justify-content-between gap-3">
      <div><span class="badge text-bg-light"><?=h(ucwords(str_replace('_',' ',$item['status'])))?></span><h2 class="h5 mt-2 mb-1"><?=h($item['topic'] ?: 'Customer enquiry')?></h2><div><strong><?=h($item['name'])?></strong> · <?=h($item['email'] ?? '')?> · <?=h($item['phone'] ?? '')?></div><div class="small text-secondary">Reference FF-ENQ-<?=str_pad((string)$id,6,'0',STR_PAD_LEFT)?> · Received <?=h($item['received_at'])?> · Assigned to <?=h($item['staff_name'] ?? 'Nobody')?></div></div>
      <?php if ($isManager): ?><form method="post" class="d-flex align-items-start gap-2"><?=csrf_field()?><input type="hidden" name="action" value="reassign"><input type="hidden" name="inquiry_id" value="<?=$id?>"><select class="form-select form-select-sm" name="staff_id" required aria-label="Reassign enquiry"><option value="">Reassign to</option><?php foreach ($staff as $person): ?><option value="<?=(int)$person['id']?>" <?=(int)$item['assigned_to']===(int)$person['id']?'selected':''?>><?=h($person['display_name'])?></option><?php endforeach; ?></select><button class="btn btn-sm btn-outline-dark">Move</button></form><?php endif; ?>
    </div>
    <div class="enquiry-conversation" aria-label="Conversation for enquiry FF-ENQ-<?=str_pad((string)$id,6,'0',STR_PAD_LEFT)?>">
      <article class="enquiry-message is-customer"><div class="enquiry-message-head"><strong><?=h($item['name'])?></strong><span>Customer · Website</span><time><?=h($item['received_at'])?></time></div><p class="enquiry-message-body"><?=h($item['message'])?></p></article>
      <?php foreach (($byInquiry[$id] ?? []) as $entry): ?><article class="enquiry-message <?=$entry['kind']==='note'?'is-note':'is-staff'?>"><div class="enquiry-message-head"><strong><?=h($entry['staff'])?></strong><span><?=h($entry['role'])?> · <?=h($entry['channel'])?></span><time><?=h($entry['created_at'])?></time><span class="badge text-bg-light"><?=h($entry['status'])?></span><?php if (!empty($entry['reference'])): ?><span class="small">Provider ref: <?=h($entry['reference'])?></span><?php endif; ?><?php if (!empty($entry['request_key'])): ?><span class="small">Reconciliation key: <?=h($entry['request_key'])?></span><?php endif; ?></div><p class="enquiry-message-body"><?=h($entry['body'])?></p>
        <?php foreach ($entry['audit'] ?? [] as $audit): ?><p class="small mt-2 mb-0"><strong>Reconciled by <?=h($audit['display_name'] ?: 'Former manager')?></strong> · <?=h($audit['created_at'])?> · <?=h($audit['action']==='confirmed_accepted'?'Confirmed accepted':'Confirmed not accepted')?><?php if (!empty($audit['provider_message_id'])): ?> · Provider ref <?=h($audit['provider_message_id'])?><?php endif; ?><br><?=h($audit['verification_note'])?></p><?php endforeach; ?>
        <?php if ($isManager && !empty($entry['request_key'])): ?><form class="enquiry-reconcile mt-3" data-enquiry-reconcile><?=csrf_field()?><input type="hidden" name="action" value="reconcile_email"><input type="hidden" name="message_id" value="<?=$entry['id']?>"><label class="form-label">After checking Brevo activity, record the verified outcome</label><select class="form-select mb-2" name="decision" required><option value="">Choose verified outcome</option><option value="accepted">Brevo accepted the email</option><option value="failed">Brevo did not accept the email</option></select><input class="form-control mb-2" name="provider_message_id" maxlength="190" placeholder="Brevo message reference (required if accepted)"><textarea class="form-control mb-2" name="verification_note" rows="2" maxlength="2000" minlength="10" required placeholder="Record how you verified the outcome (at least 10 characters)"></textarea><button class="btn btn-sm btn-outline-dark" type="submit">Save reconciliation</button><span class="small text-secondary ms-2" data-reconcile-feedback role="status"></span></form><?php endif; ?>
      </article><?php endforeach; ?>
    </div>
    <div class="row g-3 align-items-end">
      <div class="col-12 col-xl-8"><form class="enquiry-compose" data-enquiry-compose data-enquiry-id="<?=$id?>"><?=csrf_field()?><input type="hidden" name="inquiry_id" value="<?=$id?>"><input type="hidden" name="idempotency_key"><label class="form-label" for="message-<?=$id?>">Reply or internal note</label><select class="form-select mb-2" name="channel" aria-label="Reply channel"><option value="email" <?=$emailAvailable?'':'disabled'?>>Email<?=$emailAvailable?'':' (unavailable: configure Brevo)'?></option><option value="manual_note" <?=$emailAvailable?'':'selected'?>>Manual note — internal only</option><option value="whatsapp" disabled>WhatsApp — not configured</option></select><textarea class="form-control" id="message-<?=$id?>" name="message" rows="3" maxlength="5000" required placeholder="Write your reply or note"></textarea><p class="enquiry-provider-note mt-2 mb-2" data-channel-hint>Email replies are sent to the address saved on this enquiry. A reply is recorded in the customer conversation only after Brevo accepts it.</p><p class="enquiry-feedback text-secondary mb-2" data-enquiry-feedback role="status" aria-live="polite"></p><button class="btn btn-dark" type="submit">Save note</button></form></div>
      <div class="col-12 col-xl-4"><form class="enquiry-status-form" data-enquiry-status><?=csrf_field()?><input type="hidden" name="inquiry_id" value="<?=$id?>"><input type="hidden" name="action" value="update_status"><label class="form-label" for="status-<?=$id?>">Enquiry status</label><select class="form-select mb-2" id="status-<?=$id?>" name="status"><?php foreach ($validStatuses as $status): ?><option value="<?=h($status)?>" <?=$item['status']===$status?'selected':''?>><?=h(ucwords(str_replace('_',' ',$status)))?></option><?php endforeach; ?></select><button class="btn btn-outline-dark" type="submit">Update status</button></form></div>
    </div>
  </div></article>
  <?php endforeach; ?>
  <?php if (!$items): ?><div class="card"><div class="card-body text-center text-secondary py-5">No enquiries are assigned to this queue.</div></div><?php endif; ?>
</main>
<script src="assets/inquiries.js" defer></script>
</body></html>
