// Show saved bag items and apply the two-bakhoor offer automatically when a pair is in the bag.
(() => {
  const host = document.querySelector('#cart-content');
  if (!host) return;
  const esc = value => String(value).replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
  const naira = value => `₦${Number(value).toLocaleString('en-NG')}`;
  // Recover safely if this browser has no bag yet or its saved JSON is damaged.
  const read = () => { try { return JSON.parse(localStorage.getItem('ff-cart') || '[]'); } catch { return []; } };
  function render() {
    const cart = read();
    if (!cart.length) { host.innerHTML = '<div class="empty-cart"><i class="ri-shopping-bag-3-line" aria-hidden="true"></i><h2>Your bag is waiting for a scent.</h2><a class="button button-dark" href="fine-perfumes.html">Browse fine perfumes</a></div>'; return; }
    const itemsTotal = cart.reduce((sum, item) => sum + Number(item.price) * Number(item.quantity), 0);
    const bakhoorCount = cart.filter(item => item.category === 'bakhoor').reduce((sum, item) => sum + Number(item.quantity), 0);
    const offerDiscount = Math.floor(bakhoorCount / 2) * 1500;
    const subtotal = itemsTotal - offerDiscount;
    host.innerHTML = `<div class="cart-layout"><div class="cart-items">${cart.map(item => `<article class="cart-item">${item.image ? `<img src="${esc(encodeURI(item.image))}" alt="${esc(item.name)} product photo">` : '<div class="cart-item-image-placeholder" aria-label="Product photo coming soon">Photo coming soon</div>'}<div class="cart-item-details"><h2><a href="${esc(item.url || 'fine-perfumes.html')}">${esc(item.name)}</a></h2><p>${naira(item.price)} each</p>${item.size ? `<span class="cart-item-size">${esc(item.size)}</span>` : ''}<label>Quantity <input class="cart-quantity" type="number" min="1" max="99" value="${Number(item.quantity)}" data-item="${esc(item.name)}"></label></div><strong>${naira(Number(item.price) * Number(item.quantity))}</strong><button type="button" class="remove-cart-item" data-item="${esc(item.name)}" aria-label="Remove ${esc(item.name)}">Remove</button></article>`).join('')}</div><aside class="cart-summary"><h2>Summary</h2><p class="cart-summary-line"><span>Items total</span><strong>${naira(itemsTotal)}</strong></p>${offerDiscount ? `<p class="cart-summary-line cart-summary-promo"><span>Bakhoor pair offer</span><strong>−${naira(offerDiscount)}</strong></p>` : ''}<p class="cart-summary-line cart-summary-total"><span>Subtotal</span><strong>${naira(subtotal)}</strong></p><small>Delivery is calculated at checkout.</small><a class="button button-dark" href="checkout.html">Proceed to checkout <i class="ri-arrow-right-line" aria-hidden="true"></i></a><a class="cart-continue-link" href="products.html">Continue browsing</a></aside></div>`;
  }
  host.addEventListener('change', event => {
    if (!event.target.matches('.cart-quantity')) return;
    const cart = read(); const item = cart.find(row => row.name === event.target.dataset.item);
    if (item) { item.quantity = Math.max(1, Math.min(99, Number(event.target.value) || 1)); localStorage.setItem('ff-cart', JSON.stringify(cart)); render(); window.updateCartCount?.(); }
  });
  host.addEventListener('click', event => {
    const button = event.target.closest('.remove-cart-item'); if (!button) return;
    localStorage.setItem('ff-cart', JSON.stringify(read().filter(row => row.name !== button.dataset.item))); render(); window.updateCartCount?.();
  });
  render();
})();

