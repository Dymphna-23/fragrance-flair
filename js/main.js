// Shared layout behavior: header/footer, responsive navigation, search, forms, and bag count.
const page = document.body.dataset.page || 'home';
const root = document.body.dataset.root || '';

// The shared header uses this prefix so its links work on both root and nested product pages.
const headerHost = document.querySelector('#site-header');
const footerHost = document.querySelector('#site-footer');

// Build the shared site header; product search now lives behind the navbar search icon.
if (headerHost) {
  headerHost.innerHTML = `
    <header class="site-header">
      <nav class="nav-wrap" aria-label="Main navigation">
        <a class="brand" href="${root}index.html" aria-label="Fragrance Flair home">
          <img src="${root}img/ff logo white mode.png" alt="" width="42" height="42">
          <span>FRAGRANCE <b>FLAIR</b></span>
        </a>
        <div class="nav-search-control">
          <button class="nav-search-toggle" type="button" aria-label="Search perfumes" aria-expanded="false" aria-controls="nav-search-panel"><i class="ri-search-line" aria-hidden="true"></i><span class="sr-only">Search perfumes</span></button>
          <form class="nav-search-panel" id="nav-search-panel" action="${root}fine-perfumes.html" method="get" hidden>
            <label class="sr-only" for="nav-search-input">Search perfumes</label>
            <input id="nav-search-input" name="search" type="search" placeholder="Search perfumes…" autocomplete="off">
            <button type="submit" aria-label="Submit perfume search"><i class="ri-arrow-right-line" aria-hidden="true"></i></button>
          </form>
        </div>
        <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="site-menu" aria-label="Open navigation">
          <i class="ri-menu-3-line" aria-hidden="true"></i>
        </button>
        <div class="nav-menu" id="site-menu">
          <a href="${root}index.html" data-nav="home">Home</a>
          <a href="${root}about.html" data-nav="about">About Us</a>
          <a href="${root}products.html" data-nav="products">Our Scents</a>

          <a href="${root}services.html" data-nav="services">What We Offer</a>
          
          <a href="${root}register.html" data-nav="register">Register</a>
          <a class="nav-cart" href="${root}cart.html" data-nav="cart">Bag <span data-cart-count>0</span></a>
          <a class="nav-contact" href="${root}contact.html" data-nav="contact">Contact Us <i class="ri-arrow-right-up-line" aria-hidden="true"></i></a>
        </div>
      </nav>
    </header>`;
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

if (footerHost) {
  footerHost.innerHTML = `
    <footer class="site-footer">
      <a class="brand footer-brand" href="${root}index.html">
        <img src="${root}img/ff logo white mode.png" alt="" width="40" height="40">
        <span>FRAGRANCE <b>FLAIR</b></span>
      </a>
      <p>Fragrance for the moments that matter.</p>
      <div class="footer-links"><a href="${root}index.html">Home</a><a href="${root}about.html">About Us</a><a href="${root}products.html">Our Scents</a><a href="${root}fine-perfumes.html">Fine Perfumes</a><a href="${root}cart.html">Shopping Bag</a><a href="${root}services.html">What We Offer</a><a href="${root}contact.html">Contact Us</a></div>
      <div class="footer-bottom">
        <span>© <span data-current-year></span> Fragrance Flair</span>
        <a href="mailto:fragranceflair88@gmail.com">fragranceflair88@gmail.com</a>
        <a href="tel:+2348137024291">+234 813 702 4291</a>
      </div>
    </footer>`;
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
  toggle.addEventListener('click', () => {
    const open = menu.classList.toggle('is-open');
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'Close navigation' : 'Open navigation');
  });
  menu.querySelectorAll('a').forEach(link => link.addEventListener('click', () => {
    menu.classList.remove('is-open');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.setAttribute('aria-label', 'Open navigation');
  }));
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
  enquiryForm.addEventListener('submit', event => {
    event.preventDefault();
    if (!enquiryForm.reportValidity()) return;
    const notice = document.querySelector('#form-notice');
    notice.hidden = false;
    notice.textContent = 'Thank you for your enquiry. This form is a preview and has not sent your message. Please email or call us using the contact details on this page.';
    enquiryForm.reset();
    notice.scrollIntoView({behavior:'smooth',block:'center'});
  });
}

function updateCartCount() {
  let count = 0;
  try { count = JSON.parse(localStorage.getItem('ff-cart') || '[]').reduce((sum, item) => sum + item.quantity, 0); } catch { count = 0; }
  document.querySelectorAll('[data-cart-count]').forEach(el => el.textContent = String(count));
}
updateCartCount();
window.addEventListener('storage', updateCartCount);







