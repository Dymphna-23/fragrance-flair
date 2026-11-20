# Fragrance Flair backend foundation

This directory begins Phase 2. The public storefront is still frontend-only; this foundation adds the database schema, PDO connection, administrator session, and protected CRM dashboard. The product schema is designed for every current card group and the upcoming Gift Sets, Bakhoor Sets, and Body Care collections.

## Local XAMPP setup

1. Start Apache and MySQL in XAMPP.
2. Create a database named `fragrance_flair_crm` in phpMyAdmin.
3. Select that database and import `backend/schema/schema.sql`.
4. Import `backend/schema/002_customer_addresses_and_orders.sql` into the same database to add customer accounts, addresses and order tables, or run `php backend/scripts/migrate_customer_checkout.php` in a terminal after MySQL starts.
5. The local PDO defaults target `127.0.0.1`, database `fragrance_flair_crm`, user `root`, and an empty password. If your local MySQL differs, set `FF_DB_HOST`, `FF_DB_NAME`, `FF_DB_USER`, and `FF_DB_PASS` for Apache or create `backend/config/database.local.php` from the example.
6. Create an administrator account from a local terminal with `php backend/scripts/create_admin.php`. It asks for an email, display name and password. The password is hashed before it is stored. Do not expose that CLI script through a browser.
7. Open the storefront and `/admin/login.php` through XAMPP. Customer registration, login, profile, and checkout require the site to be served by Apache; opening HTML files directly will not run PHP.

## InfinityFree configuration

Create the database in the hosting control panel, import the same schema, and copy `database.local.php.example` to `database.local.php` with the exact host, database name, username and password from the host. Set `FF_ENV` to `production` when the hosting environment supports it. The `.htaccess` rule blocks direct web requests to configuration and include directories while PHP can still include their files. Never commit or share `database.local.php`.

## Product-card data contract

`products.slug` is the stable key for every detail page. Fine perfumes use `perfumes/{slug}.html`; bakhoor, oils, and accessories use `{slug}.html`. Each record has one `category_id`; the category table keeps the slugs `fine-perfumes`, `bakhoor`, `perfume-oils`, `gift-sets`, `body-care`, `bakhoor-sets`, and `accessory`.

The public JavaScript currently expects fine perfume fields `slug`, `name`, `price`, `description`, and `image`; ritual cards expect `slug`, `name`, `category`, `size`, `price`, `image`, and `availability`. A future PHP product endpoint should map `image_path` to a web-root-relative `image`, `size_label` to `size`, and `status` to `availability` (`active` becomes `available`; `coming_soon` remains `coming-soon`). It should also adapt the database category slug `perfume-oils` to the current ritual-card category value `oil`; `bakhoor` and `accessory` already match. Keep the shopping bag payload (`name`, `price`, `image`, `url`, `quantity`, `category`, `size`) stable while replacing its local catalog source with the database source.

The current static HTML and JavaScript catalogue have not been switched to the database yet. Product CRUD and public catalogue integration are the next catalogue module; the schema already includes all categories and statuses needed for that step.

## Customer profile, addresses, and payment access

Migration `backend/schema/002_customer_addresses_and_orders.sql` prepares customer accounts, saved delivery addresses, and order snapshots. A customer profile will let the signed-in customer add, edit, remove, and choose a default delivery address. Checkout will collect recipient name, phone number, street address, city, state, and optional delivery notes; a signed-in customer can choose a saved address or enter a new one. Each order stores an address and contact snapshot so editing a profile address later cannot change an existing order.

**Payment is restricted to authenticated customer accounts.** Guests may browse and add products to the browser cart, but checkout must send them to register/sign-in before collecting delivery details or creating an order/payment session. Preserve the cart across that redirect, then return the customer to checkout after successful authentication. Enforce the rule on every PHP checkout/order/payment endpoint by requiring the customer session and loading the order by both its ID and the authenticated customer's ID. Never rely only on hiding a payment button in HTML or JavaScript, and never accept an arbitrary client-supplied amount as the payment total. Create the order and total server-side from current product records, then verify the payment provider's callback before marking the order paid. The order schema requires a customer ID, so it cannot represent a paid guest order.

`register.html` and `login.html` now submit to PHP customer endpoints. Registration stores a password hash, signs the customer in, and the PHP session is checked by profile and order endpoints. `profile.html` supports viewing the account, adding/editing/removing saved addresses, choosing a default address, and signing out. `checkout.html` requires a customer session before unlocking delivery fields; `backend/customer/create_order.php` verifies cart slugs and quantities against the committed server-side price lists, saves the address, and creates an unpaid pending order. The online payment control intentionally remains disabled; no payment is collected and delivery fees still need a business rule.

These customer/order features require importing migration `backend/schema/002_customer_addresses_and_orders.sql`. The public app still serves its catalog from committed CSV/JavaScript data; the PHP order endpoint reads the CSV price lists as a trusted interim source until database-backed product CRUD/catalog integration is completed.

## Security foundation

- PDO uses exception mode, `utf8mb4`, and native prepared statements.
- Passwords are stored only as PHP `password_hash()` values and checked with `password_verify()`.
- Admin forms use per-session CSRF tokens. Login regenerates the session ID; cookies are HttpOnly and SameSite Lax.
- Admin pages require a session, and logout only accepts a CSRF-protected POST request.
- Customer identity uses separate session keys from the administrator CRM identity. Every order route checks the active customer account server-side; payment routes must do the same when a provider is connected.
- Production database credentials must be explicitly configured; local root/blank defaults are development-only.

