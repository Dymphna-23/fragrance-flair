// Shared layout behavior: header/footer, responsive navigation, search, forms, and bag count.
const page = document.body.dataset.page || 'home';
const root = document.body.dataset.root || '';

// The shared header uses this prefix so its links work on both root and nested product pages.
const headerHost = document.querySelector('#site-header');

// Page files contain a static header/footer fallback; this script enhances it.
if (headerHost) {
  headerHost.querySelector(`[data-nav="${page}"]`)?.setAttribute('aria-current', 'page');

  // Signed-in customers get a profile link in place of the registration shortcut.
  fetch(`${root}backend/customer/session.php`, {credentials: 'same-origin', cache: 'no-store'})
    .then(response => response.json())
    .then(session => {
      const accountLink = headerHost.querySelector('[data-nav="register"]');
      if (!session.authenticated || !accountLink) return;
      accountLink.href = `${root}profile.html`;
      accountLink.textContent = 'My Account';
      accountLink.dataset.nav = 'profile';
      if (page === 'profile') accountLink.setAttribute('aria-current', 'page');
    })
    .catch(() => { /* Guests retain the Register link when PHP is unavailable. */ });
}

// AOS animates cards as they enter the viewport. The fallback keeps cards visible if its CDN is unavailable.
if (window.AOS) {
  window.AOS.init({duration:650,easing:'ease-out-cubic',once:true,offset:48});
  window.refreshAos = () => window.AOS.refreshHard();
} else {
  window.refreshAos = () => document.querySelectorAll('[data-aos]').forEach(item => item.removeAttribute('data-aos'));
}

// The navbar search opens a small search form and passes the entered term to the catalogue.
const searchToggle = document.querySelector('.nav-search-toggle');
const searchPanel = document.querySelector('#nav-search-panel');
const searchInput = document.querySelector('#nav-search-input');
if (searchToggle && searchPanel) {
  searchToggle.addEventListener('click', () => {
    const open = searchPanel.hidden;
    searchPanel.hidden = !open;
    searchToggle.setAttribute('aria-expanded', String(open));
    if (open) searchInput?.focus();
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !searchPanel.hidden) { searchPanel.hidden = true; searchToggle.setAttribute('aria-expanded','false'); searchToggle.focus(); }
  });
  document.addEventListener('click', event => {
    if (!event.target.closest('.nav-search-control') && !searchPanel.hidden) { searchPanel.hidden = true; searchToggle.setAttribute('aria-expanded','false'); }
  });
}

const toggle = document.querySelector('.menu-toggle');
const menu = document.querySelector('#site-menu');
if (toggle && menu) {
  const closeMenu = (restoreFocus = false) => {
    menu.classList.remove('is-open');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.setAttribute('aria-label', 'Open navigation');
    if (restoreFocus) toggle.focus();
  };
  toggle.addEventListener('click', () => {
    const open = menu.classList.toggle('is-open');
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'Close navigation' : 'Open navigation');
  });
  menu.querySelectorAll('a').forEach(link => link.addEventListener('click', () => closeMenu()));
  document.addEventListener('click', event => {
    if (menu.classList.contains('is-open') && !menu.contains(event.target) && !toggle.contains(event.target)) closeMenu();
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && menu.classList.contains('is-open')) closeMenu(true);
  });
}

document.querySelectorAll('[data-current-year]').forEach(el => el.textContent = String(new Date().getFullYear()));

const enquiryForm = document.querySelector('#enquiry-form');
if (enquiryForm) {
  const params = new URLSearchParams(window.location.search);
  const interest = params.get('interest');
  if (interest) {
    const select = enquiryForm.querySelector('[name="interest"]');
    if (select && [...select.options].some(option => option.value === interest)) select.value = interest;
  }
  enquiryForm.addEventListener('submit', async event => {
    event.preventDefault();
    if (!enquiryForm.reportValidity()) return;
    const notice = document.querySelector('#form-notice');
    const button = enquiryForm.querySelector('[type="submit"]');
    const data = new FormData(enquiryForm);
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    try {
      // The shared customer session endpoint provides the storefront's CSRF token.
      const sessionResponse = await fetch('backend/customer/session.php', {credentials:'same-origin', headers:{Accept:'application/json'}});
      const session = await sessionResponse.json();
      if (!sessionResponse.ok || !session.csrf_token) throw new Error('Could not start a secure enquiry session. Reload this page and try again.');
      data.set('csrf_token', session.csrf_token);
      const response = await fetch(enquiryForm.action, {method:'POST', body:data, credentials:'same-origin', headers:{Accept:'application/json'}});
      const result = await response.json();
      notice.hidden = false;
      notice.textContent = result.message || (response.ok ? 'Your enquiry has been received.' : 'We could not save your enquiry. Please try again later.');
      notice.setAttribute('role', response.ok && result.ok ? 'status' : 'alert');
      if (response.ok && result.ok) enquiryForm.reset();
    } catch (error) {
      notice.hidden = false;
      notice.setAttribute('role', 'alert');
      notice.textContent = error instanceof Error ? error.message : 'We could not save your enquiry. Please try again later.';
    } finally {
      button.disabled = false;
      button.removeAttribute('aria-busy');
      notice.scrollIntoView({behavior:'smooth',block:'center'});
    }
  });
}

function updateCartCount() {
  let count = 0;
  try { count = JSON.parse(localStorage.getItem('ff-cart') || '[]').reduce((sum, item) => sum + item.quantity, 0); } catch { count = 0; }
  document.querySelectorAll('[data-cart-count]').forEach(el => el.textContent = String(count));
}
updateCartCount();
window.addEventListener('storage', updateCartCount);
document.body.classList.add('js-enhanced');

