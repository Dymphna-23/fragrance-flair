// Keep checkout quote-first: PHP verifies catalogue prices, while payment stays disabled.
(() => {
  const summary = document.querySelector('#checkout-summary');
  const status = document.querySelector('#checkout-status');
  const form = document.querySelector('#delivery-form');
  const gate = document.querySelector('#checkout-auth-gate');
  const fieldset = document.querySelector('#checkout-fieldset');
  const submitButton = document.querySelector('#submit-order-request');
  const acceptWrap = document.querySelector('#price-acceptance-wrap');
  const acceptInput = document.querySelector('#accept-price-changes');
  if (!summary || !status || !form || !gate || !fieldset || !submitButton) return;

  const esc = value => String(value).replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
  const naira = value => `₦${Number(value || 0).toLocaleString('en-NG')}`;
  const readCart = () => {
    try {
      const value = JSON.parse(localStorage.getItem('ff-cart') || '[]');
      return Array.isArray(value) ? value.filter(item => item && typeof item.name === 'string') : [];
    } catch { return []; }
  };
  const cartLines = cart => cart.map(item => ({ slug: String(item.slug || ''), quantity: Number(item.quantity || 0) }));
  const estimateMap = cart => Object.fromEntries(cart.map(item => [String(item.slug || ''), Number(item.price || 0)]));
  let cart = readCart();
  let csrfToken = '';
  let activeQuote = null;
  let priceChangeNeedsAcceptance = false;
  let submitted = false;
  let requestKeyNeedsReview = false;
  let requestKey = '';
  let signedIn = false;

  if (!cart.length) {
    summary.innerHTML = '<h2>Your order</h2><p class="checkout-empty">Your bag is empty.</p><a class="button button-dark" href="products.html">Explore our scents</a>';
    submitButton.disabled = true;
    return;
  }

  // A stable key is reused after network failures to prevent duplicate order requests.
  function getRequestKey() {
    if (requestKey) return requestKey;
    try { requestKey = sessionStorage.getItem('ff-order-request-key') || ''; } catch { /* session storage may be unavailable */ }
    if (!requestKey) {
      requestKey = globalThis.crypto?.randomUUID?.() || 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, char => { const value = Math.random() * 16 | 0; return (char === 'x' ? value : (value & 0x3 | 0x8)).toString(16); });
      try { sessionStorage.setItem('ff-order-request-key', requestKey); } catch { /* request still works for this page */ }
    }
    return requestKey;
  }

  // Render exclusively from the signed quote returned by PHP; delivery and total stay unpriced.
  function renderQuote(quote, estimates = estimateMap(cart)) {
    activeQuote = quote;
    const changes = quote.items.filter(item => Number(estimates[item.slug] ?? 0) !== Number(item.unit_price));
    priceChangeNeedsAcceptance = changes.length > 0;
    if (acceptWrap) acceptWrap.hidden = !priceChangeNeedsAcceptance;
    if (acceptInput) acceptInput.checked = false;
    if (changes.length) {
      const details = changes.map(item => `${item.name}: ${naira(estimates[item.slug])} → ${naira(item.unit_price)}`).join('; ');
      status.textContent = `Some catalogue prices have changed. Review the updated prices and accept them before submitting. ${details}`;
    }
    const items = quote.items.map(item => `<div class="checkout-order-item"><span>${esc(item.name)} <b>× ${Number(item.quantity)}</b></span><strong>${naira(item.line_total)}</strong><small>${naira(item.unit_price)} each</small></div>`).join('');
    summary.innerHTML = `<h2>Your order</h2><div class="checkout-order-items">${items}</div><p class="cart-summary-line"><span>Items total</span><strong>${naira(quote.items_total)}</strong></p>${Number(quote.discount) ? `<p class="cart-summary-line cart-summary-promo"><span>Bakhoor pair offer</span><strong>−${naira(quote.discount)}</strong></p>` : ''}<p class="cart-summary-line"><span>Product subtotal</span><strong>${naira(quote.subtotal)}</strong></p><p class="cart-summary-line"><span>Delivery charge</span><strong>To be confirmed</strong></p><p class="cart-summary-line cart-summary-total"><span>Final payable amount</span><strong>To be confirmed</strong></p><button class="button button-dark checkout-pay-button" type="button" disabled><i class="ri-lock-line" aria-hidden="true"></i> Online payment not configured</button><small>Delivery pricing is not configured yet. Fragrance Flair will communicate the delivery charge and final amount after reviewing your address. The order is not confirmed until final details are communicated.</small>`;
    updateSubmitState();
  }

  function updateSubmitState() {
    submitButton.disabled = submitted || requestKeyNeedsReview || !signedIn || !activeQuote || (priceChangeNeedsAcceptance && !acceptInput?.checked);
    if (!submitted) submitButton.innerHTML = 'Submit Order Request <i class="ri-arrow-right-line" aria-hidden="true"></i>';
  }

  // Request prices from the active MySQL catalogue. Browser-saved prices are comparison hints only.
  async function fetchQuote() {
    const current = readCart();
    if (!current.length) throw new Error('Your bag is empty. Add products before continuing.');
    const body = new FormData();
    body.set('csrf_token', csrfToken);
    body.set('cart', JSON.stringify(cartLines(current)));
    const response = await fetch('backend/customer/quote.php', { method: 'POST', body, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
    const result = await response.json();
    if (!response.ok || !result.ok) throw new Error(result.message || 'Current product prices could not be checked.');
    return { quote: result.quote, estimates: estimateMap(current) };
  }

  // Confirm the customer session before allowing address details or requests to be sent.
  fetch('backend/customer/session.php', { credentials: 'same-origin', cache: 'no-store' })
    .then(async response => {
      const session = await response.json();
      csrfToken = session.csrf_token || '';
      if (!response.ok || !session.authenticated || !session.customer || !csrfToken) {
        fieldset.disabled = true;
        gate.hidden = false;
        status.textContent = 'Sign in or register to review prices and submit an order request.';
        return;
      }
      signedIn = true;
      gate.hidden = true;
      fieldset.disabled = false;
      form.elements.csrf_token.value = csrfToken;
      status.textContent = `Signed in as ${session.customer.name}. Verifying current product prices…`;
      await loadSavedAddresses();
      const verified = await fetchQuote();
      renderQuote(verified.quote, verified.estimates);
      if (!priceChangeNeedsAcceptance) status.textContent = 'Prices verified against the current catalogue. Delivery fee and final amount will be confirmed after your address is reviewed.';
    })
    .catch(error => {
      fieldset.disabled = true;
      gate.hidden = false;
      status.textContent = error.message || 'Open this site through XAMPP so PHP can verify your sign-in and current product prices.';
    });

  // Make the customer review any refreshed catalogue price before saving a quote request.
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (!form.reportValidity() || !csrfToken || !signedIn || submitted) return;
    submitButton.disabled = true;
    status.textContent = 'Refreshing prices before you submit…';
    try {
      const verified = await fetchQuote();
      if (!activeQuote || verified.quote.quote_token !== activeQuote.quote_token) {
        renderQuote(verified.quote, verified.estimates);
        status.textContent = 'Prices were refreshed. Review the current quote and accept any price changes, then submit again.';
        return;
      }
      if (priceChangeNeedsAcceptance && !acceptInput.checked) {
        status.textContent = 'Please accept the updated catalogue prices before submitting your request.';
        updateSubmitState();
        return;
      }

      const payload = new FormData(form);
      payload.set('cart', JSON.stringify(cartLines(readCart())));
      payload.set('quote_token', activeQuote.quote_token);
      payload.set('request_key', getRequestKey());
      // Send the selected saved-address ID so the server can verify ownership and bind retries to it.
      payload.set('address_id', document.querySelector('#saved-address-select')?.value || '');
      status.textContent = 'Submitting your quotation request…';
      const response = await fetch('backend/customer/create_order.php', { method: 'POST', body: payload, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
      const result = await response.json();
      if (response.status === 409 && result.quote) {
        renderQuote(result.quote, estimateMap(readCart()));
        status.textContent = 'A catalogue price changed during checkout. Review the refreshed quote and submit again.';
        return;
      }
      if (response.status === 409 && result.code === 'request_key_conflict') {
        requestKey = '';
        try { sessionStorage.removeItem('ff-order-request-key'); } catch { /* A fresh key is still available for this page. */ }
        status.textContent = 'This key belongs to a different order request. Your current request was not created; review it, then submit again to start a new request.';
        updateSubmitState();
        return;
      }
      if (response.status === 409 && result.code === 'request_key_unverifiable') {
        requestKeyNeedsReview = true;
        status.textContent = result.message || 'This request key cannot be verified. Contact Fragrance Flair before trying again.';
        updateSubmitState();
        return;
      }
      if (!response.ok || !result.ok) {
        if (response.status === 401) { signedIn = false; gate.hidden = false; fieldset.disabled = true; }
        throw new Error(result.message || 'Your order request could not be saved.');
      }
      submitted = true;
      localStorage.removeItem('ff-cart');
      try { sessionStorage.removeItem('ff-order-request-key'); } catch { /* no action required */ }
      window.updateCartCount?.();
      summary.insertAdjacentHTML('beforeend', `<p class="checkout-order-reference">Request reference: <strong>${esc(result.order_number)}</strong></p><p class="checkout-order-reference">Final delivery fee and total: <strong>To be confirmed</strong></p>`);
      status.textContent = result.message || 'Your quotation request was received. No payment has been taken.';
      submitButton.innerHTML = 'Order request received';
      updateSubmitState();
    } catch (error) {
      status.textContent = error.message || 'We could not reach the order service. Check XAMPP and the CRM database, then retry.';
      updateSubmitState();
    }
  });

  // Explicit customer acceptance is required only when a displayed unit price differs.
  acceptInput?.addEventListener('change', updateSubmitState);

  // A second tab may alter the shared local cart while checkout is open; refresh server pricing.
  window.addEventListener('storage', async event => {
    if (event.key !== 'ff-cart' || !signedIn || submitted) return;
    cart = readCart();
    activeQuote = null;
    requestKey = '';
    try { sessionStorage.removeItem('ff-order-request-key'); } catch { /* no action required */ }
    if (!cart.length) {
      summary.innerHTML = '<h2>Your order</h2><p class="checkout-empty">Your bag is empty.</p><a class="button button-dark" href="products.html">Explore our scents</a>';
      status.textContent = 'Your bag changed and is now empty.';
      updateSubmitState();
      return;
    }
    status.textContent = 'Your bag changed in another tab. Refreshing verified prices…';
    updateSubmitState();
    try { const verified = await fetchQuote(); renderQuote(verified.quote, verified.estimates); }
    catch (error) { status.textContent = error.message || 'Current prices could not be refreshed.'; updateSubmitState(); }
  });

  // Keep address entry convenient while retaining the profile page as the address editor.
  async function loadSavedAddresses() {
    const wrap = document.querySelector('#saved-address-wrap');
    const select = document.querySelector('#saved-address-select');
    if (!wrap || !select) return;
    try {
      const response = await fetch('backend/customer/profile.php', { credentials: 'same-origin', cache: 'no-store' });
      const profile = await response.json();
      if (!response.ok || !profile.ok || !profile.addresses?.length) return;
      const addresses = profile.addresses;
      select.innerHTML = '<option value="">Enter a new delivery address</option>' + addresses.map(address => `<option value="${Number(address.id)}">${esc(address.label)} — ${esc(address.city)}, ${esc(address.state_region)}${Number(address.is_default) ? ' (default)' : ''}</option>`).join('');
      wrap.hidden = false;
      const defaultAddress = addresses.find(address => Number(address.is_default)) || addresses[0];
      select.value = String(defaultAddress.id);
      applyAddress(defaultAddress);
      select.addEventListener('change', () => {
        const address = addresses.find(item => Number(item.id) === Number(select.value));
        if (address) applyAddress(address); else clearAddress();
      });
    } catch { /* The customer can still enter a new address manually. */ }
  }

  function applyAddress(address) {
    for (const field of ['recipient_name', 'phone', 'address_line1', 'address_line2', 'city', 'state_region', 'delivery_instructions']) form.elements[field].value = address[field] || '';
  }
  function clearAddress() {
    for (const field of ['recipient_name', 'phone', 'address_line1', 'address_line2', 'city', 'state_region', 'delivery_instructions']) form.elements[field].value = '';
  }
})();
