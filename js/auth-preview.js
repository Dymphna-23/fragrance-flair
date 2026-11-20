// Switch between the animated auth views and submit account details to the PHP session endpoints.
(() => {
  const card = document.querySelector('.auth-card-switcher');
  if (!card) return;
  const params = new URLSearchParams(window.location.search);
  const requested = params.get('mode');
  const initial = ['login', 'register'].includes(requested) ? requested : document.body.dataset.authInitial;
  const setMode = (mode, updateAddress = true) => {
    const next = mode === 'login' ? 'login' : 'register';
    card.dataset.authMode = next;
    document.title = `${next === 'login' ? 'Sign In' : 'Create an Account'} | Fragrance Flair`;
    card.querySelectorAll('[data-auth-form-view]').forEach(view => { view.hidden = view.dataset.authFormView !== next; });
    card.querySelectorAll('[data-auth-welcome]').forEach(view => { view.hidden = view.dataset.authWelcome !== next; });
    document.body.dataset.page = next;
    if (updateAddress) {
      const url = new URL(window.location.href);
      url.searchParams.set('mode', next);
      window.history.replaceState({}, '', url);
    }
  };
  setMode(initial, false);
  card.querySelectorAll('[data-auth-switch]').forEach(button => button.addEventListener('click', () => setMode(button.dataset.authSwitch)));

  // The form posts only after a session CSRF token has been fetched from PHP.
  let csrfToken = '';
  fetch('backend/customer/session.php', {credentials: 'same-origin', cache: 'no-store'})
    .then(response => response.json())
    .then(payload => { csrfToken = payload.csrf_token || ''; })
    .catch(() => { csrfToken = ''; });

  card.querySelectorAll('[data-customer-auth-form]').forEach(form => form.addEventListener('submit', async event => {
    event.preventDefault();
    if (!form.reportValidity()) return;
    const kind = form.dataset.formKind;
    const result = card.querySelector(`[data-auth-result="${kind}"]`);
    const submit = form.querySelector('[type="submit"]');
    if (!result || !csrfToken) {
      if (result) { result.hidden = false; result.textContent = 'Account services are unavailable. Open the site through XAMPP and try again.'; }
      return;
    }
    form.elements.csrf_token.value = csrfToken;
    form.elements.next.value = params.get('next') || 'checkout.html';
    submit.disabled = true;
    result.hidden = false;
    result.textContent = kind === 'register' ? 'Creating your account…' : 'Signing you in…';
    try {
      const response = await fetch(form.action, {method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: {'Accept': 'application/json'}});
      const payload = await response.json();
      result.textContent = payload.message || 'Please try again.';
      if (payload.ok) {
        csrfToken = '';
        window.location.assign(payload.next || 'checkout.html');
      }
    } catch {
      result.textContent = 'Account services are unavailable. Please try again.';
    } finally {
      submit.disabled = false;
    }
  }));
})();
