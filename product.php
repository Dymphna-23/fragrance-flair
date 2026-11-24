<?php
/** Database-backed detail view for products added from the CRM without a prebuilt static page. */
declare(strict_types=1);
require_once __DIR__ . '/backend/includes/bootstrap.php';
require_once __DIR__ . '/backend/includes/customer_auth.php';

$slug = trim((string) ($_GET['slug'] ?? ''));
$statement = db()->prepare("SELECT p.*, c.name AS category_name, c.slug AS category_slug FROM products p INNER JOIN product_categories c ON c.id=p.category_id WHERE p.slug=:slug AND p.status IN ('active','coming_soon') AND c.is_active=1 LIMIT 1");
$statement->execute(['slug' => $slug]);
$product = $statement->fetch();
if (!$product) {
    http_response_code(404);
}

function product_href(array $row): string
{
    $root = __DIR__;
    $fine = $root . '/perfumes/' . $row['slug'] . '.html';
    $ritual = $root . '/' . $row['slug'] . '.html';
    if ($row['category_slug'] === 'fine-perfumes' && is_file($fine)) return 'perfumes/' . rawurlencode($row['slug']) . '.html';
    if (is_file($ritual)) return rawurlencode($row['slug']) . '.html';
    return 'product.php?slug=' . rawurlencode($row['slug']);
}

