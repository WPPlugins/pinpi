=== Pinpi – Catalog & Conversion Tracking for Pinterest ===
Contributors: rubenvill
Tags: pinterest, pinterest tag, conversions api, product feed, woocommerce
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell on Pinterest from your WooCommerce store: Pinterest tag, Conversions API and a product catalog feed. Light, reliable and easy to set up.

== Description ==

Pinpi connects your WooCommerce store with Pinterest so you can show your products as shoppable Pins and measure the sales they bring you.

It was built around one idea: **it must never break your store**. No heavy background jobs, no database bloat, no surprises after an update.

= What it does =

* **Pinterest tag** – loads the tag on your store and tracks page visits, category views, searches, add to cart and purchases.
* **Conversions API (server-side)** – sends the same events from your server, so ad blockers and browser limits don't hide your sales. Tag and server events share the same event ID, so Pinterest counts each one only once.
* **Product catalog feed** – builds a feed of your products (title, description, price, sale price, stock, images and variations) that Pinterest reads every day to create your product Pins.
* **Website verification** – paste the code Pinterest gives you and Pinpi adds it to your site. No theme editing.
* **Save button** – optional Pinterest "Save" button on product images.
* **Test mode** – validate your Conversions API setup with Pinterest before going live.
* **Consent support** – optionally track only visitors who accepted marketing cookies (WP Consent API).

= Built to be light =

* Server events are sent in **one request per page**, after the page has been delivered to the visitor. No queue of background jobs filling your database.
* The catalog is built **in small batches** into a static file, so large catalogs don't time out and Pinterest downloads a plain file.
* Works with both the **classic and the block checkout**, and with **HPOS** (custom order tables).
* **Sales are not lost** when the customer pays with PayPal or another external payment page and never comes back to your thank-you page: the sale is sent from the server as soon as the order is paid.
* **Cache friendly**: works with full-page caching plugins.
* The catalog includes **brand, GTIN, color and size** when your products have them.

= Requirements =

* WooCommerce 8.0 or later.
* A Pinterest business account with an ad account (free). You don't need to run ads to use the tag or the catalog.

== Installation ==

1. Install and activate Pinpi from **Plugins > Add New**.
2. Go to **WooCommerce > Pinpi**.
3. **Tag ID**: in Pinterest Ads Manager open *Conversions > Tag manager* and copy your Tag ID.
4. **Conversions API**: copy your ad account ID (it's the number in the Ads Manager URL: `ads.pinterest.com/advertiser/<ID>/`) and generate a conversion access token in *Conversions > Conversions API*. Paste both and keep *Test mode* on until you've checked that events arrive.
5. **Verify your website**: in Pinterest open *Settings > Claimed accounts > Websites > Claim*, choose *Add HTML tag*, paste the code in Pinpi, save, and press *Continue* in Pinterest.
6. **Catalog**: copy the catalog address shown on the settings page and add it in Pinterest under *Catalogs > Add data source > Provide URL* (format: XML).

== Frequently Asked Questions ==

= Do I need to pay for Pinterest ads? =

No. The tag, the Conversions API and catalogs work with a free Pinterest business account. Ads are optional.

= Will it slow down my store? =

No. The tag loads asynchronously, and server events are sent once per page after the response has been sent to the visitor.

= Will Pinterest count my sales twice? =

No. Each event is sent by the browser and by the server with the same event ID, and Pinterest removes the duplicate.

= What if the customer pays with PayPal and doesn't come back to my store? =

The sale is still sent to Pinterest from your server as soon as the order is marked as paid.

= Does it work with caching plugins? =

Yes. Page-level events get their ID in the browser, so cached pages never share the same event.

= Does it work with variable products? =

Yes. Each variation is sent to the catalog as its own item, grouped under the parent product.

= Is the customer's email sent to Pinterest? =

Only if *Better sale matching* is on, and always as a one-way SHA-256 hash, as Pinterest requires. It is never sent in plain text.

== External services ==

This plugin connects your store to Pinterest, a third-party service operated by Pinterest, Inc. It is needed to measure conversions and to show your products on Pinterest.

* **Pinterest tag (in the visitor's browser).** When a page of your store is viewed, the visitor's browser loads `https://s.pinimg.com/ct/core.js` and sends the event (page visit, category view, search, add to cart or checkout) to Pinterest, together with the products involved, their price and quantity, the order value, and the hashed email of logged-in customers if Better sale matching is on. It only runs once you enter a Tag ID, and, if you enable the consent option, only for visitors who accepted marketing cookies.
* **Pinterest Conversions API (from your server).** If you enable it and enter an ad account ID and access token, your server sends the same events to `https://api.pinterest.com/v5/ad_accounts/{ad_account_id}/events`. Each event includes the event name, time and ID, the page URL, the visitor's IP address and user agent, a hashed browser identifier, the hashed email (if Better sale matching is on) and the products, value and order number.
* **Pinterest Save button (optional, off by default).** If you turn it on (and, when consent is required, only for visitors who accepted marketing cookies), product and shop pages load `https://assets.pinterest.com/js/pinit.js` from Pinterest to show the Save button on images.
* **Website verification.** If you paste a verification code, Pinpi prints it in a `p:domain_verify` meta tag so Pinterest can confirm you own the site. No data is sent by the plugin for this.
* **Product catalog feed.** If the feed is enabled, Pinpi builds a list of your public product data (title, description, price, stock, images, link) and serves it at a secret address on your own site. Pinterest downloads it from that address once you add it to your Pinterest account. The address stops working as soon as you turn the feed off or create a new secret address.

Pinterest's [Terms of Service](https://policy.pinterest.com/en/terms-of-service) and [Privacy Policy](https://policy.pinterest.com/en/privacy-policy) apply to this data. Pinterest is a trademark of Pinterest, Inc. This plugin is not affiliated with or endorsed by Pinterest.

== Screenshots ==

1. Settings: tag, Conversions API and catalog feed in one page.

== Changelog ==

= 0.1.1 =
* A short, optional review request on the Pinpi settings page, shown only once Pinpi is working for your store. Easy to dismiss for good.

= 0.1.0 =
* First release: Pinterest tag, Conversions API with deduplication and test mode, product catalog feed (with brand, GTIN, color and size), website verification, optional Save button, consent support, classic and block checkout, server-side purchase on payment, cache-friendly page events.
