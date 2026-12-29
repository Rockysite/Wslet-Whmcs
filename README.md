<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/wslet-logo-dark.svg">
  <img src=".github/assets/wslet-logo.svg" alt="Wslet" width="260">
</picture>

# Wslet for WHMCS

Accept mobile wallet and InstaPay payments on your WHMCS invoices, confirmed automatically.

![WHMCS 8.0+](.github/assets/badge-whmcs.svg)
![PHP 7.2 to 8.3](.github/assets/badge-php.svg)
[![License: MIT](.github/assets/badge-license.svg)](LICENSE)

[Wslet](https://wslet.com) · [العربية](README.ar.md) · [Changelog](CHANGELOG.md)

</div>

---

Your client presses pay on a WHMCS invoice, sends the money from a wallet or InstaPay on the Wslet payment page, and comes back to a paid invoice. Nobody checks messages or marks invoices by hand.

## Features

- **Automatic confirmation.** The invoice is paid as soon as Wslet confirms the transfer.
- **Three ways to confirm.** The return to your site, a signed webhook, and the WHMCS cron. If one is missed, the next one picks the payment up.
- **Recorded once.** All three use the same path, and a payment is added to its invoice one time only.
- **Any invoice currency.** Wslet converts the amount to your store currency when the payment is created, and the amount stays fixed for that payment.
- **Orders accepted for you, if you want.** One setting accepts an order once it is paid and set up. It is off until you turn it on.
- **Test mode.** Try the whole flow with chosen clients and no real money.
- **English and Arabic** for your clients.
- **Private.** Your client's name, email and phone are not sent to Wslet.

## Requirements

| | |
|---|---|
| WHMCS | 8.0 or newer |
| PHP | 7.2 to 8.3 with cURL |
| Database | MySQL 5.7 or MariaDB 10.3, or newer |
| Site | HTTPS with a valid certificate |
| WHMCS cron | Running, every 5 minutes is recommended |
| Wslet | A **Webhook** store. Live payments need an active subscription |

## Installation

1. Download the module and unzip it.
2. Upload the `modules` and `includes` folders to the root of your WHMCS installation. They only add new files:

   ```text
   includes/hooks/wslet.php
   modules/gateways/wslet.php
   modules/gateways/wslet/
   modules/gateways/callback/wslet.php
   ```

3. In the WHMCS admin area, open the payment gateways page and activate **Wslet**.

## Configuration

### In Wslet

Open **Developers** and choose your Webhook store.

1. Under **Site**, save the domain of your WHMCS site and its base path, for example `billing.example.com` and `/`. This is required for live payments.
2. Create an **API key** and copy it. It is shown once.
3. Add a **webhook endpoint** with this address, then copy its signing secret:

   ```text
   https://billing.example.com/modules/gateways/callback/wslet.php
   ```

   Use the exact address shown on the gateway page in WHMCS. It has to answer directly, without a redirect from `http` to `https` or from `www` to the bare domain.

Test and live have separate keys and separate secrets.

### In WHMCS

| Setting | What to enter |
|---|---|
| Store currency | The currency of your Wslet store, such as `EGP` |
| Live API key | Starts with `wslet_sk_live_` |
| Live webhook secret | Starts with `whsec_` |
| Accept paid orders | Off by default. See [Accepting orders](#accepting-orders) |
| Test mode | On while you are testing |
| Test API key | Starts with `wslet_sk_test_` |
| Test webhook secret | Starts with `whsec_` |
| Test clients | The client IDs that can pay in test mode, separated by commas |

Leave **Convert To For Processing** set to *None*. Wslet does the conversion.

## Try it in test mode

> [!IMPORTANT]
> A test payment marks the WHMCS invoice as paid. Use a test client and a test invoice.

1. Turn on **Test mode**, enter the test key and test secret, and add the ID of your test client.
2. Sign in as that client, open an unpaid invoice and press the pay button.
3. On the Wslet page, enter any sender number, for example `01012345678`, and confirm it.
4. Send a simulated transfer with your test key. The payment id and the amount are shown on the same page:

   ```bash
   curl https://wslet.com/api/v1/test/simulate-sms \
     -H "Authorization: Bearer wslet_sk_test_..." \
     -H "Content-Type: application/json" \
     -d '{"payment": "pay_...", "amount": 25000, "sender_number": "01012345678"}'
   ```

5. The page shows the payment as received. Press the button to return, and the invoice is paid.

To check the webhook and the cron, repeat the steps and close the payment page before you return.

## Accepting orders

In WHMCS, paying an order and accepting it are two separate things. A new order stays **Pending** until an admin accepts it, even when its invoice is paid and its service is running. This gives you a chance to look at the order first.

If you do not need that step, turn on **Accept paid orders** in the gateway settings. When a client pays with Wslet, the order changes from Pending to Active by itself.

- An order is accepted only when its invoice is paid and nothing in it is still pending.
- A domain that WHMCS already sent to the registrar does not hold the order.
- If something in the order is not set up yet, the order stays Pending. The Activity Log names the item, so you can check it and accept the order yourself.
- Orders that WHMCS marked as fraud, canceled orders, and orders paid with another gateway are not touched.
- It works from the moment you turn it on. Accept older orders yourself.

The setting works in test mode too, so you can try it first.

## How it works

```mermaid
sequenceDiagram
    participant C as Client
    participant W as WHMCS
    participant S as Wslet
    C->>W: Press pay on the invoice
    W->>S: Convert the balance, create the payment
    S-->>W: Payment page address
    W-->>C: Go to the payment page
    C->>S: Send the money and confirm the sender
    S-->>C: Payment received
    C->>W: Return to the site
    W->>S: Read the payment
    S-->>W: Paid
    W->>W: Add it to the invoice, once
    S->>W: Signed webhook (same check, nothing to add)
```

**Wslet is asked every time.** Nothing in the return address or in a webhook marks an invoice as paid. The module reads the payment from the Wslet API and compares its mode, amount, currency, reference and invoice number with what it asked for.

**A payment is added once.** Before adding it, the module takes a database lock for the invoice, claims the payment, and looks for the transaction in WHMCS. If the server stops in the middle, a later cron run looks again before it does anything, and your admins are told to check the invoice.

**The amount is always explicit.** The invoice receives the amount the client was asked to pay, in the invoice currency.

**Money on its way is not dropped.** After a payment expires, it is followed for seven more days. A client who comes back to an expired payment is told that money already sent is still added, and starts a new payment only by choosing to.

### When a payment needs you

These payments are not added to the invoice. The module writes them to the Gateway Log and emails your admins.

| Case | What to do |
|---|---|
| The money was received after the payment had expired | Decide in Wslet, then update the invoice. The client cannot start another payment for it before that |
| The invoice was already paid another way, canceled or deleted | Refund the client, or add the payment by hand |
| The paid payment does not match the invoice | Compare both before you do anything |

When you add a payment by hand, use its `pay_...` id as the transaction ID. The module then knows it is settled.

## Troubleshooting

Open the **Gateway Log** in WHMCS first. Every refusal is there with its reason and a request id.

| In the log | Fix |
|---|---|
| `authentication_failed` | The API key is wrong, revoked or replaced. Paste the current one |
| `store_inactive` | Subscribe your store in Wslet, or renew it |
| `site_domain_not_set`, `site_domain_mismatch` | Save the domain and path of your WHMCS site under Developers |
| `url_invalid` | The WHMCS System URL has to start with `https://` |
| `currency_mismatch` | Set **Store currency** to the currency of your Wslet store |
| `rate_unavailable` | There is no live rate for the invoice currency right now. Try again later |
| `reference_already_paid` | Wslet already received money for this invoice. Check it before the client pays again |

If an order is paid but still Pending, see [Accepting orders](#accepting-orders).

If the pay button is missing in test mode, add the client ID to **Test clients**.

## Update and removal

To update, upload the new files over the old ones. Your settings and payment records stay.

To remove the module, deactivate it in WHMCS and delete the files listed under [Installation](#installation). The tables that start with `mod_wslet_` hold the payment records and can stay.

## Refunds

Money goes from client to merchant directly, so refunds are sent by you and recorded in Wslet. The module does not send refunds from WHMCS.

## Security

Found a vulnerability? Please follow the [security policy](SECURITY.md) and do not open a public issue.

## License

Released under the [MIT License](LICENSE).
