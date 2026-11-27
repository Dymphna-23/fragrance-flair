// Load the signed-in customer's details and provide owned-address add, edit, default and delete actions.
(() => {
  const intro = document.querySelector('#profile-intro');
  const alert = document.querySelector('#profile-alert');
  const accountCard = document.querySelector('#profile-account-card');
  const addressList = document.querySelector('#profile-addresses');
  const editor = document.querySelector('#address-editor');
  const form = document.querySelector('#address-form');
  const ordersState = document.querySelector('#profile-orders-state');
  const ordersList = document.querySelector('#profile-orders-list');
  const messagesState = document.querySelector('#profile-messages-state');
  const messagesList = document.querySelector('#profile-messages-list');
  const messageDetail = document.querySelector('#profile-message-detail');
  const messageDetailContent = document.querySelector('#profile-message-detail-content');
  const orderDetail = document.querySelector('#profile-order-detail');
  const orderDetailContent = document.querySelector('#profile-order-detail-content');
  if (!intro || !alert || !accountCard || !addressList || !editor || !form || !ordersState || !ordersList || !orderDetail || !orderDetailContent || !messagesState || !messagesList || !messageDetail || !messageDetailContent) return;

  let csrfToken = '';
  let addresses = [];
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const notify = message => { alert.hidden = !message; alert.textContent = message || ''; };
  const money = (amount, currency = 'NGN') => amount === null || amount === undefined
    ? 'Pending confirmation'
    : `${escape(currency)} ${Number(amount).toLocaleString('en-NG', {minimumFractionDigits: 2, maximumFractionDigits: 2})}`;
  const dateLabel = value => {
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? escape(value) : escape(date.toLocaleString('en-NG', {dateStyle: 'medium', timeStyle: 'short'}));
  };

  async function loadOrders() {
    ordersState.textContent = 'Loading your orders…';
    ordersList.replaceChildren();
    try {
      const response = await fetch('backend/customer/orders.php', {credentials: 'same-origin', cache: 'no-store'});
      const data = await response.json();
      if (response.status === 401) { window.location.assign('register.html?mode=login&next=profile.html'); return; }
      if (!response.ok || !data.ok) throw new Error(data.message || 'Unable to load your orders.');
      const orders = Array.isArray(data.orders) ? data.orders : [];
      if (!orders.length) {
        ordersState.textContent = 'You have not placed any orders yet.';
        return;
      }
      ordersState.textContent = '';
      const attemptMessage = order => order.latest_product_payment_status === 'pending'
        ? 'Product payment is pending verification. Resume will check or continue the same attempt.'
        : order.latest_product_payment_status === 'failed'
          ? 'The previous product payment did not complete (failed or cancelled). No payment was confirmed.'
          : '';
      const deliveryPaymentLabel = status => ({
        not_confirmed: 'Not confirmed', awaiting_transfer: 'Awaiting transfer', pending: 'Awaiting transfer',
        paid: 'Paid', failed: 'Failed', refunded: 'Refunded'
      }[status] || 'Not confirmed');
      const utcDateLabel = value => {
        const raw = String(value || '').trim();
        return raw ? dateLabel(`${raw.replace(' ', 'T')}Z`) : '';
      };
      ordersList.innerHTML = orders.map(order => `<article class="profile-order-card">
        <div class="profile-order-card-main"><div><span class="profile-order-label">Order</span><h3>${escape(order.order_number)}</h3></div>
        <span class="profile-order-status">${escape(String(order.order_status || '').replaceAll('_', ' '))}</span></div>
        <dl class="profile-order-summary"><div><dt>Date placed</dt><dd>${dateLabel(order.created_at)}</dd></div>
        <div><dt>Product payment</dt><dd>${money(order.subtotal, order.currency)}</dd></div>
        <div><dt>Delivery fee</dt><dd>${money(order.delivery_fee, order.currency)}</dd></div>
        <div><dt>Delivery payment</dt><dd>${escape(deliveryPaymentLabel(order.delivery_payment_status))}${order.delivery_payment_status === 'paid' && order.delivery_payment_confirmed_at ? `<small class="d-block mt-1">Confirmed ${utcDateLabel(order.delivery_payment_confirmed_at)}</small>` : ''}</dd></div>
        <div><dt>Final total</dt><dd>${money(order.total_amount, order.currency)}</dd></div></dl>
        ${order.payment_eligible ? `<div class="profile-payment-action">
          <p class="profile-delivery-notice"><strong>IMPORTANT: Delivery fee is separate.</strong> The amount shown covers your products only. Delivery charges are not included in this payment. Our team will confirm your delivery fee separately. Once confirmed, we will notify you of the amount and provide bank transfer instructions. You will pay the delivery fee separately after confirmation.</p>
          <p class="profile-product-payment-amount">Product payment: <strong>${money(order.subtotal, order.currency)}</strong></p>
          <p class="profile-payment-mode">Paystack test mode</p>
          ${attemptMessage(order) ? `<p class="profile-payment-message">${escape(attemptMessage(order))}</p>` : ''}
          ${order.payment_message ? `<p class="profile-payment-message">${escape(order.payment_message)}</p>` : ''}
          <button class="button button-dark profile-pay-now" type="button" data-pay-order="${Number(order.id)}" ${order.can_pay ? '' : 'disabled'}>${order.can_pay && order.latest_product_payment_status === 'pending' ? 'Resume payment' : 'Pay Now'}</button>
          ${order.can_pay ? `<p class="profile-payment-feedback" data-payment-feedback="${Number(order.id)}" role="status" aria-live="polite"></p>` : ''}
        </div>` : `<div class="profile-payment-state ${order.product_payment_complete ? 'is-complete' : ''}">
          <strong>${escape(order.payment_message || 'Product payment is not currently available.')}</strong>
          ${attemptMessage(order) ? `<span>${escape(attemptMessage(order))}</span>` : ''}
          ${order.quotation_expired && !order.product_payment_complete ? `<a class="text-link" href="checkout.html?renew_order=${encodeURIComponent(order.id)}">Renew quotation</a>` : ''}
          ${!order.product_payment_complete && order.latest_product_payment_status === 'failed' ? '<span>The last attempt was not successful. Contact us if you need help.</span>' : ''}
        </div>`}
        <button class="button button-outline profile-order-view" type="button" data-view-order="${escape(order.order_number)}">View details</button>
      </article>`).join('');
    } catch (error) {
      ordersState.innerHTML = `${escape(error.message)} <button class="text-link" type="button" data-retry-orders>Try again</button>`;
    }
  }

  // Load only enquiries attached to this authenticated account; the server supplies no internal staff notes.
  async function loadMessages() {
    messagesState.textContent = 'Loading your enquiries…';
    messagesList.replaceChildren();
    try {
      const response = await fetch('backend/customer/inquiries.php', {credentials: 'same-origin', cache: 'no-store'});
      const data = await response.json();
      if (response.status === 401) { window.location.assign('register.html?mode=login&next=profile.html'); return; }
      if (!response.ok || !data.ok) throw new Error(data.message || 'Unable to load your enquiry history.');
      const enquiries = Array.isArray(data.enquiries) ? data.enquiries : [];
      if (!enquiries.length) {
        messagesState.textContent = 'You have no enquiries linked to this account yet. Enquiries submitted while signed in will appear here.';
        return;
      }
      messagesState.textContent = '';
      messagesList.innerHTML = enquiries.map(item => `<article class="profile-message-card">
        <div class="profile-message-card-head"><div><span class="profile-order-label">${escape(item.reference)}</span><h3>${escape(item.subject || 'Customer enquiry')}</h3></div><span class="profile-order-status">${escape(String(item.status || '').replaceAll('_', ' '))}</span></div>
        <p class="profile-message-preview">${escape(item.preview || '')}</p>
        <p class="profile-message-date">Received ${dateLabel(item.received_at)}</p>
        <button class="button button-outline" type="button" data-view-enquiry="${Number(item.id)}">View conversation</button>
      </article>`).join('');
    } catch (error) {
      messagesState.textContent = `${error.message} `;
      const retry = document.createElement('button');
      retry.type = 'button'; retry.className = 'text-link'; retry.textContent = 'Try again';
      retry.addEventListener('click', loadMessages, {once: true});
      messagesState.append(retry);
    }
  }

  // Fetch a single conversation separately and render only its owner-authorized customer-visible entries.
  async function showEnquiry(enquiryId, button) {
    if (!Number.isSafeInteger(enquiryId) || enquiryId < 1) return;
    button.disabled = true;
    messageDetail.hidden = false;
    messageDetailContent.textContent = 'Loading conversation…';
    messageDetail.scrollIntoView({behavior: 'smooth', block: 'start'});
    try {
      const query = new URLSearchParams({enquiry_id: String(enquiryId)});
      const response = await fetch(`backend/customer/inquiry_detail.php?${query}`, {credentials: 'same-origin', cache: 'no-store'});
      const data = await response.json();
      if (response.status === 401) { window.location.assign('register.html?mode=login&next=profile.html'); return; }
      if (response.status === 404) throw new Error('This enquiry was not found in your account.');
      if (!response.ok || !data.ok) throw new Error(data.message || 'Unable to load this conversation.');
      const enquiry = data.enquiry || {};
      const entries = Array.isArray(enquiry.messages) ? enquiry.messages : [];
      messageDetailContent.innerHTML = `<p><strong>${escape(enquiry.reference)}</strong> · ${escape(enquiry.subject)}<br><span>Received ${dateLabel(enquiry.received_at)} · Status: ${escape(String(enquiry.status || '').replaceAll('_', ' '))}</span></p>
        <div class="profile-message-thread">${entries.map(entry => `<article class="profile-message-entry ${entry.sender_type === 'customer' ? 'is-customer' : 'is-staff'}"><div><strong>${escape(entry.sender)}</strong><span>${escape(entry.sender_type === 'customer' ? 'You' : 'Fragrance Flair')} · ${escape(entry.channel)} · ${dateLabel(entry.sent_at)}</span><small>${escape(entry.delivery_status)}</small></div><p>${escape(entry.message)}</p></article>`).join('')}</div>`;
    } catch (error) {
      messageDetailContent.textContent = error.message || 'Unable to load this conversation.';
    } finally { button.disabled = false; }
  }

  async function initiatePayment(button) {
    const orderId = Number(button.dataset.payOrder);
    const feedback = ordersList.querySelector(`[data-payment-feedback="${orderId}"]`);
    if (!Number.isSafeInteger(orderId) || orderId < 1 || !csrfToken) return;
    button.disabled = true;
    button.textContent = 'Connecting to Paystack…';
    if (feedback) feedback.textContent = '';
    try {
      const body = new FormData();
      body.set('csrf_token', csrfToken);
      body.set('order_id', String(orderId));
      const response = await fetch('backend/customer/start_product_payment.php', {method: 'POST', body, credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}});
      const data = await response.json();
      if (data.already_paid) {
        if (feedback) feedback.textContent = 'Product Payment Completed';
        await loadOrders();
        return;
      }
      if (response.status === 409 && data.code === 'quote_expired') {
        if (feedback) feedback.textContent = 'This quotation has expired. Refreshing the order details…';
        await loadOrders();
        return;
      }
      if (!response.ok || !data.ok || !data.authorization_url) throw new Error(data.message || 'Online payment is not currently available.');
      const destination = new URL(data.authorization_url);
      if (destination.protocol !== 'https:' || destination.hostname !== 'checkout.paystack.com') throw new Error('The payment service returned an invalid checkout link.');
      window.location.assign(destination.href);
    } catch (error) {
      if (feedback) feedback.textContent = error.message || 'Could not start payment. Your order remains saved.';
      button.disabled = false;
      button.textContent = 'Pay Now';
    }
  }

  async function showOrderDetails(orderNumber, button) {
    button.disabled = true;
    orderDetail.hidden = false;
    orderDetailContent.textContent = 'Loading order details…';
    orderDetail.scrollIntoView({behavior: 'smooth', block: 'start'});
    try {
      const query = new URLSearchParams({order_number: orderNumber});
      const response = await fetch(`backend/customer/order_detail.php?${query}`, {credentials: 'same-origin', cache: 'no-store'});
      const data = await response.json();
      if (response.status === 401) { window.location.assign('register.html?mode=login&next=profile.html'); return; }
      if (!response.ok || !data.ok) throw new Error(data.message || 'Unable to load this order.');
      const order = data.order;
      const address = [order.shipping_address_line1, order.shipping_address_line2, order.shipping_city, order.shipping_state_region, order.shipping_postal_code].filter(Boolean).map(escape).join(', ');
      const items = Array.isArray(order.items) ? order.items : [];
      orderDetailContent.innerHTML = `<div class="profile-order-detail-meta"><p><strong>${escape(order.order_number)}</strong> · ${dateLabel(order.created_at)}</p><p>Current status: <strong>${escape(String(order.order_status || '').replaceAll('_', ' '))}</strong></p>
        <p>${escape(order.contact_name)} · ${escape(order.contact_phone)}<br>${address}</p>
        ${order.delivery_instructions ? `<p>Delivery instructions: ${escape(order.delivery_instructions)}</p>` : ''}</div>
        <div class="profile-order-items">${items.length ? items.map(item => `<article class="profile-order-item"><div><strong>${escape(item.product_name)}</strong>${item.size ? `<span>${escape(item.size)}</span>` : ''}<small>Quantity: ${Number(item.quantity)}</small></div><div class="profile-order-item-price"><span>${money(item.unit_price, order.currency)} each</span><strong>${money(item.line_total, order.currency)}</strong></div></article>`).join('') : '<p>No item details are available for this order.</p>'}</div>
        <dl class="profile-order-totals"><div><dt>Product subtotal</dt><dd>${money(order.subtotal, order.currency)}</dd></div><div><dt>Delivery fee</dt><dd>${money(order.delivery_fee, order.currency)}</dd></div><div><dt>Final total</dt><dd>${money(order.total_amount, order.currency)}</dd></div></dl>`;
    } catch (error) {
      orderDetailContent.textContent = error.message;
    } finally { button.disabled = false; }
  }

  async function loadProfile() {
    const response = await fetch('backend/customer/profile.php', {credentials: 'same-origin', cache: 'no-store'});
    const data = await response.json();
    if (response.status === 401) { window.location.assign('register.html?mode=login&next=profile.html'); return; }
    if (!response.ok || !data.ok) throw new Error(data.message || 'Unable to load your profile.');
    csrfToken = data.csrf_token;
    addresses = data.addresses || [];
    const customer = data.customer || {};
    intro.textContent = `Welcome, ${customer.first_name || ''} ${customer.last_name || ''}. Manage your contact details and delivery addresses here.`;
    accountCard.innerHTML = `<div><span>Full name</span><strong>${escape(`${customer.first_name || ''} ${customer.last_name || ''}`.trim())}</strong></div><div><span>Email address</span><strong>${escape(customer.email)}</strong></div><div><span>Phone number</span><strong>${escape(customer.phone)}</strong></div>`;
    renderAddresses();
    await loadOrders();
    await loadMessages();
  }

  ordersList.addEventListener('click', event => {
    const payButton = event.target.closest('[data-pay-order]');
    if (payButton) { initiatePayment(payButton); return; }
    const button = event.target.closest('[data-view-order]');
    if (button) showOrderDetails(button.dataset.viewOrder, button);
  });
  messagesList.addEventListener('click', event => {
    const button = event.target.closest('[data-view-enquiry]');
    if (button) showEnquiry(Number(button.dataset.viewEnquiry), button);
  });
  document.querySelector('#close-message-detail').addEventListener('click', () => { messageDetail.hidden = true; messageDetailContent.replaceChildren(); });
  ordersState.addEventListener('click', event => { if (event.target.closest('[data-retry-orders]')) loadOrders(); });
  document.querySelector('#close-order-detail').addEventListener('click', () => { orderDetail.hidden = true; orderDetailContent.replaceChildren(); });

  function renderAddresses() {
    addressList.innerHTML = addresses.length ? addresses.map(address => `<article class="profile-address-card"><div class="profile-address-card-top"><span class="profile-address-label">${escape(address.label)}</span>${Number(address.is_default) ? '<span class="profile-default-badge">Default</span>' : ''}</div><h3>${escape(address.recipient_name)}</h3><p>${escape(address.phone)}<br>${escape(address.address_line1)}${address.address_line2 ? `, ${escape(address.address_line2)}` : ''}<br>${escape(address.city)}, ${escape(address.state_region)}${address.postal_code ? ` ${escape(address.postal_code)}` : ''}</p>${address.landmark ? `<p class="profile-address-extra">Near ${escape(address.landmark)}</p>` : ''}<div class="profile-address-actions"><button type="button" data-address-action="edit" data-address-id="${Number(address.id)}">Edit</button>${Number(address.is_default) ? '' : `<button type="button" data-address-action="default" data-address-id="${Number(address.id)}">Set as default</button>`}<button type="button" class="is-danger" data-address-action="delete" data-address-id="${Number(address.id)}">Remove</button></div></article>`).join('') : '<div class="profile-empty-address"><i class="ri-map-pin-add-line" aria-hidden="true"></i><p>No saved delivery addresses yet.</p><button class="text-link" type="button" data-open-address>Add your first address</button></div>';
  }

  function editAddress(address = null) {
    form.reset();
    form.elements.csrf_token.value = csrfToken;
    form.elements.address_id.value = address ? address.id : '';
    form.elements.label.value = address?.label || 'Home';
    for (const name of ['recipient_name','phone','address_line1','address_line2','city','state_region','postal_code','landmark','delivery_instructions']) form.elements[name].value = address?.[name] || '';
    form.elements.is_default.checked = Boolean(Number(address?.is_default));
    document.querySelector('#address-editor-title').textContent = address ? 'Edit delivery address' : 'Add a delivery address';
    editor.hidden = false;
    editor.scrollIntoView({behavior: 'smooth', block: 'start'});
  }

  async function mutate(action, addressId, extra = {}) {
    const body = new FormData();
    body.set('csrf_token', csrfToken);
    body.set('action', action);
    if (addressId) body.set('address_id', addressId);
    for (const [key, value] of Object.entries(extra)) body.set(key, value);
    const response = await fetch('backend/customer/profile.php', {method: 'POST', body, credentials: 'same-origin', headers: {'Accept':'application/json'}});
    const data = await response.json();
    if (!response.ok || !data.ok) throw new Error(data.message || 'Address update failed.');
    csrfToken = data.csrf_token || csrfToken;
    addresses = data.addresses || addresses;
    renderAddresses();
    notify(data.message || 'Profile updated.');
  }

  document.querySelector('#new-address').addEventListener('click', () => editAddress());
  document.querySelector('#cancel-address').addEventListener('click', () => { editor.hidden = true; });
  addressList.addEventListener('click', async event => {
    if (event.target.closest('[data-open-address]')) { editAddress(); return; }
    const button = event.target.closest('[data-address-action]');
    if (!button) return;
    const address = addresses.find(item => Number(item.id) === Number(button.dataset.addressId));
    if (!address) return;
    try {
      if (button.dataset.addressAction === 'edit') editAddress(address);
      if (button.dataset.addressAction === 'default') await mutate('default', address.id);
      if (button.dataset.addressAction === 'delete' && window.confirm(`Remove the ${address.label} address from your profile?`)) await mutate('delete', address.id);
    } catch (error) { notify(error.message); }
  });
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (!form.reportValidity()) return;
    const button = form.querySelector('[type="submit"]');
    button.disabled = true;
    try {
      const body = new FormData(form);
      body.set('csrf_token', csrfToken);
      const response = await fetch('backend/customer/profile.php', {method:'POST', body, credentials:'same-origin', headers:{'Accept':'application/json'}});
      const data = await response.json();
      if (!response.ok || !data.ok) throw new Error(data.message || 'Address update failed.');
      csrfToken = data.csrf_token || csrfToken;
      addresses = data.addresses || [];
      renderAddresses();
      editor.hidden = true;
      notify(data.message || 'Address saved.');
    } catch (error) { notify(error.message); }
    finally { button.disabled = false; }
  });
  document.querySelector('#customer-logout').addEventListener('click', async event => {
    const button = event.currentTarget;
    button.disabled = true;
    try {
      const body = new FormData(); body.set('csrf_token', csrfToken);
      await fetch('backend/customer/logout.php', {method:'POST', body, credentials:'same-origin', headers:{'Accept':'application/json'}});
      window.location.assign('index.html');
    } catch { notify('Could not sign out. Please try again.'); button.disabled = false; }
  });

  loadProfile().catch(error => { intro.textContent = 'Open this site through XAMPP to load your account.'; notify(error.message); });
})();
