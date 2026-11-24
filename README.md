# Fragrance Flair public website

This is the Fragrance Flair storefront and CRM coursework project. The public storefront has searchable perfume cards, dedicated product detail pages, a browser-local shopping bag, and PHP/MySQL customer registration, profile addresses, and authenticated order-quotation requests. Admins can manage products in the CRM and published product records feed the storefront.

## Preview locally

For a static preview, open `index.html`; the committed JavaScript catalog remains available as a fallback. For authentication, live products, profile addresses, and order creation, serve the project through XAMPP/PHP and MySQL as described in `backend/README.md`. Select a catalogue card or search suggestion to open its product detail page. Product and recommendation cards use AOS scroll reveals with reduced-motion-friendly hover styles. Add items to the bag directly from a card or product page.

Google Fonts, Remix Icon, and AOS use CDNs when internet access is available. AOS includes a visible-card fallback if its script does not load. The catalogue shows the provided Fragrance Flair prices in Nigerian naira. 88 of the 105 products currently have downloaded, exact-match photos: 61 from other online product sources and 27 from Fragrance Sea, as requested. The remaining 17 products display a photo-coming-soon placeholder because matching listings were not found. The bakhoor, oil and accessory pages use the matching local product photos supplied in `img/`; Halut 2 shows a placeholder until its photo is added. Product images from online sources remain mapped separately in the catalogue image data.

The bag is saved in this browser and preserved through sign-in. Signed-in customers can save addresses and submit an order quotation request; checkout verifies catalogue prices on the server first. Delivery charges and final totals remain unconfirmed until staff review the address. Guests cannot submit requests. Online payment is disabled. The contact form remains a preview.

## Shared files

- `css/index.css` — shared storefront styling
- `css/pages.css` — page-specific and catalogue styling
- `js/main.js` — shared header/footer, mobile navigation, CRM enquiry submission, bag count
- `js/fine-perfumes-data.js` — catalogue product data
- `js/shop.js`, `js/product-page.js`, `js/ritual-products.js`, `js/ritual-product-page.js`, `js/cart.js` — catalogue search, product recommendations, ritual product cards and detail pages, and browser-local bag behavior
- `perfumes/` — 105 dedicated, static product detail pages
- `js/auth-preview.js` — register/sign-in panel behavior and PHP customer authentication requests
- `js/checkout.js` — customer-session gate, server-verified quote, and protected quotation request
- `js/profile.js` — saved delivery address management in the customer profile
- `backend/api/products.php` — live product feed used by storefront cards
- `admin/products.php` — CRM product create/edit/archive/permanent-delete screen
- `admin/staff.php`, `admin/orders.php`, `admin/inquiries.php`, `admin/performance.php` — staff account and assigned-work CRM screens
- `product.php` — database-backed detail page for products added from the CRM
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
- `gift-sets.html`, `bakhoor-sets.html`, and `body-care.html` — collection pages that display products when an admin adds them
- `cart.html` — browser-local shopping bag
- `register.html` and `login.html` — customer account pages (run through XAMPP for PHP authentication)
- `profile.html` and `checkout.html` — customer profile and authenticated checkout preview
- `services.html` — services and offerings
- `contact.html` — contact details and CRM-backed enquiry/complaint form (staff response notes are logged internally)

## Price interpretation

Two prices in the supplied list omitted the `k` suffix: Club de Nuit EDT `#58` and Club de Nuit EDP Limited Edition `#125`. They are displayed as ₦58,000 and ₦125,000, respectively. Qimmah for Her and Qimmah for Him are separate catalogue cards at ₦27,000 each.















## PHP/MySQL backend foundation

The Phase 2 backend is in `backend/` and `admin/`. See `backend/README.md` for XAMPP database setup, migrations, the catalogue seeder, secure account setup, InfinityFree credentials, and the product-card data contract. The local database has 116 catalog products seeded and the first owner Admin account created.
