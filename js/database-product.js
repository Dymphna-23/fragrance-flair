// Add a database-managed item to the same browser bag used by static product pages.
(() => {
  const product = window.fragranceFlairProduct;
  const button = document.querySelector('#database-product-add');
  if (!product || !button) return;
  button.addEventListener('click', () => {
    const quantity = Math.max(1, Math.min(99, Number(document.querySelector('#database-product-quantity').value) || 1));
    let cart = [];
    try { cart = JSON.parse(localStorage.getItem('ff-cart') || '[]'); } catch { cart = []; }
    const existing = cart.find(item => item.slug === product.slug || item.name === product.name);
    if (existing) existing.quantity = Math.min(99, Number(existing.quantity) + quantity);
    else cart.push({...product, quantity});
    localStorage.setItem('ff-cart', JSON.stringify(cart));
    window.updateCartCount?.();
    button.innerHTML = '<i class="ri-check-line" aria-hidden="true"></i> Added';
    document.querySelector('#database-product-message').textContent = `${product.name} added to your bag.`;
    window.setTimeout(() => { button.innerHTML = '<i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag'; }, 1100);
  });
})();
