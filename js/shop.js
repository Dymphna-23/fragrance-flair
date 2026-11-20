// Filter the catalogue, route product selections to detail pages, and keep the bag in this browser.
(() => {
  const init = () => {
  const grid = document.querySelector('#perfume-grid');
  if (!grid || !Array.isArray(window.finePerfumes)) return;
  const search = document.querySelector('#perfume-search');
  const count = document.querySelector('#catalogue-count');
  const suggestions = document.querySelector('#search-suggestions');
  const naira = value => `₦${Number(value).toLocaleString('en-NG')}`;
  const esc = value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const url = product => product.url || `perfumes/${encodeURIComponent(product.slug)}.html`;
  // A search from the navbar arrives as a query string so the catalogue opens on matching items.
  search.value = new URLSearchParams(window.location.search).get('search') || '';
  // Rebuild visible product cards, prices and search suggestions from the current query.
  function render() {
    const term = search.value.trim().toLocaleLowerCase();
    const products = window.finePerfumes.filter(product => product.name.toLocaleLowerCase().includes(term));
    count.textContent = `${products.length} ${products.length === 1 ? 'perfume' : 'perfumes'}`;
    grid.innerHTML = products.length ? products.map((product, index) => {
      const imageAvailable = Boolean(product.image);
      const detailUrl = url(product);
      return `<article class="perfume-card" data-aos="fade-up" data-aos-delay="${(index % 4) * 60}">
        <a class="perfume-image${imageAvailable ? '' : ' perfume-image-placeholder'}" href="${detailUrl}" aria-label="View ${esc(product.name)} details">
          ${imageAvailable ? `<img src="${esc(product.image)}" alt="${esc(product.name)} perfume bottle" loading="lazy">` : '<span>Photo coming soon</span>'}
        </a>
        <div class="perfume-card-copy"><h2><a href="${detailUrl}">${esc(product.name)}</a></h2><p class="perfume-price">${naira(product.price)}</p><p class="perfume-card-description">${esc(product.description)}</p><div class="perfume-card-actions"><a class="text-link" href="${detailUrl}">View details</a><button class="button button-dark add-to-cart" type="button" data-product="${esc(product.name)}"><i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag</button></div></div>
      </article>`;
    }).join('') : '<p class="empty-state">No perfumes match that search. Try another name.</p>';
    const matches = term ? products.slice(0, 7) : [];
    suggestions.innerHTML = matches.map(product => `<a role="option" aria-selected="false" href="${url(product)}" class="search-suggestion">${product.image ? `<img src="${esc(product.image)}" alt="" loading="lazy">` : '<span class="search-suggestion-placeholder"><i class="ri-drop-line" aria-hidden="true"></i></span>'}<span>${esc(product.name)}</span><strong>${naira(product.price)}</strong></a>`).join('');
    suggestions.hidden = matches.length === 0;
    window.refreshAos?.();
  }
  search.addEventListener('input', render);
  search.addEventListener('keydown', event => {
    if (event.key !== 'Enter') return;
    const term = search.value.trim().toLocaleLowerCase();
    const matches = window.finePerfumes.filter(product => product.name.toLocaleLowerCase().includes(term));
    if (!term || !matches.length) return;
    event.preventDefault();
    const exact = matches.find(product => product.name.toLocaleLowerCase() === term);
    window.location.href = url(exact || matches[0]);
  });
  search.addEventListener('focus', render);
  document.addEventListener('click', event => { if (!event.target.closest('.shop-search-wrap')) suggestions.hidden = true; });
  // Cards can add an item immediately without requiring a trip through its detail page.
  grid.addEventListener('click', event => {
    const button = event.target.closest('.add-to-cart');
    if (!button) return;
    const product = window.finePerfumes.find(item => item.name === button.dataset.product);
    if (!product) return;
    let cart = [];
    try { cart = JSON.parse(localStorage.getItem('ff-cart') || '[]'); } catch { cart = []; }
    const existing = cart.find(item => item.name === product.name);
    if (existing) existing.quantity += 1;
    else cart.push({slug: product.slug, name: product.name, price: Number(product.price), image: product.image, url: url(product), quantity: 1, category: 'fine-perfumes'});
    localStorage.setItem('ff-cart', JSON.stringify(cart));
    window.updateCartCount?.();
    button.innerHTML = '<i class="ri-check-line" aria-hidden="true"></i> Added';
    // Reset the button label after briefly confirming the add-to-bag action.
    window.setTimeout(() => { button.innerHTML = '<i class="ri-shopping-bag-line" aria-hidden="true"></i> Add to bag'; }, 1100);
  });
  render();
  };
  if (window.ffFineCatalogReady) window.ffFineCatalogReady.then(init); else init();
})();





