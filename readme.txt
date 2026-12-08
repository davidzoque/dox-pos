=== Dox POS for WooCommerce ===
Contributors: davidzoque
Tags: woocommerce, pos, point of sale, barcode scanner, inventory
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 0.68.0
Requires Plugins: woocommerce
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A WooCommerce register for WhatsApp, Instagram and the store counter: barcode scanner, cash and change, receipts, till closing, stock.

== Description ==

Dox POS adds a `/pos` page (`/caja` on a Spanish site) with its own sign-in screen. From there you search products with their photo and stock, record the sales that come in through WhatsApp or Instagram (each one is a WooCommerce order, so stock goes down on its own), put products on layaway while the customer pays, record the stock that arrives and keep the list of what has to be shipped.

It was born for the shop that sells through chat and ships by courier, where a phone is enough. If you also have a physical store, turn on the **Counter**: a till screen for a computer or a tablet with a barcode scanner, cash with the change worked out, receipts on any printer and opening and closing the till.

It follows the country of the store (WooCommerce > Settings > General): the payment methods it offers, the carriers it suggests and the default sales channels are the ones of that country, and where WhatsApp is not the norm (the United States, for instance) the messages to the customer open as text messages in the phone's Messages app instead. Everything can be renamed, turned off or added to in WooCommerce > Dox POS > Sales.

= What it does =

* **Sell and put on layaway.** Channel, customer, city, shipping, discount and payment method. A sale becomes a WooCommerce order, so the stock, the reports and the emails are the ones the store already had. A layaway holds the stock until its deadline (or with no deadline), takes deposits that count as sales on the day the money comes in, and cancels itself if it is not paid in time, unless it already has deposits.
* **Inventory.** Record what arrives with supplier, invoice and cost. It adds to the stock and warns you if the same invoice was already recorded from another phone.
* **Orders.** The ones from the register and, if you want, the ones from the website, with their status and the WhatsApp message ready. Mark them shipped with a carrier and a tracking number, and the customer gets an email with the tracking link, using the store's own email design.
* **Products.** Create and edit products from the phone: photos (iPhone HEIC included, stored as WebP), sizes and colors or whatever each category varies by (capacity, model, material), units of each one, weight and size for shipping, and an automatic SKU that follows the one the store already uses.
* **Stores in several languages.** With Polylang or WPML each product exists once per language; the register shows it once, in the main language, in Sell, Inventory, the search, the counts and the Excel files. A product created in the register is created in the main language, and what sells on the website in another language counts toward its main product.
* **Shipping costs.** Set what shipping costs without opening wp-admin: a fixed price, by weight, free from an amount or store pickup, for the whole country or for some of its regions. They are saved as WooCommerce shipping zones, so the web checkout and the register charge the same.
* **History.** Sales, the daily cash, the stock ledger and, with costs on, what each product leaves. Everything downloads as a real Excel file.
* **Costs and profit.** A cost per unit for each product, stored in the WooCommerce cost field. Every purchase recalculates the weighted average cost, and every sale freezes the cost in the order, so raising a cost later does not rewrite past sales.
* **The Counter, for a physical store.** Scan barcodes with any USB or Bluetooth scanner, or with the phone camera. Quick buttons for products without a barcode, keyboard shortcuts, sales on hold, a discount, and cash with suggested bills and the change in large type, card or several payment methods in one sale.
* **Till and receipts.** Open the till with its float and close it counting the drawer: the register tells you whether it matches. Every sale has a receipt for 58 or 80 mm paper, printed from the browser on any printer, with a barcode that opens its return. Returns put the pieces back in stock.
* **Roles for the store.** A Cashier role that sells and never sees the WordPress dashboard, and a Counter cashier role that only reaches the Counter. Discounts can be capped for them, and they close the till blind.
* **No signal, no problem.** A sale recorded with the screen open and no connection is kept on the phone and goes in on its own when the connection is back, without duplicating.

The business assistant (today's pending work, a store review, a chat, a forecast and a daily summary by email), the extras for a busy store (cashiers with a PIN, several tills, a Stripe card reader, a customer screen, direct printing to Star and Epson receipt printers with the cash drawer, and a fuller receipt editor) and the tools for international stores (writing each language's text and creating products in every language from the register with Polylang, and selling in the currency and with the prices of a Price Based on Country zone) live in a separate add-on, Dox POS Pro. The register works fully without it.

= Third-party libraries =

The Counter's camera scanner uses **ZXing** (zxing-js/library 0.21.3, Apache License 2.0) on browsers that cannot read barcodes on their own, such as Safari on the iPhone. It is bundled in `assets/vendor/zxing` with its license, loaded only when someone taps Camera, and never loaded from outside the site. Source code: https://github.com/zxing-js/library

