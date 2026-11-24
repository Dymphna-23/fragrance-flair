<?php
/** Admin product catalogue editor: create, inspect, update, and archive products. */
declare(strict_types=1);
require_once __DIR__ . '/../backend/includes/bootstrap.php';
$admin = require_admin();
require_admin_role($admin, ['admin', 'manager']);
$pdo = db();
$message = '';
$error = '';
$allowedStatuses = ['draft', 'active', 'coming_soon', 'archived'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? 'save');
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    try {
        if ($action === 'mark_out_of_stock' && $id > 0) {
            $exists = $pdo->prepare('SELECT id FROM products WHERE id=:id LIMIT 1');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) throw new InvalidArgumentException('Product was not found.');
            $statement = $pdo->prepare('UPDATE products SET stock_quantity=0, updated_by=:admin_id WHERE id=:id');
            $statement->execute(['admin_id' => $admin['id'], 'id' => $id]);
            $message = 'Product marked out of stock. Edit its stock quantity to record new stock later.';
        } elseif ($action === 'delete' && $id > 0) {
            $statement = $pdo->prepare('DELETE FROM products WHERE id=:id');
            $statement->execute(['id' => $id]);
            $message = $statement->rowCount() ? 'Product permanently deleted. Existing order item snapshots remain in order history.' : 'Product was not found.';
        } elseif ($action === 'archive' && $id > 0) {
            $statement = $pdo->prepare("UPDATE products SET status='archived', updated_by=:admin_id WHERE id=:id");
            $statement->execute(['admin_id' => $admin['id'], 'id' => $id]);
            $message = 'Product archived. Existing orders keep their item snapshots.';
        } elseif ($action === 'save') {
            $slug = strtolower(trim((string) ($_POST['slug'] ?? '')));
            $name = trim((string) ($_POST['name'] ?? ''));
            $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $description = trim((string) ($_POST['description'] ?? ''));
            $price = filter_var($_POST['price'] ?? null, FILTER_VALIDATE_FLOAT);
            $size = trim((string) ($_POST['size_label'] ?? ''));
            $imagePath = trim((string) ($_POST['image_path'] ?? ''));
            $imageAlt = trim((string) ($_POST['image_alt'] ?? ''));
            $stockRaw = trim((string) ($_POST['stock_quantity'] ?? ''));
            $stock = $stockRaw === '' ? null : filter_var($stockRaw, FILTER_VALIDATE_INT);
            $status = (string) ($_POST['status'] ?? 'draft');
            $displayOrder = filter_var($_POST['display_order'] ?? '0', FILTER_VALIDATE_INT);
            $featured = isset($_POST['is_featured']) ? 1 : 0;

            $categoryCheck = $pdo->prepare('SELECT id FROM product_categories WHERE id=:id AND is_active=1 LIMIT 1');
            $categoryCheck->execute(['id' => $categoryId]);
            if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || $name === '' || mb_strlen($name) > 190
                || !$categoryCheck->fetchColumn() || $price === false || $price < 0 || mb_strlen($description) > 10000
                || mb_strlen($size) > 60 || mb_strlen($imagePath) > 500 || mb_strlen($imageAlt) > 190
                || ($imagePath !== '' && (str_contains($imagePath, '..') || preg_match('/^(https?:|\/|\\\\)/i', $imagePath)))
                || ($stockRaw !== '' && ($stock === false || $stock < 0)) || !in_array($status, $allowedStatuses, true)
                || $displayOrder === false) {
                throw new InvalidArgumentException('Check the required fields, price, category, status, and relative image path.');
            }
            $values = ['category_id' => $categoryId, 'slug' => $slug, 'name' => $name, 'description' => $description ?: null,
                'price' => $price, 'size_label' => $size ?: null, 'image_path' => $imagePath ?: null,
                'image_alt' => $imageAlt ?: null, 'stock_quantity' => $stock, 'status' => $status,
                'is_featured' => $featured, 'display_order' => $displayOrder];
            if ($id > 0) {
                $statement = $pdo->prepare('UPDATE products SET category_id=:category_id, slug=:slug, name=:name, description=:description, price=:price, size_label=:size_label, image_path=:image_path, image_alt=:image_alt, stock_quantity=:stock_quantity, status=:status, is_featured=:is_featured, display_order=:display_order, updated_by=:admin_id WHERE id=:id');
                $statement->execute($values + ['admin_id' => $admin['id'], 'id' => $id]);
                $message = 'Product updated.';
            } else {
                $statement = $pdo->prepare('INSERT INTO products (category_id, slug, name, description, price, size_label, image_path, image_alt, stock_quantity, status, is_featured, display_order, created_by, updated_by) VALUES (:category_id, :slug, :name, :description, :price, :size_label, :image_path, :image_alt, :stock_quantity, :status, :is_featured, :display_order, :created_by, :updated_by)');
                $statement->execute($values + ['created_by' => $admin['id'], 'updated_by' => $admin['id']]);
                $message = 'Product created.';
            }
        } elseif ($action !== 'delete') {
            throw new InvalidArgumentException('Unknown product action.');
        }
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        $error = (string) $exception->getCode() === '23000' ? 'That product slug is already in use.' : 'The database could not save this product.';
        error_log('Fragrance Flair product save failed: ' . $exception->getMessage());
    }
}

