// Render bakhoor, oil and accessory cards with dedicated detail-page links.
(() => {
  const init = () => {
  if (!Array.isArray(window.ritualProducts)) return;
  const category = document.body.dataset.ritualCategory;
  const naira = amount => `₦${Number(amount).toLocaleString('en-NG')}`;
  const esc = value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const slugFor = item => item.name.toLowerCase().replace(/[^a-z0-9]+/g, '-');
  const card = (item,index) => {
    const slug = slugFor(item);
    const detailUrl = item.url || `${slug}.html`;
    const image = item.image
      ? `<a class="ritual-product-image-link" href="${detailUrl}" aria-label="View ${esc(item.name)} details"><img src="${esc(encodeURI(item.image))}" alt="${esc(item.name)} product photo" loading="lazy"></a>${item.imageNote ? `<span class="reference-photo-tag">${esc(item.imageNote)}</span>` : ''}`
      : `<a class="ritual-photo-placeholder" href="${detailUrl}" aria-label="View ${esc(item.name)} details"><i class="ri-image-line" aria-hidden="true"></i><span>Photo coming soon · View details</span></a>`;
    const type = item.category === 'bakhoor' ? 'BAKHOOR · 50 ML' : item.category === 'oil' ? 'PERFUME OIL · 10 ML' : 'BAKHOOR ACCESSORY';
    const bagButton = item.availability === 'coming-soon'
      ? '<button class="button button-dark ritual-add-to-bag" type="button" disabled>Coming soon</button>'
      : `<button class="button button-dark ritual-add-to-bag" type="button" data-product="${esc(item.name)}"><i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag</button>`;
    return `<article class="ritual-product-card" id="${slug}" data-aos="fade-up" data-aos-delay="${(index%4)*60}">
      <div class="ritual-product-image">${image}</div>
      <div class="ritual-product-copy"><p class="eyebrow">${type}</p><h2><a href="${detailUrl}">${esc(item.name)}</a></h2><a class="ritual-details-link" href="${detailUrl}">View product details</a>${item.size ? `<p class="ritual-product-size">${esc(item.size)}</p>` : ''}<p class="ritual-product-price">${naira(item.price)}</p>${bagButton}</div>
    </article>`;
  };
  const productsGrid = document.querySelector('#ritual-products-grid');
  const accessoriesGrid = document.querySelector('#ritual-accessories-grid');
  const products = window.ritualProducts.filter(item => item.category === category);
  if (productsGrid) productsGrid.innerHTML = products.map(card).join('');
  if (accessoriesGrid) accessoriesGrid.innerHTML = window.ritualProducts.filter(item => item.category === 'accessory').map((item,index) => card(item,index)).join('');
  window.refreshAos?.();
  // Add-to-bag buttons remain separate from product links and save to the browser bag.
  document.querySelectorAll('.ritual-products-grid').forEach(grid => grid.addEventListener('click', event => {
    const button = event.target.closest('.ritual-add-to-bag');
    if (!button || button.disabled) return;
    const item = window.ritualProducts.find(product => product.name === button.dataset.product);
    if (!item) return;
    let cart = [];
    try { cart = JSON.parse(localStorage.getItem('ff-cart') || '[]'); } catch { cart = []; }
    const itemUrl = item.url || `${item.name.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.html`;
    const existing = cart.find(row => row.name === item.name);
    if (existing) existing.quantity = Math.min(99, Number(existing.quantity) + 1);
    else cart.push({slug:item.slug, name:item.name,price:Number(item.price),image:item.image,url:itemUrl,quantity:1,category:item.category,size:item.size});
    localStorage.setItem('ff-cart', JSON.stringify(cart));
    window.updateCartCount?.();
    button.innerHTML = '<i class="ri-check-line" aria-hidden="true"></i> Added';
    window.setTimeout(() => { button.innerHTML = '<i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag'; }, 1100);
  }));
  };
  if (window.ffRitualCatalogReady) window.ffRitualCatalogReady.then(init); else init();
})();