= External services =

The register can load its two fonts from **Google Fonts** (fonts.googleapis.com and fonts.gstatic.com). This is off by default: a fresh install uses the fonts of the phone or the computer and the plugin does not connect to any outside service.

If you turn on the "Load the fonts from Google Fonts" switch in WooCommerce > Dox POS > Brand, the browser of whoever opens the register requests those fonts from Google, which receives their IP address and the usual data of a web request. With the switch on, the settings page loads the fonts the same way while you pick one, and when you type a font name the plugin asks Google whether a font by that name exists. No store, order or customer data is ever sent, and turning the switch off stops every request.

Google terms: https://policies.google.com/terms
Google privacy: https://policies.google.com/privacy

== Installation ==

1. Upload the `dox-pos` folder to `/wp-content/plugins/` and activate the plugin.
2. Open `/pos` (`/caja` on a Spanish site) and sign in with an administrator, a shop manager or a user with the "Cashier" role.
3. Set the brand, the colors, the address of the screen, the sales channels and the payment methods in WooCommerce > Dox POS. If you use other Dox Studio plugins, the same page is in their shared menu: Dox Plugins > POS.

== Frequently Asked Questions ==

= Do I need a barcode scanner or a receipt printer? =

No. For selling through chat a phone is enough: you search the product by name or SKU, record the sale and the order is in WooCommerce. In a physical store, the Counter works with any USB or Bluetooth barcode scanner (it types like a keyboard) or with the camera, and prints receipts from the browser on any printer.

= Does it change my stock twice? =

No. The plugin never touches stock directly for a sale: it creates the WooCommerce order and WooCommerce discounts the stock, exactly as it does with an order from the website. Only stock entries add units, and voiding one takes them back.

= Can two people use it at the same time? =

Yes. When a sale is recorded, the order reserves its units with the same mechanism the WooCommerce checkout uses, so the last unit cannot be sold twice.

= Who can see the costs and the profit? =

Administrators and shop managers. Someone with only the Cashier role sells and records stock without seeing any cost. Costs can be turned off entirely in WooCommerce > Dox POS > Products.

= Where does the cost of a product live? =

In the WooCommerce cost field ("Cost of Goods Sold"), so it also shows in the WooCommerce product editor and other plugins can read it. The plugin turns that feature on when you save the settings with the costs switch on.

= How do I charge shipping by weight? =

Open the register, tap the gear at the top and choose Shipping costs. Add a cost "By weight" and write the ranges ("up to 1 lb, 6", "up to 5 lb, 10") and what a heavier order pays. It is a regular WooCommerce shipping method, so the web checkout charges the same, with no table rate plugin. Each product gets its weight and its size in the Products tab of the register; a product with no weight counts as zero.

= I am not in Colombia. Does it fit my shop? =

Yes. The register reads the store country from WooCommerce. A Colombian store gets Nequi, the local carriers (Coordinadora, Servientrega, Interrapidísimo, TCC...) and WhatsApp; a US store gets Zelle and Venmo, USPS, UPS, FedEx and DHL, and text messages instead of WhatsApp; Mexico, Spain, Argentina, Chile, Peru and Ecuador have their own carriers, and any other country starts with DHL, UPS and FedEx. Card, cash, bank transfer and cash on delivery are there everywhere, and you can rename, turn off or add payment methods, carriers and channels in WooCommerce > Dox POS > Sales.

= Does it work with a store in several languages (Polylang, WPML)? =

Yes. With Polylang or WPML each product exists once per language. Dox POS shows only the products in the store's default language (and the ones with no language), so each product appears once in Sell, Inventory, the Excel file and the counts. A web order placed in another language counts toward its main product in the best sellers and in Movements, and a product created from the register is created in the default language. Without Dox POS Pro, editing a product from the register changes only the main product. Dox POS Pro adds, with Polylang, a tab per language in the product form, creating a new product in every language at once and repairing a half-made translation. Dox POS changes stock only through WooCommerce, but it does not copy stock between translations: Polylang (free) does not do it either, so the store needs Polylang for WooCommerce, WooCommerce Multilingual (WPML) or a snippet that keeps the stock of the translations the same.

= Can it sell in several currencies? =

Dox POS sells in the store currency, also when Price Based on Country is installed and whoever opens the register is in another country. Dox POS Pro works with Price Based on Country zones: choose the zone of the register (for example Colombia in COP) and it sells in that currency with that zone's prices, with prices by zone in the product form, reports that show one currency at a time and store credit and layaways that keep their currency. Dox POS also detects CURCY, WOOCS and Aelia Currency Switcher to show a notice, but it does not sell in their currencies.

