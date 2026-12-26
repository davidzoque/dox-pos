=== Dox POS for WooCommerce ===
Contributors: davidzoque
Tags: woocommerce, pos, point of sale, barcode scanner, inventory
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.77.1
Requires Plugins: woocommerce
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A WooCommerce register for WhatsApp, Instagram and the store counter: barcode scanner, cash and change, receipts, till closing, stock.

== Description ==

Dox POS adds a `/pos` page (`/caja` on a Spanish site) with its own sign-in screen. From there you search products with their photo and stock, record the sales that come in through WhatsApp or Instagram (each one is a WooCommerce order, so stock goes down on its own), put products on layaway while the customer pays, record the stock that arrives and keep the list of what has to be shipped.

It was born for the shop that sells through chat and ships by courier, where a phone is enough. If you also have a physical store, turn on the **Counter**: a till screen for a computer or a tablet with a barcode scanner, cash with the change worked out, receipts on any printer and opening and closing the till.

It follows the country of the store (WooCommerce > Settings > General): the payment methods it offers, the carriers it suggests and the default sales channels are the ones of that country, and where WhatsApp is not the norm (the United States, for instance) the messages to the customer open as text messages in the phone's Messages app instead. Everything can be renamed, turned off or added to in WooCommerce > Dox POS > Sales.

= What it does =

* **Sell and put on layaway.** Channel, customer (with one-tap repeat customer address autofill and previous order count), city, shipping, discount and payment method. A sale becomes a WooCommerce order, so the stock, the reports and the emails are the ones the store already had. A layaway holds the stock until its deadline (or with no deadline), takes deposits that count as sales on the day the money comes in, and cancels itself if it is not paid in time, unless it already has deposits.
* **Inventory and barcode labels.** Record what arrives with supplier, invoice and cost. It adds to the stock, warns you if the same invoice was already recorded from another phone, and lets you print barcode labels straight from the stock entry.
* **Orders.** The ones from the register and, if you want, the ones from the website, with live status filters and the customer message ready. Mark them shipped with a carrier and a tracking number, and the customer gets an email with the tracking link, using the store's own email design.
* **Products.** Create, duplicate ("Create similar") and edit products from the phone: photos (iPhone HEIC included, stored as WebP), regular and sale price, sizes and colors or whatever each category varies by (capacity, model, material), units of each one, weight and size for shipping, printable barcode labels by product or by variation, and an automatic SKU that follows the one the store already uses.
* **Stores in several languages.** With Polylang or WPML each product exists once per language; the register shows it once, in the main language, in Sell, Inventory, the search, the counts and the Excel files. A product created in the register is created in the main language, and what sells on the website in another language counts toward its main product.
* **Shipping costs.** Set what shipping costs without opening wp-admin: a fixed price, by weight, free from an amount or store pickup, for the whole country or for some of its regions. They are saved as WooCommerce shipping zones, so the web checkout and the register charge the same.
* **History.** Sales, the daily cash, the stock ledger and, with costs on, what each product leaves. Everything downloads as a real Excel file.
* **Costs and profit.** A cost per unit for each product, stored in the WooCommerce cost field. Every purchase recalculates the weighted average cost, and every sale freezes the cost in the order, so raising a cost later does not rewrite past sales.
* **The Counter, for a physical store.** Scan barcodes (product or variation SKUs) with any USB or Bluetooth scanner, or with the phone camera. Quick buttons for products without a barcode, keyboard shortcuts, sales on hold, a discount, and cash with suggested bills and the change in large type, card or several payment methods in one sale.
* **Till and receipts.** Open the till with its float and close it counting the drawer: the register tells you whether it matches. Every sale has a receipt for 58 or 80 mm paper, printed from the browser on any printer, with a barcode that opens its return. Returns put the pieces back in stock.
* **Roles for the store.** A Cashier role that sells and never sees the WordPress dashboard, and a Counter cashier role that only reaches the Counter. Discounts can be capped for them, and they close the till blind.
* **No signal, no problem.** A sale recorded with the screen open and no connection is kept on the phone and goes in on its own when the connection is back, without duplicating, with a recoverable offline queue if an item runs out of stock.

