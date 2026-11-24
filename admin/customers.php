<?php
/** CRM customer directory with contact details, segments and product-interest links. */
declare(strict_types=1);

require_once __DIR__ . '/../backend/includes/bootstrap.php';
$admin = require_admin();
require_admin_role($admin, ['admin', 'manager']);

$pdo = db();
$message = '';
$error = '';
$formData = [];
$editing = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'category_create') {
            $name = trim((string) ($_POST['category_name'] ?? ''));
            $description = trim((string) ($_POST['category_description'] ?? ''));
            if (mb_strlen($name) < 2 || mb_strlen($name) > 100 || mb_strlen($description) > 300) {
                throw new InvalidArgumentException('Enter a category name (2–100 characters) and a description up to 300 characters.');
            }
            $create = $pdo->prepare('INSERT INTO customer_categories (name, description) VALUES (:name, :description)');
            $create->execute(['name' => $name, 'description' => $description !== '' ? $description : null]);
            $message = 'Customer category created.';
        } elseif ($action === 'save') {
            $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
            $firstName = trim((string) ($_POST['first_name'] ?? ''));
            $lastName = trim((string) ($_POST['last_name'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $phone = trim((string) ($_POST['phone'] ?? ''));
            $alternatePhone = trim((string) ($_POST['alternate_phone'] ?? ''));
            $address = trim((string) ($_POST['address'] ?? ''));
            $city = trim((string) ($_POST['city'] ?? ''));
            $state = trim((string) ($_POST['state_region'] ?? ''));
            $source = trim((string) ($_POST['source'] ?? ''));
            $notes = trim((string) ($_POST['notes'] ?? ''));
            $categoryRaw = trim((string) ($_POST['customer_category_id'] ?? ''));
            $categoryId = $categoryRaw === '' ? null : filter_var($categoryRaw, FILTER_VALIDATE_INT);
            $interestRaw = $_POST['interest_product_ids'] ?? [];
            $interestIds = [];

            if (!is_array($interestRaw) || count($interestRaw) > 200) {
                throw new InvalidArgumentException('Choose a valid set of product interests.');
            }
            foreach ($interestRaw as $interestId) {
                $validatedId = filter_var($interestId, FILTER_VALIDATE_INT);
                if ($validatedId === false || $validatedId < 1) {
                    throw new InvalidArgumentException('A selected product interest is invalid.');
                }
                $interestIds[] = (int) $validatedId;
            }
            $interestIds = array_values(array_unique($interestIds));
            sort($interestIds, SORT_NUMERIC);

            if (mb_strlen($firstName) < 1 || mb_strlen($firstName) > 100
                || mb_strlen($lastName) < 1 || mb_strlen($lastName) > 100
                || !preg_match('/^[0-9+().\s-]{7,32}$/', $phone)
                || ($alternatePhone !== '' && !preg_match('/^[0-9+().\s-]{7,32}$/', $alternatePhone))
                || ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190))
                || mb_strlen($address) > 255 || mb_strlen($city) > 100 || mb_strlen($state) > 100
                || mb_strlen($source) > 80 || mb_strlen($notes) > 10000
                || ($categoryRaw !== '' && ($categoryId === false || $categoryId < 1))) {
                throw new InvalidArgumentException('Check the required names and phone number, email format, and field lengths.');
            }

            if ($categoryId !== null) {
                $categoryCheck = $pdo->prepare('SELECT id FROM customer_categories WHERE id=:id LIMIT 1');
                $categoryCheck->execute(['id' => $categoryId]);
                if (!$categoryCheck->fetchColumn()) {
                    throw new InvalidArgumentException('Choose an existing customer category.');
                }
            }
            if ($interestIds) {
                $placeholders = implode(',', array_fill(0, count($interestIds), '?'));
                $productCheck = $pdo->prepare("SELECT COUNT(*) FROM products WHERE id IN ($placeholders)");
                $productCheck->execute($interestIds);
                if ((int) $productCheck->fetchColumn() !== count($interestIds)) {
                    throw new InvalidArgumentException('One or more selected products could not be found.');
                }
            }

            $pdo->beginTransaction();
            $values = [
                'category_id' => $categoryId,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email !== '' ? $email : null,
                'phone' => $phone,
                'alternate_phone' => $alternatePhone !== '' ? $alternatePhone : null,
                'address' => $address !== '' ? $address : null,
                'city' => $city !== '' ? $city : null,
                'state_region' => $state !== '' ? $state : null,
                'notes' => $notes !== '' ? $notes : null,
                'source' => $source !== '' ? $source : null,
            ];

            if ($id > 0) {
                $exists = $pdo->prepare('SELECT id FROM customers WHERE id=:id LIMIT 1');
                $exists->execute(['id' => $id]);
                if (!$exists->fetchColumn()) {
                    throw new InvalidArgumentException('That customer record no longer exists.');
                }
                $save = $pdo->prepare('UPDATE customers SET customer_category_id=:category_id, first_name=:first_name, last_name=:last_name, email=:email, phone=:phone, alternate_phone=:alternate_phone, address=:address, city=:city, state_region=:state_region, notes=:notes, source=:source, updated_by=:admin_id WHERE id=:id');
                $save->execute($values + ['admin_id' => $admin['id'], 'id' => $id]);
                $customerId = $id;
                $message = 'Customer record updated.';
            } else {
                $save = $pdo->prepare('INSERT INTO customers (customer_category_id, first_name, last_name, email, phone, alternate_phone, address, city, state_region, notes, source, created_by, updated_by) VALUES (:category_id, :first_name, :last_name, :email, :phone, :alternate_phone, :address, :city, :state_region, :notes, :source, :created_by, :updated_by)');
                $save->execute($values + ['created_by' => $admin['id'], 'updated_by' => $admin['id']]);
                $customerId = (int) $pdo->lastInsertId();
                $message = 'Customer record created.';
            }

            // Replace interest links as one transaction so edits cannot leave stale selections behind.
            $removeInterests = $pdo->prepare('DELETE FROM customer_product_interests WHERE customer_id=:customer_id');
            $removeInterests->execute(['customer_id' => $customerId]);
            if ($interestIds) {
                $addInterest = $pdo->prepare('INSERT INTO customer_product_interests (customer_id, product_id) VALUES (:customer_id, :product_id)');
                foreach ($interestIds as $productId) {
                    $addInterest->execute(['customer_id' => $customerId, 'product_id' => $productId]);
                }
            }
            $pdo->commit();
        } elseif ($action === 'delete') {
            $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
            if ($id < 1) {
                throw new InvalidArgumentException('Choose a customer record to delete.');
            }
            $remove = $pdo->prepare('DELETE FROM customers WHERE id=:id');
            $remove->execute(['id' => $id]);
            $message = $remove->rowCount()
                ? 'Customer deleted. Their linked CRM activity and saved addresses were removed; order history remains without a customer link.'
                : 'That customer record was not found.';
        } else {
            throw new InvalidArgumentException('Unknown customer action.');
        }
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
        if ($action === 'save') {
            $formData = $_POST;
            $editId = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
            if ($editId > 0) {
                $edit = $pdo->prepare('SELECT * FROM customers WHERE id=:id LIMIT 1');
                $edit->execute(['id' => $editId]);
                $editing = $edit->fetch() ?: null;
            }
        }
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = (string) $exception->getCode() === '23000'
            ? ($action === 'category_create' ? 'A customer category with that name already exists.' : 'A related customer or product record changed; refresh the page and try again.')
            : 'The customer record could not be saved.';
        error_log('Fragrance Flair customer save failed: ' . $exception->getMessage());
        if ($action === 'save') {
            $formData = $_POST;
            $editId = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
            if ($editId > 0) {
                $edit = $pdo->prepare('SELECT * FROM customers WHERE id=:id LIMIT 1');
                $edit->execute(['id' => $editId]);
                $editing = $edit->fetch() ?: null;
            }
        }
    }
}