$related = [];
if ($product) {
    $relatedQuery = db()->prepare("SELECT p.slug,p.name,p.price,p.image_path,p.image_alt,p.status,c.slug AS category_slug FROM products p JOIN product_categories c ON c.id=p.category_id WHERE p.category_id=:category AND p.id<>:id AND p.status IN ('active','coming_soon') ORDER BY p.is_featured DESC,p.display_order,p.name LIMIT 4");
    $relatedQuery->execute(['category' => $product['category_id'], 'id' => $product['id']]);
    $related = $relatedQuery->fetchAll();
}
$siteTitle = $product ? $product['name'] . ' | Fragrance Flair' : 'Product not found | Fragrance Flair';
$cartCategory = $product && $product['category_slug'] === 'perfume-oils' ? 'oil' : ($product['category_slug'] ?? '');
$clientProduct = $product ? [
    'slug' => $product['slug'], 'name' => $product['name'], 'price' => (float) $product['price'],
    'image' => $product['image_path'] ?? '', 'url' => 'product.php?slug=' . rawurlencode($product['slug']),
    'category' => $cartCategory, 'size' => $product['size_label'] ?? '',
    'availability' => $product['status'] === 'coming_soon' ? 'coming-soon' : 'available',
] : null;
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#17101d"><title><?= h($siteTitle) ?></title><link rel="icon" href="img/ff logo white mode.png" type="image/png"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/remixicon@4.9.0/fonts/remixicon.css" rel="stylesheet"><link rel="stylesheet" href="https://unpkg.com/aos@2.3.1/dist/aos.css"><link rel="stylesheet" href="css/index.css"><link rel="stylesheet" href="css/pages.css"><script src="https://unpkg.com/aos@2.3.1/dist/aos.js" defer></script><script src="js/main.js" defer></script><?php if ($product && $product['status'] === 'active'): ?><script>window.fragranceFlairProduct = <?= json_encode($clientProduct, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?>;</script><script src="js/database-product.js" defer></script><?php endif; ?></head>
<body data-page="products">
  <!-- Static shared navigation stays available if JavaScript is unavailable. -->
  <div id="site-header"><header class="site-header"><nav class="nav-wrap" aria-label="Main navigation"><a class="brand" href="index.html" aria-label="Fragrance Flair home"><img src="img/ff logo white mode.png" alt="" width="42" height="42"><span>FRAGRANCE <b>FLAIR</b></span></a><div class="nav-search-control"><button class="nav-search-toggle" type="button" aria-label="Search perfumes" aria-expanded="false" aria-controls="nav-search-panel"><i class="ri-search-line" aria-hidden="true"></i><span class="sr-only">Search perfumes</span></button><form class="nav-search-panel" id="nav-search-panel" action="fine-perfumes.html" method="get" hidden><label class="sr-only" for="nav-search-input">Search perfumes</label><input id="nav-search-input" name="search" type="search" placeholder="Search perfumes…" autocomplete="off"><button type="submit" aria-label="Submit perfume search"><i class="ri-arrow-right-line" aria-hidden="true"></i></button></form></div><button class="menu-toggle" type="button" aria-expanded="false" aria-controls="site-menu" aria-label="Open navigation"><i class="ri-menu-3-line" aria-hidden="true"></i></button><div class="nav-menu" id="site-menu"><a href="index.html" data-nav="home">Home</a><a href="about.html" data-nav="about">About Us</a><a href="products.html" data-nav="products">Our Scents</a><a href="services.html" data-nav="services">What We Offer</a><a href="register.html" data-nav="register">Register</a><a class="nav-cart" href="cart.html" data-nav="cart">Bag <span data-cart-count>0</span></a><a class="nav-contact" href="contact.html" data-nav="contact">Contact Us <i class="ri-arrow-right-up-line" aria-hidden="true"></i></a></div></nav></header></div>
  <main><section class="section-wrap product-detail-section">
    <?php if (!$product): ?><div class="empty-state"><h1>Product not found</h1><a class="button button-dark" href="products.html">Return to products</a></div>
    <?php else: ?>
      <!-- Product details come from the database record managed in the admin catalogue. -->
      <nav class="breadcrumbs" aria-label="Breadcrumb"><a href="<?= h(match ($product['category_slug']) { 'fine-perfumes' => 'fine-perfumes.html', 'bakhoor' => 'bakhoor.html', 'perfume-oils' => 'perfume-oils.html', 'gift-sets' => 'gift-sets.html', 'bakhoor-sets' => 'bakhoor-sets.html', 'body-care' => 'body-care.html', default => 'products.html' }) ?>"><?= h($product['category_name']) ?></a><i class="ri-arrow-right-s-line" aria-hidden="true"></i><span><?= h($product['name']) ?></span></nav>
      <div class="product-detail-grid"><div class="product-detail-visual"><?php if (!empty($product['image_path'])): ?><img src="<?= h($product['image_path']) ?>" alt="<?= h($product['image_alt'] ?: $product['name']) ?>"><?php else: ?><div class="product-detail-placeholder"><span>Photo coming soon</span></div><?php endif; ?></div>
        <div class="product-detail-copy"><p class="eyebrow">FRAGRANCE FLAIR · <?= h(strtoupper($product['category_name'])) ?></p><?php if ($product['status'] === 'coming_soon'): ?><span class="coming-soon-label">COMING SOON</span><?php endif; ?><h1><?= h($product['name']) ?></h1><?php if ($product['size_label']): ?><p class="ritual-detail-size"><?= h($product['size_label']) ?></p><?php endif; ?><p class="product-detail-price">₦<?= number_format((float) $product['price'], 0) ?></p><p class="product-detail-description"><?= nl2br(h($product['description'] ?: 'A Fragrance Flair selection, chosen to make everyday moments feel special.')) ?></p>
          <?php if ($product['status'] === 'active'): ?><div class="product-detail-stock">Available to add to your bag</div><div class="product-detail-actions"><label for="database-product-quantity">Quantity</label><input id="database-product-quantity" type="number" min="1" max="99" value="1"><button id="database-product-add" class="button button-dark" type="button"><i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag</button></div><p id="database-product-message" class="product-add-message" aria-live="polite"></p><?php endif; ?><a class="product-back-link" href="<?= h(match ($product['category_slug']) { 'fine-perfumes' => 'fine-perfumes.html', 'bakhoor' => 'bakhoor.html', 'perfume-oils' => 'perfume-oils.html', 'gift-sets' => 'gift-sets.html', 'bakhoor-sets' => 'bakhoor-sets.html', 'body-care' => 'body-care.html', default => 'products.html' }) ?>"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back to <?= h($product['category_name']) ?></a><p class="product-detail-note">Sign in is required to place an order. Online payment setup is pending.</p>
        </div></div>
      <!-- Related products share this product's category and use the same database detail route. -->
      <?php if ($related): ?><section class="ritual-related-section"><div class="recommended-heading"><p class="eyebrow">EXPLORE THE COLLECTION</p><h2>More from <?= h($product['category_name']) ?>.</h2></div><div class="ritual-related-grid"><?php foreach ($related as $item): ?><article class="ritual-related-card"><a href="<?= h(product_href($item)) ?>"><?php if ($item['image_path']): ?><img src="<?= h($item['image_path']) ?>" alt="<?= h($item['image_alt'] ?: $item['name']) ?>" loading="lazy"><?php else: ?><span class="ritual-related-placeholder">Photo coming soon</span><?php endif; ?></a><div><h3><a href="<?= h(product_href($item)) ?>"><?= h($item['name']) ?></a></h3><p>₦<?= number_format((float) $item['price'], 0) ?></p><a class="text-link" href="<?= h(product_href($item)) ?>">View product</a></div></article><?php endforeach; ?></div></section><?php endif; ?>
    <?php endif; ?>
  </section></main>
  <div id="site-footer"><footer class="site-footer"><a class="brand footer-brand" href="index.html"><img src="img/ff logo white mode.png" alt="" width="40" height="40"><span>FRAGRANCE <b>FLAIR</b></span></a><p>Fragrance for the moments that matter.</p><div class="footer-links"><a href="index.html">Home</a><a href="about.html">About Us</a><a href="products.html">Our Scents</a><a href="fine-perfumes.html">Fine Perfumes</a><a href="cart.html">Shopping Bag</a><a href="services.html">What We Offer</a><a href="contact.html">Contact Us</a></div><div class="footer-bottom"><span>© <span data-current-year>2026</span> Fragrance Flair</span><a href="mailto:fragranceflair88@gmail.com">fragranceflair88@gmail.com</a><a href="tel:+2348137024291">+234 813 702 4291</a></div></footer></div>
</body></html>
