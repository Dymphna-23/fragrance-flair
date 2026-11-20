# Fragrance Flair project phases

## Phase 1 — Public website frontend
- [x] Preserve the existing Fragrance Flair storefront and brand assets
- [x] Create Home, About Us, Products, Services, and Contact Us pages
- [x] Add shared navigation, footer, active-page state, and responsive menu
- [x] Add six product categories without unsupported prices or stock claims
- [x] Add a searchable fine-perfume catalogue with 105 entries and the provided naira prices
- [x] Add Bakhoor and Perfume Oils category pages with listed sizes and prices
- [x] Add the two-bakhoor ₦4,500 promotion and price-list accessories to the bag flow
- [x] Create dedicated product pages for each fine perfume, bakhoor, perfume oil, and accessory
- [x] Show four related perfume recommendations on every product page, with product links and add-to-bag buttons
- [x] Link all product cards, Explore Scents cards, catalogue cards, and search suggestions to their matching detail or category pages
- [x] Replace the Fine Perfumes navbar text link with an accessible product-search icon
- [x] Add AOS scroll reveals and gentle hover motion to perfume cards
- [x] Add plain-language code comments to shared search, product and cart scripts
- [x] Download 88 exact-match perfume photos (61 from other sources and 27 from Fragrance Sea); keep 17 unavailable products as placeholders
- [x] Add a browser-local shopping bag with quantity changes, item removal, and links back to product details
- [x] Add a checkout preview with delivery fields, order summary, sign-in/register gate, and disabled payment choice; no order or payment is processed yet
- [x] Add register and sign-in page previews without collecting or storing credentials
- [x] Add a frontend-only enquiry form with clear preview messaging
- [x] Add coming-soon landing pages for Gift Sets, Bakhoor Sets, and Body Care for future admin-managed listings
- [x] Improve product-card text contrast and make the Our Scents phone layout use two columns (one on narrow phones)
- [x] Use a compact dropdown navigation menu on tablet widths
- [x] Comment each HTML section and document CSS groups and shared JavaScript behavior
- [x] Check page links, image references, and JavaScript syntax
- [ ] Preview desktop, laptop, tablet, and mobile layouts

## Phase 2 — CRM backend foundation
- [x] Plan the PHP and MySQL application structure in `backend/`
- [x] Create the MySQL schema for admin users, product categories and products, customers, product interests, interactions, follow-ups, and enquiries
- [x] Add a PDO connection using `utf8mb4`, native prepared statements, and local/production configuration paths
- [x] Add session-based admin login/logout, password hashing, CSRF checks, and a protected dashboard
- [x] Add customer registration/sign-in, customer session endpoints, and sign-out with hashed passwords and CSRF checks
- [x] Add a customer profile with saved-address add/edit/remove/default actions
- [x] Add authenticated pending-order creation using server-side product prices and order-time delivery snapshots
- [x] Create/import the database in local MySQL and verify the PDO connection
- [x] Import migration `backend/schema/002_customer_addresses_and_orders.sql` into the local MySQL database
- [ ] Verify customer login, address editing, and protected order creation through XAMPP
- [ ] Create the first admin account and verify login/logout through XAMPP
- [ ] Connect product CRUD and public product cards to live database records

## Phase 3 — Customer records
- [ ] Add, view, edit, delete, categorize, and search CRM customers
- [ ] Store Fragrance Flair product interests and contact details

## Phase 4 — CRM activity
- [ ] Record customer calls, messages, enquiries, and other interactions
- [ ] Schedule follow-ups and track overdue/completed status
- [ ] Build dashboard activity summaries

## Phase 5 — Integration and quality review
- [ ] Connect public enquiries to the CRM where appropriate
- [x] Require customer sign-in/registration before PHP can create an order; preserve the cart through authentication and enforce customer ownership on PHP endpoints
- [ ] Configure a real payment provider before enabling card/bank payment
- [ ] Add delivery pricing and display the final delivery-inclusive total before payment
- [ ] Calculate order totals from server-side product data and verify provider callbacks before marking orders paid
- [ ] Check forms, validation, database behavior, and project-defence flow

## Phase 6 — Hosting and submission
- [ ] Configure the InfinityFree database and credentials
- [ ] Upload the PHP/MySQL CRM and verify the live application
- [ ] Submit the live project URL

**Current phase:** Phase 2 — CRM backend foundation. Customer account, profile-address, and authenticated pending-order code is in place. Migration `002` has been applied locally and the customer/order tables are present. The actual customer login, address editing, and protected order flow still need verification through XAMPP. Payment processing remains disabled until a payment provider is configured, and delivery fees still need to be set. A first CRM admin account and login/logout flow also remain to be verified. Product CRUD and public database-backed catalogue integration remain upcoming. Phase 1 visual viewport review remains pending.











