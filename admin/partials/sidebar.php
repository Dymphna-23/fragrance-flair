<?php
/** Shared CRM sidebar: one consistent place for role-aware navigation and sign-out. */
$crmUser = $admin ?? $user;
$crmRole = (string) ($crmUser['role'] ?? 'staff');
$crmCanManage = in_array($crmRole, ['admin', 'manager'], true);
$crmIsAdmin = $crmRole === 'admin';
$crmCurrentPage = basename((string) ($_SERVER['PHP_SELF'] ?? 'index.php'));
$crmLinks = [
    ['file' => 'index.php', 'label' => 'Dashboard', 'icon' => 'bi-grid-1x2'],
    ['file' => 'orders.php', 'label' => $crmCanManage ? 'Order queue' : 'My orders', 'icon' => 'bi-bag-check'],
    ['file' => 'inquiries.php', 'label' => $crmCanManage ? 'Enquiries' : 'My enquiries', 'icon' => 'bi-chat-left-text'],
];
if ($crmCanManage) $crmLinks[] = ['file' => 'performance.php', 'label' => 'Staff performance', 'icon' => 'bi-graph-up-arrow'];
$crmLinks[] = ['file' => 'activity.php', 'label' => 'Customer activity', 'icon' => 'bi-journal-text'];
if ($crmCanManage) $crmLinks[] = ['file' => 'customers.php', 'label' => 'Customers', 'icon' => 'bi-person-lines-fill'];
if ($crmCanManage) $crmLinks[] = ['file' => 'products.php', 'label' => 'Products', 'icon' => 'bi-droplet'];
if ($crmCanManage) $crmLinks[] = ['file' => 'product-performance.php', 'label' => 'Product performance', 'icon' => 'bi-bar-chart-line'];
if ($crmCanManage) $crmLinks[] = ['file' => 'sales-analytics.php', 'label' => 'Sales analytics', 'icon' => 'bi-currency-exchange'];
if ($crmIsAdmin) $crmLinks[] = ['file' => 'staff.php', 'label' => 'Staff accounts', 'icon' => 'bi-people'];
?>
<!-- Shared desktop sidebar and mobile navigation drawer for every CRM screen. -->
<div class="crm-mobilebar">
  <button class="crm-menu-toggle" type="button" aria-label="Open CRM navigation" aria-expanded="false" aria-controls="crm-sidebar"><i class="bi bi-list" aria-hidden="true"></i></button>
  <a class="crm-mobile-brand" href="index.php"><img src="../img/white%20ff%20logo%20with%20full%20name.jpg" alt="Fragrance Flair logo"><span>Fragrance Flair <small>CRM</small></span></a>
  <span class="crm-mobile-user"><?= h($crmUser['name'] ?? '') ?></span>
</div>
<button class="crm-sidebar-backdrop" type="button" aria-label="Close navigation"></button>
<aside class="crm-sidebar" id="crm-sidebar" aria-label="CRM navigation">
  <a class="crm-brand" href="index.php"><img src="../img/white%20ff%20logo%20with%20full%20name.jpg" alt="Fragrance Flair logo"><span class="crm-brand-copy"><strong>FRAGRANCE FLAIR</strong><small>Customer relations</small></span></a>
  <div class="crm-sidebar-label">WORKSPACE</div>
  <nav class="crm-nav">
    <?php foreach ($crmLinks as $link): ?><a class="crm-nav-link<?= $crmCurrentPage === $link['file'] ? ' is-active' : '' ?>" href="<?= h($link['file']) ?>"<?= $crmCurrentPage === $link['file'] ? ' aria-current="page"' : '' ?>><i class="bi <?= h($link['icon']) ?>" aria-hidden="true"></i><span><?= h($link['label']) ?></span><?php if ($crmCurrentPage === $link['file']): ?><span class="crm-nav-indicator" aria-hidden="true"></span><?php endif; ?></a><?php endforeach; ?>
  </nav>
  <div class="crm-sidebar-bottom">
    <div class="crm-account-card"><span class="crm-avatar" aria-hidden="true"><?= h(mb_strtoupper(mb_substr((string) ($crmUser['name'] ?? 'U'), 0, 1))) ?></span><span class="crm-account-copy"><strong><?= h($crmUser['name'] ?? '') ?></strong><small><?= h(ucfirst($crmRole)) ?> account</small></span></div>
    <form method="post" action="logout.php"><?= csrf_field() ?><button class="crm-signout" type="submit"><i class="bi bi-box-arrow-left" aria-hidden="true"></i><span>Sign out</span></button></form>
  </div>
</aside>
<div class="crm-content">
<script>
// Keep the small-screen sidebar accessible and easy to dismiss.
(() => {
  const sidebar = document.querySelector('#crm-sidebar');
  const toggle = document.querySelector('.crm-menu-toggle');
  const backdrop = document.querySelector('.crm-sidebar-backdrop');
  if (!sidebar || !toggle || !backdrop) return;
  const close = () => { sidebar.classList.remove('is-open'); document.body.classList.remove('crm-nav-open'); toggle.setAttribute('aria-expanded', 'false'); };
  toggle.addEventListener('click', () => { const open = sidebar.classList.toggle('is-open'); document.body.classList.toggle('crm-nav-open', open); toggle.setAttribute('aria-expanded', String(open)); });
  backdrop.addEventListener('click', close);
  sidebar.querySelectorAll('a').forEach(link => link.addEventListener('click', close));
  document.addEventListener('keydown', event => { if (event.key === 'Escape') close(); });
})();
</script>
