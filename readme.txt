=== ROKI Connect for WooCommerce ===
Contributors: rokiconnect
Tags: payment gateway, credit card, payments, checkout, honduras
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept credit and debit cards in Honduran lempira with ROKI Connect, using the hosted checkout or card fields inside your own store.

== Description ==

ROKI Connect lets your WooCommerce store accept credit and debit cards in Honduran lempira (HNL).

The plugin is written in English and ships with a complete Spanish translation (Spain, Mexico, Colombia, Argentina, Chile, Peru, Venezuela and the rest of Latin America). A store whose site language is Spanish sees the settings, the notices, the checkout messages and the order notes in Spanish, and so do its customers.

**Two ways to charge, and you pick**

* **Card fields in your store.** ROKI draws the card fields inside your own checkout, in a secure iframe. The customer never leaves your page and the card number never touches your server.
* **The ROKI hosted checkout.** The customer goes out to a ROKI page, pays, and comes back. It is the simplest path and it works even if your store has no HTTPS.

Both behave the same in the classic checkout and in the block checkout.

**What it does for you**

* **Refunds and voids from the admin.** Eligible full voids take effect immediately. ROKI reviews refund requests before WooCommerce records a refund.
* **Automatic reconciliation.** Every five minutes it looks at pending orders and asks ROKI about them. If a webhook is lost to a deployment or a network outage, your customer is not left with a stuck order.
* **Verified webhooks.** The signature is checked with HMAC-SHA256 over the raw body and in constant time, and repeated deliveries are discarded by their event id.
* **A diagnostics button.** It checks your configuration end to end - key, environment, webhook, signature - and tells you exactly what is missing, instead of failing only when a customer tries to pay.
* **Processing fee passed to the customer.** An optional switch: ROKI recalculates the total so that your store keeps the order amount.

**What this plugin does NOT do, said plainly**

* It does not mark an order as paid because the customer came back from the checkout. Coming back means the browser came back, not that money moved. An order is marked paid by the webhook or by reconciliation.
* It does not store card numbers. It never receives them: card entry always happens on a ROKI surface.

**Third-party service: a ROKI account is required**

This plugin connects your store to ROKI Connect, a payment service operated by ROKI, and it does nothing without it. You need a ROKI merchant account to obtain your API keys. Card numbers are never sent by your server: they are typed directly into a ROKI surface.

Exactly what is sent, when, and the links to ROKI's terms and privacy policy are in the **External services** section below. It is written out there once rather than in two places, so the two cannot drift apart.

* Service and merchant accounts: https://roki.la
* Technical documentation: https://connect.roki.la

Built in Honduras by Danilo Antúnez.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it from **Plugins > Add New**.
2. Activate it from the **Plugins** menu.
3. Press **Connect with ROKI** in the notice that appears, or go to **WooCommerce > Settings > Payments > ROKI Connect**. The screen is split into four steps.
4. **Step 1**: paste your secret key. It starts with `sk_test_` for testing and with `sk_live_` to charge for real. You will find it in the API integration tab of the ROKI portal. A key pasted in the wrong field is not saved, and the screen tells you why.
5. **Step 2**: copy the webhook address shown on that screen, register it in the ROKI portal, and paste back the signing secret it gives you.
6. **Step 3**: tick **Enable** and choose how you want to charge in **How to charge**: **ROKI checkout (the customer leaves your store)** sends the customer out to ROKI, and **Card fields in your store** draws the card fields inside your own checkout. For the second one you also need the publishable key (`pk_test_` or `pk_live_`) and your store must be served over HTTPS.
7. **Step 4**: save, then press the **Run diagnostics** button. If every check comes out green, you can start charging.

The store currency must be Honduran lempira (HNL). With any other currency the payment method is not offered at checkout, so an order in another currency can never be charged as if it were in lempiras.

== Frequently Asked Questions ==

= Which languages does the plugin come in? =

English, plus a complete Spanish translation in every Spanish variant WordPress offers. The plugin follows your site language: with Spanish selected in **Settings > General**, the screens, the checkout messages and the order notes are in Spanish, and translations approved on translate.wordpress.org are used first when they exist. Any other Spanish variant, such as Honduras, falls back to the Spanish translation instead of English.

= Do I need HTTPS? =

Not for the ROKI hosted checkout: the payment happens on a ROKI page, which is HTTPS. For the card fields inside your store, yes - ROKI requires the return addresses to be HTTPS. If you have no certificate, the plugin falls back to the hosted checkout on its own and says so in the diagnostics.

= What happens if a webhook is lost? =