$categories = $pdo->query('SELECT id, name, description FROM customer_categories ORDER BY name')->fetchAll();
$products = $pdo->query('SELECT p.id, p.name, c.name AS category_name FROM products p INNER JOIN product_categories c ON c.id=p.category_id WHERE p.status IN (\'active\',\'coming_soon\') ORDER BY c.display_order, p.name')->fetchAll();

$editId = filter_var($_GET['edit'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
if (!$editing && $editId) {
    $edit = $pdo->prepare('SELECT * FROM customers WHERE id=:id LIMIT 1');
    $edit->execute(['id' => $editId]);
    $editing = $edit->fetch() ?: null;
}
$viewId = filter_var($_GET['view'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
$viewing = null;
$viewInterests = [];
$viewAddresses = [];
$viewAccount = null;
if ($viewId) {
    $view = $pdo->prepare('SELECT c.*, cc.name AS category_name FROM customers c LEFT JOIN customer_categories cc ON cc.id=c.customer_category_id WHERE c.id=:id LIMIT 1');
    $view->execute(['id' => $viewId]);
    $viewing = $view->fetch() ?: null;
    if ($viewing) {
        $interestQuery = $pdo->prepare('SELECT p.name, c.name AS category_name, i.interest_note FROM customer_product_interests i INNER JOIN products p ON p.id=i.product_id INNER JOIN product_categories c ON c.id=p.category_id WHERE i.customer_id=:id ORDER BY c.display_order,p.name');
        $interestQuery->execute(['id' => $viewId]);
        $viewInterests = $interestQuery->fetchAll();
        $addressQuery = $pdo->prepare('SELECT label, recipient_name, phone, address_line1, address_line2, city, state_region, postal_code, landmark, delivery_instructions, is_default FROM customer_addresses WHERE customer_id=:id ORDER BY is_default DESC, updated_at DESC, id DESC');
        $addressQuery->execute(['id' => $viewId]);
        $viewAddresses = $addressQuery->fetchAll();
        $accountQuery = $pdo->prepare('SELECT email, is_active, last_login_at FROM customer_accounts WHERE customer_id=:id LIMIT 1');
        $accountQuery->execute(['id' => $viewId]);
        $viewAccount = $accountQuery->fetch() ?: null;
    }
}

$postedInterestIds = $formData['interest_product_ids'] ?? [];
$selectedInterestIds = is_array($postedInterestIds) ? array_map('intval', $postedInterestIds) : [];
if ($editing && !$formData) {
    $interestQuery = $pdo->prepare('SELECT product_id FROM customer_product_interests WHERE customer_id=:id');
    $interestQuery->execute(['id' => $editing['id']]);
    $selectedInterestIds = array_map('intval', $interestQuery->fetchAll(PDO::FETCH_COLUMN));
}

$search = trim((string) ($_GET['q'] ?? ''));
$categoryFilter = filter_var($_GET['category'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
$page = max(1, filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1);
$perPage = 50;
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(c.first_name LIKE :first_name OR c.last_name LIKE :last_name OR CONCAT(c.first_name, \' \', c.last_name) LIKE :full_name OR c.email LIKE :email OR c.phone LIKE :phone OR c.alternate_phone LIKE :alternate_phone)';
    $like = '%' . $search . '%';
    $params += ['first_name' => $like, 'last_name' => $like, 'full_name' => $like, 'email' => $like, 'phone' => $like, 'alternate_phone' => $like];
}
if ($categoryFilter > 0) {
    $where[] = 'c.customer_category_id=:category_id';
    $params['category_id'] = $categoryFilter;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$countQuery = $pdo->prepare('SELECT COUNT(*) FROM customers c' . $whereSql);
$countQuery->execute($params);
$totalCustomers = (int) $countQuery->fetchColumn();
$totalPages = max(1, (int) ceil($totalCustomers / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$listQuery = $pdo->prepare('SELECT c.id,c.first_name,c.last_name,c.email,c.phone,c.city,c.state_region,cc.name AS category_name FROM customers c LEFT JOIN customer_categories cc ON cc.id=c.customer_category_id' . $whereSql . ' ORDER BY c.last_name,c.first_name,c.id LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $listQuery->bindValue(':' . $key, $value);
$listQuery->bindValue(':limit', $perPage, PDO::PARAM_INT);
$listQuery->bindValue(':offset', $offset, PDO::PARAM_INT);
$listQuery->execute();
$customerList = $listQuery->fetchAll();

$getValue = static function (string $key, mixed $fallback = '') use ($formData, $editing): string {
    if (array_key_exists($key, $formData)) return h((string) $formData[$key]);
    return h((string) ($editing[$key] ?? $fallback));
};
$formCategoryId = (string) ($formData['customer_category_id'] ?? $editing['customer_category_id'] ?? '');
$formId = (int) ($editing['id'] ?? ($formData['id'] ?? 0));
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Customers | Fragrance Flair CRM</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link rel="stylesheet" href="assets/admin.css">
</head>
<body class="admin-dashboard-page">
  <!-- Customer workspace uses the shared sidebar and existing plum CRM styles. -->
  <?php require __DIR__ . '/partials/sidebar.php'; ?>
  <main class="container-fluid px-lg-5 py-4">
    <header class="mb-4">
      <p class="admin-kicker mb-1">CUSTOMER RELATIONSHIP MANAGEMENT</p>
      <h1 class="h2 mb-1">Customers</h1>
      <p class="text-secondary mb-0">Keep contact details, customer segments and fragrance interests in one place.</p>
    </header>
    <?php if ($message): ?><div class="alert alert-success" role="status"><?= h($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif; ?>

    <div class="row g-4">
      <section class="col-12 col-xxl-5" aria-labelledby="customer-form-title">
        <div class="card"><div class="card-body p-4">
          <h2 class="h5 mb-3" id="customer-form-title"><?= $editing ? 'Edit customer' : 'Add customer' ?></h2>
          <form method="post" action="customers.php<?= $editing ? '?edit=' . (int) $formId : '' ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $formId ?>">
            <div class="row g-3">
              <div class="col-md-6"><label class="form-label" for="customer-first-name">First name</label><input class="form-control" id="customer-first-name" name="first_name" maxlength="100" required value="<?= $getValue('first_name') ?>"></div>
              <div class="col-md-6"><label class="form-label" for="customer-last-name">Last name</label><input class="form-control" id="customer-last-name" name="last_name" maxlength="100" required value="<?= $getValue('last_name') ?>"></div>
              <div class="col-md-6"><label class="form-label" for="customer-phone">Phone number</label><input class="form-control" id="customer-phone" name="phone" type="tel" maxlength="32" required value="<?= $getValue('phone') ?>" placeholder="+234..."></div>
              <div class="col-md-6"><label class="form-label" for="customer-alt-phone">Alternate phone <span class="text-secondary">(optional)</span></label><input class="form-control" id="customer-alt-phone" name="alternate_phone" type="tel" maxlength="32" value="<?= $getValue('alternate_phone') ?>"></div>
              <div class="col-12"><label class="form-label" for="customer-email">Email address <span class="text-secondary">(optional)</span></label><input class="form-control" id="customer-email" name="email" type="email" maxlength="190" value="<?= $getValue('email') ?>"></div>
              <div class="col-md-6"><label class="form-label" for="customer-category">Customer category</label><select class="form-select" id="customer-category" name="customer_category_id"><option value="">Uncategorized</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= $formCategoryId === (string) $category['id'] ? 'selected' : '' ?>><?= h($category['name']) ?></option><?php endforeach; ?></select></div>
              <div class="col-md-6"><label class="form-label" for="customer-source">How they found us <span class="text-secondary">(optional)</span></label><input class="form-control" id="customer-source" name="source" maxlength="80" value="<?= $getValue('source') ?>" placeholder="e.g. Instagram"></div>
              <div class="col-12"><label class="form-label" for="customer-address">Address <span class="text-secondary">(optional)</span></label><input class="form-control" id="customer-address" name="address" maxlength="255" value="<?= $getValue('address') ?>"></div>
              <div class="col-md-6"><label class="form-label" for="customer-city">City <span class="text-secondary">(optional)</span></label><input class="form-control" id="customer-city" name="city" maxlength="100" value="<?= $getValue('city') ?>"></div>
              <div class="col-md-6"><label class="form-label" for="customer-state">State <span class="text-secondary">(optional)</span></label><input class="form-control" id="customer-state" name="state_region" maxlength="100" value="<?= $getValue('state_region') ?>"></div>
              <div class="col-12"><label class="form-label" for="customer-interests">Fragrance interests <span class="text-secondary">(optional)</span></label><select class="form-select" id="customer-interests" name="interest_product_ids[]" multiple size="7"><?php foreach ($products as $product): ?><option value="<?= (int) $product['id'] ?>" <?= in_array((int) $product['id'], $selectedInterestIds, true) ? 'selected' : '' ?>><?= h($product['category_name'] . ' — ' . $product['name']) ?></option><?php endforeach; ?></select><div class="form-text">Select one or more items. Hold Ctrl (Windows) or Command (Mac) to choose multiple.</div></div>
              <div class="col-12"><label class="form-label" for="customer-notes">Staff notes <span class="text-secondary">(optional)</span></label><textarea class="form-control" id="customer-notes" name="notes" rows="3" maxlength="10000"><?= $getValue('notes') ?></textarea></div>
              <div class="col-12"><button class="btn btn-dark" type="submit"><?= $editing ? 'Save customer changes' : 'Create customer' ?></button><?php if ($editing): ?> <a class="btn btn-outline-secondary" href="customers.php">Cancel</a><?php endif; ?></div>
            </div>
          </form>
          <hr class="my-4">
          <details><summary class="fw-semibold">Add a customer category</summary>
            <form class="mt-3" method="post" action="customers.php"><?= csrf_field() ?><input type="hidden" name="action" value="category_create">
              <label class="form-label" for="new-category-name">Category name</label><input class="form-control mb-2" id="new-category-name" name="category_name" maxlength="100" required>
              <label class="form-label" for="new-category-description">Description <span class="text-secondary">(optional)</span></label><input class="form-control mb-3" id="new-category-description" name="category_description" maxlength="300">
              <button class="btn btn-sm btn-outline-dark" type="submit">Add category</button>
            </form>
          </details>
        </div></div>
      </section>

      <section class="col-12 col-xxl-7" aria-labelledby="customer-list-title">
        <?php if ($viewing): ?>
        <div class="card mb-4"><div class="card-body p-4">
          <div class="d-flex flex-wrap justify-content-between gap-3"><div><p class="admin-kicker mb-1">CUSTOMER PROFILE</p><h2 class="h4 mb-1"><?= h($viewing['first_name'] . ' ' . $viewing['last_name']) ?></h2><div class="text-secondary"><?= h($viewing['category_name'] ?: 'Uncategorized') ?></div></div><div class="d-flex gap-2"><a class="btn btn-outline-dark btn-sm" href="customers.php?edit=<?= (int) $viewing['id'] ?>">Edit</a><a class="btn btn-outline-secondary btn-sm" href="customers.php">Close</a></div></div>
          <dl class="row mt-3 mb-0"><dt class="col-sm-4">Phone</dt><dd class="col-sm-8"><?= h($viewing['phone']) ?><?= $viewing['alternate_phone'] ? ' · ' . h($viewing['alternate_phone']) : '' ?></dd><dt class="col-sm-4">Email</dt><dd class="col-sm-8"><?= h($viewing['email'] ?: 'Not provided') ?></dd><dt class="col-sm-4">Address</dt><dd class="col-sm-8"><?= h($viewing['address'] ?: 'Not provided') ?><?= $viewing['city'] ? ', ' . h($viewing['city']) : '' ?><?= $viewing['state_region'] ? ', ' . h($viewing['state_region']) : '' ?></dd><dt class="col-sm-4">Source</dt><dd class="col-sm-8"><?= h($viewing['source'] ?: 'Not recorded') ?></dd><dt class="col-sm-4">Staff notes</dt><dd class="col-sm-8"><?= nl2br(h($viewing['notes'] ?: 'None')) ?></dd><dt class="col-sm-4">Added</dt><dd class="col-sm-8"><?= h($viewing['created_at']) ?></dd></dl>
          <?php if ($viewAccount): ?><p class="small text-secondary mb-0">Online account: <?= (int) $viewAccount['is_active'] === 1 ? 'Active' : 'Inactive' ?><?= $viewAccount['last_login_at'] ? ' · Last sign-in ' . h($viewAccount['last_login_at']) : '' ?></p><?php endif; ?>
          <?php if ($viewAddresses): ?><h3 class="h6 mt-3">Saved delivery addresses</h3><div class="row g-2"><?php foreach ($viewAddresses as $address): ?><div class="col-12 col-md-6"><div class="border rounded-3 p-3 h-100"><strong><?= h($address['label']) ?></strong><?= (int) $address['is_default'] === 1 ? ' <span class="badge text-bg-light">Default</span>' : '' ?><div><?= h($address['recipient_name']) ?> · <?= h($address['phone']) ?></div><div><?= h($address['address_line1']) ?><?= $address['address_line2'] ? ', ' . h($address['address_line2']) : '' ?>, <?= h($address['city']) ?>, <?= h($address['state_region']) ?><?= $address['postal_code'] ? ' ' . h($address['postal_code']) : '' ?></div><?php if ($address['landmark']): ?><div class="small text-secondary">Landmark: <?= h($address['landmark']) ?></div><?php endif; ?><?php if ($address['delivery_instructions']): ?><div class="small text-secondary">Delivery note: <?= h($address['delivery_instructions']) ?></div><?php endif; ?></div></div><?php endforeach; ?></div><?php endif; ?>
          <h3 class="h6 mt-3">Fragrance interests</h3><?php if ($viewInterests): ?><ul class="mb-0"><?php foreach ($viewInterests as $interest): ?><li><?= h($interest['name']) ?> <span class="text-secondary">· <?= h($interest['category_name']) ?></span></li><?php endforeach; ?></ul><?php else: ?><p class="text-secondary mb-0">No product interests recorded yet.</p><?php endif; ?>
        </div></div>
        <?php endif; ?>
        <div class="card"><div class="card-body p-4">
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3"><h2 class="h5 mb-0" id="customer-list-title">Customer directory</h2><span class="text-secondary small"><?= $totalCustomers ?> record<?= $totalCustomers === 1 ? '' : 's' ?></span></div>
          <form class="row g-2 mb-3" method="get" action="customers.php">
            <div class="col"><label class="visually-hidden" for="customer-search">Search customers</label><input class="form-control" id="customer-search" name="q" value="<?= h($search) ?>" placeholder="Search name, email or phone"></div>
            <div class="col-md-4"><label class="visually-hidden" for="customer-filter-category">Filter by category</label><select class="form-select" id="customer-filter-category" name="category"><option value="0">All categories</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= $categoryFilter === (int) $category['id'] ? 'selected' : '' ?>><?= h($category['name']) ?></option><?php endforeach; ?></select></div>
            <div class="col-auto"><button class="btn btn-outline-dark" type="submit">Search</button></div>
          </form>
          <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Customer</th><th>Contact</th><th>Category</th><th><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
            <?php foreach ($customerList as $customer): ?><tr><td><strong><?= h($customer['first_name'] . ' ' . $customer['last_name']) ?></strong><?php if ($customer['city'] || $customer['state_region']): ?><div class="small text-secondary"><?= h(trim(($customer['city'] ?? '') . ', ' . ($customer['state_region'] ?? ''), ', ')) ?></div><?php endif; ?></td><td><a href="tel:<?= h(preg_replace('/[^0-9+]/', '', $customer['phone'])) ?>"><?= h($customer['phone']) ?></a><?php if ($customer['email']): ?><div class="small"><a href="mailto:<?= h($customer['email']) ?>"><?= h($customer['email']) ?></a></div><?php endif; ?></td><td><?= h($customer['category_name'] ?: 'Uncategorized') ?></td><td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-dark" href="customers.php?view=<?= (int) $customer['id'] ?>">View</a> <a class="btn btn-sm btn-outline-secondary" href="customers.php?edit=<?= (int) $customer['id'] ?>">Edit</a> <form class="d-inline" method="post" onsubmit="return confirm('Permanently delete this customer, their saved addresses, product interests, interactions, and follow-ups? Their order history will remain, but will no longer be linked to the customer. This cannot be undone.')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $customer['id'] ?>"><button class="btn btn-sm btn-outline-danger" type="submit">Delete</button></form></td></tr><?php endforeach; ?>
            <?php if (!$customerList): ?><tr><td colspan="4" class="text-center text-secondary py-4">No customers match. Add a customer or adjust the search.</td></tr><?php endif; ?>
          </tbody></table></div>
          <?php if ($totalPages > 1): ?><nav aria-label="Customer pages" class="d-flex justify-content-between align-items-center"><span class="small text-secondary">Page <?= $page ?> of <?= $totalPages ?></span><div class="d-flex gap-2"><?php if ($page > 1): ?><a class="btn btn-sm btn-outline-dark" href="?q=<?= rawurlencode($search) ?>&amp;category=<?= $categoryFilter ?>&amp;page=<?= $page - 1 ?>">Previous</a><?php endif; ?><?php if ($page < $totalPages): ?><a class="btn btn-sm btn-outline-dark" href="?q=<?= rawurlencode($search) ?>&amp;category=<?= $categoryFilter ?>&amp;page=<?= $page + 1 ?>">Next</a><?php endif; ?></div></nav><?php endif; ?>
        </div></div>
      </section>
    </div>
  </main>
</div>
</body>
</html>
