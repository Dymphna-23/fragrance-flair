// Render the bakhoor, oil and burner price list; bag entries stay in browser storage for this frontend phase.
(() => {
  if (!Array.isArray(window.ritualProducts)) return;
  const category = document.body.dataset.ritualCategory;
  const naira = amount => `₦${Number(amount).toLocaleString('en-NG')}`;
  const esc = value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const card = (item,index) => `<article class="ritual-product-card" id="${item.name.toLowerCase().replace(/[^a-z0-9]+/g,'-')}" data-aos="fade-up" data-aos-delay="${(index%4)*60}">
    <div class="ritual-product-image">${item.image ? `<img src="${esc(encodeURI(item.image))}" alt="${esc(item.name)} product photo" loading="lazy">${item.imageNote ? `<span class="reference-photo-tag">${esc(item.imageNote)}</span>` : ""}` : '<div class="ritual-photo-placeholder"><i class="ri-image-line" aria-hidden="true"></i><span>Photo coming soon</span></div>'}</div>
    <div class="ritual-product-copy"><p class="eyebrow">${item.category === 'bakhoor' ? 'BAKHOOR · 50 ML' : item.category === 'oil' ? 'PERFUME OIL · 10 ML' : 'BAKHOOR ACCESSORY'}</p><h2>${esc(item.name)}</h2>${item.size ? `<p class="ritual-product-size">${esc(item.size)}</p>` : ''}<p class="ritual-product-price">${naira(item.price)}</p><button class="button button-dark ritual-add-to-bag" type="button" data-product="${esc(item.name)}"><i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag</button></div>
  </article>`;
  const productsGrid = document.querySelector('#ritual-products-grid');
  const accessoriesGrid = document.querySelector('#ritual-accessories-grid');
  const products = window.ritualProducts.filter(item => item.category === category);
  if (productsGrid) productsGrid.innerHTML = products.map(card).join('');
  if (accessoriesGrid) accessoriesGrid.innerHTML = window.ritualProducts.filter(item => item.category === 'accessory').map((item,index) => card(item,index)).join('');
  window.refreshAos?.();
  // Put a selected item into the same local bag used by the perfume catalogue.
  document.querySelectorAll('.ritual-products-grid').forEach(grid => grid.addEventListener('click', event => {
    const button = event.target.closest('.ritual-add-to-bag');
    if (!button) return;
    const item = window.ritualProducts.find(product => product.name === button.dataset.product);
    if (!item) return;
    let cart = [];
    try { cart = JSON.parse(localStorage.getItem('ff-cart') || '[]'); } catch { cart = []; }
    const itemUrl = `${window.location.pathname.split('/').pop()}#${item.name.toLowerCase().replace(/[^a-z0-9]+/g,'-')}`;
    const existing = cart.find(row => row.name === item.name);
    if (existing) existing.quantity += 1;
    else cart.push({name:item.name,price:Number(item.price),image:item.image,url:itemUrl,quantity:1,category:item.category,size:item.size});
    localStorage.setItem('ff-cart', JSON.stringify(cart));
    window.updateCartCount?.();
    button.innerHTML = '<i class="ri-check-line" aria-hidden="true"></i> Added';
    window.setTimeout(() => { button.innerHTML = '<i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag'; }, 1100);
  }));
})();

