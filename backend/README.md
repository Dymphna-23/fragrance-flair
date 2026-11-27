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
9. Apply quote-expiry migration with `php backend/scripts/migrate_order_quote_expiry.php` after migrations 002, 004 and order idempotency. It adds a nullable UTC quote acceptance timestamp and leaves historical rows unknown rather than inventing dates.
10. Open the storefront and `/admin/login.php` through XAMPP. Customer registration, login, profile, checkout, the public catalogue API, and dynamic product details require PHP; opening HTML files directly keeps the committed JavaScript fallback catalog instead.
11. Apply the enquiry conversation table with `php backend/scripts/migrate_inquiry_conversations.php` before using customer-visible enquiry replies. It preserves all existing enquiries and internal notes.

## InfinityFree configuration

Create the database in the hosting control panel, import the same schema, and copy `database.local.php.example` to `database.local.php` with the exact host, database name, username and password from the host. Set `FF_ENV` to `production` when the hosting environment supports it. The `.htaccess` rule blocks direct web requests to configuration and include directories while PHP can still include their files. Never commit or share `database.local.php`.

## Product-card data contract

`products.slug` is the stable key for every detail page. Current products use their existing static detail pages; newly added admin products route to `product.php?slug={slug}`. Each record has one `category_id`; the category table keeps the slugs `fine-perfumes`, `bakhoor`, `perfume-oils`, `gift-sets`, `body-care`, `bakhoor-sets`, and `accessory`.

The public feed `backend/api/products.php` maps `image_path` to a web-root-relative `image`, `size_label` to `size`, and status to `availability` (`active` becomes `available`; `coming_soon` becomes `coming-soon`). It adapts database category `perfume-oils` to the storefront value `oil`. The existing card and cart scripts use this feed when PHP is available and retain the committed JS arrays as a static fallback. Cart records now include a stable `slug`; PHP recalculates every order price and bakhoor pair discount from active database products.

`admin/products.php` provides product create, edit, publish, archive, and permanent-delete actions with prepared statements, validation, and CSRF protection. Deleting a product keeps historical order item snapshots. Admin and Manager roles can manage products; Staff cannot.

## Staff CRM and customer support

Admins can create and update staff accounts, reset passwords, and deactivate/reactivate access. Accounts are deactivated instead of deleted so their order assignments and response history stay attributable. Editing an account invalidates existing sessions, allowing a successor to take over its work history; when a staff member leaves, reassign open orders and enquiries before deactivating their account.

New orders and public contact-form enquiries are assigned to the active staff member with the fewest open items of that type. Admins can distribute unassigned work evenly or reassign individual orders/enquiries. Staff dashboard metrics and queue pages are scoped to their assigned orders and enquiries. Staff can update order status and add enquiry response/contact notes. Admins can view staff workload, delivered orders, response counts, and average time to first logged response.

The Enquiries page now shows the original website enquiry, internal manual notes and outbound email replies in chronological order. Manual notes remain internal and are never sent. Staff can independently change enquiry status; sending a reply does not close the enquiry. Email uses the existing Brevo settings and sends only to the saved email address on the enquiry. A reply becomes visible in the CRM and customer account only after Brevo returns an accepted message reference; this means provider acceptance, not confirmed delivery or reading. Failed and uncertain attempts remain staff-only. Each email request has a durable server-side idempotency key. Uncertain attempts block further sends until an administrator or manager checks Brevo and records an audited reconciliation decision.

Configure `FF_BREVO_ENABLED=true`, a Brevo API key, and a verified sender email/name through the private settings file or server environment to enable email replies. Use `backend/scripts/brevo_sandbox_diagnostic.php` first to validate API access without sending an email; detailed setup is in `backend/config/README.md`. Without Brevo settings, Email is unavailable and staff may still save internal notes. WhatsApp is shown as unavailable and no WhatsApp message is sent. The official WhatsApp Cloud API has not been connected.