= Does it work with the block checkout and with HPOS? =

Yes. Orders are created through the WooCommerce API, and the plugin declares compatibility with High-Performance Order Storage and with the cart and checkout blocks.

== Screenshots ==

1. Recording a sale: search on the left, the order on the right, with the channel it came in through, the customer and how they pay.
2. Inventory, with the supplier, the invoice and the cost of each unit.
3. Orders from the register and from the website, with their status and the WhatsApp message ready.
4. Creating a product from the phone: photos, sizes, colors and units.
5. History: sales, daily cash and the stock ledger, with the profit of each sale.
6. The settings, with a live preview of the register.
7. The Counter for a physical store: scan a barcode and the product goes into the sale.
8. Charging cash at the Counter, with suggested bills and the change in large type.
9. The receipt editor, with its live preview.

== Changelog ==

= 0.68.0 =
* Performance: History, Daily Cash and Dashboard now query order IDs directly in SQL (compatible with both HPOS and classic storage), load orders in batches of 100 using WooCommerce cache priming, skip full order formatting when only totals are needed, and aggregate top-selling products directly in SQL (subtracting partial refunds and excluding trashed refunds).
* Performance: Search and Catalog now prime products, published variations, thumbnails, attribute labels (multilingual-safe) and shared stock pools in batches, cutting database queries per page and search dramatically.
* Performance: zero extra database queries on public storefront hits (autoloaded internal schema options and on-demand loading for register/report modules that do not run on the public storefront, while keeping web checkout, shared stock pools, weight shipping, store credit and the stock ledger active).
* Performance: added composite database indexes on `dox_pos_stock_log` (`reason, created_at` and `product_id, created_at`) and `dox_pos_entries` (`invoice` and `status, created_at`), and avoided N+1 shipping refund queries on orders without refunds.
* Improved: Settings > Products now serializes changed category variation rules into a single JSON field so stores with 300+ categories never hit PHP's `max_input_vars` limit, and caches category summaries until categories or products change.

= 0.67.0 =
* New: status filter chips with live server counts in Orders (All, To ship, Layaways, To confirm, On the way, Unpaid, Delivered), linked directly from the Dashboard "Orders to handle" cards and querying the full order list rather than only the last 80 orders.
* New: automatic draft saving in Sell (per store and user, with instant flush when switching apps on mobile) so carts and customer details survive tab reloads on iOS/Android, preserving the anti-duplicate order reference while a sale is in flight.
* New: recoverable offline queue viewer ("View queue"): records rejected by the store when the connection returns (for example, out of stock) stay saved with the error message instead of being dropped, with Retry, Edit in Sell (for regular sales) and Discard actions.
* Improved: mobile Counter UX (390px) with a floating bottom bar to open the sale and charge without scrolling (and quick access to sales on hold when the cart is empty), a "Keep scanning" header, single-tap clear and no automatic keyboard pop-up on touch devices.
* Fix: Save button bar in Edit/New product now hides only while the virtual keyboard is actually open (via visualViewport, ignoring pinch-zoom), plus 390px overflow fixes for cash bill buttons, return modal actions, product review table and receipt preview in wp-admin.

= 0.66.0 =
* New: customer ID / Tax ID field on register orders (Sell, Counter and on-hold sales). Off by default in Settings > Sales, with optional or required mode (layaways remain optional), country-aware default label (Cédula / NIT in CO, RFC in MX, RUT in CL, DNI / RUC in PE, Tax ID elsewhere, editable) and automatic detection of the store's existing checkout field so shipping carriers and invoicing plugins find it in the same order meta key. Auto-fills from the customer's previous orders by phone, displays on order details and supports searching orders by document (with or without dots/hyphens).
* New: convert a one-size (simple) product into a variable product directly from Edit this product in the register, keeping its photos, SKU, regular and sale prices, cost and sales history. Blocks conversion if the product is in an open layaway or pending order, balances the stock ledger cleanly, and warns before saving if fewer units are distributed than the product previously had.
* New: one-tap conversion for products that use a custom local attribute in WooCommerce (such as "Talla" or "Color") matching one of the store's global attributes. Instead of blocking edits, the register offers "Convert and open", migrating the parent, default attributes and variations to the global taxonomy without losing photos, SKU, stock, prices or order history.

