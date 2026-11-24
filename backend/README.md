# Fragrance Flair backend foundation

This directory contains the Phase 2 CRM foundation, customer accounts, product catalogue, and authenticated order preparation. The product schema covers all current card groups and the upcoming Gift Sets, Bakhoor Sets, and Body Care collections.

## Local XAMPP setup

1. Start Apache and MySQL in XAMPP.
2. Create a database named `fragrance_flair_crm` in phpMyAdmin.
3. Select that database and import `backend/schema/schema.sql`.
4. Import `backend/schema/002_customer_addresses_and_orders.sql` into the same database to add customer accounts, addresses and order tables, or run `php backend/scripts/migrate_customer_checkout.php` in a terminal after MySQL starts.
5. Apply the staff workflow migration with `php backend/scripts/migrate_staff_workflow.php`. It adds staff assignment to orders, enquiry assignment and response history. The project database in this workspace already has this migration applied.
6. The local PDO defaults target `127.0.0.1`, database `fragrance_flair_crm`, user `root`, and an empty password. If your local MySQL differs, set `FF_DB_HOST`, `FF_DB_NAME`, `FF_DB_USER`, and `FF_DB_PASS` for Apache or create `backend/config/database.local.php` from the example.
7. Create the first Admin account from a local terminal with `php backend/scripts/create_admin.php`. It asks for an email, display name, role (`admin` or `staff`), and password. Press Enter at the role prompt for Admin. The password is hashed before it is stored. Do not expose that CLI script through a browser. After setup, an Admin can create, edit, deactivate, and reactivate staff accounts at `/admin/staff.php`.
8. Seed the starting catalogue with `php backend/scripts/seed_catalogue.php`. It imports the 105 fine perfumes and 11 bakhoor/oil/accessory records from the supplied CSV lists into MySQL. Run it for initial setup or to reset those records to the CSV values.
9. Open the storefront and `/admin/login.php` through XAMPP. Customer registration, login, profile, checkout, the public catalogue API, and dynamic product details require PHP; opening HTML files directly keeps the committed JavaScript fallback catalog instead.

## InfinityFree configuration

Create the database in the hosting control panel, import the same schema, and copy `database.local.php.example` to `database.local.php` with the exact host, database name, username and password from the host. Set `FF_ENV` to `production` when the hosting environment supports it. The `.htaccess` rule blocks direct web requests to configuration and include directories while PHP can still include their files. Never commit or share `database.local.php`.

## Product-card data contract

`products.slug` is the stable key for every detail page. Current products use their existing static detail pages; newly added admin products route to `product.php?slug={slug}`. Each record has one `category_id`; the category table keeps the slugs `fine-perfumes`, `bakhoor`, `perfume-oils`, `gift-sets`, `body-care`, `bakhoor-sets`, and `accessory`.

The public feed `backend/api/products.php` maps `image_path` to a web-root-relative `image`, `size_label` to `size`, and status to `availability` (`active` becomes `available`; `coming_soon` becomes `coming-soon`). It adapts database category `perfume-oils` to the storefront value `oil`. The existing card and cart scripts use this feed when PHP is available and retain the committed JS arrays as a static fallback. Cart records now include a stable `slug`; PHP recalculates every order price and bakhoor pair discount from active database products.

`admin/products.php` provides product create, edit, publish, archive, and permanent-delete actions with prepared statements, validation, and CSRF protection. Deleting a product keeps historical order item snapshots. Admin and Manager roles can manage products; Staff cannot.

## Staff CRM and customer support

Admins can create and update staff accounts, reset passwords, and deactivate/reactivate access. Accounts are deactivated instead of deleted so their order assignments and response history stay attributable. Editing an account invalidates existing sessions, allowing a successor to take over its work history; when a staff member leaves, reassign open orders and enquiries before deactivating their account.

