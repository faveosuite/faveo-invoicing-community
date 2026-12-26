# Faveo Invoicing

[![StyleCI](https://styleci.io/repos/51429040/shield)](https://styleci.io/repos/51429040) [![License](https://img.shields.io/badge/License-OSL-blue.svg)](https://opensource.org/licenses/OSL)

**Faveo Invoicing is an open-source billing, subscription and software licensing platform for SaaS businesses, software companies and developers.**

It handles the full customer journey in one place: sign-up, checkout, payment, invoicing, license issuing, downloads, updates and renewals.

Developed by [Ladybird Web Solution Pvt. Ltd.](https://www.faveohelpdesk.com/) since **March 2016**.

---

## Key Features

### Billing and Subscriptions
- Products, plans and pricing in multiple currencies
- Cart, checkout, coupons and promotions
- Invoices, payments and account credits
- Recurring subscriptions with optional auto-renewal
- Configurable tax rates by country and state

### Built-in License Manager
Licensing is part of Faveo Invoicing. A separate license manager is no longer needed.
- Licenses are issued automatically when an order is placed
- Plugins (add-ons) can be linked to a product's licenses
- Product downloads and updates are signed and delivered per license
- Your own Laravel products check their license with the [Faveo License Package](https://github.com/faveosuite/faveo-license-package)

### Security
- Two-factor authentication (2FA) with recovery codes
- Google reCAPTCHA on public forms
- Email and mobile (OTP) verification at sign-up
- Social login: Google, GitHub, Twitter and LinkedIn

### Administration
- Customer, order and license management
- Reports with selectable columns and exports
- Activity, mail and error logs
- Available in 23 languages

---

## Integrations

| Category | Service |
|---|---|
| Payment gateways | [Stripe](https://stripe.com/), [Razorpay](https://razorpay.com/) |
| CRM | [Zoho CRM](https://www.zoho.com/crm/), [Pipedrive](https://www.pipedrive.com/) |
| Email marketing | [Zoho Campaigns](https://www.zoho.com/campaigns/), [Mailchimp](https://mailchimp.com/) |
| Email validation | [Reoon](https://emailverifier.reoon.com/) |
| OTP verification | [MSG91](https://msg91.com/) |
| Product releases | [GitHub](https://github.com/) |
| Spam protection | [Google reCAPTCHA](https://www.google.com/recaptcha/) |
| Error monitoring | [Sentry](https://sentry.io/) |

### Developer Resources

| Resource | Use it to |
|---|---|
| [Faveo License Package](https://github.com/faveosuite/faveo-license-package) | Add license checks, entitlements and safe updates to your Laravel product |
| [Faveo Invoicing WordPress Plugin](https://github.com/faveosuite/Faveo-Invoicing-Wordpress-Plugin) | Show Faveo Invoicing products and pricing on your WordPress site |

### Connecting Faveo Helpdesk

Faveo Invoicing has an API for helpdesks: agents see a client's balance, orders, invoices and organisation next to a ticket, can resend invoices, send payment links, raise renewal invoices, cancel or extend subscriptions and reissue licences, and receive signed webhooks when something changes.

1. In **Settings › Helpdesk connections**, create a connection and pick its scopes (`helpdesk.read` to show context; `helpdesk.notes`, `helpdesk.invoices`, `helpdesk.subscriptions` for actions; `organizations.read`/`organizations.write` for organisation matching; `webhooks.manage` for webhooks). Copy the token: it is shown once.
2. In the helpdesk, use `https://<your-billing-domain>/v3` as the base URL and the token as a bearer token. `GET /v3/helpdesk/ping` tests the connection and lists the supported features.
3. Optional: register the helpdesk's webhook URL (from the helpdesk, with `POST /v3/helpdesk/webhooks`, or in **Settings › Webhooks**). Keep the signing secret to verify `X-Faveo-Signature: v1=hex(hmac_sha256(secret, timestamp + "." + body))`.
4. Run the scheduler (`php artisan schedule:run` every minute): it retries webhook deliveries and sends the daily `subscription.expiring` / `subscription.expired` events.

Organisations are staff-only and never shown to clients. Staff see them on client profiles and in the client list (with an organisation filter), on order and invoice pages, and in the admin search box; *Organisations › Suggestions* proposes groups of clients that share a company e-mail domain or company name, says why, and every accept, merge or ignore can be undone. The full contract is in [`routes/ApiDocs/helpdeskapi.yaml`](routes/ApiDocs/helpdeskapi.yaml). Settings: `HELPDESK_RATE_LIMIT` (300/min), `HELPDESK_ALLOW_IMMEDIATE_CANCEL` (off), `HELPDESK_MAX_EXTEND_DAYS` (90), `HELPDESK_PAYMENT_LINKS` (on), `WEBHOOKS_ALLOW_PRIVATE` (off; development only: allows plain http and LAN/loopback receivers, never link-local metadata addresses).

---

## Who Is It For?

- SaaS businesses running recurring subscriptions
- Software companies selling products and licenses
- Developers who want to license and update their own applications
- Teams that need invoicing, payments and customer management in one place

---

## Requirements

| Component | Version |
|---|---|
| PHP | 8.4+ |
| Laravel | 12+ |
| Database | MySQL 8.0 |
| Web server | Apache, Nginx or IIS, with pretty URLs enabled |
| PHP extensions | curl, gd, intl, mbstring, mysqli, pdo_mysql, xml, zip, sodium, pcntl, posix |

The other extensions Laravel needs are included with PHP by default.

## Installation

Installation is the same as for [Faveo Helpdesk](https://www.faveohelpdesk.com/). Follow the step-by-step [Faveo Installation Guide](https://docs.faveohelpdesk.com/).

## Documentation

- [Faveo Invoicing Wiki](https://github.com/faveosuite/faveo-invoicing-community/wiki): user manual
- [Features](https://github.com/faveosuite/faveo-invoicing-community/wiki/Faveo-Features): full feature list

---

## Error Reporting

Faveo Invoicing uses [Sentry](https://sentry.io/) to monitor stability in production, so we can find and fix issues quickly.

**Customizing in development?** Turn error reporting off under **Error Logs and Debugging** in the admin panel, or set `APP_ENV` to anything other than `production` in your `.env` file.

## Contributing

Report issues or share your changes on [GitHub Issues](https://github.com/faveosuite/faveo-invoicing-community/issues). Changes that follow our [contributing guidelines](https://github.com/faveosuite/faveo-invoicing-community/blob/development/CONTRIBUTING.md) may be merged into the main application.

## Security

See [SECURITY.md](SECURITY.md) for supported versions and how to report a vulnerability.

---

## Support

- **Email:** [support@faveohelpdesk.com](mailto:support@faveohelpdesk.com)
- **Custom development and commercial support:** [contact us](https://www.faveohelpdesk.com/contact-us/)

## License

Faveo Invoicing is open-source software licensed under the [Open Software License v3.0](LICENSE).
