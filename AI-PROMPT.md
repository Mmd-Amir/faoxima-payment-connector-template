# Adapt the Faoxima payment connector example to a real gateway

Give this prompt to your coding assistant together with this project folder and the target gateway's API documentation or SDK. Fill in the placeholders. Keep real credentials out of the chat; the connector reads them from `faoxima-pay-app/config.php` on the server.

```text
Adapt the "Faoxima payment connector example" project to my payment gateway. Keep the Faoxima Payment Connector contract version 1 exactly as it is implemented in the project; replace only the demo gateway.

My details:
- Gateway name and API version: [GATEWAY NAME AND API VERSION]
- Gateway API documentation, OpenAPI file or SDK: [GATEWAY DOCUMENTATION OR ATTACHED FILES]
- Hosting: [SHARED cPanel HOST / VPS, PHP VERSION, DATABASE]
- Currency Faoxima will send: [IRR or IRT]
- Notifications to Faoxima: [ENABLED OR DISABLED]

Rules:
- Use only the supplied gateway documentation. Do not call live endpoints, do not invent endpoints, fields, status values or signature schemes, and never ask me for real keys, passwords or merchant IDs. Cite the documentation section behind every gateway call.
- Before writing code, report in a short table what the documentation says about each item below, marking anything missing as UNRESOLVED:
  1. Authentication (static key, OAuth, login session, per-request signing, IP allow-list, sandbox vs live credentials).
  2. Payment creation: endpoint, required fields, how the merchant order reference is sent, the returned payment id, and the hosted payment URL and its host names.
  3. Status verification: a server-side call that returns the final status and the exact paid amount, plus any separate verify, capture or settle step the gateway requires before money is final.
  4. Amount units and currency: Rial or Toman, integer rules, and the exact conversion from the currency Faoxima sends.
  5. Customer return: how the gateway redirects the customer back and what it appends.
  6. Callbacks or webhooks from the gateway: how they are authenticated (signature algorithm, header, timestamp tolerance) and whether they can be trusted at all.
  7. Idempotency: whether creating twice with the same merchant reference returns the original payment, whether an idempotency header exists, and how to look a payment up by merchant reference after a timeout.
- Then give one verdict: Compatible, Needs verification, or Not compatible. It is Not compatible when there is no server-side way to confirm the final status and exact amount, when the customer cannot be sent to a plain HTTPS payment page, or when amounts cannot be expressed as integers in Rial or Toman. Name each blocking item instead of working around it.

What to change:
- Implement a new class in faoxima-pay-app/src/Provider/ that implements the Provider interface (capabilities, create, find, status, callback), and return it from ProviderFactory::make(). Keep DemoProvider and DemoCheckout only as a reference or remove them together with the faoxima-pay/checkout public folder.
- capabilities(): provider name, environment test or live, currencies (IRR and/or IRT), and checkout_hosts listing the exact host names of the gateway's payment pages.
- create(order): create one gateway payment for order_ref with the exact amount, pass return_url (or the connector's own callback URL when the gateway needs a fixed URL), and return payment_id, payment_url and expires_at. Throw ProviderRejected only when the gateway definitively created nothing. Throw ProviderUnavailable when the result is unknown.
- find(orderRef): look the payment up at the gateway by merchant reference so a retried create never makes a second payment. Return null only when the gateway is certain that no payment exists.
- status(payment): verify server-side, run any required verify or capture step, and return status (pending, paid, failed, cancelled, expired), the amount and currency as confirmed by the gateway, and transaction_ref. Report paid only when the money is final.
- callback(method, query, raw, headers): authenticate the gateway callback with the gateway's own mechanism and return the order_ref it refers to, or null. The connector then re-checks status and notifies Faoxima.
- Store gateway credentials in config.php under a new "provider" section, add the fields to the admin settings page as masked inputs, and never write them to logs, activity entries or HTML after saving.

Do not change:
- Api.php, Payments.php and Notifier.php behavior: Bearer connector key, GET /v1/health, POST /v1/payments with Idempotency-Key (same key and same order_ref, amount and currency return the original payment; a different request returns 409 idempotency_conflict), GET /v1/payments/{order_ref} (404 only when no payment exists), normalized statuses, and signed notifications with X-Faoxima-Timestamp and X-Faoxima-Signature: v1=<hex HMAC-SHA256 of timestamp + "." + body>.
- The private faoxima-pay-app directory outside the web root, the browser installer and its lock, the admin panel, and the log redaction rules.

Deliver:
1. The documentation table and the verdict.
2. The complete changed and new files, ready to upload to a cPanel host without Composer or a terminal (use cURL from PHP unless the gateway's official PHP SDK is required; if it is, vendor it into faoxima-pay-app).
3. The settings the administrator must enter in the connector admin panel and the values to enter in Faoxima's "Payment Connector" form.
4. A sandbox test plan: health check with a wrong connector key, one successful payment, one failed or cancelled payment, a repeated create with the same Idempotency-Key, a create whose response is lost followed by a retry, a status check for an unknown order_ref, a notification rejected for a bad signature, a duplicate notification, and a wrong amount reported by the gateway.
5. A list of UNRESOLVED items to confirm with the gateway before going live.
```