Nothing serious. Every five minutes the plugin looks at the orders that are still pending and asks ROKI about each one. A paid order is credited on its own even if the notification never arrived.

= Can I refund from WooCommerce? =

Yes. An eligible full void is immediate. For a refund, ROKI returns HTTP 202 with a `refund_request`. The order note shows the request ID. The pending notice means the request was submitted; do not submit it again. WooCommerce records the applied amount after the signed refund webhook arrives. In the order's actions, select **Check refund status in ROKI** to check `GET /payments/{transaction_id}/refund-requests` and recover a missed notification. A rejection adds an order note with the reason.

= Which currency does it charge in? =

Honduran lempira (HNL), which is what ROKI Connect processes.

= Can I test without charging for real? =

Yes. With an `sk_test_` key everything works the same against ROKI's sandbox, without moving money.

== External services ==

This plugin connects to **ROKI Connect**, the payment API of ROKI Technologies S.A. de C.V., to
create and manage card payments. A ROKI merchant account is required; the plugin does nothing
without one. ROKI is the payment processor, so this connection is what the plugin is for.

**Every place this plugin reaches out, and from where**

There are exactly four, and all four are ROKI:

| Where in the code | Address | When it happens |
|---|---|---|
| `includes/class-roki-gateway.php` | `https://aura.roki.systems/api/connect/v1` | Server-side. Creating a payment, reading its status, voiding, refunding, fetching a receipt |
| `includes/class-roki-gateway.php` | `https://aura.roki.systems/api/connect/v1/embed/confirm` | Server-side. Only in the embedded card-fields mode, to complete a charge from the single-use token |
| `includes/class-roki-gateway.php` | `https://aura.roki.systems/connect/components/v1/roki.js` | In the customer's browser, on the checkout page of the classic checkout, only in the embedded card-fields mode |
| `includes/class-roki-blocks.php` | `https://aura.roki.systems/connect/components/v1/roki.js` | The same script, for the block checkout |

The two server-side calls carry your secret API key. The browser script never does: it is loaded
with the publishable key, which cannot charge anything on its own.

**With the hosted checkout, no ROKI script is loaded on your site at all** - the customer goes to a
ROKI page instead. The browser only contacts ROKI when you turn on the card fields inside your own
store.

**What is sent, and when**

Every time a customer places an order and chooses this payment method, the plugin sends the
following to `https://aura.roki.systems/api/connect/v1`:

* the order total, and a label built from the order number, so you can recognise the payment;
* the order id, the order key and your store URL, so the payment can be matched back to the order
  when ROKI notifies your site;
* an expiry time for the payment link;
* the return addresses on your store, so the customer comes back after paying;
* the billing name, email address and phone number, **only if the customer filled them in** at
  checkout. They prefill ROKI's payment form and are used for the receipt.

The card number is never sent by the plugin and never reaches your server: the customer types it on
ROKI's own page, or into an iframe served by ROKI, and only a single-use token comes back.

The plugin also queries that same API to check the status of pending orders, and to void or refund a
payment when you ask it to from the order screen.

**What the browser script does**

`roki.js` draws the card fields inside an iframe served by ROKI and turns the card into a
single-use token. The card number is entered inside that iframe, on ROKI's domain, so it never
reaches your page or your server - only the token does, and your server exchanges it for a charge.

**Terms and privacy**

* Terms and Conditions: https://roki.la/terms
* Privacy Policy: https://roki.la/privacy

== Screenshots ==

1. ROKI Connect offered as a payment method in the block checkout, with the ROKI logo.
2. The settings screen, organised in four steps: account, payment notices, how to charge, and the final check.
3. The diagnostics, checking the configuration point by point.
4. A paid order, showing its ROKI transaction identifier.

== Changelog ==

= 1.2.1 =
* EN: The source texts are now in English, as WordPress.org requires, so the plugin can be translated on translate.wordpress.org. Before, the source was Spanish and the directory reported it as never translated.
* EN: Complete Spanish translation included in `languages/` (.po and .mo) for es_ES, es_MX, es_CO, es_AR, es_CL, es_PE, es_VE, es_CR, es_GT, es_UY, es_EC, es_DO and es_PR, written with accents and in the formal "usted" form. Any other Spanish variant falls back to it. A store in Spanish keeps seeing everything in Spanish: settings, notices, checkout messages and order notes.
* EN: The diagnostics results and the origin of each payment confirmation in the order notes are now translatable too; they used to be fixed Spanish text.
* EN: Default title and description saved by 1.2.0 are recognised as defaults, so they follow the site language.
* EN: `Domain Path: /languages` header and `load_plugin_textdomain()`; the translation template is `languages/roki-connect-for-woocommerce.pot`.
* ES: Los textos fuente pasan a inglés, como exige WordPress.org, para que el plugin se pueda traducir en translate.wordpress.org.
* ES: Traducción completa al español incluida en `languages/` (.po y .mo) para es_ES, es_MX, es_CO, es_AR, es_CL, es_PE, es_VE, es_CR, es_GT, es_UY, es_EC, es_DO y es_PR, con tildes y de usted. Cualquier otra variante de español usa esa misma traducción. Una tienda en español sigue viendo todo en español: ajustes, avisos, mensajes del checkout y notas de la orden.
* ES: Los resultados del diagnóstico y el origen de cada confirmación de pago en las notas de la orden ahora también se traducen.

