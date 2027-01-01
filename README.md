# VeliraPay for WooCommerce

[![Tests](https://github.com/VeliraPay/velirapay-woocommerce/actions/workflows/tests.yml/badge.svg)](https://github.com/VeliraPay/velirapay-woocommerce/actions/workflows/tests.yml)
[![License](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

The official WooCommerce plugin for [VeliraPay](https://velirapay.com), the crypto payment processor. It adds a payment method that turns each order into a VeliraPay invoice, sends the customer to the invoice's hosted page to pick a coin and pay, and marks the order paid once the payment confirms.

- [Requirements](#requirements)
- [Installation](#installation)
- [Setup](#setup)
- [How orders map to invoices](#how-orders-map-to-invoices)
- [How statuses map](#how-statuses-map)
- [Webhooks](#webhooks)
- [Polling](#polling)
- [Test mode](#test-mode)
- [Refunds](#refunds)
- [Emails to customers](#emails-to-customers)
- [Privacy and external services](#privacy-and-external-services)
- [Development](#development)
- [Releases](#releases)

## Requirements

- WordPress 6.4 or later
- WooCommerce 8.3 or later, with the classic or the block checkout, on the posts table or on High-Performance Order Storage
- PHP 8.1 or later
- A store currency VeliraPay can bill in: USD, EUR, GBP, CAD, AUD, CHF or TRY. VeliraPay takes no payment under the currency's lowest price, about half a dollar: 0.50 USD, EUR, GBP or CHF, 0.70 CAD, 0.80 AUD or 25.00 TRY.

## Installation

The plugin is on WordPress.org as [VeliraPay for WooCommerce](https://wordpress.org/plugins/velirapay-for-woocommerce/): search for it under **Plugins → Add New Plugin**, install it and activate it. Each version is also attached to its [release](https://github.com/VeliraPay/velirapay-woocommerce/releases) as `velirapay-for-woocommerce-<version>.zip`, to upload under **Plugins → Add New Plugin → Upload Plugin** or unzip into `wp-content/plugins/`. The plugin has no runtime dependencies and needs no `composer install`.

New versions come from WordPress.org, on WordPress's **Plugins** and **Updates** screens like any other plugin's. The zip unpacks to `velirapay-for-woocommerce/`, the plugin's slug on WordPress.org, so a copy installed from it gets those updates too. A copy installed from a zip of 0.3.1 or earlier sits in a `velirapay-woocommerce` folder instead: deactivate and delete it, then install the new one. Its settings are kept.

To build the zip yourself:

```bash
bin/build.sh
```

## Setup

1. Create an API key in the VeliraPay dashboard under **Developers → API keys**. Keys starting with `vp_live_` work in live mode, `vp_test_` in test mode. The plugin only creates, reads and voids invoices, so a restricted key with **Read invoices** and **Create invoices** (`invoices:read`, `invoices:write`) is all it needs. A key the store already uses can be restricted the same way with the pencil next to it on that page, with no need to paste it again.
2. Open **WooCommerce → Settings → Payments → VeliraPay** and paste the key into the live or test field. The prefix is checked when you save, and a new key is checked with VeliraPay (`GET /v1/account`, `GET /v1/invoices?per_page=1`): a key that is invalid or revoked, refused from the store's address, or without `invoices:read` is reported on the settings page, though saved anyway.
3. Copy the **Webhook URL** shown on that page: `https://your-store.example/wc-api/velirapay/`, `https://your-store.example/index.php/wc-api/velirapay/` or `https://your-store.example/?wc-api=velirapay`, depending on your permalinks. VeliraPay only delivers to an `https://` address on port 443 that answers within 15 seconds without redirecting, so the URL is always shown with `https://`, and the page warns when the site's own address is still `http://`. In the dashboard, under **Developers → Webhooks**, add an endpoint with it and tick `invoice.paid`, `invoice.voided`, `charge.payment_detected`, `charge.underpaid`, `charge.expired`, `charge.canceled`, `charge.late_payment` and `charge.refunded`. Ticking every event works too: the rest only add notes.
4. Paste the endpoint's signing secret (`whsec_…`) into the webhook secret field of its own mode: a delivery signed with the other mode's secret is refused.
5. Enable the gateway and save.
6. Back on the endpoint's page in the dashboard, press **Verify**. The plugin answers the challenge VeliraPay sends, and the endpoint receives nothing until it has.

Each mode has its own keys and endpoints, so do the dashboard steps once in live mode and once in test mode. The settings page shows a notice when the gateway is enabled without a key for its mode, or when the store currency is not one VeliraPay bills in, and when the checkout last found that the account takes no coin at all, with no payout address for any network; in each case the method is not offered at checkout. It also shows what VeliraPay last said refusing the current mode's key (401 or 403), such as a key without `invoices:write` at checkout, which cannot be checked without creating an invoice, until a request needing the same permission succeeds: a read of an invoice for `invoices:read`, a creation or void for `invoices:write`. A refusal of the coins on offer or the account, which need no permission, such as a key refused from the store's address, ends with any request that succeeds, while listing the coins, as the checkout does every ten minutes, never ends a refusal of an invoice request.

## How orders map to invoices

A store does not know which coin a customer wants to pay in, and a charge needs its coin up front, so an order becomes an invoice, whose hosted page lets the customer pick. USDT and USDC on Ethereum start where the day's gas to pay them out stays within 10% of the payment, never above 10 of the token, so a smaller order may not offer them there. USDT on Tron asks the customer for a network surcharge of 2.50 USDT on top of the price, which the hosted page shows before the coin is chosen; the invoice, and what the order is paid for, stay the order total.

At checkout, and on the page where a customer pays for an existing order, the method is only offered when the total reaches the currency's lowest price (`Gateway::LOWEST_PRICES`, the same as VeliraPay's) and a coin the account takes can be paid for that much. The plugin asks `GET /v1/assets?currency=…` which coins the account takes and the lowest price of each, waits at most three seconds for the answer, and remembers it for ten minutes, or a failure to get it for three, falling back on the currency's lowest price meanwhile. On the block checkout the method follows the total as it changes: it is left out as soon as a coupon or a removed item takes the total below that amount, and shown once shipping or another item lifts it there. It is only asked on the storefront's requests, the Store API requests the block checkout makes included, when the cart or the order being paid has a total, and never on admin pages, through WooCommerce's REST API or from cron.

When the customer chooses VeliraPay, the plugin creates an invoice with `POST /v1/invoices`:

| Invoice | |
| --- | --- |
| `amount` | The order total, as a two-decimal string. No line items are sent, so tax and shipping rounding can never make the invoice differ from the order. |
| `currency` | The order's currency. |
| `customer_name`, `customer_email` | The billing name and email. When the billing email is missing, the plugin uses the customer's account email if available. A billing name alone is enough to create the invoice. |
| `customer_business_name`, `customer_tax_id`, `customer_address` | The billing company, the customer's VAT number where a VAT plugin keeps one or the `velirapay_customer_tax_id` filter gives it, and the billing address when it names a country, each left out when the order has none. A state WooCommerce keeps under a code of its own, one with a digit in it or starting with the country's code such as `TR34` or `DE-BE`, goes by its name; any other, such as `CA`, goes as it is. |
| `memo` | `Order #1042 at Your Store`. |
| `send_email` | `false`: the customer is sent straight to the hosted page, so the invoice itself is not emailed. This only governs the invoice email; see [Emails to customers](#emails-to-customers). |
| `success_url`, `cancel_url` | The order-received page and the order's own payment page (`/checkout/order-pay/…`): once the customer has paid, the hosted page offers a button back to the order, and until then a link back to pay for it another way, which works even once the cart was emptied. VeliraPay only takes public `https://` addresses, so a store served over plain HTTP, on `localhost`, a `.local` name or an IP address sends neither and its customers simply get no way back. |

Every request to the API goes to `https://api.velirapay.com`, waits at most 15 seconds, and never follows a redirect, so the API key is never sent anywhere else; a redirect is taken as an error.

When VeliraPay refuses the email, because its domain cannot receive mail (a typo, usually), or the amount, the customer is shown its message, such as "Crypto payment: Mail cannot be delivered to this address. Check how it is spelled.", and can correct it; any other failure shows a general notice. Either way the full message is noted on the order and logged.

Billing details VeliraPay refuses, such as a VAT number that is not its country's format, never stop the payment. The request is sent again without the ones it named, the whole address when any part of it was refused, and without any of them if it is refused for them again. The order notes what was left out and what VeliraPay said.

The request carries the idempotency key `woocommerce-order-<order id>-<order key>-<n>`, where `n` counts the order's requests for an invoice (`_velirapay_invoice_attempts`). Before it is sent, the request is kept on the order (`_velirapay_invoice_attempt`: its key, its mode, when it was first and last sent, the invoice it replaces and its exact body, hex-encoded so no store changes a byte of it), and it is forgotten once its invoice is remembered, or when WooCommerce removes the order's personal data. The invoice's code and hosted URL are kept in the order's meta (`_velirapay_invoice_code`, `_velirapay_invoice_url`) and noted on the order, the order stays **Pending payment**, and the customer is redirected to the hosted page. There they pick a coin, which locks the exchange rate for 30 minutes, and send the payment.

When the answer never came back, the customer's next try settles that request before anything else is asked for, with the key of the mode it was sent in. Within 23 hours, an hour inside the day VeliraPay keeps a key, it is sent again byte for byte under its own key, whatever the customer changed meanwhile, so VeliraPay answers with the invoice it made, or makes it now if the first request never arrived. A 422 means nothing was made, and the request is forgotten; VeliraPay out of reach, a refused key, a rate limit or a server error keeps it for the next try. When VeliraPay cannot say what the first request did (a 409 with `idempotency_outcome_unknown`), when it answers with another 409, or once the request is older than 23 hours, the plugin looks for its invoice instead, with `GET /v1/invoices?search=` by the customer's email or name as the request sent them, without a status, up to three pages of a hundred: an open or paid invoice the order does not know yet, with the request's amount, currency, memo and return addresses, becomes the order's. Only after an unknown outcome, or once the request is older than 23 hours and was last sent over an hour ago, does finding none show that nothing was made, so the order goes on to a new request; any other 409, or a request sent again within the hour, may be the first request still running. When more than one invoice fits, or none within three full pages, or the invoices cannot be read, nothing is created and the order keeps a note. An invoice found again is kept with the name and billing details it was made out to, which the customer may have corrected since, unless their email changed: VeliraPay sends the receipt there, so it is replaced as below.

Cancelling or trashing an order looks the invoices of such a request up the same way from WP-Cron, without sending the request again, which would make the invoice had the first never arrived, and voids every open one that fits while the order is still cancelled or in the trash, an invoice an earlier release left behind included; a paid one is applied as a cancelled order's paid invoice is. The look waits until an hour after the request was last sent, so it never meets it still running, is tried again after 1, 5, 15 and 60 minutes as a void is, and is noted on the order when the invoices cannot be told; an order deleted before then can no longer be asked about, which is logged. The hourly poll does the same on an order still waiting for payment once its request was last sent over an hour ago: a paid invoice it finds is applied, and each open one, which the customer was never sent to, is set aside among the replaced ones and voided, so the order goes on waiting and the customer's next try makes a new invoice. An open invoice found is kept among the order's replaced ones and a paid one becomes the order's own, so news of either reaches the order. Finding none forgets the request only once it is known to have made none, as above; while VeliraPay keeps its key, the customer's next try sends it again instead.

If the customer comes back to pay the same order again, the open invoice is reused while its amount and currency still match the order, and so does who it is made out to: the customer's name, email and billing details, kept as a hash in `_velirapay_invoice_customer` (an invoice made before that was kept is compared on its amount and currency alone). VeliraPay sends the receipt to the invoice's email and prints its billing details, so a customer who corrected them gets an invoice that carries them. When they no longer match, the old invoice is voided and a new one created, under an idempotency key of its own so a retry can never be answered with an invoice voided since. If the void returns 409, checkout and the hourly check read the invoice again. A paid invoice is applied to the order, a voided one stays set aside, and an open one with a payment in progress remains the order's invoice. If the status cannot be confirmed, checkout stops before creating another invoice. An order you put back to pending or failed after its invoice was paid gets a new invoice too, once the paid one was applied to it: its charge completed the order, or the order was held for an accepted payment or for another total. One whose completion WooCommerce could not save keeps its paid invoice, which is applied again. The order remembers the codes of the invoices it replaced (`_velirapay_superseded_invoice_code`), so a payment that reaches one of them anyway is still matched to it.

The old invoice is set aside among the replaced ones before it is voided, since VeliraPay announces the void at once: its `invoice.voided` is then not taken for the order's own invoice, which would cancel the order. If it cannot be voided it is the order's own again. If it was voided but the new invoice could not be created, the order is left with no invoice: polling only looks up the request whose answer was lost, as above, and the customer's next attempt sends it again under the same idempotency key, so a creation whose answer was lost is not made twice.

WooCommerce's **Hold stock** timer leaves alone an order whose invoice a customer is paying. Before it cancels a pending VeliraPay order, the plugin reads the invoice with `GET /v1/invoices/{id}`: one with a charge still pending, inside its 30-minute rate lock or with a transfer confirming, or with a short payment, keeps the order (a short one puts it on hold). A paid charge keeps the order while the invoice is still open. Once the invoice shows as paid, the usual payment checks apply; an order you opened again after that payment is left to the timer. While VeliraPay cannot be reached or its reply is unreadable, it keeps only orders younger than the **Hold stock** minutes plus 90, the rate lock and an hour for the payment to confirm, and asks once a run rather than once an order. The invoice is read with the key of the mode it was made in, whatever mode the store was switched to since. When that mode has no key that can read it, because the key was removed, revoked or belongs to another account (401, 403 or 404), the order is kept for the same window, with a note added once, since its webhook can still complete it. An older order, a test order once the store is back in live mode, and an order placed before 0.4.10, whose mode was not kept and which the current key cannot read, are left to the timer.

Cancelling an order, from the admin, from the customer's account or by the **Hold stock** timer, voids its invoice with `POST /v1/invoices/{id}/void`, so the hosted page stops taking payment, also when the order was last tried with another payment method. A void VeliraPay could not be reached for, was too busy for (429) or failed on its side (5xx) is tried again from WP-Cron after 1, 5, 15 and 60 minutes, as long as the order is still cancelled and names the same invoice, and only the last failure is noted. One refused because the invoice belongs to the other mode or account (404) is noted at once. VeliraPay answers 409 when the invoice is already paid or voided, or a short payment or one still confirming keeps it payable; the plugin then reads the invoice. One found paid, on an order that was never paid, is applied to it from WP-Cron right after the cancellation has run, as below, so a paid order whose news never arrived is not left cancelled; a test one, once the store is back in live mode, is only noted. One a payment keeps payable is noted so you can settle it in the dashboard, along with what the invoice being paid would do to a cancelled order, and VeliraPay reports what happens to it. A payment that completes the invoice anyway brings the order back as a pending order would be, when its `invoice.paid` arrives or when you choose **Check VeliraPay status**: to **Processing**, or **On hold** when the invoice was paid by accepting a short or late payment (see [How statuses map](#how-statuses-map)). WooCommerce takes the order's stock again either way. Until then, news of a payment only adds a note to the cancelled order.

Trashing or deleting an order still pending, on hold or failed voids its invoice the same way, whatever payment method it was last tried with, so a payment to it is not left matching no order. That void runs from WP-Cron, so neither a single removal nor a bulk one waits on VeliraPay, and is retried there; it covers the trash of both order stores and of the posts table's own order list.

An order paid with another payment method, by card after the customer came back from the hosted page say, has its invoice voided too, so it cannot be paid a second time. That void also runs from WP-Cron, once WooCommerce reports the payment or the order enters a paid status, so the customer's checkout never waits on VeliraPay. It is dropped if the order waits for payment again by then. An invoice a payment is already on its way to cannot be voided and is noted on the order, as above. An order VeliraPay itself was paid for keeps its invoice, unless you opened it again since and it was given a new one.

## How statuses map

The same mapping is applied whether the news comes from a webhook or from polling:

| VeliraPay | WooCommerce | |
| --- | --- | --- |
| `invoice.paid`, or an invoice polled as `paid` | `payment_complete()` | An order still pending, on hold or failed, or a cancelled one, moves to **Processing** or **Completed** with the paying charge's code as its transaction id. Applied once: a paid order is never completed again, and a charge never completes the same order twice, while an order you put back to pending, failed or on hold after an earlier payment is completed by a new one. |
| `invoice.paid` for a different amount or currency than the order now comes to | **On hold** | The order was edited after its invoice was raised. The note gives both amounts; it is added once, whether the news came from the webhook or from polling. A cancelled order is held too. |
| `invoice.paid` by accepting a late payment, or a short one | **On hold** | The paying charge says when you accepted it (`accepted_at`), which VeliraPay only sets when you accept a short or late payment, something you also have to do before refunding one, so the order is held for you to fulfil or cancel, a cancelled one included. The note is added once. A short payment the customer topped up in time has no `accepted_at` and completes the order as usual. The webhook and every poll read the same field, so the order the deliveries arrive in, or one that never arrives, changes nothing. An `invoice.paid` that does not carry the field, as a retry of a delivery first made before 2026-11-24 does not, is checked against the invoice as it is now, and answered with a 503 while it cannot be read. |
| `invoice.paid` for a cancelled order | `payment_complete()` or **On hold** | The invoice was paid after all, as when a payment still confirming kept VeliraPay from voiding it. The order is handled as a pending one would be, which is also how WooCommerce's `payment_complete()` treats a cancelled order: completed when the payment covered it in time, held as in the two rows above otherwise, and WooCommerce takes its stock again. The hourly poll and the order-received page only read orders waiting for payment, so a cancelled order is brought back by the webhook or by **Check VeliraPay status**. A cancelled order with a recorded payment date stays cancelled. An order in any other status that was never paid, such as a custom one, keeps its status and gets a note, unless the invoice no longer covers it, which puts it on hold. A trashed or deleted order is not looked up at all, so news about its invoice is acknowledged and ignored. |
| `invoice.paid` for an invoice the order replaced | **On hold** | Never counted as the order's payment. On an order already paid, only a note saying the customer paid twice. An invoice already applied to the order before you opened it again changes nothing. |
| `charge.payment_detected`, `charge.underpaid` or `charge.late_payment` for an invoice the order replaced | note | Money is moving to the old invoice; check it in the dashboard. A `charge.refunded` is noted as for the order's own invoice; anything else about a replaced invoice, its void included, is ignored. |
| `charge.payment_detected` | **On hold** | A transfer was seen on chain and is gathering confirmations. The note says how much, in which coin, naming the network of a token or of a coin on another chain, such as `USDT (Tron)` or `ETH (Base)`. A cancelled order only gets the note. |
| `charge.underpaid`, or an open invoice polled with an underpaid charge | **On hold** | The note says what was received against what was due. A cancelled order only gets the note; on one that was never paid, the note says that an on-time top-up completes it and that accepting the short payment brings it back on hold. |
| `invoice.voided`, or an invoice polled as `void` | **Cancelled** | Unless the order was paid after all, in which case only a note is added. |
| `charge.expired` | note | The rate lock ran out; the customer can get a new quote on the hosted page. |
| `charge.expired` or `charge.canceled` with no transfer left, on an order held for a transfer seen to that charge | **Pending payment** | VeliraPay forgets a transfer the chain no longer knows, 30 minutes after it was first seen if it never got into a block, or a day after it was last seen if it had confirmations, as after a reorganisation, then closes the charge with nothing paid to it, so the order waits for payment again and the customer can pay on the hosted page. An order also held for another reason, such as a short or late payment, stays on hold. |
| `charge.late_payment` on an expired, canceled or underpaid charge | **On hold** | Funds arrived after the charge expired or was canceled, or as a late top-up to an underpaid charge. A top-up seen before `expires_at` or mined no later than one hour after it still counts on time. They wait for you to accept them in the dashboard, before any refund, so the order is held rather than left pending for the **Hold stock** timer to cancel. Only an order still pending, failed or on hold is moved; a cancelled one gets the note alone, which says, when the order was never paid, that accepting the payment brings it back on hold. TRX and USDT on Tron share deposit addresses, so when a charge closed with none of its own coin while the other arrived, VeliraPay quotes it again in the coin that arrived, keeping the first quote in the charge's `switched_from`, and the note first says which coin the customer sent instead of which and what is now due. The charge's later events are in the new coin. |
| `charge.late_payment` on a paid charge | note | Funds arrived on top of a paid charge, and are counted automatically once confirmed. |
| `charge.refunded` | note | A refund you recorded, with the total refunded so far. |
| `payout.sent`, `payout.confirmed` | note | Your share of the charge went out, and reached your wallet. The plugin does not need them, so they are not among the events to tick. |
| `charge.created`, `charge.paid`, `charge.canceled`, `invoice.viewed`, anything else | note | |

A paid invoice sends both `charge.paid` and `invoice.paid`; only `invoice.paid` completes the order, so the order is fulfilled once.

Refunded orders and orders with a recorded payment date keep their status when delayed events arrive, including when the merchant moved a paid order to a custom status or cancelled it afterward. One the merchant put back to pending, failed or on hold waits for a new payment: that payment holds or completes it as it would any unpaid order, while late news of the charge that already paid it only adds a note. A cancelled order that was never paid is only brought back by its own invoice being paid; a detected, short or late payment, or an invoice it replaced being paid, only adds a note to it.

## Webhooks

The receiver listens at the WooCommerce API URL, `wc-api=velirapay`, and handles each delivery as follows:

- The `X-VeliraPay-Signature` header is checked exactly as VeliraPay signs: `t=<unix time>,v1=<hex>`, where `v1` is HMAC-SHA256 of `<t>.<raw body>` with the endpoint secret. A header with several `v1` values passes when one matches, a timestamp more than five minutes from now fails, and the comparison is constant-time. Every secret in both webhook secret fields is tried, so a delivery of either mode is verified; to rotate a secret without losing a delivery, list the old and the new one separated by a comma, then drop the old one. A failed check is answered with **400**.
- The dashboard's "Send test event" delivery, which carries `"test": true`, is answered with **200** and does nothing.
- A delivery is applied in the mode its order's invoice was made in (`_velirapay_invoice_mode`): a live one whatever mode the gateway is in, a test one only while the gateway is in test mode. One whose `mode` is not its invoice's, which VeliraPay never sends since an invoice's code is unique across both modes, is answered with **200** and ignored, so a test payment can never fulfil a live order placed since 0.4.10. A test order's `invoice.paid` while the gateway is in live mode is answered with **200** and only noted on the order, once, and is applied if it is sent again after the gateway is back in test mode. For an order placed before 0.4.10, whose mode was not kept, a delivery of the mode the gateway is not in is answered with **200** and ignored, as before.
- The order is found by the invoice code in its meta, through `wc_get_orders`, which works on the posts table and on HPOS. A charge event is resolved through its charge's `invoice`. A delivery about no invoice at all, such as a payment-link charge on the same account, is answered with **200** and ignored; so is one about an invoice no order in the store uses (made in the dashboard, say), since VeliraPay retries refusals and switches an endpoint off after repeated ones. An invoice an order outgrew when its total changed is found through the order's replaced invoice codes and handled as in the table above.
- Each `event_id` is remembered in the order's meta (`_velirapay_events`), so a retried or resent delivery is applied once and answered with **200**.
- Once handled, the delivery is answered with **200**.

Deliveries answered with 4xx are logged under **WooCommerce → Status → Logs**, source `velirapay`.

## Polling

A webhook can be missed: the site was down, the endpoint was mistyped, or the secret was rotated. The plugin therefore also reads the invoice with `GET /v1/invoices/{id}` and applies the mapping above:

- when the customer lands on the order-received page of a pending, on-hold or failed order,
- when you choose **Check VeliraPay status** under Order actions on the order's edit screen, which also notes the invoice's current state,
- every hour, through WP-Cron, for orders paid with VeliraPay that are younger than three days and still pending, on hold or failed. Three days is how long VeliraPay keeps retrying a delivery.

Hourly polling snapshots the eligible order IDs and checks up to 50 at a time, with remaining batches scheduled at least a minute apart. Orders already paid or removed before their batch runs are skipped. This keeps older pending orders in the polling queue while leaving room under the API's per-key rate limit; WP-Cron needs traffic or a server cron job to run the batches.

## Test mode

Tick **Test mode** in the settings to create new orders' invoices with the test API key and have test deliveries act on test orders. Test payments run on each chain's test network and move no real funds; a test charge's page in the dashboard has a **Simulate payment** button when no test coins are at hand. The coins on BNB Chain, Base, Arbitrum One, Polygon and Zcash are offered in live mode only, so the test hosted page leaves them out. A simulated transfer is counted at once and never announced as detected, and the order follows the invoice as in live mode: a short payment topped up by another simulation completes it, and one you accept in the dashboard holds it. The two modes share nothing, so an invoice created in one is unknown to the other, and each order keeps the mode its invoice was made in (`_velirapay_invoice_mode`). A live order goes on being settled while the store is in test mode, as long as the live API key and webhook secret stay saved: its webhooks, the hourly poll, the order-received page, **Check VeliraPay status**, the **Hold stock** timer and its cancellation all use them. A test order is never completed once the store is back in live mode: its `invoice.paid`, **Check VeliraPay status** and a refused void only add a note, the hourly poll and the order-received page skip it, and the **Hold stock** timer cancels it as usual. Retrying the payment of an order made in the other mode, or with another account's key, fails rather than replace its invoice. Orders placed before 0.4.10, whose mode was not kept, are read with the current mode's key, as before.

## Refunds

Crypto payments cannot be pulled back, so the gateway does not support WooCommerce's refund button. Send the coins back from your own wallet and record the refund on the charge in the VeliraPay dashboard, which sends `charge.refunded` and notes it on the order.

## Emails to customers

`send_email: false` only keeps VeliraPay from emailing the invoice. In live mode, when a customer email address is available, VeliraPay emails that address on the store's behalf and in the checkout's language, alongside WooCommerce's own emails:

- a receipt when the payment confirms,
- a notice when the payment falls short,
- a notice of each refund you record.

In test mode VeliraPay only emails addresses of the account's own members, so a test customer gets nothing.

## Privacy and external services

The plugin talks to one service, **VeliraPay's API**, `https://api.velirapay.com`, the payment processor it adds, and to nothing else. When a customer pays, it creates the order's invoice with the available billing name, billing or account email, billing company, billing address and VAT number, the order total and currency, a memo naming the order number and the store, and the addresses of the order's order-received and payment pages, for the hosted page to send the customer back to. On the storefront and the block checkout, while a customer has something in the cart or pays for an existing order, it reads which coins the account takes in the store currency, at most once every ten minutes, sending nothing about the customer or the cart. It reads the order's invoice on the order-received page, from **Check VeliraPay status**, every hour for orders waiting for payment, and before WooCommerce's **Hold stock** timer cancels an order, and voids it when the order is cancelled, trashed, deleted or paid with another payment method. When an API key is saved, it reads the account and the invoices list to check the key. The customer then pays on VeliraPay's hosted page, and VeliraPay sends the store signed webhooks. VeliraPay's [terms](https://velirapay.com/terms) and [privacy policy](https://velirapay.com/privacy) apply.

Under **Settings → Privacy**, WordPress offers text for the store's privacy policy saying what is sent to VeliraPay and which emails it sends customers.

Deleting the plugin keeps its settings, the API keys and webhook secrets included, and what it stored on orders, so a copy installed again goes on where it left off. When you stop using it for good, revoke its API key under **Developers → API keys** and remove its endpoint under **Developers → Webhooks** in the VeliraPay dashboard, in each mode you set up.

## Development

```bash
composer install
composer test        # PHPUnit
composer types       # PHPStan, with the WordPress and WooCommerce stubs
composer lint        # Pint
```

The API client, the signature check, the status mapping and the webhook handler are plain PHP, tested without WordPress: HTTP goes through an injected transport and the order behind a small interface.

CI also builds the zip and runs WordPress's [Plugin Check](https://wordpress.org/plugins/plugin-check/), which WordPress.org reviews plugins with, on the plugin it holds, and fails on any error.

## Releases

A release starts from a version tag, `v<version>`, on a commit on `main`. The tag, the plugin header's `Version`, `Plugin::VERSION` and readme.txt's `Stable tag` must agree, and the tests, static analysis, code style and Plugin Check must pass. The release workflow then builds the zip with `bin/build.sh` and publishes it as the tag's GitHub release, with the version's section of CHANGELOG.md as its notes.

It then deploys the same files to the plugin's Subversion repository on WordPress.org, `https://plugins.svn.wordpress.org/velirapay-for-woocommerce/`, as `trunk` and as the version's tag, with [10up's deploy action](https://github.com/10up/action-wordpress-plugin-deploy). The listing's banners and icons come from `.wordpress-org`, which stays out of the zip. WordPress.org offers the version to every site once readme.txt's `Stable tag` names it, which the tag check makes sure of. The deploy needs two repository secrets, `SVN_USERNAME`, the WordPress.org username with commit access to the plugin, and `SVN_PASSWORD`, the SVN password set under **Account & Security** in its WordPress.org profile. While they are not set, as until WordPress.org approves the plugin, the deploy's steps are skipped and a tag only publishes the GitHub release. Once they are, re-running the **Deploy to WordPress.org** job of a tag's release run deploys that version.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
