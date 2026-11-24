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
- [x] Preview desktop, laptop, tablet, and mobile layouts at 1440, 1366, 768, 390, and 360px

## Phase 2 — CRM backend foundation
- [x] Plan the PHP and MySQL application structure in `backend/`
- [x] Create the MySQL schema for admin users, product categories and products, customers, product interests, interactions, follow-ups, and enquiries
- [x] Add a PDO connection using `utf8mb4`, native prepared statements, and local/production configuration paths
- [x] Add session-based admin login/logout, password hashing, CSRF checks, and a protected dashboard
- [x] Add customer registration/sign-in, customer session endpoints, and sign-out with hashed passwords and CSRF checks
- [x] Add a customer profile with saved-address add/edit/remove/default actions
- [x] Add authenticated quotation requests using server-side prices and order-time delivery snapshots
- [x] Create/import the database in local MySQL and verify the PDO connection
- [x] Import migration `backend/schema/002_customer_addresses_and_orders.sql` into the local MySQL database
- [x] Verify customer registration/login, address add/edit, server-priced order creation, and guest order blocking through XAMPP
- [x] Verify admin login/logout, product create/edit/archive, public catalogue API, and dynamic product detail through XAMPP using temporary test accounts
- [x] Add Admin/Staff account-type selection at CRM login and enforce product-management role access
- [x] Let Admin create, edit, deactivate, and reactivate staff accounts while preserving staff CRM history
- [x] Assign orders to active staff with the lightest open order queue; add admin balancing and reassignment
- [x] Give staff a scoped CRM view for assigned orders and allow order status updates
- [x] Connect public enquiry/complaint submissions to the CRM and distribute new cases across active staff
- [x] Add enquiry assignment/reassignment, staff response-note logging, and status tracking
- [x] Show admin staff workload, order completion, response counts, and average first logged response time
- [x] Add permanent product deletion while preserving order-time item snapshots
- [x] Apply migration `backend/schema/003_staff_workflow.sql` to local MySQL
- [x] Seed 116 current products from the provided price/image data into MySQL
- [x] Connect admin product CRUD and public product cards/details to live database records
- [x] Create the first permanent CRM admin account using the owner's email/name/password
- [x] Verify the owner's permanent Admin account can sign in and out through XAMPP using the normal login and sign-out forms

## Phase 3 — Customer records
- [x] Add, view, edit, delete, categorize, and search CRM customers
- [x] Store Fragrance Flair product interests and contact details

## Phase 4 — CRM activity
- [x] Record public enquiries/complaints and staff response notes with status and ownership
- [x] Record other customer calls and messages as interactions
- [x] Schedule follow-ups and track overdue/completed status
- [x] Build dashboard activity summaries

## Phase 5 — Integration and quality review
- [x] Connect public enquiries to the CRM and make them available to staff
- [x] Require customer sign-in/registration before PHP can create an order; preserve the cart through authentication and enforce customer ownership on PHP endpoints
- [ ] Configure a real payment provider before enabling card/bank payment
- [ ] Add delivery pricing and display the final delivery-inclusive total before payment
- [ ] Configure delivery pricing and payment provider before calculating final payable totals or verifying payment callbacks
- [x] Add admin product-performance reporting for best sellers and active products with no recent order activity
- [x] Track product stock as untracked, in-stock quantity, or out of stock in the CRM
- [x] Restore the customer profile sign-out button's visibility and theme styling
- [ ] Check forms, validation, database behavior, and project-defence flow

## Phase 6 — Hosting and submission
- [ ] Configure the InfinityFree database and credentials
- [ ] Upload the PHP/MySQL CRM and verify the live application
- [ ] Submit the live project URL

**Current phase:** Phase 5 — Integration and quality review. Phases 1–4 are complete. Phase 4 now records customer calls/messages, schedules follow-ups, tracks assignment and overdue/completed/cancelled status, and shows interaction and follow-up summaries on admin and staff dashboards. Local XAMPP smoke checks verified interaction creation, follow-up assignment and completion, overdue labeling and dashboard counts; temporary test records were removed. Existing interaction/follow-up tables were reused, so no schema migration was needed. Phase 1 responsive review passed at 1440, 1366, 768, 390, and 360px across the five public pages; mobile navigation checks passed at 390 and 360px. Cart checkout verifies current catalogue prices before submission and records signed-in customer requests as `quote_requested`; delivery fee and final total remain NULL until quoted. Migration `004` supports this and prevents duplicate submissions. Online payment stays disabled. Product-performance counts use non-cancelled order demand, including quote requests, and are not paid-sales or revenue figures. Existing registration/login and profile address handling are preserved. Staff account management, assigned order/enquiry queues, contact-form enquiry capture, response logging, and admin performance summaries are implemented. Owner Admin sign-in and sign-out have been verified through XAMPP. Phases 2–4 are complete. Staff response notes are internal logs, not outbound email/WhatsApp messages.











