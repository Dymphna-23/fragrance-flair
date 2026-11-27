// A redirect is only a prompt to verify; PHP asks Paystack to confirm before showing success.
(() => {
  const status = document.querySelector('#payment-return-status');
  const actions = document.querySelector('#payment-return-actions');
  const referenceText = document.querySelector('#payment-return-reference');
  if (!status || !actions || !referenceText) return;

  const params = new URLSearchParams(window.location.search);
  let reference = params.get('reference') || params.get('trxref') || '';
  if (!reference) {
    try { reference = sessionStorage.getItem('ff-payment-reference') || ''; } catch { /* URL reference is preferred. */ }
  }
  if (reference) {
    try { sessionStorage.setItem('ff-payment-reference', reference); } catch { /* The current page can still verify. */ }
  }
  const safeText = value => String(value || '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
  const button = (label, onClick) => {
    const control = document.createElement('button');
    control.className = 'button button-dark';
    control.type = 'button';
    control.textContent = label;
    control.addEventListener('click', onClick);
    actions.replaceChildren(control);
  };
  const link = (label, href) => {
    const anchor = document.createElement('a');
    anchor.className = 'button button-dark';
    anchor.href = href;
    anchor.textContent = label;
    actions.replaceChildren(anchor);
  };

  let csrfToken = '';
  let orderId = 0;
  let orderNumber = '';

  async function startRetry() {
    if (!orderId || !csrfToken) return;
    status.textContent = 'Preparing a fresh Paystack test checkout for the saved order…';
    try {
      const body = new FormData();
      body.set('csrf_token', csrfToken);
      body.set('order_id', String(orderId));
      const response = await fetch('backend/customer/start_product_payment.php', { method: 'POST', body, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
      const result = await response.json();
      if (result.already_paid) {
        showSuccess(result.order_number || orderNumber);
        return;
      }
      if (response.status === 409 && result.code === 'quote_expired' && result.order_id) {
        try { sessionStorage.setItem('ff-quotation-renewal-order-id', String(result.order_id)); } catch { /* Query string carries the same safe order ID. */ }
        window.location.assign(`checkout.html?renew_order=${encodeURIComponent(result.order_id)}`);
        return;
      }
      if (!response.ok || !result.ok || !result.authorization_url) throw new Error(result.message || 'A new test payment could not be started.');
      window.location.assign(result.authorization_url);
    } catch (error) {
      status.textContent = error.message || 'The payment service is unavailable. Your order remains saved.';
      button('Retry test payment', startRetry);
    }
  }

  function showSuccess(number) {
    orderNumber = number || orderNumber;
    document.querySelector('#payment-return-title').textContent = 'Product Payment Completed';
    status.textContent = `Paystack verified the product payment for order ${orderNumber}. The delivery fee remains separate and unpaid.`;
    referenceText.textContent = `Order reference: ${orderNumber || 'confirmed'}`;
    try { sessionStorage.removeItem('ff-pending-payment-order'); sessionStorage.removeItem('ff-payment-reference'); } catch { /* Confirmation is still visible. */ }
    link('View order history', 'profile.html');
  }

  async function verify() {
    if (!reference) {
      status.textContent = 'We could not find a payment reference. Open checkout to review your saved order.';
      link('Return to checkout', 'checkout.html');
      return;
    }
    referenceText.textContent = `Payment reference: ${reference}`;
    try {
      const sessionResponse = await fetch('backend/customer/session.php', { credentials: 'same-origin', cache: 'no-store' });
      const session = await sessionResponse.json();
      csrfToken = session.csrf_token || '';
      if (!sessionResponse.ok || !session.authenticated || !csrfToken) {
        try { sessionStorage.setItem('ff-payment-reference', reference); } catch { /* Keep the URL reference if storage is unavailable. */ }
        status.textContent = 'Sign in to view the result for your payment.';
        link('Sign in to continue', 'register.html?mode=login&next=payment-return.html');
        return;
      }

      const body = new FormData();
      body.set('csrf_token', csrfToken);
      body.set('reference', reference);
      const response = await fetch('backend/customer/verify_product_payment.php', { method: 'POST', body, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
      const result = await response.json();
      if (result.order_id) orderId = Number(result.order_id);
      if (result.order_number) orderNumber = String(result.order_number);
      if (response.ok && result.status === 'success' && result.verified) {
        showSuccess(result.order_number);
      } else if (result.status === 'failed' && result.order_id) {
        status.textContent = `${result.message || 'The test payment did not complete.'} Delivery remains to be confirmed.`;
        button('Retry product payment', startRetry);
      } else if (response.status === 404) {
        status.textContent = 'This payment reference does not belong to your account.';
        link('Return to checkout', 'checkout.html');
      } else {
        status.textContent = result.message || 'Payment verification is pending. A redirect alone does not confirm payment.';
        if (orderId) button('Check payment again', verify);
        else link('Return to checkout', 'checkout.html');
      }
    } catch {
      status.textContent = 'We could not contact the verification service. Payment is not confirmed yet; try again shortly.';
      button('Check payment again', verify);
    }
  }

  verify();
})();
