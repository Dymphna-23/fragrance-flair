// The server verifies catalogue prices and creates the order before starting hosted test payment.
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
  let renewalOrderId = Number(new URLSearchParams(window.location.search).get('renew_order') || 0);
  try {
    if (renewalOrderId > 0) sessionStorage.setItem('ff-quotation-renewal-order-id', String(renewalOrderId));
    else renewalOrderId = Number(sessionStorage.getItem('ff-quotation-renewal-order-id') || 0);
  } catch { /* The URL remains the renewal source when session storage is unavailable. */ }
  const readCart = () => {
    try {
      const value = JSON.parse(localStorage.getItem('ff-cart') || '[]');
      return Array.isArray(value) ? value.filter(item => item && typeof item.name === 'string') : [];
    } catch { return []; }
  };
  const cartLines = cart => cart.map(item => ({ slug: String(item.slug || ''), quantity: Number(item.quantity || 0) }));
  const estimateMap = cart => Object.fromEntries(cart.map(item => [String(item.slug || ''), Number(item.price || 0)]));
  let cart = readCart();
  let pendingOrder = null;
  try {
    if (renewalOrderId > 0) {
      sessionStorage.removeItem('ff-pending-payment-order');
      sessionStorage.removeItem('ff-order-request-key');
    } else pendingOrder = JSON.parse(sessionStorage.getItem('ff-pending-payment-order') || 'null');
  } catch { /* Re-enter checkout from the saved order or cart if storage is unavailable. */ }
  let csrfToken = '';
  let activeQuote = null;
  let priceChangeNeedsAcceptance = false;
  let submitted = false;
  let requestKeyNeedsReview = false;
  let requestKey = '';
  let signedIn = false;
  let renewingQuotation = renewalOrderId > 0;

  if (!cart.length && !pendingOrder && !renewingQuotation) {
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
    priceChangeNeedsAcceptance = changes.length > 0 || renewingQuotation;
    if (acceptWrap) acceptWrap.hidden = !priceChangeNeedsAcceptance;
    if (acceptInput) acceptInput.checked = false;
    const acceptanceCopy = document.querySelector('#price-acceptance-copy');
    if (acceptanceCopy && renewingQuotation) acceptanceCopy.textContent = 'I have reviewed and explicitly accept this refreshed product quotation. It will be valid for 48 hours after I submit.';
    if (changes.length) {
      const details = changes.map(item => `${item.name}: ${naira(estimates[item.slug])} → ${naira(item.unit_price)}`).join('; ');
      status.textContent = `Some catalogue prices have changed. Review the updated prices and accept them before submitting. ${details}`;
    }
    const items = quote.items.map(item => `<div class="checkout-order-item"><span>${esc(item.name)} <b>× ${Number(item.quantity)}</b></span><strong>${naira(item.line_total)}</strong><small>${naira(item.unit_price)} each</small></div>`).join('');
    summary.innerHTML = `<h2>Your order</h2><div class="checkout-order-items">${items}</div><p class="cart-summary-line"><span>Items total</span><strong>${naira(quote.items_total)}</strong></p>${Number(quote.discount) ? `<p class="cart-summary-line cart-summary-promo"><span>Bakhoor pair offer</span><strong>−${naira(quote.discount)}</strong></p>` : ''}<p class="cart-summary-line"><span>Product subtotal</span><strong>${naira(quote.subtotal)}</strong></p><p class="cart-summary-line"><span>Delivery charge</span><strong>To be confirmed</strong></p><p class="cart-summary-line cart-summary-total"><span>Final payable amount</span><strong>To be confirmed</strong></p><small>${renewingQuotation ? 'This refreshed quotation is valid for 48 hours after you submit and accept it. You must explicitly accept the updated amount. Delivery is still to be confirmed.' : 'Your accepted product subtotal is valid for 48 hours after the order is saved. Submitting starts a Paystack test payment for products only. Delivery is still to be confirmed.'}</small>`;
    updateSubmitState();
  }

  function updateSubmitState() {
    submitButton.disabled = submitted || requestKeyNeedsReview || !signedIn || !activeQuote || (priceChangeNeedsAcceptance && !acceptInput?.checked);
    if (!submitted) submitButton.innerHTML = 'Create order & continue to test payment <i class="ri-arrow-right-line" aria-hidden="true"></i>';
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
      if (renewingQuotation) {
        await loadSavedAddresses();
        const contextBody = new FormData();
        contextBody.set('csrf_token', csrfToken);
        contextBody.set('order_id', String(renewalOrderId));
        const contextResponse = await fetch('backend/customer/quotation_renewal_context.php', { method: 'POST', body: contextBody, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
        const context = await contextResponse.json();
        if (!contextResponse.ok || !context.ok) {
          if (contextResponse.status === 404 || contextResponse.status === 409) {
            try { sessionStorage.removeItem('ff-quotation-renewal-order-id'); } catch { /* no action required */ }
          }
          throw new Error(context.message || 'This quotation cannot be refreshed.');
        }
        cart = context.items.map(item => ({ slug: String(item.slug), name: String(item.name), price: Number(item.price), quantity: Number(item.quantity) }));
        localStorage.setItem('ff-cart', JSON.stringify(cart));
        window.updateCartCount?.();
        for (const field of ['recipient_name', 'phone', 'address_line1', 'address_line2', 'city', 'state_region', 'delivery_instructions']) form.elements[field].value = context.address[field] || '';
        const savedAddressSelect = document.querySelector('#saved-address-select');
        if (savedAddressSelect) savedAddressSelect.value = '';
        const verifiedRenewal = await fetchQuote();
        renderQuote(verifiedRenewal.quote, verifiedRenewal.estimates);
        status.textContent = 'Your previous 48-hour quotation expired. Review the current prices and explicitly accept them to save a new quotation.';
        return;
      }
      if (pendingOrder && Number(pendingOrder.order_id) > 0) {
        signedIn = true;
        fieldset.disabled = true;
        form.hidden = false;
        renderSavedOrder(pendingOrder, 'Your order is saved. Continue to Paystack test checkout when ready.');
        return;
      }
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
      if (renewingQuotation) {
        if (!acceptInput?.checked) {
          status.textContent = 'Please explicitly accept the refreshed quotation before submitting.';
          updateSubmitState();
          return;
        }
        payload.set('renew_order_id', String(renewalOrderId));
        payload.set('accept_updated_quote', '1');
      }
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
      pendingOrder = {
        order_id: Number(result.order_id),
        order_number: String(result.order_number || ''),
        product_subtotal: Number(result.product_subtotal || activeQuote.subtotal),
      };
      if (!pendingOrder.order_id || !pendingOrder.order_number) throw new Error('The order was saved, but its payment reference could not be loaded. Sign in and retry from checkout.');
      try { sessionStorage.setItem('ff-pending-payment-order', JSON.stringify(pendingOrder)); } catch { /* Current page still keeps the retry action available. */ }
      localStorage.removeItem('ff-cart');
      try { sessionStorage.removeItem('ff-order-request-key'); sessionStorage.removeItem('ff-pending-payment-order'); sessionStorage.removeItem('ff-quotation-renewal-order-id'); } catch { /* no action required */ }
      renewingQuotation = false;
      window.updateCartCount?.();
      renderSavedOrder(pendingOrder, 'Order saved. Preparing your Paystack test checkout…');
      await startPayment(pendingOrder);
    } catch (error) {
      status.textContent = error.message || 'We could not reach the order service. Check XAMPP and the CRM database, then retry.';
      updateSubmitState();
    }
  });

  // Keep the saved order available after a network interruption and reuse its server-side amount.
  function renderSavedOrder(order, message) {
    submitted = true;
    fieldset.disabled = true;
    gate.hidden = true;
    summary.innerHTML = `<h2>Order saved</h2><p class="checkout-order-reference">Order reference: <strong>${esc(order.order_number)}</strong></p><p class="cart-summary-line"><span>Product subtotal</span><strong>${naira(order.product_subtotal)}</strong></p><p class="cart-summary-line"><span>Delivery charge</span><strong>To be confirmed</strong></p><p class="cart-summary-line cart-summary-total"><span>Final payable amount</span><strong>To be confirmed</strong></p><button class="button button-dark checkout-payment-retry" id="retry-product-payment" type="button"><i class="ri-bank-card-line" aria-hidden="true"></i> Continue to Paystack test checkout</button><small>Product payment is verified by the server. Delivery remains separate and unpaid.</small>`;
    submitButton.textContent = 'Order saved';
    submitButton.disabled = true;
    status.textContent = message;
    document.querySelector('#retry-product-payment')?.addEventListener('click', () => startPayment(order));
  }

  // The server looks up the saved order and computes the NGN amount; the browser sends only its ID.
  async function startPayment(order) {
    const button = document.querySelector('#retry-product-payment');
    if (button) { button.disabled = true; button.textContent = 'Connecting to Paystack…'; }
    status.textContent = 'Preparing secure Paystack test checkout…';
    try {
      const body = new FormData();
      body.set('csrf_token', csrfToken);
      body.set('order_id', String(order.order_id));
      const response = await fetch('backend/customer/start_product_payment.php', { method: 'POST', body, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
      const result = await response.json();
      if (result.already_paid) {
        status.textContent = result.message || 'Product payment was already verified.';
        summary.innerHTML = `<h2>Payment verified</h2><p>Order <strong>${esc(result.order_number || order.order_number)}</strong> has a verified product payment.</p><p>Delivery fee and final amount remain to be confirmed.</p>`;
        try { sessionStorage.removeItem('ff-pending-payment-order'); } catch { /* no action required */ }
        return;
      }
      if (response.status === 409 && result.code === 'quote_expired' && result.order_id) {
        try { sessionStorage.removeItem('ff-pending-payment-order'); } catch { /* The renewal URL is still sufficient. */ }
        window.location.assign(`checkout.html?renew_order=${encodeURIComponent(result.order_id)}`);
        return;
      }
      if (!response.ok || !result.ok || !result.authorization_url) throw new Error(result.message || 'Paystack test checkout could not be started. Your order remains saved.');
      status.textContent = 'Opening Paystack secure test checkout…';
      window.location.assign(result.authorization_url);
    } catch (error) {
      if (button) { button.disabled = false; button.innerHTML = '<i class="ri-refresh-line" aria-hidden="true"></i> Retry test payment'; }
      status.textContent = error.message || 'Paystack could not be reached. Your order remains saved and can be retried safely.';
    }
  }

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