Customers can read enquiries and accepted email replies in the read-only Messages section of `profile.html`. Public enquiries submitted while the customer is signed in are linked to that account. Guest enquiries remain unlinked; they are not automatically associated with an account based on a matching email address. Customer endpoints filter by the authenticated customer session and omit manual notes, failed attempts, provider references and diagnostics. Customer replies from this account are not supported; customers must use the published contact channels to respond.

## Customer profile, addresses, and payment access

Migration `backend/schema/002_customer_addresses_and_orders.sql` prepares customer accounts, saved delivery addresses, and order snapshots. A customer profile will let the signed-in customer add, edit, remove, and choose a default delivery address. Checkout will collect recipient name, phone number, street address, city, state, and optional delivery notes; a signed-in customer can choose a saved address or enter a new one. Each order stores an address and contact snapshot so editing a profile address later cannot change an existing order.

**Payment is restricted to authenticated customer accounts.** Guests may browse and add products to the browser cart, but checkout must send them to register/sign-in before collecting delivery details or creating an order/payment session. Preserve the cart across that redirect, then return the customer to checkout after successful authentication. Enforce the rule on every PHP checkout/order/payment endpoint by requiring the customer session and loading the order by both its ID and the authenticated customer's ID. Never rely only on hiding a payment button in HTML or JavaScript, and never accept an arbitrary client-supplied amount as the payment total. Create the order and total server-side from current product records, then verify the payment provider's callback before marking the order paid. The order schema requires a customer ID, so it cannot represent a paid guest order.

`register.html` and `login.html` submit to PHP customer endpoints. Registration stores a password hash and signs the customer in. `profile.html` supports viewing the account, customer-scoped order history and saved order-item details, adding/editing/removing saved addresses, choosing a default address, and signing out. `backend/customer/orders.php` and `backend/customer/order_detail.php` derive ownership from the active customer session; orders belonging to another account return not found. NULL delivery fees and totals remain pending confirmation in the profile. `checkout.html` requires a customer session before unlocking delivery fields. The quote endpoint returns current names and prices from active database products; the order endpoint rechecks the accepted quote inside a transaction and creates a `quote_requested` record with nullable delivery fee and total. A customer-scoped unique request key is bound to a SHA-256 fingerprint of the verified quote and delivery snapshot. Exact retries return the customer's original order; changed contents return HTTP 409. Legacy requests without a fingerprint fail closed and are not returned as successful retries. Each newly saved quotation records `quote_accepted_at_utc` from MySQL UTC time and is valid for 48 hours. Historical orders without a reliable timestamp remain NULL and require a fresh quotation before initiating payment, while already paid orders remain compatible. An expired unpaid order can be renewed through checkout: the server loads its item/address snapshot, the customer reviews current catalogue pricing and explicitly accepts it, and the existing order endpoint creates a separate order with a fresh idempotency key and a new 48-hour window. The expired order and its price snapshot remain unchanged. Once Phase 2 test keys are privately configured, checkout starts hosted Paystack payment for the saved NGN product subtotal only. Delivery fee and final total remain `NULL` until separately confirmed.

These customer/order features require migrations `backend/schema/002_customer_addresses_and_orders.sql` and `backend/schema/004_order_quote_requests.sql`; apply the latter with `php backend/scripts/migrate_order_quote_requests.php`. It preserves existing order totals while allowing unknown delivery fees and totals to be stored as `NULL`, adds the `quote_requested` status, and adds the initial request-key index. Then apply the safe, rerunnable customer-scoped idempotency migration with `php backend/scripts/migrate_order_request_idempotency.php`. It adds the nullable request fingerprint, creates the unique `(customer_id, request_key)` index, and removes the old global request-key index without deleting historical orders. Finally run `php backend/scripts/migrate_order_quote_expiry.php`; it adds a nullable UTC acceptance timestamp, never backfills historical timestamps, and is safe to rerun. New installations must apply these migrations before using checkout.

