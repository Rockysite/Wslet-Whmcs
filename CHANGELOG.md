# Changelog

All notable changes to this module are listed here. Versions follow [Semantic Versioning](https://semver.org).

## [1.1.0] - 2026-12-29

- New setting, off by default: accept an order by itself when its invoice is paid with Wslet and nothing in it is still pending

## [1.0.0] - 2026-12-27

First release.

- Pay WHMCS invoices with mobile wallets and InstaPay on the hosted Wslet payment page
- Confirmation on return, by signed webhook and by the WHMCS cron, with each payment recorded once
- Conversion from the invoice currency by Wslet when the payment is created
- Test mode limited to chosen clients
- English and Arabic client texts
- Gateway Log entries and admin emails for payments that need a decision

[1.1.0]: https://github.com/Rockysite/Wslet-Whmcs
[1.0.0]: https://github.com/Rockysite/Wslet-Whmcs
