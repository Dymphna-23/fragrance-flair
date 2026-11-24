<?php
/** Admin-only staff account control. Account deactivation preserves CRM history and attribution. */
declare(strict_types=1);
require_once __DIR__ . '/../backend/includes/bootstrap.php';
$admin = require_admin();
require_admin_role($admin, ['admin']);
$pdo = db(); $message = ''; $error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
    try {
        if ($action === 'save') {
            $name = trim((string) ($_POST['display_name'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');
            if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190
                || ($id === 0 && strlen($password) < 8) || ($password !== '' && strlen($password) < 8)) {
                throw new InvalidArgumentException('Enter a valid name and email. New passwords must be at least 8 characters.');
            }
            if ($id > 0) {
                $check = $pdo->prepare("SELECT id FROM admin_users WHERE id=:id AND role='staff' LIMIT 1"); $check->execute(['id'=>$id]);
                if (!$check->fetchColumn()) throw new InvalidArgumentException('That staff account could not be found.');
                if ($password !== '') {
                    $save = $pdo->prepare("UPDATE admin_users SET display_name=:name,email=:email,password_hash=:hash,session_version=session_version+1 WHERE id=:id AND role='staff'");
                    $save->execute(['name'=>$name,'email'=>$email,'hash'=>password_hash($password,PASSWORD_DEFAULT),'id'=>$id]);
                } else {
                    $save = $pdo->prepare("UPDATE admin_users SET display_name=:name,email=:email,session_version=session_version+1 WHERE id=:id AND role='staff'");
                    $save->execute(['name'=>$name,'email'=>$email,'id'=>$id]);
                }
                $message = 'Staff account updated. Existing CRM history remains attached to this account.';
            } else {
                $save = $pdo->prepare("INSERT INTO admin_users (display_name,email,password_hash,role,is_active) VALUES (:name,:email,:hash,'staff',1)");
                $save->execute(['name'=>$name,'email'=>$email,'hash'=>password_hash($password,PASSWORD_DEFAULT)]);
                $message = 'Staff account created and ready to sign in.';
            }
        } elseif (in_array($action, ['deactivate','reactivate'], true) && $id > 0) {
            $active = $action === 'reactivate' ? 1 : 0;
            $save = $pdo->prepare("UPDATE admin_users SET is_active=:active,session_version=session_version+1 WHERE id=:id AND role='staff'");
            $save->execute(['active'=>$active,'id'=>$id]);
            $message = $active ? 'Staff account reactivated.' : 'Staff account deactivated. Reassign their open orders and enquiries from the queue pages.';
        } else { throw new InvalidArgumentException('Unknown staff action.'); }
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
      catch (PDOException $e) { $error = (string)$e->getCode()==='23000' ? 'That email address is already in use.' : 'The staff account could not be saved.'; error_log('Staff account update failed: '.$e->getMessage()); }
}

$editId = filter_var($_GET['edit'] ?? 0, FILTER_VALIDATE_INT) ?: 0; $editing = null;
if ($editId) { $q=$pdo->prepare("SELECT id,display_name,email FROM admin_users WHERE id=:id AND role='staff'"); $q->execute(['id'=>$editId]); $editing=$q->fetch() ?: null; }
$viewId = filter_var($_GET['view'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
$viewing = null;
if ($viewId) {
    $q = $pdo->prepare("SELECT u.id,u.display_name,u.email,u.is_active,u.last_login_at,u.created_at,
        (SELECT COUNT(*) FROM orders o WHERE o.assigned_to=u.id AND o.order_status NOT IN ('delivered','cancelled')) AS open_orders,
        (SELECT COUNT(*) FROM orders o WHERE o.assigned_to=u.id AND o.order_status='delivered') AS delivered_orders,
        (SELECT COUNT(*) FROM inquiries i WHERE i.assigned_to=u.id AND i.status IN ('new','in_progress')) AS active_inquiries,
        (SELECT COUNT(*) FROM inquiries i WHERE i.assigned_to=u.id AND i.last_responded_at IS NOT NULL) AS inquiries_responded,
        (SELECT COUNT(*) FROM inquiry_responses r WHERE r.admin_user_id=u.id) AS response_notes,
        (SELECT ROUND(AVG(TIMESTAMPDIFF(MINUTE,i.received_at,(SELECT MIN(r.created_at) FROM inquiry_responses r WHERE r.inquiry_id=i.id))),0)
            FROM inquiries i WHERE i.assigned_to=u.id AND EXISTS(SELECT 1 FROM inquiry_responses r WHERE r.inquiry_id=i.id)) AS avg_first_response_minutes
        FROM admin_users u WHERE u.id=:id AND u.role='staff' LIMIT 1");
    $q->execute(['id'=>$viewId]);
    $viewing=$q->fetch() ?: null;
}
$staff = $pdo->query("SELECT u.id,u.display_name,u.email,u.is_active,u.last_login_at,u.created_at,
 (SELECT COUNT(*) FROM orders o WHERE o.assigned_to=u.id AND o.order_status NOT IN ('delivered','cancelled')) AS open_orders,
 (SELECT COUNT(*) FROM inquiries i WHERE i.assigned_to=u.id AND i.status IN ('new','in_progress')) AS open_inquiries
 FROM admin_users u WHERE u.role='staff' ORDER BY u.is_active DESC,u.display_name")->fetchAll();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Staff Accounts | Fragrance Flair CRM</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"><link rel="stylesheet" href="assets/admin.css"></head>
<body class="admin-dashboard-page"><?php require __DIR__ . '/partials/sidebar.php'; ?>
<main class="container-fluid px-lg-5 py-4"><div class="mb-4"><p class="admin-kicker mb-1">TEAM ACCESS</p><h1 class="h2 mb-1">Staff accounts</h1><p class="text-secondary">Create staff logins, update account details, or deactivate access. Edit an account when a successor should take over its history; deactivate it when a staff member leaves.</p></div>
<?php if($message):?><div class="alert alert-success"><?=h($message)?></div><?php endif;?><?php if($error):?><div class="alert alert-danger"><?=h($error)?></div><?php endif;?>
<?php if($viewing): ?>
<section class="card staff-overview mb-4" aria-labelledby="staff-overview-title"><div class="card-body p-4 p-lg-5"><div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4"><div><p class="admin-kicker mb-1">INDIVIDUAL TEAM OVERVIEW</p><h2 class="h4 mb-1" id="staff-overview-title"><?=h($viewing['display_name'])?></h2><p class="text-secondary mb-0"><?=h($viewing['email'])?> · Joined <?=h(date('M j, Y', strtotime((string)$viewing['created_at'])))?></p></div><div class="d-flex align-items-center gap-2"><span class="badge <?=$viewing['is_active']?'text-bg-success':'text-bg-secondary'?>"><?=$viewing['is_active']?'Active':'Inactive'?></span><a class="btn btn-sm btn-outline-dark" href="staff.php?edit=<?=(int)$viewing['id']?>">Edit account</a><a class="btn btn-sm btn-outline-secondary" href="staff.php">Close overview</a></div></div>
<div class="row g-3"><div class="col-6 col-lg-4"><div class="staff-stat"><span>Open orders</span><strong><?=number_format((int)$viewing['open_orders'])?></strong></div></div><div class="col-6 col-lg-4"><div class="staff-stat"><span>Delivered orders</span><strong><?=number_format((int)$viewing['delivered_orders'])?></strong></div></div><div class="col-6 col-lg-4"><div class="staff-stat"><span>Active enquiries</span><strong><?=number_format((int)$viewing['active_inquiries'])?></strong></div></div><div class="col-6 col-lg-4"><div class="staff-stat"><span>Enquiries with response</span><strong><?=number_format((int)$viewing['inquiries_responded'])?></strong></div></div><div class="col-6 col-lg-4"><div class="staff-stat"><span>Response notes</span><strong><?=number_format((int)$viewing['response_notes'])?></strong></div></div><div class="col-6 col-lg-4"><div class="staff-stat"><span>Average first response</span><strong><?=$viewing['avg_first_response_minutes']===null?'—':h((string)$viewing['avg_first_response_minutes']).' min'?></strong></div></div></div><p class="small text-secondary mt-3 mb-0">Last sign-in: <?=h($viewing['last_login_at']?:'Never')?>. Response figures are based on internal CRM notes.</p></div></section>
<?php elseif($viewId): ?><div class="alert alert-warning">That staff account could not be found.</div><?php endif; ?>
<div class="row g-4 align-items-start"><section class="col-12 col-xl-5"><div class="card h-100"><div class="card-body p-4 p-lg-5"><p class="admin-kicker mb-1">ACCOUNT ACCESS</p><h2 class="h5 mb-1"><?=$editing?'Edit staff account':'Register staff'?></h2><p class="text-secondary small mb-4"><?=$editing?'Update account details or set a replacement password.':'Create a login for a new team member.'?></p><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)($editing['id']??0)?>"><div class="mb-4"><label class="form-label" for="staff-name">Display name</label><input class="form-control" id="staff-name" name="display_name" maxlength="120" required value="<?=h($editing['display_name']??'')?>"></div><div class="mb-4"><label class="form-label" for="staff-email">Email</label><input class="form-control" id="staff-email" name="email" type="email" maxlength="190" required value="<?=h($editing['email']??'')?>"></div><div class="mb-4"><label class="form-label" for="staff-password"><?=$editing?'New password (optional)':'Temporary password'?></label><input class="form-control" id="staff-password" name="password" type="password" minlength="8" maxlength="128" <?=$editing?'':'required'?> autocomplete="new-password"><div class="form-text">At least 8 characters. Share new credentials with the staff member securely.</div></div><button class="btn btn-dark" type="submit"><?=$editing?'Save account':'Create staff account'?></button><?php if($editing):?><a class="btn btn-outline-secondary ms-2" href="staff.php">Cancel</a><?php endif;?></form></div></div></section>
<section class="col-12 col-xl-7"><div class="card h-100"><div class="card-body p-4 p-lg-5"><div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-4"><div><p class="admin-kicker mb-1">TEAM DIRECTORY</p><h2 class="h5 mb-1">Team accounts</h2><p class="small text-secondary mb-0">Select a staff member's name to open their activity overview.</p></div><span class="badge text-bg-light"><?=count($staff)?> staff</span></div><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Staff member</th><th>Open work</th><th>Status</th><th>Manage</th></tr></thead><tbody><?php foreach($staff as $person):?><tr><td><a class="staff-name-link" href="staff.php?view=<?=(int)$person['id']?>"><strong><?=h($person['display_name'])?></strong></a><div class="small text-secondary"><?=h($person['email'])?></div><div class="small text-secondary">Last sign-in: <?=h($person['last_login_at']?:'Never')?></div></td><td><?= (int)$person['open_orders']?> orders<br><span class="small text-secondary"><?= (int)$person['open_inquiries']?> enquiries</span></td><td><span class="badge <?= $person['is_active']?'text-bg-success':'text-bg-secondary'?>"><?= $person['is_active']?'Active':'Inactive'?></span></td><td class="text-nowrap"><a class="btn btn-sm btn-outline-dark mb-1" href="staff.php?edit=<?=(int)$person['id']?>">Edit</a><form method="post" onsubmit="return confirm('<?= $person['is_active']?'Deactivate':'Reactivate'?> this staff account?')"><?=csrf_field()?><input type="hidden" name="id" value="<?=(int)$person['id']?>"><input type="hidden" name="action" value="<?=$person['is_active']?'deactivate':'reactivate'?>"><button class="btn btn-sm <?=$person['is_active']?'btn-outline-danger':'btn-outline-success'?>" type="submit"><?=$person['is_active']?'Deactivate':'Reactivate'?></button></form></td></tr><?php endforeach;?><?php if(!$staff):?><tr><td colspan="4" class="text-center text-secondary py-4">No staff accounts yet. Create the first account here.</td></tr><?php endif;?></tbody></table></div></div></div></section></div></main></div></body></html>