### Delivery bank-transfer confirmation

Staff can save a delivery fee as before; this moves the separate `delivery_payment_status` to `awaiting_transfer` and keeps delivery payment distinct from the product-payment ledger. After confirming receipt of the bank transfer, an administrator, manager, or the staff member assigned to that order can record the saved amount. The confirmation is row-locked, CSRF-protected, and stored once in `order_delivery_payment_confirmations` with its amount, currency, UTC timestamp, and confirming staff account. The unique order constraint prevents a second confirmation. Confirmation does not change product payment or order status, and it does not send email or WhatsApp messages.

Apply `backend/scripts/migrate_delivery_payment_confirmation.php` after `migrate_paystack_product_payments.php`. It extends the delivery status enum with `awaiting_transfer`, maps orders with an existing saved delivery fee from `not_confirmed`/legacy `pending` to `awaiting_transfer` without inferring payment from order status, and creates the append-only confirmation table. It preserves all existing orders and payment transactions, never fabricates a `paid` outcome, and is safe to rerun. Previously saved delivery fees will therefore require staff to verify bank records and confirm receipt. Customer order history then displays the delivery fee, final total, separate delivery payment status, and the confirmation date when paid.

For local verification, start the PHP server and local database, then run `php backend/tests/order_quote_test.php` and `php backend/tests/order_idempotency_integration_test.php`. The integration test creates temporary customers and order/address rows, exercises retry and conflict behavior, and cleans up its records in a `finally` block.

## Phase 2: Paystack product payments (test mode only)

Apply the payment transaction schema with `php backend/scripts/migrate_paystack_product_payments.php` after the checkout/order migrations. It adds separate product and delivery payment states and a transaction ledger without deleting or recreating orders. It preserves the legacy `payment_status`; historical `quote_requested` records remain unpaid. Delivery fee and final order total remain `NULL` until delivery pricing is confirmed.

To enable a local test, obtain **test-mode** keys from the Paystack dashboard and configure them privately in `backend/config/settings.local.php` (copy the example) or Apache environment variables. Set `FF_ENV=local`, `FF_PAYSTACK_ENABLED=true`, `FF_PAYMENT_MODE=test`, the test public/secret keys, and `FF_BASE_URL=http://localhost/fragrance-flair` (use the actual XAMPP URL). Keep live keys blank. Never paste credentials into chat, HTML, JavaScript, or a public response. The webhook signing secret is optional until webhook delivery is configured; keep it private too. If test keys are absent, payment endpoints remain unavailable and order requests remain saved.

Customers can start product payment from their account order history. The browser sends only the saved order ID; PHP derives the amount from the saved discounted product subtotal and verifies that it matches the immutable order item snapshots. Delivery is never included. Paystack verification remains server-side; a callback redirect is not proof of payment, and webhook events are independently verified. Test payment configuration is checked before Pay Now is offered. Payment retries reuse a pending reference after ambiguous network failures. Product payment does not change the CRM order status. If Paystack reports a successful payment completion at or after the 48-hour quote expiry, the payment remains Paid and a single manual-review opening event is recorded. Ensure migration 007 is applied with `php backend/scripts/migrate_manual_payment_review.php` before enabling customer payments.

Run the focused checks locally:

```powershell
& 'C:\xampp\php\php.exe' .\backend\tests\payments_test.php
& 'C:\xampp\php\php.exe' .\backend\tests\config_foundation_test.php
& 'C:\xampp\php\php.exe' .\backend\tests\order_quote_test.php
```

These tests use synthetic values and a stub transport. They do not contact Paystack. A real Paystack test checkout requires private test keys, an authenticated test customer, and browser testing. Production/live Paystack is intentionally not enabled by this phase.

## Security foundation

