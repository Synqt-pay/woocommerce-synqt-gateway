# Changelog

## 0.1.0 (Unreleased)

First release.

- A SYNQT payment method for WooCommerce, in both the block and the classic checkout, with HPOS support.
- Shoppers are redirected to the SYNQT Payment Web App with an auth token limited to one payment and the exact order amount.
- Orders are updated from the status returned by the SYNQT API. The callback and the shopper's return only trigger a status check.
- Orders whose amount, currency or test flag don't match are put on hold instead of being completed.
- Callbacks are only acted on for payment IDs this site issued for that order. Status checks on the order-received page are rate limited, and a 429 from SYNQT slows all calls from the site.
- Merchant credentials can only be read or changed by administrators, including over the WooCommerce REST API.
- Licensed under GPL-3.0-or-later.
- Sandbox, Live and (development only) Stable environments, and optional transaction logging that never records keys, tokens or shopper details.
