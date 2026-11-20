// Show admin-added products on their matching collection landing page.
(() => {
  const category = document.body.dataset.collectionCategory;
  const section = document.querySelector('#collection-products');
  const grid = document.querySelector('#collection-products-grid');
  if (!category || !section || !grid) return;
  const esc = value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const naira = amount => `₦${Number(amount).toLocaleString('en-NG')}`;
  const root = document.body.dataset.root || '';
  fetch(`${root}backend/api/products.php?category=${encodeURIComponent(category)}`, {cache: 'no-store'})
    .then(response => response.ok ? response.json() : null)
    .then(result => {
      if (!result?.ok || !result.products?.length) return;
      const products = result.products;
      section.hidden = false;
      if (products.some(item => item.availability === 'available')) {
        document.querySelector('[data-collection-status]').textContent = 'NOW AVAILABLE';
        document.querySelector('[data-collection-title]').textContent = `${section.dataset.collectionName} are here.`;
        document.querySelector('[data-collection-description]').textContent = `Explore the current Fragrance Flair ${section.dataset.collectionName.toLowerCase()} collection.`;
      }
      grid.innerHTML = products.map(item => {
        const detailUrl = `${root}${item.url || `product.php?slug=${encodeURIComponent(item.slug)}`}`;
        const image = item.image ? `<a class="ritual-product-image-link" href="${esc(detailUrl)}"><img src="${esc(root + item.image)}" alt="${esc(item.imageAlt || item.name)}" loading="lazy"></a>` : `<a class="ritual-photo-placeholder" href="${esc(detailUrl)}"><i class="ri-image-line" aria-hidden="true"></i><span>Photo coming soon · View details</span></a>`;
        const add = item.availability === 'coming-soon' ? '<button class="button button-dark ritual-add-to-bag" type="button" disabled>Coming soon</button>' : `<button class="button button-dark collection-add-to-bag" type="button" data-slug="${esc(item.slug)}"><i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag</button>`;
        return `<article class="ritual-product-card"><div class="ritual-product-image">${image}</div><div class="ritual-product-copy"><p class="eyebrow">${esc(section.dataset.collectionName.toUpperCase())}</p><h2><a href="${esc(detailUrl)}">${esc(item.name)}</a></h2>${item.size ? `<p class="ritual-product-size">${esc(item.size)}</p>` : ''}<p class="ritual-product-price">${naira(item.price)}</p>${add}</div></article>`;
      }).join('');
      grid.addEventListener('click', event => {
        const button = event.target.closest('.collection-add-to-bag');
        if (!button) return;
        const product = products.find(item => item.slug === button.dataset.slug);
        if (!product) return;
        let cart = [];
        try { cart = JSON.parse(localStorage.getItem('ff-cart') || '[]'); } catch { cart = []; }
        const existing = cart.find(item => item.slug === product.slug);
        if (existing) existing.quantity = Math.min(99, Number(existing.quantity) + 1);
        else cart.push({slug: product.slug, name: product.name, price: Number(product.price), image: product.image, url: `${root}${product.url}`, quantity: 1, category: product.category, size: product.size});
        localStorage.setItem('ff-cart', JSON.stringify(cart));
        window.updateCartCount?.();
        button.innerHTML = '<i class="ri-check-line" aria-hidden="true"></i> Added';
      });
      window.refreshAos?.();
    })
    .catch(() => { /* Keep the coming-soon page copy when PHP is unavailable. */ });
})();