- PDO uses exception mode, `utf8mb4`, and native prepared statements.
- Passwords are stored only as PHP `password_hash()` values and checked with `password_verify()`.
- Admin forms use per-session CSRF tokens. Login regenerates the session ID; cookies are HttpOnly and SameSite Lax.
- Admin pages require a session, and logout only accepts a CSRF-protected POST request.
- Customer identity uses separate session keys from the administrator CRM identity. Every order route checks the active customer account server-side; payment routes must do the same when a provider is connected.
- Production database credentials must be explicitly configured; local root/blank defaults are development-only.

## Late product-payment review

Apply `backend/schema/007_manual_payment_review.sql` through `php backend/scripts/migrate_manual_payment_review.php`. The runner checks each column, index, and foreign key before adding it, and creates the audit table with `IF NOT EXISTS`, so reruns are safe. It adds order-level review status, reason, opened time, decision attribution, and a separate refund workflow (`not_required`, `required`, `completed_verified`). A refund is only stored as completed after staff verification; this migration does not call a provider or change payment amounts/statuses.

Staff identities reference the existing `admin_users` table. `order_payment_review_audit` stores review events with previous/new review state, staff identity, notes, UTC timestamp, and optional refund reference. The CRM Order Queue now lets administrators and managers approve a pending late-payment review, require a refund, or record a refund completion after independently verifying it. Decisions are CSRF-protected, transactionally locked, require a verified product-payment ledger row, and cannot be repeated or contradicted. Refund-required and refund-completed reviews block fulfilment status changes. Customer order history shows a concise review outcome without staff notes. The CRM never initiates a refund; “verified refund” records a staff assertion based on separate provider verification. Product payment, delivery payment and order status remain separate. The existing migration runner remains the required schema setup; this workflow adds no migration.


## Order status transitions

The CRM applies a server-side graph: Quote Requested → Pending Payment → Confirmed → Processing → Shipped → Delivered. Cancellation is a separate terminal path from Quote Requested, Pending Payment, Confirmed, or Processing; a recorded product payment must be resolved before cancellation. Cancelled and Delivered orders cannot be reopened or moved backward through the regular status control. Confirmation and later fulfilment require a verified product payment; pending payment review or an outstanding refund blocks fulfilment. Delivery payment remains independent and status changes never mark it paid.

The order queue submits the current status with each change, locks the row in MySQL, checks the transition and role/assignment on the server, and writes the change and actor to the order_status_history table in the same transaction. Cancellation requires a reason. To enable the audit history on an existing database, run php backend/scripts/migrate_order_status_history.php after migration 004. This safe, rerunnable migration creates only a new table and does not invent history for existing orders. It was not run as part of the code change.

## Sales analytics

Administrators and managers can open **Sales analytics** from the CRM sidebar (`admin/sales-analytics.php`). Reports accept This Month, Last 3/6/9 Months, and This Year filters in the application timezone. Product revenue is gross verified **live-mode** product payments matched to the saved order reference, customer, amount, currency, and successful ledger row. Test, pending, failed, unpaid, and cancelled transactions are excluded. Delivery bank-transfer confirmations are a separate metric and never enter product revenue. Product attribution uses saved `order_items` snapshots; the accepted product subtotal (including the saved discount) is allocated across saved line totals with largest-remainder cent allocation. Items/orders with inconsistent snapshots are omitted from product-level attribution and called out while the verified order payment remains in gross totals.

The current schema stores a staff-verified refund state/reference but no verified refund amount ledger. Therefore the page shows gross product collections and a separate count of refund completions recorded by CRM staff; it does not claim net revenue or subtract an unknown refund amount. The page provides CSV exports for summary, product performance, and monthly totals. New databases receive the analytics index from migration 005. Existing databases can safely apply/re-run `php backend/scripts/migrate_sales_analytics_index.php`; it adds only the composite index on `(payment_type, provider, mode, status, verified_at, order_id)` and does not modify records. Run the report checks with `php backend/tests/sales_analytics_test.php`; fixtures use a transaction and roll back.

