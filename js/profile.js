// Load the signed-in customer's details and provide owned-address add, edit, default and delete actions.
(() => {
  const intro = document.querySelector('#profile-intro');
  const alert = document.querySelector('#profile-alert');
  const accountCard = document.querySelector('#profile-account-card');
  const addressList = document.querySelector('#profile-addresses');
  const editor = document.querySelector('#address-editor');
  const form = document.querySelector('#address-form');
  if (!intro || !alert || !accountCard || !addressList || !editor || !form) return;

  let csrfToken = '';
  let addresses = [];
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const notify = message => { alert.hidden = !message; alert.textContent = message || ''; };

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
  }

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