$categories = $pdo->query('SELECT id, name, slug FROM product_categories WHERE is_active=1 ORDER BY display_order, name')->fetchAll();
$editId = filter_var($_GET['edit'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$editing = null;
if ($editId) {
    $edit = $pdo->prepare('SELECT * FROM products WHERE id=:id LIMIT 1');
    $edit->execute(['id' => $editId]);
    $editing = $edit->fetch() ?: null;
}
$search = trim((string) ($_GET['q'] ?? ''));
$categoryFilter = trim((string) ($_GET['category'] ?? ''));
$query = 'SELECT p.id, p.slug, p.name, p.price, p.status, p.image_path, p.stock_quantity, c.name AS category_name FROM products p INNER JOIN product_categories c ON c.id=p.category_id WHERE 1=1';
$params = [];
if ($search !== '') { $query .= ' AND (p.name LIKE :search_name OR p.slug LIKE :search_slug)'; $params['search_name'] = '%' . $search . '%'; $params['search_slug'] = '%' . $search . '%'; }
if ($categoryFilter !== '') { $query .= ' AND c.slug=:category'; $params['category'] = $categoryFilter; }
$query .= ' ORDER BY c.display_order, p.display_order, p.name LIMIT 250';
$list = $pdo->prepare($query);
$list->execute($params);
$products = $list->fetchAll();
$value = static fn(string $key, mixed $fallback = ''): string => h((string) ($editing[$key] ?? $fallback));
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Product Catalogue | Fragrance Flair CRM</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"><link rel="stylesheet" href="assets/admin.css"></head>
<body class="admin-dashboard-page">
  <!-- The admin navigation keeps product management one click from the CRM dashboard. -->
  <?php require __DIR__ . '/partials/sidebar.php'; ?>
  <main class="container-fluid px-lg-5 py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4"><div><p class="admin-kicker mb-1">STOREFRONT CATALOGUE</p><h1 class="h2 mb-1">Products</h1><p class="text-secondary mb-0">Create, edit, publish, archive, or permanently delete products. Past order snapshots are retained.</p></div><a href="products.php" class="btn btn-dark"><i class="bi bi-plus-lg" aria-hidden="true"></i> New product</a></div>
    <?php if ($message): ?><div class="alert alert-success" role="status"><?= h($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif; ?>
    <div class="row g-4">
      <!-- Fixed-field admin form validates relative image paths and uses a CSRF token. -->
      <section class="col-12 col-xl-5" aria-labelledby="product-form-title"><div class="card"><div class="card-body p-4"><h2 class="h5 mb-3" id="product-form-title"><?= $editing ? 'Edit product' : 'Add product' ?></h2>
        <form method="post" action="products.php<?= $editing ? '?edit=' . (int) $editing['id'] : '' ?>"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
          <div class="row g-3"><div class="col-12"><label class="form-label" for="product-name">Product name</label><input class="form-control" id="product-name" name="name" maxlength="190" required value="<?= $value('name') ?>"></div>
            <div class="col-sm-7"><label class="form-label" for="product-slug">Slug</label><input class="form-control" id="product-slug" name="slug" pattern="[a-z0-9]+(-[a-z0-9]+)*" maxlength="160" required value="<?= $value('slug') ?>"><div class="form-text">Used by the existing product detail URL.</div></div>
            <div class="col-sm-5"><label class="form-label" for="product-price">Price (NGN)</label><input class="form-control" id="product-price" name="price" type="number" min="0" step="0.01" required value="<?= $value('price', '0') ?>"></div>
            <div class="col-md-7"><label class="form-label" for="product-category">Category</label><select class="form-select" id="product-category" name="category_id" required><option value="">Choose category</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= (int) ($editing['category_id'] ?? 0) === (int) $category['id'] ? 'selected' : '' ?>><?= h($category['name']) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-5"><label class="form-label" for="product-status">Status</label><select class="form-select" id="product-status" name="status"><?php foreach ($allowedStatuses as $status): ?><option value="<?= h($status) ?>" <?= ($editing['status'] ?? 'active') === $status ? 'selected' : '' ?>><?= h(ucwords(str_replace('_', ' ', $status))) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-6"><label class="form-label" for="product-size">Size label</label><input class="form-control" id="product-size" name="size_label" maxlength="60" value="<?= $value('size_label') ?>" placeholder="e.g. 100 ml"></div>
            <div class="col-md-6"><label class="form-label" for="product-stock">Stock quantity</label><input class="form-control" id="product-stock" name="stock_quantity" type="number" min="0" value="<?= $value('stock_quantity') ?>"><div class="form-text">Use 0 to mark out of stock, a positive number for available units, or leave blank when stock is not tracked.</div></div>
            <div class="col-12"><label class="form-label" for="product-image">Image path</label><input class="form-control" id="product-image" name="image_path" maxlength="500" value="<?= $value('image_path') ?>" placeholder="img/perfumes/example.png"><div class="form-text">Use a path inside the project. Remote URLs and parent-directory paths are blocked.</div></div>
            <div class="col-12"><label class="form-label" for="product-image-alt">Image alt text</label><input class="form-control" id="product-image-alt" name="image_alt" maxlength="190" value="<?= $value('image_alt') ?>"></div>
            <div class="col-12"><label class="form-label" for="product-description">Short description</label><textarea class="form-control" id="product-description" name="description" rows="4" maxlength="10000"><?= $value('description') ?></textarea></div>
            <div class="col-md-6"><label class="form-label" for="product-order">Display order</label><input class="form-control" id="product-order" name="display_order" type="number" value="<?= $value('display_order', '0') ?>"></div>
            <div class="col-md-6 d-flex align-items-end"><div class="form-check mb-2"><input class="form-check-input" id="product-featured" name="is_featured" type="checkbox" value="1" <?= !empty($editing['is_featured']) ? 'checked' : '' ?>><label class="form-check-label" for="product-featured">Feature this product</label></div></div>
            <div class="col-12 d-flex gap-2"><button class="btn btn-dark" type="submit"><?= $editing ? 'Save changes' : 'Create product' ?></button><?php if ($editing): ?><a class="btn btn-outline-secondary" href="products.php">Cancel</a><?php endif; ?></div>
          </div>
        </form>
      </div></div></section>
      <!-- Catalogue table includes a prepared search filter and status/category view. -->
      <section class="col-12 col-xl-7" aria-labelledby="catalogue-list-title"><div class="card"><div class="card-body p-4"><div class="d-flex justify-content-between align-items-center gap-3 mb-3"><h2 class="h5 mb-0" id="catalogue-list-title">Catalogue products</h2><span class="text-secondary small"><?= count($products) ?> shown</span></div>
        <form class="row g-2 mb-3" method="get"><div class="col"><input class="form-control" name="q" value="<?= h($search) ?>" placeholder="Search name or slug"></div><div class="col-auto"><select class="form-select" name="category"><option value="">All categories</option><?php foreach ($categories as $category): ?><option value="<?= h($category['slug']) ?>" <?= $categoryFilter === $category['slug'] ? 'selected' : '' ?>><?= h($category['name']) ?></option><?php endforeach; ?></select></div><div class="col-auto"><button class="btn btn-outline-dark" type="submit">Filter</button></div></form>
        <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Product</th><th>Category</th><th>Price</th><th>Catalogue status</th><th>Stock</th><th><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
        <?php foreach ($products as $product): ?><tr><td><strong><?= h($product['name']) ?></strong><div class="small text-secondary"><?= h($product['slug']) ?></div></td><td><?= h($product['category_name']) ?></td><td>₦<?= number_format((float) $product['price'], 0) ?></td><td><span class="badge text-bg-light"><?= h(ucwords(str_replace('_', ' ', $product['status']))) ?></span></td><td><?php if ($product['stock_quantity'] === null): ?><span class="badge text-bg-secondary">Not tracked</span><?php elseif ((int) $product['stock_quantity'] === 0): ?><span class="badge text-bg-danger">Out of stock</span><?php else: ?><span class="badge text-bg-success">In stock · <?= number_format((int) $product['stock_quantity']) ?></span><?php endif; ?></td><td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-dark" href="products.php?edit=<?= (int) $product['id'] ?>">Edit</a><?php if ((int) ($product['stock_quantity'] ?? -1) !== 0): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="mark_out_of_stock"><input type="hidden" name="id" value="<?= (int) $product['id'] ?>"><button class="btn btn-sm btn-outline-warning" type="submit">Mark out of stock</button></form><?php endif; ?><?php if ($product['status'] !== 'archived'): ?><form method="post" class="d-inline" onsubmit="return confirm('Archive this product from the storefront?')"><?= csrf_field() ?><input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?= (int) $product['id'] ?>"><button class="btn btn-sm btn-outline-danger" type="submit">Archive</button></form><?php endif; ?><form method="post" class="d-inline" onsubmit="return confirm('Permanently delete this product? Existing order history is kept, but this cannot be undone.')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $product['id'] ?>"><button class="btn btn-sm btn-danger" type="submit">Delete</button></form></td></tr><?php endforeach; ?>
        <?php if (!$products): ?><tr><td colspan="5" class="text-center text-secondary py-4">No products match. Add one with the form.</td></tr><?php endif; ?>
        </tbody></table></div>
      </div></div></section>
    </div>
  </main></div>
</body></html>
