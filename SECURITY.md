# Security policy

## Reporting a vulnerability

Please report security problems privately. On GitHub, open the **Security** tab of this repository and choose **Report a vulnerability**. Do not open a public issue.

Include the module version, your WHMCS and PHP versions, and the steps to reproduce the problem. Remove API keys, webhook secrets and client data from anything you send.

## Supported versions

Security fixes are released for the latest version.

## Keeping your keys safe

- Keys and secrets belong in the gateway settings only. Never put them in a template, a ticket or a public repository.
- If a key may have leaked, rotate it on the Developers page of Wslet. The old key stops working at once.
