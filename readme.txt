=== VeliraPay for WooCommerce ===
Contributors: velirapay
Tags: crypto, bitcoin, ethereum, payments, woocommerce
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
WC requires at least: 8.3
WC tested up to: 11.3
Stable tag: 0.4.16
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take Bitcoin, Ethereum, USDC and other coins at checkout. Each order becomes a VeliraPay invoice the customer pays on a hosted page.

== Description ==

[VeliraPay](https://velirapay.com) is a crypto payment processor. This plugin adds it as a payment method to WooCommerce, on the classic and the block checkout.

When a customer picks it, the order becomes a VeliraPay invoice for the order total, in the store currency, and the customer is sent to the invoice's hosted page. There they choose a coin, the exchange rate is locked for 30 minutes, and they send the payment. Once it confirms on-chain, VeliraPay tells the store through a signed webhook and the order is marked paid, exactly as it would be after a card payment.

* Every coin VeliraPay takes, chosen by the customer at the moment of payment.
* Orders priced in USD, EUR, GBP, CAD, AUD, CHF or TRY, the store's own currency.
* Webhooks checked against the endpoint's signing secret, each event applied once, with the store's test and live modes kept apart.
* A fallback that checks the invoice on the order-received page, from an order action, and every hour for pending, on-hold and failed orders younger than three days.
* Order notes for everything VeliraPay reports: payments seen on chain, underpayments, expired quotes, late payments and refunds.
* High-Performance Order Storage and block checkout support.

Refunds are not automated. Crypto cannot be pulled back: send the coins from your own wallet and record the refund in the VeliraPay dashboard, which notes it on the order.

== External services ==

This plugin connects to VeliraPay's API, https://api.velirapay.com, the crypto payment processor it adds to the store, to take payments:

* When a customer pays an order, it creates a VeliraPay invoice for it, sending the available billing name, billing or account email, billing company, billing address and VAT number, the order total and currency, a memo with the order number and the store's name, and the addresses of the order's order-received and payment pages, for the hosted page to send the customer back to.
* On the store's pages and the block checkout, while a customer has something in the cart or pays for an existing order, it reads which coins the store's VeliraPay account takes in the store currency, at most once every ten minutes, sending nothing about the customer or the cart.
* It reads the order's invoice when the customer opens the order-received page, when you choose "Check VeliraPay status", every hour for orders waiting for payment, and before WooCommerce's "Hold stock" timer cancels an order.
* It voids the order's invoice when the order is cancelled, trashed, deleted or paid with another payment method.
* When VeliraPay's answer to a request for an invoice never arrived, it sends that request again, or looks its invoice up among the account's invoices by the customer's email or name, when the customer tries again, when the order is cancelled or trashed, and in the hourly check.
* When you save an API key, it reads the account and its invoices to check the key.

The customer then pays on VeliraPay's hosted invoice page, and VeliraPay sends the store signed webhooks about the invoice. VeliraPay's terms of service: https://velirapay.com/terms. Its privacy policy: https://velirapay.com/privacy.

The plugin calls no other service.

== Installation ==

1. Under Plugins → Add New Plugin, search for "VeliraPay for WooCommerce", install it and activate it. WooCommerce 8.3 or later must be active.
2. In the VeliraPay dashboard, under Developers → API keys, create an API key. The plugin only creates, reads and voids invoices, so a restricted key with Read invoices and Create invoices is all it needs. A key the store already uses can be restricted the same way with the pencil next to it on that page, with no need to paste it again.
3. Go to WooCommerce → Settings → Payments → VeliraPay and paste the key into the live or test field. A new key is checked with VeliraPay when you save, and a key VeliraPay refuses later, at checkout or while polling, is reported in a notice on the Plugins screen and WooCommerce's settings and order lists.
4. Under Developers → Webhooks in the dashboard, add an endpoint with the webhook URL shown on the settings page (VeliraPay only delivers to an https:// address on port 443 that answers within 15 seconds without redirecting) and tick the invoice.paid, invoice.voided, charge.payment_detected, charge.underpaid, charge.expired, charge.canceled, charge.late_payment and charge.refunded events. Copy its signing secret into the settings page.
5. Enable the gateway and save.
6. Back on the endpoint's page in the dashboard, press Verify. The plugin answers the challenge VeliraPay sends, and the endpoint receives nothing until it has.

Live and test mode each need their own key and endpoint: switch the dashboard to test mode to create the test ones, then turn on "Test mode" in the settings to use them.

== Frequently Asked Questions ==

= Which currencies can the store use? =

USD, EUR, GBP, CAD, AUD, CHF and TRY. With any other store currency the gateway is not offered at checkout and a notice says so.

= Is there a smallest order? =

Yes. VeliraPay takes no payment under the currency's lowest price, about half a dollar: 0.50 USD, EUR, GBP or CHF, 0.70 CAD, 0.80 AUD or 25.00 TRY. Below it, or when no coin your account takes can be paid for the total, the method is not offered at checkout.

= Which coins can customers pay in? =

Every coin your VeliraPay account takes, which needs a payout address for its network under Payment settings in the dashboard. USDT and USDC on Ethereum start where the day's gas to pay them out stays within 10% of the payment, never above 10 of the token, so a smaller order may not offer them. See https://velirapay.com/docs/assets for the list.

= Does the invoice carry the customer's billing address and VAT number? =

Yes. The order's billing company, address and VAT number go on the VeliraPay invoice and are printed under "Billed to" on it and on the customer's receipt. The VAT number is read from the order meta the common VAT plugins use (`_billing_vat_number`, `_vat_number`, `vat_number`, `_billing_vat_id`); a store that keeps it elsewhere can give it with the `velirapay_customer_tax_id` filter, which receives the value found and the order. VeliraPay checks a European VAT number against its country's format; if it refuses one of the billing details, the invoice is made without it and the order keeps a note of what was left out, so the payment still goes ahead. VeliraPay does not add VAT to the price: the order total is what the customer pays.

= What happens to the order while the customer pays? =

It stays "Pending payment" with the invoice's number and link in its notes. When a payment is seen on chain it goes "On hold", and when the payment confirms it goes "Processing" or "Completed", as any paid order would. If the customer never pays, it stays pending; WooCommerce's "Hold stock" setting cancels pending orders after the minutes you set, which also voids the invoice. An order whose invoice is being paid, with a coin picked and its rate still locked, a payment confirming or a short payment, is not cancelled by that timer.

= Does cancelling an order stop the payment? =

Cancelling an order voids its invoice, so the hosted page no longer takes payment. An invoice found already paid is applied to the order right after the cancellation, as its invoice.paid webhook would be. An invoice with a payment already on its way cannot be voided. If that invoice is paid after all, the order is brought back as a pending one would be, once VeliraPay's invoice.paid webhook arrives or you choose "Check VeliraPay status" (the hourly check and the order-received page skip cancelled orders): it goes "Processing", or "On hold" when the invoice was paid by accepting a short or late payment, and WooCommerce takes its stock again. Until then, news of the payment only adds notes to the cancelled order.

= What if the customer pays too little, or too late? =

The order goes "On hold" with a note. The customer can send the rest of a short payment while the rate is locked. A top-up seen before the lock ends or mined no later than one hour afterwards counts on time. Later top-ups need your acceptance in the VeliraPay dashboard. Accepting a short or late payment leaves the order on hold. Move it to "Processing" to fulfil it, or cancel it once the payment is refunded. The plugin reads the acceptance time from the paid invoice, including when it polls for updates.

= What if a webhook never arrives? =

The plugin asks VeliraPay for the invoice's state when the customer opens the order-received page, when you choose "Check VeliraPay status" on the order's edit screen, and every hour for orders younger than three days that still wait for payment.

Hourly polling works through every eligible order in batches of up to 50, at least a minute apart. WP-Cron needs site traffic or a server cron job to run the batches.

= Can I test without real coins? =

Yes. Turn on test mode and use a test API key and a test endpoint: payments then run on the test networks, and a test charge's page in the VeliraPay dashboard has a "Simulate payment" button.

An order keeps its invoice, and the mode it was made in, when you switch modes. A live order goes on being completed, polled and kept from the "Hold stock" timer while the store is in test mode, as long as the live API key and webhook secret stay saved. A test order is never completed once the store is back in live mode: what VeliraPay says of its payment is only noted on it. Retrying the payment of an order made in the other mode, or with another account's key, fails rather than replace its invoice.

= Does VeliraPay email my customers? =

The invoice itself is not emailed: the customer is sent straight to its page. In live mode, when a customer email address is available, VeliraPay emails that address on the store's behalf and alongside WooCommerce's own emails, a receipt when the payment confirms, a notice when it falls short, and a notice of each refund you record. In test mode it only emails addresses of your VeliraPay account's own members.

= How is the plugin updated? =

From WordPress.org: WordPress offers each new version on its Plugins and Updates screens, like any other plugin's.

= What happens to my settings when I delete the plugin? =

They stay. Deleting the plugin keeps its settings, the API keys and webhook secrets included, and what it stored on orders, so you can install it again without setting it up anew. If you stop using it for good, revoke its API key under Developers → API keys and remove its endpoint under Developers → Webhooks in the VeliraPay dashboard, in each mode you set up.

= How are refunds handled? =

By hand. Send the coins back from your wallet and record the refund in the VeliraPay dashboard; the plugin adds a note to the order.

== Changelog ==

= 0.4.16 =
* Cancelling, trashing or deleting an unpaid order voids its VeliraPay invoice also when the order was last tried with another payment method, and so does paying the order another way.
* An order opened again after its VeliraPay invoice was paid can be paid with VeliraPay again, and goes on hold while that payment is on its way.
* On the block checkout, VeliraPay appears once the cart reaches the smallest total payable, without reloading the page.
* Only the billing details VeliraPay refuses are left out of the invoice, and a state WooCommerce keeps under a code of its own goes on it by its name.
* The suggested privacy policy says that the billing company, address and VAT number are sent to VeliraPay. Copy it into your policy again.

= 0.4.15 =
* An order cancelled and then opened again by the merchant is no longer cancelled a second time for the same voided invoice.
* A status check and a webhook of the same payment can no longer complete an order twice, its emails included.
* A payment completes an order that waits for payment again after an earlier one.
* Orders another payment method failed on are checked like pending ones, so a missed webhook no longer leaves one paid with VeliraPay as failed.
* An order whose completion WooCommerce could not save is noticed, and VeliraPay sends its webhook again.

= 0.4.14 =
* An invoice VeliraPay answers with is checked before the order acts on it, so an incomplete answer never marks an order paid or cancelled.
* A void refused because the invoice was paid or is being paid reads the invoice again: a paid one is applied, and one being paid stays the order's invoice.
* The "Hold stock" timer keeps an order whose invoice holds a paid charge, and a young order when VeliraPay's answer cannot be read.
* A webhook whose order WooCommerce could not save is answered with 503, so VeliraPay sends it again.
* Late refund and payout deliveries no longer add misleading notes.
* An API key saved in the other mode's field counts as no key, and VeliraPay is then not offered at checkout.

= 0.4.13 =
* A payment detection that arrives after its charge already expired or was canceled with nothing sent no longer puts the order on hold.
* The settings page lists charge.canceled among the webhook events to tick.
* An underpayment's order note says the customer can send the rest while the rate is locked.
* Tested up to WordPress 7.2.

= 0.4.12 =
* A live order goes on being settled after the store is switched to test mode, as long as the live API key and webhook secret stay saved, and the "Hold stock" timer no longer cancels it as unknown.
* A webhook in the other mode than the order's invoice is ignored, so a test-mode delivery can no longer complete a live order.
* A customer who corrects their name, email or billing details before paying gets a new invoice made out to them, the old one voided.
* An order no longer gets a second invoice when the answer to its first request was lost, and an invoice made for an abandoned checkout is voided when the order is cancelled.
* Order notes name USDT and USDC on Solana by their network, as for every other token.

= 0.4.11 =
* The VeliraPay invoice carries the order's billing company, address and VAT number, printed under "Billed to" on the invoice and the customer's receipt. The VAT number comes from the common VAT plugins' order meta, or from the new velirapay_customer_tax_id filter.
* Billing details VeliraPay refuses are left out and noted on the order rather than stopping the payment.

= 0.4.10 =
* An order whose first invoice was paid while the plugin could not tell whether it had been created is now completed from that invoice when the plugin finds it, instead of the customer being asked to pay a second one.
* Cancelling or trashing an order voids its invoice in the mode it was made in, even when the store has switched between test and live since.

= 0.4.9 =
* A void notice delivered after an invoice was paid no longer cancels the order held for you.
* A payment notice that does not say whether you accepted a short payment is checked against VeliraPay before the order is completed, and waits to be sent again while VeliraPay cannot be reached or no API key is saved.
* When the answer to an order's first invoice was lost and VeliraPay cannot say whether it was made, the plugin looks for it among the open invoices before making another. A retry with changed details, or a day later, could still make a second one.
* News of an old invoice no longer completes or cancels an order that moved to another payment method.

= 0.4.8 =
* A webhook is only believed about the mode whose secret signed it, so a test secret cannot mark a live order paid. Keep each webhook secret in its own mode's field.
* An order whose invoice was paid by accepting a short or late payment is held whatever order its webhooks arrive in, and a short payment topped up completes the order.

= 0.4.7 =
* Orders with a billing name can pay even when the store has no email address for the customer.

= 0.4.6 =
* Requests to VeliraPay are encoded with wp_json_encode(), and the webhook URL field on the settings page no longer carries an inline script.

= 0.4.5 =
* What VeliraPay sends, webhook deliveries and API answers alike, is sanitized as soon as it is decoded, before it reaches an order note, the order's meta or a redirect. A webhook's raw body is still checked against its signature as it came.

= 0.4.4 =
* A detected payment is noted the same way in every coin: the Lightning-specific order note and the "BTC (Lightning)" label are gone, since VeliraPay no longer offers Bitcoin over Lightning.

= 0.4.3 =
* The plugin's admin notices show only on the Plugins screen and WooCommerce's settings and order lists, instead of on every admin page.

= 0.4.2 =
* The note on a late payment says first when VeliraPay quoted its charge again in the coin the customer sent, USDT on Tron instead of TRX or the other way round, and what is now due.

= 0.4.1 =
* The invoice's page sends the customer back to the store: a button to the order-received page once they have paid, and a link back to the order's payment page until then.

= 0.4.0 =
* A late payment puts an order still waiting for payment on hold, so the "Hold stock" timer no longer cancels it and voids its invoice meanwhile.
* An invoice paid by accepting a late payment, or a short one no top-up followed, holds the order instead of marking it paid. A short payment topped up in time still completes it.
* A detected or short payment only adds a note to a cancelled order. Its invoice being paid still brings it back, on hold when you accepted a short or late payment.
* The "Hold stock" timer no longer cancels an order whose invoice is being paid.
* The method is only offered for totals VeliraPay takes: the currency's lowest price, and a coin the account takes for that amount.
* Replacing an outdated invoice can no longer cancel the order, even when the new invoice cannot be created.
* An order held for a payment that never confirmed goes back to pending payment.
* The checkout shows why VeliraPay refused the customer's email or the amount, and an order without an email uses the customer's account email.
* Voiding a cancelled order's invoice is retried when VeliraPay cannot be reached, and a trashed or deleted unpaid order's invoice is voided too.
* API requests never follow redirects, the webhook URL is always shown with https://, and a new API key is checked with VeliraPay when saved.
* Order notes name the coin's network, and a Lightning payment is noted as final.
* The plugin's folder and text domain are now velirapay-for-woocommerce, its slug on WordPress.org, where new versions come from once it is listed there.
* Exception messages are escaped, and request input and saved keys are sanitized.
* The privacy policy guide suggests text about VeliraPay.
* Tested up to WooCommerce 11.3.

= 0.3.1 =
* Retrying an order after changing modes or accounts no longer replaces its existing invoice.
* Delayed events leave refunded orders and orders with a recorded payment date alone.
* Pending-order polling continues beyond fifty orders, in batches at least a minute apart.
* The settings explain that an endpoint receives nothing until it is verified.

= 0.3.0 =
* A payout.sent or payout.confirmed webhook adds a note saying your share of the charge went out or reached your wallet, on an endpoint subscribed to them.

= 0.2.0 =
* The webhook receiver answers the verification challenge an endpoint has to pass before it receives anything.
* A paid invoice only completes an order it still covers; one for a different amount or currency puts the order on hold with a note.
* Paying again for an order whose invoice was voided or outdated no longer reaches that invoice, and an outdated invoice with a payment on its way is kept rather than replaced.
* A payment that reaches an invoice the order replaced is noted, and puts the order on hold.

= 0.1.0 =
* First release: the payment method, the webhook receiver, the status sync and the settings page.

== Upgrade Notice ==

= 0.4.8 =
Check that the live webhook secret is in the live field and the test secret in the test field: a webhook signed with the other mode's secret is now refused.

= 0.4.0 =
Orders paid by accepting a short or late payment now wait on hold for you. The plugin's folder is now velirapay-for-woocommerce: deactivate and delete a copy installed from an earlier zip before uploading this one. Its settings are kept.
