# Fragrance Flair public website

This is the public-facing storefront for Fragrance Flair. Phase 1 now includes a searchable fine-perfume catalogue with a dedicated detail page for each perfume with related recommendations, a browser-local shopping bag, and register/sign-in page previews. The catalogue includes a short scent description for every perfume. Bakhoor and perfume oil pages now list the additional prices from the supplied price list, plus available bakhoor accessories and the two-for-₦4,500 offer. The CRM and PHP/MySQL backend are planned phases and are not connected yet.

## Preview locally

Open `index.html` in a browser, or place the project under XAMPP `htdocs` and visit its localhost URL. Use the navigation to visit the Home, About Us, Our Scents, Fine Perfumes, Shopping Bag, Register, Sign In, Services, and Contact pages. Select a catalogue card or search suggestion to open its dedicated product page. Use the navbar search icon to search the catalogue. Product and recommendation cards use AOS scroll reveals with reduced-motion-friendly hover styles. Add to bag directly from a card or product page.

Google Fonts, Remix Icon, and AOS use CDNs when internet access is available. AOS includes a visible-card fallback if its script does not load. The catalogue shows the provided Fragrance Flair prices in Nigerian naira. 88 of the 105 products currently have downloaded, exact-match photos: 61 from other online product sources and 27 from Fragrance Sea, as requested. The remaining 17 products display a photo-coming-soon placeholder because matching listings were not found. The bakhoor, oil and accessory pages use the matching local product photos supplied in `img/`; Halut 2 shows a placeholder until its photo is added. Product images from online sources remain mapped separately in the catalogue image data.

The bag is saved in this browser only. Checkout and payment are not active. Contact, register, and sign-in forms are previews; they do not send messages, create accounts, or save passwords. PHP sessions, database persistence, and authentication will be added during the backend phase.

## Shared files

- `css/index.css` — shared storefront styling
- `css/pages.css` — page-specific and catalogue styling
- `js/main.js` — shared header/footer, mobile navigation, contact form preview, bag count
- `js/fine-perfumes-data.js` — catalogue product data
- `js/shop.js`, `js/product-page.js`, `js/ritual-products.js`, `js/ritual-product-page.js`, `js/cart.js` — catalogue search, product recommendations, ritual product cards and detail pages, and browser-local bag behavior
- `perfumes/` — 105 dedicated, static product detail pages
- `js/auth-preview.js` — register/sign-in panel behavior and PHP customer authentication requests
- `js/checkout.js` — customer-session gate, order summary, and protected pending-order request
- `js/profile.js` — saved delivery address management in the customer profile
- `data/perfumes.csv` — perfume names, prices, and short descriptions
- `data/ritual-products.csv` — bakhoor, oil, burner, charcoal, and lighter prices plus image references
- `data/product-image-map.csv` — product image paths and original source URLs
- `img/perfumes/` and `img/` — perfume and locally supplied ritual-item photos; the ritual image filenames correspond to product titles

## Public pages

- `index.html` — Home
- `about.html` — About Us
- `products.html` — product categories
- `fine-perfumes.html` — searchable fine-perfume catalogue
- `bakhoor.html` — bakhoor, two-for offer, burners, charcoal, and lighter
- `sandal-oud.html`, `halut-2.html`, `juri.html`, `bury.html`, `fitri.html`, `red-tobacco.html`, and `maracuja-musk.html` — dedicated bakhoor and perfume oil detail pages
- `clay-burner.html`, `ceramic-burner.html`, `charcoal.html`, and `gas-lighter.html` — dedicated accessory detail pages with local photos, prices, related accessories, and add-to-bag
- `perfume-oils.html` — perfume oil prices and products
- `gift-sets.html`, `bakhoor-sets.html`, and `body-care.html` — coming-soon collection pages, ready to be connected to admin-managed products during the PHP/MySQL backend phase
- `cart.html` — browser-local shopping bag
- `register.html` and `login.html` — customer account pages (run through XAMPP for PHP authentication)
- `profile.html` and `checkout.html` — customer profile and authenticated checkout preview
- `services.html` — services and offerings
- `contact.html` — contact details and enquiry form preview

## Price interpretation

Two prices in the supplied list omitted the `k` suffix: Club de Nuit EDT `#58` and Club de Nuit EDP Limited Edition `#125`. They are displayed as ₦58,000 and ₦125,000, respectively. Qimmah for Her and Qimmah for Him are separate catalogue cards at ₦27,000 each.















## PHP/MySQL backend foundation

The Phase 2 starter is in `backend/` and `admin/`. See `backend/README.md` for XAMPP database setup, secure admin creation, InfinityFree credentials, and the product-card data contract. The public storefront still uses its frontend data files until the catalogue API and product manager are implemented.