= Dox POS Pro =

The free register works completely on its own. An optional add-on, **Dox POS Pro**, extends the same register with four extra modules:

* **AI business assistant:** daily summary email, pending tasks, 14 catalogue checks with one-tap fixes, chat that proposes product and order changes with 24-hour undo, inventory forecast and margin performance reports.
* **Counter Pro for physical stores:** cashier PINs, multiple tills, cash in and out of the drawer, Z-closings in Reports with Excel export, Stripe Terminal card readers, second-monitor customer display, direct printing to Star and Epson printers with cash drawer, and a receipt editor with templates, QR codes and next-purchase coupons.
* **International stores:** create and edit product translations from the register with Polylang (including AI translate), and sell in multiple currencies and price zones with Price Based on Country (automatic or manual zone prices, single-currency reports and currency-safe layaways and store credit).
* **Recover lost sales:** reminder emails and ready-to-send customer messages for unpaid orders and abandoned carts (classic and block checkout), with links that reopen payment or restore the cart.

Learn more about Dox POS Pro: https://doxstudio.com/dox-pos/

= Third-party libraries =

The Counter's camera scanner uses **ZXing** (zxing-js/library 0.21.3, Apache License 2.0) on browsers that cannot read barcodes on their own, such as Safari on the iPhone. It is bundled in `assets/vendor/zxing` with its license, loaded only when someone taps Camera, and never loaded from outside the site. Source code: https://github.com/zxing-js/library

