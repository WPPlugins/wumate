=== Wumate ===
Contributors: zeireed
Tags: woocommerce, product badges, side cart, countdown timer, checkout field editor
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Modular WooCommerce toolkit: badges, side cart, Buy Now, countdowns, offers, smart rules, checkout fields and shop controls. No template edits.

== Description ==

Wumate brings the store features you would otherwise install a dozen plugins for into one lightweight, modular plugin.

Every feature is a module you can switch on or off. A module that is off loads nothing, and a module that is on loads its CSS and JavaScript only on the pages that use it, never on your home page, blog or contact page unless products are shown there.

Wumate uses WordPress and WooCommerce hooks only. It does not override template files. It works with classic and block themes, and supports the Cart and Checkout blocks and High-Performance Order Storage (HPOS).

= Shop and product loop =
* Products per page, columns, result count and sorting dropdown
* Show or hide loop elements: image, title, price, short description, SKU, categories, tags, stock status, stock quantity, Add to Cart
* Product Badges: Sale (with discount percentage), "New", Low stock and a custom per-product badge
* Hover effects for product images
* Shop filters: product search and taxonomy filter widgets (AJAX)

= Single product page =
* Show or hide title, price, short description, stock, Add to Cart, meta (SKU, categories, tags) and sharing
* Buy Now button (simple and variable products)
* Sticky Add To Cart bar
* Countdown Timer: fixed end date, daily reset or the product's sale end
* Stock urgency: "Only X left" from real stock
* Estimated delivery date and trust badges
* Size chart popup with an optional "How to measure" guide (image and measurement points), FAQ tab (with FAQ schema) and custom product tabs
* Recently viewed products slider (also as `[wumate_recently_viewed]`)

= Cart and conversion =
* Side cart panel with quantity, remove and checkout, opened after add to cart
* Free shipping progress bar on the cart, mini-cart and side cart, updated live
* Cross-sell popup after add to cart
* Exit intent popup (desktop and mobile), with an optional coupon
* Cart notices and checkout notices
* `[wumate_add_to_cart]` shortcode button

= Offers and rules =
* Free gift: spend a minimum, get a product free
* BOGO deals (buy X get Y)
* First order discount for new customers (checked by account and billing email)
* Smart Rules: IF conditions match, THEN show a badge, an urgency message, a notice or a popup, or apply a discount
* Rule Debugger: store managers see which rules matched on each page

= Checkout =
* Checkout field editor: labels, placeholders, required, order and visibility, billing and shipping separately, with conditional rules on the classic checkout
* Delivery instructions field, saved with the order (classic checkout and Checkout block)
* Custom terms and conditions text

= Admin =
* Turn modules on and off from one screen
* AJAX saving, reset to defaults and inline help
* Export and import settings as a JSON file
* Recommended settings in one click
* Performance Mode: defers Wumate's scripts and non-critical styles
* Admin toolbar shortcuts to WooCommerce and Products
* Optional "delete data on uninstall"

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/wumate`, or install the plugin through the Plugins screen.
2. Activate the plugin through the Plugins screen in WordPress. WooCommerce must be active.
3. Go to **Wumate** in the admin menu, turn on the modules you want and adjust their settings.

== Frequently Asked Questions ==

= Does this modify WooCommerce template files? =
No. The plugin uses WordPress and WooCommerce hooks only.

= Does it work with block themes and the Cart / Checkout blocks? =
Yes. Some checkout features work differently in the Checkout block, because the block does not run the classic checkout hooks. For example, field placeholders and conditional field rules apply only to the classic checkout, and the delivery instructions field is a single-line field in the block. The Checkout Fields and Delivery Instructions settings show a notice when your checkout page uses the block.

= Is it compatible with HPOS? =
Yes. Order data is read and written through WooCommerce's order API only.

= Does it work with multi-vendor plugins? =
Yes. It is tested with Dokan, WCFM Marketplace and WC Vendors. Product features (badges, hover effects, size chart, side cart and more) also work on vendor store pages and vendor products. Delivery instructions appear on vendor sub-orders, in vendor emails and on the vendor order pages of Dokan, WCFM and WC Vendors.

= Does it work with other side cart, checkout field, swatch and bundle plugins? =
Yes. It is tested with Side Cart Woocommerce, Flexible Checkout Fields, Variation Swatches for WooCommerce and YITH WooCommerce Product Bundles. With Side Cart Woocommerce active, Wumate's side cart and cross-sell open after add to cart and that plugin's cart no longer opens by itself (its cart icon still works). With Flexible Checkout Fields, Wumate's field settings are applied after it. Products inside a bundle keep their fixed quantity in the side cart.

= Will this slow down my store? =
Modules you switch off load nothing. Modules you switch on load their files only on pages that need them. Performance Mode defers Wumate's scripts and non-critical styles.

= Is the "people are viewing this product" number real? =
No. It is a random number within the range you set, and the setting says so. "Only X left" messages use your real stock.

= What happens to my settings when I delete the plugin? =
They are kept, unless you turn on Tools → Uninstall → "Delete data on uninstall". Order data, such as delivery instructions, is always kept.

== Screenshots ==

1. Modules screen
2. Shop loop and badge settings
3. Single product settings
4. Side cart panel and free shipping bar
5. Offers & Rules

== Changelog ==

= 1.0.0 =
* Initial release
* Shop loop and single product element controls
* Modules: Product Badges, Countdown Timer, Stock Urgency, Shipping Progress Bar, Side Cart Panel, Buy Now, Sticky Add To Cart, Cross-Sell Popup, Exit Intent, Recently Viewed, Size Chart, Product FAQ, Custom Product Tabs, Estimated Delivery, Trust Badges, Hover Effects, Free Gift, BOGO Deals, First Order Discount, Smart Rules with Rule Debugger, Cart Notices, Checkout Notices, Checkout Field Editor, Delivery Instructions, Terms Label
* Cart and Checkout blocks and HPOS supported
* Accessibility: keyboard-accessible popups and side cart (focus kept inside, Escape closes, focus returns), labelled controls, live cart messages, keyboard-reachable admin toggles, default colours meet WCAG AA contrast
* Performance: no Wumate files on pages without products; one query for all Wumate settings
* Settings: Performance Mode, Export / Import, Recommended Settings, optional data removal on uninstall, AJAX saving, reset, inline help and admin toolbar shortcuts

== Upgrade Notice ==

= 1.0.0 =
Initial release.
