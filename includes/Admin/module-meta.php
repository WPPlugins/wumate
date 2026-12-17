<?php
/**
 * Admin metadata for the built-in modules: what each one does, where its
 * settings live and which option switches it on.
 *
 * Keys are module IDs (the lowercased feature folder name).
 *
 *   title       Card title on the Modules screen.
 *   desc        One line shown under the title.
 *   icon        Dashicon name (without the "dashicons-" prefix).
 *   section     Settings section the module belongs to (see WUMATE_Admin::sections()).
 *   tab         Settings tab ID of the module (its settings_tab()), for the
 *               "Settings" link. Empty when the module has no settings tab.
 *   enable      Option (without the wumate_ prefix) that switches the feature on.
 *               When set, the card's switch writes this option, so the module
 *               has one on/off switch instead of two. Empty for modules that
 *               have no single "on" setting: their switch loads/unloads the module.
 *
 * Third-party modules can add their own entry with the wumate_module_meta filter.
 *
 * @package Wumate
 */

defined( 'ABSPATH' ) || exit;

return [
	// Shop pages.
	'shop'                 => [ 'title' => __( 'Shop Layout', 'wumate' ), 'desc' => __( 'Products per page, columns, result count and sorting on shop pages.', 'wumate' ), 'icon' => 'grid-view', 'section' => 'shop', 'tab' => 'shop-layout', 'enable' => '' ],
	'shoploop'             => [ 'title' => __( 'Shop Loop', 'wumate' ), 'desc' => __( 'Choose what product cards show on shop and category pages.', 'wumate' ), 'icon' => 'list-view', 'section' => 'shop', 'tab' => 'shoploop', 'enable' => '' ],
	'productbadges'        => [ 'title' => __( 'Product Badges', 'wumate' ), 'desc' => __( 'Sale, New, Low stock and custom badges on product images.', 'wumate' ), 'icon' => 'tag', 'section' => 'shop', 'tab' => 'productbadges', 'enable' => '' ],
	'hovereffects'         => [ 'title' => __( 'Image Hover Effects', 'wumate' ), 'desc' => __( 'Second image, zoom or overlay when shoppers hover a product card.', 'wumate' ), 'icon' => 'format-image', 'section' => 'shop', 'tab' => 'hovereffects', 'enable' => '' ],
	'addtocart'            => [ 'title' => __( 'Add To Cart', 'wumate' ), 'desc' => __( 'Button labels and the side cart panel that opens after add to cart.', 'wumate' ), 'icon' => 'cart', 'section' => 'shop', 'tab' => 'addtocart', 'enable' => '' ],
	'shopfilters'          => [ 'title' => __( 'Shop Filters', 'wumate' ), 'desc' => __( 'Search and taxonomy filter widgets for shop sidebars (Appearance → Widgets).', 'wumate' ), 'icon' => 'filter', 'section' => 'shop', 'tab' => '', 'enable' => '' ],

	// Product page.
	'singleproduct'        => [ 'title' => __( 'Product Page Elements', 'wumate' ), 'desc' => __( 'Show or hide the title, price, stock, meta and sharing on product pages.', 'wumate' ), 'icon' => 'visibility', 'section' => 'single-product', 'tab' => 'product-page-elements', 'enable' => '' ],
	'buynow'               => [ 'title' => __( 'Buy Now', 'wumate' ), 'desc' => __( 'A button that adds the product and goes straight to checkout.', 'wumate' ), 'icon' => 'controls-forward', 'section' => 'single-product', 'tab' => 'buynow', 'enable' => 'buy_now_enable' ],
	'stickyaddtocart'      => [ 'title' => __( 'Sticky Add To Cart', 'wumate' ), 'desc' => __( 'A bar with price and button that follows shoppers down the product page.', 'wumate' ), 'icon' => 'sticky', 'section' => 'single-product', 'tab' => 'stickyaddtocart', 'enable' => 'sticky_atc_enable' ],
	'stockurgency'         => [ 'title' => __( 'Stock Urgency', 'wumate' ), 'desc' => __( '"Only X left" messages from real stock levels.', 'wumate' ), 'icon' => 'warning', 'section' => 'single-product', 'tab' => 'stockurgency', 'enable' => 'stock_urgency_enable' ],
	'deliveryestimate'     => [ 'title' => __( 'Delivery Estimate', 'wumate' ), 'desc' => __( 'Shows an estimated delivery date on product pages.', 'wumate' ), 'icon' => 'calendar-alt', 'section' => 'single-product', 'tab' => 'delivery', 'enable' => 'delivery_enable' ],
	'trustbadges'          => [ 'title' => __( 'Trust Badges', 'wumate' ), 'desc' => __( 'Secure checkout, returns and payment logos under the add to cart button.', 'wumate' ), 'icon' => 'shield', 'section' => 'single-product', 'tab' => 'trustbadges', 'enable' => 'trust_badges_enable' ],
	'sizechart'            => [ 'title' => __( 'Size Chart', 'wumate' ), 'desc' => __( 'A size table popup, globally, per category or per product.', 'wumate' ), 'icon' => 'editor-table', 'section' => 'single-product', 'tab' => 'sizechart', 'enable' => 'size_chart_enable' ],
	'productfaq'           => [ 'title' => __( 'Product FAQ', 'wumate' ), 'desc' => __( 'An FAQ tab on product pages, with FAQ schema.', 'wumate' ), 'icon' => 'editor-help', 'section' => 'single-product', 'tab' => 'productfaq', 'enable' => 'faq_enable' ],
	'producttabs'          => [ 'title' => __( 'Custom Product Tabs', 'wumate' ), 'desc' => __( 'Add your own tabs to product pages, globally or per product.', 'wumate' ), 'icon' => 'index-card', 'section' => 'single-product', 'tab' => 'producttabs', 'enable' => 'product_tabs_enable' ],
	'recentlyviewed'       => [ 'title' => __( 'Recently Viewed', 'wumate' ), 'desc' => __( 'A slider of products the shopper looked at earlier.', 'wumate' ), 'icon' => 'backup', 'section' => 'single-product', 'tab' => 'recentlyviewed', 'enable' => 'rv_enable' ],

	// Cart & checkout.
	'shippingprogressbar'  => [ 'title' => __( 'Free Shipping Bar', 'wumate' ), 'desc' => __( 'Shows how much more to spend for free shipping, live in the cart.', 'wumate' ), 'icon' => 'car', 'section' => 'cart-checkout', 'tab' => 'shippingbar', 'enable' => 'fsb_enable' ],
	'cartnotices'          => [ 'title' => __( 'Cart Notices', 'wumate' ), 'desc' => __( 'Messages in the cart based on total, products or customer role.', 'wumate' ), 'icon' => 'megaphone', 'section' => 'cart-checkout', 'tab' => 'cartnotices', 'enable' => 'cart_notices_enable' ],
	'checkoutnotices'      => [ 'title' => __( 'Checkout Notices', 'wumate' ), 'desc' => __( 'Messages at the top of the checkout page.', 'wumate' ), 'icon' => 'info-outline', 'section' => 'cart-checkout', 'tab' => 'checkoutnotices', 'enable' => 'checkout_notices_enable' ],
	'checkoutfieldeditor'  => [ 'title' => __( 'Checkout Fields', 'wumate' ), 'desc' => __( 'Rename, reorder, hide or require checkout fields.', 'wumate' ), 'icon' => 'feedback', 'section' => 'cart-checkout', 'tab' => 'checkoutfields', 'enable' => 'checkout_fields_enable' ],
	'deliveryinstructions' => [ 'title' => __( 'Delivery Instructions', 'wumate' ), 'desc' => __( 'A delivery notes field at checkout, saved to the order and emails.', 'wumate' ), 'icon' => 'location', 'section' => 'cart-checkout', 'tab' => 'deliveryinstructions', 'enable' => 'di_enable' ],
	'termslabel'           => [ 'title' => __( 'Terms Label', 'wumate' ), 'desc' => __( 'Change the text of the terms and conditions checkbox.', 'wumate' ), 'icon' => 'yes-alt', 'section' => 'cart-checkout', 'tab' => 'termslabel', 'enable' => 'terms_label_enable' ],

	// Marketing & popups.
	'countdowntimer'       => [ 'title' => __( 'Countdown Timer', 'wumate' ), 'desc' => __( 'A sale countdown on product pages and shop cards.', 'wumate' ), 'icon' => 'clock', 'section' => 'marketing', 'tab' => 'countdown', 'enable' => 'countdown_enable' ],
	'crosssellpopup'       => [ 'title' => __( 'Cross-Sell Popup', 'wumate' ), 'desc' => __( 'Suggests more products right after add to cart.', 'wumate' ), 'icon' => 'screenoptions', 'section' => 'marketing', 'tab' => 'crosssell', 'enable' => 'xsell_enable' ],
	'exitintent'           => [ 'title' => __( 'Exit Intent Popup', 'wumate' ), 'desc' => __( 'A popup, with an optional coupon, when shoppers are about to leave.', 'wumate' ), 'icon' => 'migrate', 'section' => 'marketing', 'tab' => 'exitintent', 'enable' => 'exit_enable' ],

	// Offers & rules.
	'bogo'                 => [ 'title' => __( 'BOGO Deals', 'wumate' ), 'desc' => __( 'Buy X, get Y deals applied as a cart discount.', 'wumate' ), 'icon' => 'products', 'section' => 'offers', 'tab' => 'bogo', 'enable' => 'bogo_enable' ],
	'firstorderdiscount'   => [ 'title' => __( 'First Order Discount', 'wumate' ), 'desc' => __( 'A coupon for customers placing their first order.', 'wumate' ), 'icon' => 'awards', 'section' => 'offers', 'tab' => 'firstorder', 'enable' => 'first_order_enable' ],
	'freegift'             => [ 'title' => __( 'Free Gift', 'wumate' ), 'desc' => __( 'Adds a free product when the cart reaches a total.', 'wumate' ), 'icon' => 'heart', 'section' => 'offers', 'tab' => 'freegift', 'enable' => 'free_gift_enable' ],
	'smartrules'           => [ 'title' => __( 'Smart Rules', 'wumate' ), 'desc' => __( 'IF/THEN rules that show badges, messages or popups, or apply discounts.', 'wumate' ), 'icon' => 'randomize', 'section' => 'offers', 'tab' => 'smartrules', 'enable' => 'smart_rules_enable' ],
];
