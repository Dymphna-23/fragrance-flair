// Build dedicated detail pages and related-item links from the ritual product data.
(() => {
  const init = () => {
  const host = document.querySelector('#ritual-product-detail');
  if (!host || !Array.isArray(window.ritualProducts)) return;
  const product = window.ritualProducts.find(item => item.slug === document.body.dataset.ritualProductSlug || item.name.toLowerCase().replace(/[^a-z0-9]+/g, '-') === document.body.dataset.ritualProductSlug);
  const esc = value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const naira = value => `₦${Number(value).toLocaleString('en-NG')}`;
  const slugFor = item => item.name.toLowerCase().replace(/[^a-z0-9]+/g, '-');
  const listPage = item => item.category === 'oil' ? 'perfume-oils.html' : 'bakhoor.html';
  if (!product) {
    host.innerHTML = '<div class="empty-state"><h1>Product not found</h1><a href="bakhoor.html">Return to products</a></div>';
    return;
  }
  const image = product.image
    ? `<img src="${esc(encodeURI(product.image))}" alt="${esc(product.name)} product photo">`
    : '<div class="product-detail-placeholder"><span>Photo coming soon</span></div>';
  const descriptions = {
    'Sandal Oud':'A warm, woody oud incense for filling your home with a rich fragrance.',
    'Halut 2':'A home-fragrance bakhoor selected for a welcoming and comforting atmosphere.',
    'Juri':'A floral-leaning bakhoor with a soft, inviting scent for your home.',
    'Bury':'A fragrant bakhoor for adding warmth to your everyday home ritual.',
    'Fitri':'A smooth, comforting bakhoor made for a welcoming space.',
    'Red Tobacco':'A bold, warm perfume oil with rich tobacco-inspired character.',
    'Maracuja Musk':'A soft, fruity musk perfume oil for a smooth everyday scent.',
    'Clay burner':'A colourful clay burner for enjoying bakhoor at home. Choose from the available colours shown in the product photo.',
    'Ceramic Burner':'A decorative ceramic burner made for your home bakhoor ritual.',
    'Charcoal':'Charcoal tablets to warm bakhoor and release its rich fragrance.',
    'Gas lighter':'A handy lighter for lighting charcoal safely and conveniently.'
  };
  const backLink = listPage(product);
  if (product.availability === 'coming-soon') {
    host.innerHTML = `<nav class="breadcrumbs" aria-label="Breadcrumb"><a href="${backLink}">Products</a><i class="ri-arrow-right-s-line" aria-hidden="true"></i><span>${esc(product.name)}</span></nav><div class="product-detail-grid"><div class="product-detail-visual">${image}</div><div class="product-detail-copy"><p class="eyebrow">FRAGRANCE FLAIR · ${product.category === 'oil' ? 'PERFUME OIL' : product.category === 'bakhoor' ? 'BAKHOOR' : 'HOME FRAGRANCE'}</p><span class="coming-soon-label">COMING SOON</span><h1>${esc(product.name)}</h1><p class="product-detail-price">${naira(product.price)}</p><p class="product-detail-description">We’re preparing this Fragrance Flair product. Check back soon for availability.</p><a class="product-back-link" href="${backLink}"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back to products</a></div></div>`;
    document.title = `${product.name} — Coming Soon | Fragrance Flair`;
    return;
  }
  const related = window.ritualProducts.filter(item => item.category === product.category && item.name !== product.name).slice(0,4);
  const relatedTitle = product.category === 'bakhoor' ? 'More bakhoor' : product.category === 'oil' ? 'More perfume oils' : 'Related accessories';
  const cards = related.map(item => {
    const slug = slugFor(item);
    const itemUrl = item.url || `${slug}.html`;
    return `<article class="ritual-related-card"><a href="${itemUrl}">${item.image ? `<img src="${esc(encodeURI(item.image))}" alt="${esc(item.imageAlt || item.name)}" loading="lazy">` : '<div class="ritual-related-placeholder">Photo coming soon</div>'}</a><div><h3><a href="${itemUrl}">${esc(item.name)}</a></h3><p>${naira(item.price)}</p><a class="text-link" href="${itemUrl}">View product</a></div></article>`;
  }).join('');
  host.innerHTML = `<nav class="breadcrumbs" aria-label="Breadcrumb"><a href="${backLink}">${product.category === 'oil' ? 'Perfume oils' : product.category === 'bakhoor' ? 'Bakhoor &amp; incense' : 'Bakhoor accessories'}</a><i class="ri-arrow-right-s-line" aria-hidden="true"></i><span>${esc(product.name)}</span></nav><div class="product-detail-grid"><div class="product-detail-visual">${image}</div><div class="product-detail-copy"><p class="eyebrow">FRAGRANCE FLAIR · ${product.category === 'oil' ? 'PERFUME OIL' : product.category === 'bakhoor' ? 'BAKHOOR' : 'HOME FRAGRANCE'}</p><h1>${esc(product.name)}</h1>${product.size ? `<p class="ritual-detail-size">${esc(product.size)}</p>` : ''}<p class="product-detail-price">${naira(product.price)}</p><p class="product-detail-description">${esc(descriptions[product.name] || 'An essential from the Fragrance Flair collection.')}</p><div class="product-detail-stock">Available to add to your bag</div><div class="product-detail-actions"><label for="product-quantity">Quantity</label><input id="product-quantity" type="number" min="1" max="99" value="1"><button id="product-add-to-cart" class="button button-dark" type="button"><i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag</button></div><p id="product-add-message" class="product-add-message" aria-live="polite"></p><a class="product-back-link" href="${backLink}"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back to products</a><p class="product-detail-note">Sign in is required to place an order. Online payment setup is pending.</p></div></div><section class="ritual-related-section"><div class="recommended-heading"><p class="eyebrow">EXPLORE THE COLLECTION</p><h2>${relatedTitle}.</h2></div><div class="ritual-related-grid">${cards}</div></section>`;
  document.title = `${product.name} | Fragrance Flair`;
  document.querySelector('meta[name="description"]')?.setAttribute('content', descriptions[product.name] || `${product.name} from Fragrance Flair.`);
  // Save the selected item in the shared browser-local shopping bag.
  document.querySelector('#product-add-to-cart').addEventListener('click', () => {
    const quantity = Math.max(1, Math.min(99, Number(document.querySelector('#product-quantity').value) || 1));
    let cart = [];
    try { cart = JSON.parse(localStorage.getItem('ff-cart') || '[]'); } catch { cart = []; }
    const existing = cart.find(row => row.name === product.name);
    if (existing) existing.quantity = Math.min(99, Number(existing.quantity) + quantity);
    else cart.push({slug:product.slug, name:product.name,price:Number(product.price),image:product.image,url:product.url || `${slugFor(product)}.html`,quantity,category:product.category,size:product.size});
    localStorage.setItem('ff-cart', JSON.stringify(cart));
    window.updateCartCount?.();
    document.querySelector('#product-add-message').textContent = `${product.name} added to your bag.`;
  });
  window.refreshAos?.();
  };
  if (window.ffRitualCatalogReady) window.ffRitualCatalogReady.then(init); else init();
})();
