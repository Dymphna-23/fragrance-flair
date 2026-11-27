// Submit enquiry replies and status changes through authenticated, CSRF-protected CRM endpoints.
(() => {
  const uuid = () => {
    if (crypto.randomUUID) return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map(value => value.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
  };

  document.querySelectorAll('[data-enquiry-compose]').forEach(form => {
    const channel = form.elements.channel;
    const message = form.elements.message;
    const key = form.elements.idempotency_key;
    const hint = form.querySelector('[data-channel-hint]');
    const feedback = form.querySelector('[data-enquiry-feedback]');
    const button = form.querySelector('button[type="submit"]');

    const updateChannel = () => {
      const email = channel.value === 'email';
      button.textContent = email ? 'Send email reply' : 'Save internal note';
      hint.textContent = email
        ? 'Email replies go to the address saved on this enquiry. The reply appears in the customer conversation only after Brevo accepts it.'
        : 'This note is visible only to CRM staff. It is not sent to the customer.';
    };
    channel.addEventListener('change', updateChannel);
    updateChannel();

    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (channel.value === 'whatsapp' || message.value.trim().length < 2) return;
      const isEmail = channel.value === 'email';
      key.value = key.value || uuid();
      const body = new FormData(form);
      body.set('action', isEmail ? 'send_email' : 'manual_note');
      feedback.textContent = isEmail ? 'Sending email…' : 'Saving internal note…';
      feedback.className = 'enquiry-feedback text-secondary mb-2';
      button.disabled = true;
      channel.disabled = true;
      message.disabled = true;
      try {
        const response = await fetch('../backend/admin/inquiry_message.php', {
          method: 'POST', body, credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'},
        });
        const data = await response.json();
        if (response.status === 202) {
          feedback.textContent = data.message || 'The send outcome is unknown. Do not resend this reply.';
          feedback.className = 'enquiry-feedback text-warning-emphasis mb-2';
          button.textContent = 'Outcome needs review';
          return;
        }
        if (!response.ok || !data.ok) {
          // A server-confirmed rejection is safe to compose again; transport/parse failures keep the same key.
          if (isEmail && (data.delivery_status === 'failed' || data.code === 'email_unavailable')) key.value = '';
          throw new Error(data.message || 'The action could not be completed.');
        }
        feedback.textContent = data.message || (isEmail ? 'Email accepted.' : 'Internal note saved.');
        feedback.className = 'enquiry-feedback text-success mb-2';
        window.location.reload();
      } catch (error) {
        feedback.textContent = error.message || 'The action could not be completed.';
        feedback.className = 'enquiry-feedback text-danger mb-2';
        button.disabled = false;
        channel.disabled = false;
        message.disabled = false;
      }
    });
  });

  document.querySelectorAll('[data-enquiry-status]').forEach(form => {
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const button = form.querySelector('button[type="submit"]');
      button.disabled = true;
      const body = new FormData(form);
      try {
        const response = await fetch('../backend/admin/inquiry_message.php', {
          method: 'POST', body, credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'},
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'Status update failed.');
        window.location.reload();
      } catch (error) {
        window.alert(error.message || 'Status update failed.');
        button.disabled = false;
      }
    });
  });

  // Only managers/admins receive the reconciliation form; the server enforces the same role again.
  document.querySelectorAll('[data-enquiry-reconcile]').forEach(form => {
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const decision = form.elements.decision.value;
      const reference = form.elements.provider_message_id;
      const feedback = form.querySelector('[data-reconcile-feedback]');
      const button = form.querySelector('button[type="submit"]');
      if (decision === 'accepted') reference.required = true;
      if (decision === 'failed') reference.required = false;
      if (!form.reportValidity()) return;
      button.disabled = true;
      feedback.textContent = 'Saving audit decision…';
      const body = new FormData(form);
      try {
        const response = await fetch('../backend/admin/inquiry_message.php', {
          method: 'POST', body, credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'},
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'Reconciliation failed.');
        window.location.reload();
      } catch (error) {
        feedback.textContent = error.message || 'Reconciliation failed.';
        button.disabled = false;
      }
    });
  });
})();