New orders and public contact-form enquiries are assigned to the active staff member with the fewest open items of that type. Admins can distribute unassigned work evenly or reassign individual orders/enquiries. Staff dashboard metrics and queue pages are scoped to their assigned orders and enquiries. Staff can update order status and add enquiry response/contact notes. Admins can view staff workload, delivered orders, response counts, and average time to first logged response.

Response notes are stored in the CRM for tracking and defence demonstration. They are not sent to customers by email or WhatsApp. The customer-facing form clearly says it logs the enquiry for the team; an outbound messaging integration is future work.

## Customer profile, addresses, and payment access

Migration `backend/schema/002_customer_addresses_and_orders.sql` prepares customer accounts, saved delivery addresses, and order snapshots. A customer profile will let the signed-in customer add, edit, remove, and choose a default delivery address. Checkout will collect recipient name, phone number, street address, city, state, and optional delivery notes; a signed-in customer can choose a saved address or enter a new one. Each order stores an address and contact snapshot so editing a profile address later cannot change an existing order.

**Payment is restricted to authenticated customer accounts.** Guests may browse and add products to the browser cart, but checkout must send them to register/sign-in before collecting delivery details or creating an order/payment session. Preserve the cart across that redirect, then return the customer to checkout after successful authentication. Enforce the rule on every PHP checkout/order/payment endpoint by requiring the customer session and loading the order by both its ID and the authenticated customer's ID. Never rely only on hiding a payment button in HTML or JavaScript, and never accept an arbitrary client-supplied amount as the payment total. Create the order and total server-side from current product records, then verify the payment provider's callback before marking the order paid. The order schema requires a customer ID, so it cannot represent a paid guest order.

`register.html` and `login.html` submit to PHP customer endpoints. Registration stores a password hash and signs the customer in. `profile.html` supports viewing the account, adding/editing/removing saved addresses, choosing a default address, and signing out. `checkout.html` requires a customer session before unlocking delivery fields. The quote endpoint returns current names and prices from active database products; the order endpoint rechecks the accepted quote inside a transaction and creates a `quote_requested` record with nullable delivery fee and total. A customer-scoped unique request key is bound to a SHA-256 fingerprint of the verified quote and delivery snapshot. Exact retries return the customer's original order; changed contents return HTTP 409. Legacy requests without a fingerprint fail closed and are not returned as successful retries. No payment is collected; the online payment control stays disabled until delivery pricing and payment arrangements are established.

These customer/order features require migrations `backend/schema/002_customer_addresses_and_orders.sql` and `backend/schema/004_order_quote_requests.sql`; apply the latter with `php backend/scripts/migrate_order_quote_requests.php`. It preserves existing order totals while allowing unknown delivery fees and totals to be stored as `NULL`, adds the `quote_requested` status, and adds the initial request-key index. Then apply the safe, rerunnable customer-scoped idempotency migration with `php backend/scripts/migrate_order_request_idempotency.php`. It adds the nullable request fingerprint, creates the unique `(customer_id, request_key)` index, and removes the old global request-key index without deleting historical orders. New installations must apply these migrations before using checkout.

For local verification, start the PHP server and local database, then run `php backend/tests/order_quote_test.php` and `php backend/tests/order_idempotency_integration_test.php`. The integration test creates temporary customers and order/address rows, exercises retry and conflict behavior, and cleans up its records in a `finally` block.

## Security foundation

- PDO uses exception mode, `utf8mb4`, and native prepared statements.
- Passwords are stored only as PHP `password_hash()` values and checked with `password_verify()`.
- Admin forms use per-session CSRF tokens. Login regenerates the session ID; cookies are HttpOnly and SameSite Lax.
- Admin pages require a session, and logout only accepts a CSRF-protected POST request.
- Customer identity uses separate session keys from the administrator CRM identity. Every order route checks the active customer account server-side; payment routes must do the same when a provider is connected.
- Production database credentials must be explicitly configured; local root/blank defaults are development-only.

