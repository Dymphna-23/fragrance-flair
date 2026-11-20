// Keep the shopping bag through customer sign-in and post order details only to protected PHP endpoints.
(() => {
  const summary = document.querySelector('#checkout-summary');
  const status = document.querySelector('#checkout-status');
  const form = document.querySelector('#delivery-form');
  const gate = document.querySelector('#checkout-auth-gate');
  const fieldset = document.querySelector('#checkout-fieldset');
  if (!summary || !status || !form || !gate || !fieldset) return;

  const esc = value => String(value).replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
  const naira = value => `₦${Number(value).toLocaleString('en-NG')}`;
  const slugify = value => String(value).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
  // Cart entries are only product identifiers and quantities when sent to PHP; browser prices are display-only.
  const readCart = () => {
    let saved = false;
    try {
      const saved = JSON.parse(localStorage.getItem('ff-cart') || '[]');
      return Array.isArray(saved) ? saved.filter(item => item && typeof item.name === 'string') : [];
    } catch { return []; }
  };
  const cart = readCart();

  if (!cart.length) {
    summary.innerHTML = '<h2>Your order</h2><p class="checkout-empty">Your bag is empty.</p><a class="button button-dark" href="products.html">Explore our scents</a>';
    return;
  }

  // Show an estimate from the saved bag, then replace it with server totals after order creation.
  const itemsTotal = cart.reduce((sum, item) => sum + Number(item.price || 0) * Number(item.quantity || 0), 0);
  const bakhoorCount = cart.filter(item => item.category === 'bakhoor').reduce((sum, item) => sum + Number(item.quantity || 0), 0);
  const discount = Math.floor(bakhoorCount / 2) * 1500;
  const subtotal = itemsTotal - discount;
  summary.innerHTML = `<h2>Your order</h2><div class="checkout-order-items">${cart.map(item => `<div class="checkout-order-item"><span>${esc(item.name)} <b>× ${Number(item.quantity || 0)}</b></span><strong>${naira(Number(item.price || 0) * Number(item.quantity || 0))}</strong></div>`).join('')}</div><p class="cart-summary-line"><span>Items total</span><strong>${naira(itemsTotal)}</strong></p>${discount ? `<p class="cart-summary-line cart-summary-promo"><span>Bakhoor pair offer</span><strong>−${naira(discount)}</strong></p>` : ''}<p class="cart-summary-line"><span>Delivery</span><strong>Quoted after address</strong></p><p class="cart-summary-line cart-summary-total"><span>Subtotal</span><strong>${naira(subtotal)}</strong></p><button class="button button-dark checkout-pay-button" type="button" disabled><i class="ri-lock-line" aria-hidden="true"></i> Online payment not configured</button><small>Payment stays unavailable until the secure payment provider is connected.</small>`;

  let csrfToken = '';
  // Ask PHP for the real customer session before unlocking sensitive delivery form fields.
  fetch('backend/customer/session.php', {credentials: 'same-origin', cache: 'no-store'})
    .then(async response => {
      const session = await response.json();
      csrfToken = session.csrf_token || '';
      if (session.authenticated && session.customer) {
        gate.hidden = true;
        fieldset.disabled = false;
        form.elements.csrf_token.value = csrfToken;
        status.textContent = `Signed in as ${session.customer.name}. Complete the delivery details to save an order. Payment is still disabled while provider setup is pending.`;
        await loadSavedAddresses();
      } else {
        fieldset.disabled = true;
        gate.hidden = false;
      }
    })
    .catch(() => {
      fieldset.disabled = true;
      gate.hidden = false;
      status.textContent = 'Open this site through XAMPP so PHP can confirm your customer sign-in. Delivery and payment remain locked until then.';
    });

  // Place only a server-priced pending order; this does not charge or claim to process a payment.
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (!form.reportValidity() || !csrfToken) return;
    const payload = new FormData(form);
    payload.set('cart', JSON.stringify(cart.map(item => ({slug: item.slug || slugify(item.name), quantity: Number(item.quantity || 0)}))));
    status.textContent = 'Saving your delivery details and verifying your bag…';
    const button = form.querySelector('[type="submit"]');
    button.disabled = true;
    try {
      const response = await fetch('backend/customer/create_order.php', {method: 'POST', body: payload, credentials: 'same-origin', headers: {'Accept': 'application/json'}});
      const result = await response.json();
      status.textContent = result.message || 'Please try again.';
      if (result.ok) {
        saved = true;
        localStorage.removeItem('ff-cart');
        window.updateCartCount?.();
        button.textContent = `Order ${result.order_number} saved — payment pending`;
        summary.insertAdjacentHTML('beforeend', `<p class="checkout-order-reference">Order reference: <strong>${esc(result.order_number)}</strong></p><p class="checkout-order-reference">Server-verified subtotal (delivery quoted separately): <strong>${naira(result.order_total)}</strong></p>`);
      } else if (response.status === 401) {
        gate.hidden = false;
        fieldset.disabled = true;
      }
    } catch {
      status.textContent = 'We could not reach the order service. Check that XAMPP and the CRM database are running.';
    } finally {
      button.disabled = saved;
    }
  });

  async function loadSavedAddresses() {
    const wrap = document.querySelector('#saved-address-wrap');
    const select = document.querySelector('#saved-address-select');
    if (!wrap || !select) return;
    try {
      const response = await fetch('backend/customer/profile.php', {credentials: 'same-origin', cache: 'no-store'});
      const profile = await response.json();
      if (!response.ok || !profile.ok || !profile.addresses?.length) return;
      const list = profile.addresses;
      select.innerHTML = '<option value="">Enter a new delivery address</option>' + list.map(address => `<option value="${Number(address.id)}">${esc(address.label)} — ${esc(address.city)}, ${esc(address.state_region)}${Number(address.is_default) ? ' (default)' : ''}</option>`).join('');
      wrap.hidden = false;
      const defaultAddress = list.find(address => Number(address.is_default)) || list[0];
      select.value = String(defaultAddress.id);
      applyAddress(defaultAddress);
      select.addEventListener('change', () => {
        const address = list.find(item => Number(item.id) === Number(select.value));
        if (address) applyAddress(address);
        else clearAddress();
      });
    } catch { /* A customer can still enter a new address if saved addresses cannot load. */ }
  }

  function applyAddress(address) {
    for (const [field, key] of Object.entries({recipient_name:'recipient_name', phone:'phone', address_line1:'address_line1', address_line2:'address_line2', city:'city', state_region:'state_region', delivery_instructions:'delivery_instructions'})) {
      form.elements[field].value = address[key] || '';
    }
  }

  function clearAddress() {
    for (const field of ['recipient_name','phone','address_line1','address_line2','city','state_region','delivery_instructions']) form.elements[field].value = '';
  }
})();