= 1.2.0 =
* ES: Una orden ya no se marca pagada si ROKI cobró menos que su total (enlace viejo pagado después de cambiar el carrito) o en otra moneda: queda en espera con una nota que explica la diferencia.
* ES: La pasarela solo se ofrece cuando la tienda cobra en lempiras (HNL). Una tienda en otra moneda ya no puede crear un cobro en lempiras por el mismo número.
* ES: Si la red falla al crear el pago, se reintenta una vez con la misma clave de idempotencia, sin riesgo de crear dos pagos.
* ES: Con los campos en la tienda, si ROKI no responde al confirmar la tarjeta, el comprador va a la página de su pedido en vez de quedar en el checkout con riesgo de pagar dos veces.
* ES: Ajustes en cuatro pasos y en español con tildes, aviso «Conectar con ROKI» después de instalar, y validación de las llaves al guardar.
* ES: Mensajes claros para el comprador: siempre dicen si se hizo o no un cobro y qué hacer. La página del pedido explica si el pago se está confirmando o si no se completó, con un botón para pagar de nuevo.
* ES: El logo de ROKI aparece junto al medio de pago en el checkout por bloques.
* ES: Los avisos de error del checkout clásico se escriben como texto, no como HTML.
* ES: La conciliación cada cinco minutos se vuelve a programar sola si falta, también después de actualizar.
* ES: El ajuste «Comisión al cliente» aclara que solo aplica con el checkout de ROKI; con los campos en la tienda se cobra el total de la orden.
* ES: Probado con WordPress 7.2 y WooCommerce 11.4. Requiere WordPress 6.5 o superior.
* EN: An order is no longer marked as paid when ROKI charged less than its total (an old payment link paid after the cart changed) or in another currency: it is put on hold with a note that explains the difference.
* EN: The gateway is only offered when the store charges in Honduran lempira (HNL). A store in another currency can no longer create a lempira charge for the same number.
* EN: A network failure while creating the payment is retried once with the same idempotency key, so it cannot create two payments.
* EN: With the card fields in the store, if ROKI does not answer while confirming the card, the customer goes to the order page instead of staying at the checkout, where paying again could charge twice.
* EN: Settings grouped in four steps, a "Conectar con ROKI" notice after installing, and keys validated on save.
* EN: Clear customer messages that always say whether a charge was made and what to do next. The order page explains whether the payment is being confirmed or did not go through, with a button to pay again.
* EN: The ROKI logo is shown next to the payment method in the block checkout.
* EN: Classic checkout error notices are written as text, never as HTML.
* EN: The five-minute reconciliation reschedules itself when missing, including after an update.
* EN: The «Customer pays the fee» setting now says it only applies to the ROKI checkout; with the card fields in the store the order total is charged.
* EN: Tested with WordPress 7.2 and WooCommerce 11.4. Requires WordPress 6.5 or later.

= 1.1.9 =
* ES: Un HTTP 202 deja una solicitud pendiente. El webhook o la acción «Consultar estado del reembolso en ROKI» registra el importe aplicado una sola vez. La consulta muestra el motivo de rechazo en las notas de la orden. La anulación total sigue siendo inmediata. La conciliación cuenta también los reembolsos manuales. Se ignoran los avisos de recurrencia, autorización y guardado de tarjetas. Solo el tipo del evento en el cuerpo firmado puede cambiar el estado del pedido. Se incluye el SDK PHP.
* EN: HTTP 202 creates a pending refund request. The webhook or the order action records the applied amount once. Checking a rejected request adds its reason to the order notes. Full voids remain immediate. Reconciliation also counts manual refunds. Recurring, authorization and saved-card notifications are ignored. Only the event type in the signed body can change order status. The PHP SDK is bundled.

= 1.1.8 =
* Embedded card fields: the charge is now confirmed at `https://aura.roki.systems/api/connect/v1/embed/confirm`.
  ROKI moved the route under `/v1` and the old address answers with a permanent redirect; card
  payments in the embedded mode depend on reaching the new one directly.
