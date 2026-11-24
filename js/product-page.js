// Populate each static perfume URL from the shared catalog, render recommendations, and handle its bag action.
(() => {
  const init = () => {
  const host = document.querySelector('#product-detail');
  if (!host || !Array.isArray(window.finePerfumes)) return;
  const product = window.finePerfumes.find(item => item.slug === document.body.dataset.productSlug);
  if (!product) { host.innerHTML = '<div class="empty-state"><h1>Perfume not found</h1><a href="../fine-perfumes.html">Return to Fine Perfumes</a></div>'; return; }
  const esc = value => String(value).replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
  const naira = value => `₦${Number(value).toLocaleString('en-NG')}`;
  const root = document.body.dataset.root || '';
  const productUrl = item => `${root}${item.url || `${encodeURIComponent(item.slug)}.html`}`;
  const image = product.image ? `<img src="../${esc(product.image)}" alt="${esc(product.name)} perfume bottle">` : '<div class="product-detail-placeholder"><span>Photo coming soon</span></div>';
  host.innerHTML = `<nav class="breadcrumbs" aria-label="Breadcrumb"><a href="../fine-perfumes.html">Fine Perfumes</a><i class="ri-arrow-right-s-line" aria-hidden="true"></i><span>${esc(product.name)}</span></nav><div class="product-detail-grid"><div class="product-detail-visual">${image}</div><div class="product-detail-copy"><p class="eyebrow">FRAGRANCE FLAIR · FINE PERFUMES</p><h1>${esc(product.name)}</h1><p class="product-detail-price">${naira(product.price)}</p><p class="product-detail-description">${esc(product.description)}</p><div class="product-detail-stock">Available to add to your bag</div><div class="product-detail-actions"><label for="product-quantity">Quantity</label><input id="product-quantity" type="number" min="1" max="99" value="1"><button id="product-add-to-cart" class="button button-dark" type="button"><i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag</button></div><p id="product-add-message" class="product-add-message" aria-live="polite"></p><a class="product-back-link" href="../fine-perfumes.html"><i class="ri-arrow-left-line" aria-hidden="true"></i> Continue exploring fine perfumes</a><p class="product-detail-note">Sign in is required to place an order. Online payment setup is pending.</p></div></div>`;
  document.title = `${product.name} | Fragrance Flair`;
  document.querySelector('meta[name="description"]')?.setAttribute('content', product.description);

  const readCart = () => { try { return JSON.parse(localStorage.getItem('ff-cart') || '[]'); } catch { return []; } };
  const addToBag = (item, quantity) => {
    const cart = readCart();
    const existing = cart.find(row => row.name === item.name);
    if (existing) existing.quantity = Math.min(99, Number(existing.quantity) + quantity);
    else cart.push({ slug: item.slug, name: item.name, price: Number(item.price), image: item.image, url: productUrl(item), quantity, category: 'fine-perfumes' });
    localStorage.setItem('ff-cart', JSON.stringify(cart));
    window.updateCartCount?.();
  };
  document.querySelector('#product-add-to-cart').addEventListener('click', () => {
    const qty = Math.max(1, Math.min(99, Number(document.querySelector('#product-quantity').value) || 1));
    addToBag(product, qty);
    document.querySelector('#product-add-message').textContent = `${product.name} added to your bag.`;
  });

  // Group broad scent cues from descriptions so recommendations share a similar feel.
  const families = {
    gourmand: /vanilla|sweet|candy|caramel|chocolate|coffee|cacao|praline|marshmallow|creamy|latte|gourmand|honey|sugar|toffee|milk/i,
    woods: /oud|woody|woods|leather|tobacco|smoky|incense|sandalwood|amberwood|sequoia|cedar/i,
    amber: /amber|warm|spice|spicy|cinnamon|saffron|cardamom|nutmeg|pepper|benzoin/i,
    fresh: /fresh|citrus|mint|bergamot|breezy|aquatic|cool|crisp|tropical|pineapple|apple|fruity|fruit/i,
    floral: /floral|florals|rose|jasmine|blossom|flower/i
  };
  const tagsFor = item => Object.entries(families).filter(([, pattern]) => pattern.test(`${item.name} ${item.description}`)).map(([tag]) => tag);
  const wanted = new Set(tagsFor(product));
  const hash = value => [...value].reduce((sum, char) => (sum * 31 + char.charCodeAt(0)) >>> 0, 7);
  // Pick four distinct products that share the most scent families; ties stay stable per perfume.
  const recommendations = window.finePerfumes.filter(item => item.name !== product.name).map(item => {
    const overlap = tagsFor(item).filter(tag => wanted.has(tag)).length;
    return { item, overlap, tie: hash(`${product.slug}:${item.slug}`) };
  }).sort((a, b) => b.overlap - a.overlap || a.tie - b.tie).slice(0, 4).map(entry => entry.item);
  const cards = recommendations.map((item, index) => `<article class="recommended-card" data-aos="fade-up" data-aos-delay="${index * 70}"><a class="recommended-image${item.image ? '' : ' perfume-image-placeholder'}" href="${esc(productUrl(item))}">${item.image ? `<img src="${root}${esc(item.image)}" alt="${esc(item.imageAlt || item.name)}" loading="lazy">` : '<span>Photo coming soon</span>'}</a><div class="recommended-copy"><h3><a href="${esc(productUrl(item))}">${esc(item.name)}</a></h3><p class="perfume-price">${naira(item.price)}</p><p class="recommended-description">${esc(item.description)}</p><a class="text-link" href="${esc(productUrl(item))}">View perfume</a><button class="button button-dark recommended-add" type="button" data-recommend-product="${esc(item.name)}"><i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag</button></div></article>`).join('');
  // Append the related-products section after the main perfume details.
  host.insertAdjacentHTML('beforeend', `<section class="recommended-section" aria-labelledby="recommended-heading"><div class="recommended-heading"><p class="eyebrow">FIND YOUR NEXT FAVOURITE</p><h2 id="recommended-heading">You may also <em>like.</em></h2><p>More scents with a similar feel to ${esc(product.name)}.</p></div><div class="recommended-grid">${cards}</div><p class="recommended-message" aria-live="polite"></p></section>`);
  if (typeof window.refreshAos === 'function') {
    window.refreshAos();
  } else {
    // Keep dynamically added recommendations visible when the AOS script is unavailable.
    host.querySelectorAll('.recommended-card[data-aos]').forEach(card => card.removeAttribute('data-aos'));
  }
  // Suggested items use the same browser-local bag as the main product.
  host.querySelector('.recommended-grid').addEventListener('click', event => {
    const button = event.target.closest('.recommended-add');
    if (!button) return;
    const item = recommendations.find(candidate => candidate.name === button.dataset.recommendProduct);
    if (!item) return;
    addToBag(item, 1);
    host.querySelector('.recommended-message').textContent = `${item.name} added to your bag.`;
    button.innerHTML = '<i class="ri-check-line" aria-hidden="true"></i> Added';
    window.setTimeout(() => { button.innerHTML = '<i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag'; }, 1100);
  });
  };
  if (window.ffFineCatalogReady) window.ffFineCatalogReady.then(init); else init();
})();



