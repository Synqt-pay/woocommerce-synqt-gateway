<p align="center">
  <img alt="SYNQT" src="assets/images/synqt-logo.svg#gh-light-mode-only" width="180">
  <img alt="SYNQT" src="assets/images/synqt%20logo%20-%20white.svg#gh-dark-mode-only" width="180">
</p>

<h1 align="center">SYNQT Payments for WooCommerce</h1>

Accept payments in WooCommerce through the SYNQT Payment Web App, SYNQT's hosted payment page.

## What it does

The plugin adds a **SYNQT** payment method to the WooCommerce checkout. It works with both the block-based checkout and the classic shortcode checkout.

1. The shopper chooses SYNQT at checkout and places the order.
2. The plugin requests a SYNQT auth token that can only be used for this one payment and the exact order amount, then redirects the shopper to the SYNQT Payment Web App.
3. The shopper completes payment on SYNQT's page. Card and bank details never touch the WooCommerce site.
4. SYNQT returns the shopper to the order-received page and sends a payment status callback to the store.
5. The plugin confirms the result by asking the SYNQT API for the payment status, then updates the order.

The callback and the shopper's return only trigger a status check. The order is updated from the SYNQT API response, never from data sent by the browser or the callback.

| SYNQT status | Order status |
|---|---|
| `SUCCESS` | Processing (or Completed for orders that need no shipping, such as virtual downloadable products), with the SYNQT payment ID as the transaction ID |
| `SUCCESS`, but the requested or required amount, currency or test flag does not match the order | On hold, with an order note to check before fulfilling |
| `FAILED` or `REFUSED` | Failed. The shopper can try again from their account, which starts a new SYNQT payment |
| `PROCESSING` | Pending payment, until the next callback |

## Requirements

- WordPress 6.5 or later
- WooCommerce (developed against 11.2)
- PHP 8.1 or later with the OpenSSL extension
- A SYNQT merchant account with a Merchant ID and either an RSA key pair registered with SYNQT or a Merchant secret key
- A site reachable from the internet, so SYNQT's callbacks can arrive

## Installation

1. Download `synqt-gateway-<version>.zip` from the latest [release](../../releases) and upload it under **Plugins > Add New Plugin > Upload Plugin**. Use that file, not GitHub's "Source code" download, which unpacks into a differently named folder and would install under the wrong slug.
2. Activate **SYNQT Payments for WooCommerce** under **Plugins**. WooCommerce must already be active.

## Configuration

Go to **WooCommerce > Settings > Payments**, find **SYNQT** and choose **Manage**. The page has four sections.

### Checkout

| Setting | What it does |
|---|---|
| Enable/Disable | Shows SYNQT at checkout. The method stays hidden until a Merchant ID and a private key or secret are saved. |
| Title | Payment method name shown to shoppers. Default: "Pay with SYNQT". |
| Description | Text shown under the title at checkout. |

### Connection

| Setting | What it does |
|---|---|
| Environment | Which SYNQT platform to use: **Sandbox** (`api.sandbox.synqt.io`, the default) or **Live** (`api.synqt.io`). |
| Merchant ID | Your SYNQT Merchant ID for the selected environment. |
| Private key | PEM RSA private key whose public key is registered with SYNQT. Preferred method. |
| Merchant secret key | Deprecated by SYNQT. Only used when no private key is saved. |

There is one set of credentials, used for whichever environment is selected. SYNQT issues different credentials per environment, so when you switch environment, enter that environment's Merchant ID and key at the same time. Switch to Live only once live credentials are saved and tested.

Saved keys and secrets are never shown again on the settings page. A field with a saved value shows "Saved. Paste a new value to replace it." Leaving the field empty keeps the saved value, and pasting a new one replaces it. To remove a saved value, delete it from the `woocommerce_synqt_settings` option in the database.

### Payment status callbacks

| Setting | What it does |
|---|---|
| Callback URL | Where SYNQT sends payment status callbacks. Leave blank to use the store's own address, `https://your-store.example/wc-api/synqt/`. Set it to another URL, such as an ngrok tunnel, only if that URL forwards to the store's `/wc-api/synqt/` address. Only `http` and `https` URLs are accepted. |

The plugin sends this URL to SYNQT with every payment, so there is nothing to set up in the SYNQT back-office. The URL must be publicly reachable. SYNQT retries a failed callback four times at two-minute intervals. A change only affects new payments. Payments already started keep the URL they were created with.

### Troubleshooting

| Setting | What it does |
|---|---|
| Transaction logging | Off by default. When on, logs each SYNQT API call (method, URL and HTTP status), each callback received and each payment status check (status, amount, currency, test flag and failure reasons). Keys, tokens and shopper details are never logged. |

### Testing

1. With the environment set to Sandbox and that environment's credentials saved, place an order and choose SYNQT.
2. Complete the payment on the SYNQT sandbox page.
3. Check the order under **WooCommerce > Orders**. Order notes show the SYNQT payment ID and each status change.

On a local site, SYNQT's callbacks cannot reach you. The status check when the shopper returns still updates the order, but SYNQT can take a couple of minutes to confirm a payment, so the order may stay pending. Use a tunnel such as ngrok to receive callbacks while testing.

## Troubleshooting

Errors are always logged under **WooCommerce > Status > Logs** with the source `synqt`. To see the full sequence of API calls, callbacks and statuses, turn on **Transaction logging** while you investigate, then turn it off again. Common causes:

- **"We could not start your payment"** at checkout: the auth token request failed. Check the Merchant ID and key for the current mode, and that the public key is registered with SYNQT.
- **Orders stay pending:** callbacks are not reaching the site. Check that the callback URL loads from outside your network.
- **Order on hold after payment:** SYNQT reported an amount, currency or test flag that does not match the order. Compare the order with the payment in the SYNQT back-office before fulfilling it.

## Security

- The order is only ever updated from the payment status the SYNQT API returns. The callback and the shopper's return only trigger a status check.
- A callback is only acted on for a payment ID this plugin issued for that order. Anything else gets a 404 and costs no API call.
- Status checks when a shopper reloads the order-received page are limited to one every 10 seconds per order. If SYNQT answers with HTTP 429, the plugin pauses all its SYNQT calls for the time SYNQT asks (5 seconds to 5 minutes).
- Only administrators can see or change the Merchant ID, keys and environment, including through the WooCommerce REST API. Other users with access to WooCommerce settings can change everything else.
- Card and bank details are entered on SYNQT's page and never reach your site.

To report a vulnerability, see [SECURITY.md](SECURITY.md).

## Limitations

- **Refunds** are not supported in the plugin because the SYNQT API has no refund endpoint. Refund through the SYNQT back-office.
- **Keys are stored** in the WordPress database (`wp_options`), as is standard for WooCommerce gateways.

## Licence

GPL-3.0-or-later. See [LICENSE](LICENSE). Changes in each release are listed in [CHANGELOG.md](CHANGELOG.md).

## References

- [SYNQT Payment Web App integration](https://developers.synqt.io/api/payin-webapp.html)
- [SYNQT API reference](https://developers.synqt.io/api/api.html)