The plugin also bundles [qrcode-generator](https://github.com/kazuhikoarase/qrcode-generator) 1.4.4 by Kazuhiko Arase (MIT license), which draws QR codes in the browser. It makes no outside requests, and it is not loaded by default.

The App Store badge is a trademark of Apple Inc. and the Google Play badge is a trademark of Google LLC. Both are the official badges, unmodified, in `assets/badges`, and only link to the Dox POS app.

= External services =

The register can load its two fonts from **Google Fonts** (fonts.googleapis.com and fonts.gstatic.com). This is off by default: a fresh install uses the fonts of the phone or the computer and the plugin does not connect to any outside service.

If you turn on the "Load the fonts from Google Fonts" switch in WooCommerce > Dox POS > Brand, the browser of whoever opens the register requests those fonts from Google, which receives their IP address and the usual data of a web request. With the switch on, the settings page loads the fonts the same way while you pick one, and when you type a font name the plugin asks Google whether a font by that name exists. No store, order or customer data is ever sent, and turning the switch off stops every request.

Google terms: https://policies.google.com/terms
Google privacy: https://policies.google.com/privacy

**Sale alerts on connected phones** (only for people who connect the Dox POS phone app) use a relay run by Dox Studio at **api.doxstudio.com**, which hands the alert to Apple's push notification service (iPhone) or to Google's Firebase Cloud Messaging (Android). Nothing is sent until someone turns sale alerts on in the app on their phone.

* When someone turns them on: the store sends its address to api.doxstudio.com, which calls back to the store to hand it a key. The phone sends api.doxstudio.com its push token, its language and a random id of the phone's connection.
* When an order is paid, when a cash on delivery order comes in, when a website order is waiting for payment, and when you ask for a test alert: the store sends the store name, the order number, the amount, the currency (or how many sales, when several are paid at once), the type of alert and the random ids of the phones to notify. No customer name, phone, address or products are sent.
* When a phone is disconnected or its alerts are turned off, and when the plugin is deactivated or deleted: the store asks the relay to delete that phone (all of its phones when the plugin goes).

Apple or Google, depending on the phone, receives the alert text (store name and amount), the order's id and the phone's push token. The relay keeps a delivery record (alert id, store, time and result) for 30 days.

Apple privacy: https://www.apple.com/legal/privacy/
Google terms: https://policies.google.com/terms
Google privacy: https://policies.google.com/privacy
Dox Studio terms: https://doxstudio.com/terms-of-service/
Dox Studio privacy: https://doxstudio.com/privacy-policy/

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

= 0.77.1 =
* New: the window that connects the phone app has the App Store and Google Play badges.
* Improved: while the code is being made, that window shows a light animation instead of a line of text, and it keeps its size from the moment it opens. On a phone it opens at the first step.
* Improved: the Pro tab in the settings opens with the Dox POS Pro logo and a few examples of what it adds.
* Fixed: if the connection drops while changing who uses the app, the field no longer stays disabled.

= 0.77.0 =
* New: the register can connect to the Dox POS app for iPhone and Android. Open the register, tap the phone icon and scan the code, or type your store's address in the app. Each phone gets its own key, works with the permissions of its user and can be disconnected at any time. The app is for one person per store. To turn the connection off, add define( 'DOX_POS_APP_ENABLED', false ); to wp-config.php.
* New: a phone connected with the app can work as a shared till: each cashier enters their own PIN, and what they do goes under their name. If the PIN is turned off, the phone stays locked.
* New: sale alerts for the Dox POS phone app. When an order comes in, the phone gets a notification with the order total, never with customer details. Off until each person turns them on in the app.
* Fix: if the connection drops while a store credit adjustment, a return or a cash count is being saved from the phone app, trying again no longer records it twice.
* Fixed: saving a product without touching its units no longer turns on stock at 0 for sizes that did not track it, nor gives each color the whole shared total.
* Fixed: saving a product keeps the main photo, the photos two colors share and the HTML of a description that ended in a blank line.
* Fixed: the same new product sent twice at the same moment is created only once.
* Security: someone with the Counter-only role can no longer record deposits, and someone who can only record sales no longer gets drafts in the inventory Excel.
* Security: signing in to the register answers the same way for a wrong password and for an account without access to it.
* Fixed: a sale that comes in while the till is being closed is always counted, either in that shift or in the next one.
* Fixed: a sale without choosing the size of a product that has sizes, or with an impossible amount, is rejected with a clear message.
* Fixed: a unit written off on the web register is not taken out twice if the connection drops and you try again.
* Fixed: the note of a return to store credit shows the phone number the credit went to.
* Fixed: if a sale, a refund or cash taken out comes in while the drawer is being counted, closing asks to count again instead of saving a difference that does not exist.

= 0.76.1 =
* New: if your store has two or more languages in Polylang, Sell asks which language to write to the customer in. The emails sent from the register, the shipping notice and the WhatsApp message for that order go out in it.
* Fix: the shipping notice and the WhatsApp message now use the language of the order when the store keeps it.

= 0.76.0 =
* New: split the payment in Sell. A paid sale can come in through two or more payment methods, for example part by bank transfer and part by card. With two methods, you write one amount and the other fills in on its own. If the amounts do not add up to the total, the register says so and does not record the sale. It is for paid sales, not for layaways.
* New: the order, "Collected today" and the reports show how much came in through each payment method. Sales split at the Counter also show separated by method in the sales report now.
* New: a split sale from Sell that is refunded in full takes its part out of each payment method. A partial refund keeps the name of all of them.
* Fix: when several sales of the same product come in at the same moment, from the register or from the website, one that still had units available is no longer rejected, and with WooCommerce older than 11.3.1 the register no longer oversells the last ones.
* Improved: a sale no longer waits for a slow plugin that is working on another sale.
* Fix: the email the customer gets for a sale made in the register goes out in the main language of the store when it uses Polylang, instead of in English when the WordPress language was never set.
* Fix: a product that is not published, or a size that is turned off, no longer shows its details in the register to someone who cannot edit products.
* Fix: the names of the address fields (State, Postcode...) show in the language of the register even if the store does not have WooCommerce's translation installed.
* Under the hood: more groundwork for connecting phones to the register. It is still switched off by default.

= 0.75.0 =
* New: "Restore" on cancelled orders. It asks first and says which status the order goes back to, takes its units out of the stock again (with the same actual sizes if they are still there) and uses the customer's store credit again. If a unit is missing, the credit was already spent or there is a refund, nothing changes and it says why. No emails are sent and it does not count as a new sale.
* New: orders cancelled with an earlier version go back to the status in their notes, in any language the store has installed. If that status cannot be known, only administrators and shop managers can restore them.
* New: a layaway restored after its deadline gets a new one, with the hours from the settings.
* Fix: actual sizes no longer leave a product without a price or with sizes hidden after a sale, a cancellation or a change of the shared total. What was already saved wrong is corrected in the background after updating.
* Fix: when several sales of the same product come in at the same moment and the database is busy, taking the units out of the stock is now tried up to three times. Before, the sale went through and the units stayed in the stock.
* Fix: if a unit still cannot be taken, the order gets a note that says which product to adjust by hand, and cancelling that order does not add back a unit that never left.
* Fix: cancelling the same order at the same moment from the register and from WooCommerce no longer puts its units back in stock twice.
* Fix: if the units of a cancelled order cannot go back to the stock because the database is busy, the order gets a note that says so. Restoring it and cancelling it again puts them back.
* Fix: when several sales, cancellations, restores, stock entries or write-offs of sizes that share units come in at the same moment, the pieces of each actual size no longer drift away from the total, and every size of the group and the stock history keep the right number.
* Fix: in the product form, changing the units of a product or a size that has its own units no longer overwrites a sale that comes in while it is being saved. When several sizes share the same units (the total of the product or a group), that can still happen: check the number after saving.
* Fix: products that track stock but never had a number of units now count from zero when stock comes in or is sold (a size that shares the units of a group counts from what the group has). A stock entry that could not be saved no longer leaves a product marked as available with nothing in stock.
* Changed: the setting "Offer a size only if there is a piece with an actual size close to it" now also works in groups with a single actual size: the sizes too far from it show as out of stock. A size whose name is not recognised is not marked.
* Improved: actual sizes now understand preemie and newborn, 2T to 12T, 6X, Small/Medium/Large, S/M and L/XL.
* Improved: the register says when there is no piece with a tag close to a size.
* Fix: when several sales or cancellations of the same product come in at the same moment, the prices of its sizes no longer end up repeated or out of order. The store could show the wrong "from" price, or sort and filter the product by it. It also covers products whose sizes have their own units, and a product that sells out keeps its price.
* Fix: on a phone, one tap is now enough on every button of the register while a field is active. Before, the first tap on "Save changes" or "Paid: record the sale" could be lost because the bottom bar came back and moved the button.
* Fix: in Orders, purchases made on the website no longer show the size twice.
* Fix: in Orders, searching by first and last name together now finds the sales made in the register, including the ones already saved.
* Fix: a stock entry that the database undid halfway, because something else changed at the same moment (MariaDB 11.6 or newer), was shown as saved with units missing. Now it is tried again, and if it cannot be saved, it says so and nothing changes.
* Improved: with "Offer a size only if there is a piece with an actual size close to it" on, each size in the register says how many pieces can be sold in that size ("3 left"), and the product page on the website shows that same number instead of the units of the whole group.

= 0.74.0 =
* New: a search box in the product trash. Find a removed product by name, SKU or the SKU of one of its sizes, across the whole trash and not only what is on screen.
* New: "See more" in the trash. It loads 50 products at a time, so older ones can be reached and restored.
* Improved: restoring from the trash keeps your place in the list, and the keyboard and screen readers follow it better.
* Fix: names with "&" (such as "Dolce & Gabbana") are now found when searching in the trash and in Products, even if WordPress saved the title with "&amp;".

Full changelog: https://help.doxstudio.com/dox-pos-changelog/
