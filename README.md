# Hex Pay for WHMCS

Lets your clients pay WHMCS invoices in crypto (USDT, TON and other TON-ecosystem coins) through [Hex Pay](https://hexpay.io). The client clicks **Pay with crypto** on the invoice, pays on the Hex Pay checkout, and the invoice becomes **Paid** automatically.

Hex Pay is non-custodial: funds go to your store's wallet, not to Hex Pay.

## Requirements

- WHMCS 8.13 or newer, including 9.x
- PHP 8.1–8.4 with the `curl` and `bcmath` extensions
- **System URL** that starts with `https://` and is reachable from the internet

Designed to work with any client theme: no template edits are needed. No Composer is needed on your server.

## Installation

1. Download `hexpay-whmcs-<version>.zip` from [Releases](https://github.com/hexpay-io/hexpay-whmcs/releases/latest) and unpack it into the WHMCS root directory. It adds:
   ```
   modules/gateways/hexpay.php
   modules/gateways/callback/hexpay.php
   modules/gateways/hexpay/
   includes/hooks/hexpay.php
   ```
2. Open **Configuration > System Settings > Payment Gateways** and activate **Hex Pay**.
3. Fill in the settings and click **Save Changes**. The module checks them and says what to fix.

To update, unpack the new version over the old one.

### Settings

| Setting | Description |
|---|---|
| **Environment** | *Production*, or *Demo* for test payments without real money. |
| **API token** | Production only. The token the Hex Pay bot gave you when you created the store. Valid for one year; the admin area warns you 30 days before it expires. |
| **Payment method** | *Customer choice* (default): the client picks any coin enabled for your store. Or one coin, e.g. *USDT · TON*: the client goes straight to its deposit screen. The list comes from your Hex Pay store. |
| **Payment TTL** | How long the client has to pay, 900–43200 seconds. Default 7200 (2 hours). |
| **Button theme** | *Auto* (default): a light button on dark pages, a dark one on light pages. Or always *Dark* / *Light*. |
| **Convert To For Processing** | Standard WHMCS option, see below. |

## Currencies

Invoices in currencies Hex Pay accepts are sent as is. For any other currency:

1. Add an accepted currency (e.g. USD) in **Configuration > System Settings > Currencies** and keep its exchange rate up to date: the crypto amount depends on it.
2. Set **Convert To For Processing** to that currency in the Hex Pay settings.

The invoice is still credited in its own currency and closes exactly. Without conversion the gateway is hidden for such clients, and the Gateway Log lists the currencies Hex Pay accepts.

A 100.00 USD invoice can cost 100.04 USDT: Hex Pay uses the market rate, and USDT is not exactly 1.00 USD. This is the exchange rate, not a fee; the invoice is credited with 100.00 USD.

## Payments

- The invoice is credited when Hex Pay confirms the payment. The transaction has the Hex Pay payment id as **Transaction ID**, and the invoice note links to the blockchain transaction.
- If the invoice balance changes before the client pays, the next click creates a payment for the new balance.
- A late payment still closes the invoice if it is Unpaid.

### Manual review

A completed payment is not credited automatically when:

- the invoice is no longer Unpaid (Paid, Cancelled, Refunded, Collections) or was deleted;
- the invoice currency or payment method changed;
- the Hex Pay store or environment in the settings changed.

You get an admin email, a **Manual Review** entry in **Billing > Gateway Log**, an invoice note and an admin area banner.

If the money belongs to the invoice, use **Add Payment** on it with the Hex Pay payment id as **Transaction ID**: this keeps the payment from being recorded twice. Otherwise refund the client.

### Refunds

Hex Pay is non-custodial and has no refund API. Send the coins from your own wallet (the transaction linked in the invoice note shows the sender address), then record the refund in WHMCS.

## Demo

Select **Environment: Demo** to try the module without real money or a token. Keep *Customer choice*: the payment completes about 15 seconds after the client selects a coin. With a preselected coin, Demo payments do not complete yet.

## Troubleshooting

Clients only see "Crypto payments are temporarily unavailable". The reason and the fix are in **Billing > Gateway Log**.

| Problem | Fix |
|---|---|
| Hex Pay rejected the API token | Issue a new token in the Hex Pay bot and check **Environment**. |
| System URL must start with `https://` | **Configuration > System Settings > General Settings**. |
| Currency is not accepted | Set **Convert To For Processing**, see [Currencies](#currencies). |
| Webhook rejected, `signAt` is off | Sync the server clock (NTP). |

For support, email support@hexpay.io and include the `trace_id` from the log entry.

## Uninstalling

Move unpaid invoices to another gateway, deactivate Hex Pay and delete the files listed in [Installation](#installation). The tables `mod_hexpay_payments` and `mod_hexpay_kv` stay as your payment history; drop them if you do not need it.

## Privacy

Hex Pay receives the invoice id, amount, currency and technical data (module and WHMCS versions, a random install id). Names, emails, addresses and other client data are never sent.

## License

[MIT](LICENSE). The bundled sodium_compat library has its own license (ISC).