* Webhooks are now deduplicated by the event `id` in the body as well as by the delivery header,
  so a redelivered event is never applied twice.
* Bundled ROKI Connect PHP SDK updated to 3.0.0.

= 1.1.7 =
* The External services section now lists, one by one, every address this plugin contacts, which
  file does it, and under what conditions - including that with the hosted checkout the browser
  never contacts ROKI at all.

= 1.1.6 =
* Ready for the WordPress.org plugin directory. The text domain now matches the plugin slug, so the
  directory can serve translations; the plugin name follows the "for WooCommerce" pattern the
  directory requires; and this readme is in English. Nothing in the interface changed: the screens,
  the settings and their labels are exactly the same, in Spanish.
* The diagnostics script is registered and attached with `wp_add_inline_script()` instead of being
  printed as a tag, and its result is built with `createElement` rather than `innerHTML`, because
  part of that text comes from the API response.
* Added the `Requires Plugins: woocommerce` header.
* The ROKI card script is now enqueued with the plugin version attached, so updating the plugin also
  refreshes the copy the browser had cached.
* The diagnostics button is only drawn for users who can manage WooCommerce. It never granted
  anything by itself - the diagnostics action already checked the capability and rejected anyone
  else - but it printed its nonce on any admin screen that carried the right query parameter.

= 1.1.4 =
* Fixes a crash that took down the whole site when two ROKI plugins live together. Each one carries
  its own copy of the PHP client, and the second one to load brought WordPress down with a white
  screen. It showed up when installing the GiveWP donations plugin next to this one, which is a
  normal combination for a school or a church with a shop. Now the first one to load wins and the
  other reuses it.

= 1.1.3 =
* A payment made in ANOTHER store can no longer mark an order of this one as paid. If you have two
  stores connected to the same ROKI account - a test copy, two brands, or a migration with the old
  store still plugged in - each one receives the other's notifications, signed with the same secret.
  The plugin now checks whose payment it is before touching anything.

= 1.1.2 =
* The card fields inside your store are no longer marked as Beta. The mode has already taken real
  payments, 3-D Secure included, and there is no reason for the setting to keep saying otherwise.

= 1.1.1 =
* Orders taken with the embedded card fields are back in reconciliation and in the query made when
  the customer returns from the checkout. They used to fall out of both, because both started by
  asking for a numeric id that this mode never produces: if the webhook was lost, the order stayed
  pending forever.

= 1.1.0 =
* The card fields can live inside your own store: the customer no longer has to go out to the ROKI
  checkout. You choose it in the settings, under `Como cobra`.
* The hosted checkout is still there and is what gets used when the publishable key is missing or
  the store is not HTTPS.
* The diagnostics warns you when you picked the card fields in your store but they are not being
  used, and why.

= 1.0.1 =
* The API client records the warnings ROKI returns when it ignores a field.
* The automatic update check tolerates a manifest with a BOM, which used to make it fail silently.

= 1.0.0 =
* Classic and block checkout.
* Signed webhooks with deduplication by event id.
* Voids and refunds from the admin.
* Automatic reconciliation every five minutes.

== Upgrade Notice ==

= 1.2.1 =
The plugin source is now English and it ships with a complete Spanish translation: a store in Spanish keeps seeing everything in Spanish. Your settings are kept.

= 1.2.0 =
Security and reliability update: underpaid or wrong-currency payments no longer mark an order as paid, and the embedded card fields work again for stores still on 1.1.7. Your settings are kept.

= 1.1.8 =
Required if you use the embedded card fields: ROKI moved the confirmation address and the old one
no longer returns a payment result. Nothing in your configuration changes.

= 1.1.7 =
Directory housekeeping plus one hardening fix. Nothing in your configuration changes and no screen
looks different.

= 1.1.4 =
Important if you have, or will have, another ROKI plugin on the same WordPress: without this version
the second one to be installed takes the site down. With a single ROKI install it does not affect
you.

= 1.1.3 =
Fixes a payment from another store connected to the same ROKI account being able to mark an order of
this one as paid. If you only have one store it does not affect you; if you have two, update.

= 1.1.2 =
The card fields inside your store are no longer marked as Beta. Nothing in your configuration
changes.

= 1.1.1 =
Orders taken with the embedded card fields are back in reconciliation and in the query made when the
customer returns from the checkout. Before, they fell out of both and a lost webhook left them
pending forever.

= 1.1.0 =
Adds the option to charge with the card fields inside your own store. Your current configuration
keeps working exactly the same: the new mode has to be chosen.