= 0.65.1 =
* Fix: amounts with a dot as thousands separator (such as 85.000 in COP) are now parsed properly in costs, shipping minimums, weight tiers and store credit checks instead of being read as decimals.
* Fix: in stores with tax-inclusive prices, discounts now calculate exact totals down to the cent with or without shipping (including untaxed shipping, mixed tax rates, deposits and discounts above 84%).
* Fix: returning a mixed order (paid partly with store credit and partly with money) in two steps now tracks restored store credit proportionally, so the customer receives the exact full amount.
* Fix: shared stock pools now prevent overselling in the web cart/checkout when two sizes of the same pool are added together, while respecting backorders and the customer's own pending order on payment retry.
* Fix: hardened register permissions, locks and safety checks (cashier role cannot cancel paid web orders, cash refunds blocked on unpaid COD orders, credit lock taken before card refunds, atomic stock entry cancellation, shift open/close locks, login rate limit per IP and user supporting "+" in emails, and blocking edits on trashed products).
* Fix: UI and report fixes (90-day report button after 30 days, real-size counts saved when creating new colors, multiple carrier shipping rates preserved, dashboard cache separated by currency, Excel currency format and Total row excluded from autofilter, offline queue preservation on storage errors, and dark-mode select contrast).

= 0.65.0 =
* New: in "Edit this product" in the register, a color the product already has can now be tapped to change it or remove it, just like sizes. Change it for another color (from the list or typed, with its shade): every size of that color keeps its SKU, price, stock, photos, shared stock pool and sales history. Remove it: before deleting, it says how many units leave the stock and whether that color has past sales, asks to confirm, and logs the units in the stock ledger. It cannot remove the last color of a product, nor a color that is in an open layaway or order, and if the units change while the notice is open nothing is deleted.
* Technical: new POST /products/{id}/color {action: change|preview|remove, from, to or to_name, to_hex, confirm} with the same permission as editing a product (dox_pos_color_edit(), dox_pos_color_change(), dox_pos_color_remove()). Changing a color also updates _dox_pos_pool keys to the new color slug; removing sets stock to 0 through the stock ledger (note "Color removed") before deleting variations and restores units if anything fails. New actions dox_pos_color_changed( $product_id, $from_term_id, $to_term_id ) and dox_pos_color_removed( $product_id, $term_id ).

= 0.64.1 =
* Fix: the hint at the top of "Edit this product" showed in English in Spanish. Its text changed in 0.63.0 (sizes can now be changed or removed there) and the translation had not been updated.

= 0.64.0 =
* New: move a product to the trash from the register. At the bottom of "Edit this product", "Move to trash" first says how many units it has and whether it had sales, and asks to confirm. It disappears from the shop and the register, its past orders are not touched, and WordPress keeps it 30 days. A product in an open layaway or order cannot be moved. Right after, a notice offers Undo. Products has "Trash (n)" with what was moved in the last 30 days (also from wp-admin), who moved it and when, and Restore, which brings it back with its units, its variations and its status (published, private, scheduled). The stock ledger records who moved it and who restored it, with a change of 0. With Polylang or WPML the translations go and come back together. Only administrators and shop managers see it; the register role does not. If the site has the trash turned off (EMPTY_TRASH_DAYS = 0), it is not offered.
* Technical: new includes/trash.php. POST /products/{id}/trash {action: preview|trash, confirm} (preview returns units, past orders and a fingerprint; trash needs confirm equal to it), GET /products/trash and POST /products/{id}/restore, with the products permission plus delete_post. Meta _dox_pos_trashed and _dox_pos_trash_log, stock ledger reasons trash and untrash (dox_pos_stock_log_event()), cfg.can_trash, and actions dox_pos_product_trashed( $product_id ) and dox_pos_product_restored( $product_id ). dox_pos_variations_reserved() and dox_pos_variations_orders() accept $key = '_product_id' for simple products.

= 0.63.0 =
* New: in "Edit this product" in the register, a size the product already has can be tapped to change it or remove it. Change it for another size (from the list or typed): the variations keep their SKU, price, stock and sales, only the size changes. It is refused if that color already has the new size, and if something fails half way everything goes back as it was. Remove it: before deleting, it says how many units leave the stock and whether that size has past sales, asks to confirm, and records the units in the stock ledger. It cannot remove the last size of a product, nor a size that is in an open layaway, and if the units change while the notice is open nothing is deleted.
* Technical: new POST /products/{id}/size {action: change|preview|remove, from, to or to_name, confirm} with the same permission as editing a product. preview returns the units, the past orders and a fingerprint; remove needs confirm equal to that fingerprint. Removing sets the stock to 0 through the stock ledger (note "Size removed") and then deletes the variations; if that fails it puts the units back. A size typed in to_name is created only after the checks, and only for users with manage_product_terms. New actions dox_pos_size_changed ( $product_id, $from_term_id, $to_term_id ) and dox_pos_size_removed ( $product_id, $term_id ).
