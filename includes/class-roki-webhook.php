<?php
/**
 * El webhook.
 *
 * Es la unica autoridad sobre si una orden esta pagada. Todo lo demas -volver del checkout, la
 * consulta periodica- son respaldos.
 *
 * Cuatro cosas que este API obliga a hacer bien:
 *
 *  1. La firma se calcula sobre el CUERPO CRUDO. WordPress no lo consume por su cuenta, pero hay
 *     que usar los bytes de WP_REST_Request::get_body() antes de decodificar el JSON.
 *  2. La comparacion es en tiempo constante. hash_equals, nunca ===.
 *  3. Las entregas se repiten. El id del cuerpo firmado identifica cada evento.
 *  4. El orden de llegada no esta garantizado. Un payment.expired atrasado no puede pisar una
 *     orden que ya se pago: por eso cada transicion comprueba el estado actual antes de escribir.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Roki_Webhook
{
    public static function init(): void
    {
        add_action('rest_api_init', [self::class, 'registrar']);
    }

    public static function registrar(): void
    {
        register_rest_route('roki/v1', '/webhook', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'recibir'],
            'permission_callback' => '__return_true',   // la autoriza la firma, no una cookie
        ]);
    }

    private static function gateway(): ?Roki_Gateway
    {
        $todas = WC()->payment_gateways() ? WC()->payment_gateways->payment_gateways() : [];
        foreach ($todas as $g) {
            if ($g instanceof Roki_Gateway) {
                return $g;
            }
        }
        return null;
    }

    public static function recibir(WP_REST_Request $peticion): WP_REST_Response
    {
        $crudo = $peticion->get_body();
        if ($crudo === false || $crudo === '') {
            return new WP_REST_Response(['error' => 'empty body'], 400);
        }

        $gateway = self::gateway();
        $secreto = $gateway ? (string) $gateway->get_option('webhook_secret') : '';
        if ($secreto === '') {
            Roki_Logger::log('webhook rejected: no signing secret configured');
            return new WP_REST_Response(['error' => 'webhook secret not configured'], 500);
        }

        $firma = (string) $peticion->get_header('roki-signature');
        if (!RokiConnect::verifyWebhook($crudo, $firma, $secreto)) {
            Roki_Logger::log('webhook rejected: invalid signature');
            return new WP_REST_Response(['error' => 'invalid signature'], 400);
        }

        $evento = json_decode($crudo, true);
        if (!is_array($evento)) {
            return new WP_REST_Response(['error' => 'invalid json'], 400);
        }

        // El id y el tipo del cuerpo están cubiertos por la firma.
        $evento_id = (string) ($evento['id'] ?? '');
        $tipo = $evento['type'] ?? null;
        $pago = is_array($evento['data'] ?? null) ? $evento['data'] : [];
        if (($pago['object'] ?? null) === 'payment_authorization') {
            return new WP_REST_Response(['received' => true, 'ignored' => true], 200);
        }
        if (!is_string($tipo) || $tipo === '') {
            return new WP_REST_Response(['error' => 'missing signed event type'], 400);
        }
        if (str_starts_with($tipo, 'recurring.') || str_starts_with($tipo, 'payment_authorization.') || $tipo === 'payment_method.saved') {
            return new WP_REST_Response(['received' => true, 'ignored' => true], 200);
        }

        $es_reembolso = in_array($tipo, ['payment.refunded', 'payment.partially_refunded'], true);
        if (!$es_reembolso && $evento_id === '') {
            $evento_id = (string) $peticion->get_header('roki-webhook-event-id');
        }
        $visto = 'roki_evt_' . md5($evento_id);
        if (!$es_reembolso && $evento_id !== '' && get_transient($visto)) {
            return new WP_REST_Response(['received' => true, 'duplicate' => true], 200);
        }

        $orden = self::buscar_orden($pago);
        if (!$orden) {
            Roki_Logger::log('webhook without a matching order', [
                'tipo' => $tipo, 'referencia' => $pago['external_reference'] ?? null,
            ]);
            /* 200 igual: si respondieramos error, ROKI reintentaria para siempre un evento que no
               nos corresponde -por ejemplo, de otra tienda con el mismo comercio. */
            return new WP_REST_Response(['received' => true, 'matched' => false], 200);
        }

        if ($es_reembolso) {
            $uuid = (string) $orden->get_meta('_roki_transaction_id');
            if ($orden->get_payment_method() !== 'roki_connect' || $uuid === '' || $uuid !== ($pago['transaction_id'] ?? null)) {
                return new WP_REST_Response(['error' => 'transaction does not match'], 409);
            }
            try {
                Roki_Refunds::evento($orden, $pago, $evento_id);
            } catch (Exception $e) {
                Roki_Logger::log('refund left for reconciliation', ['order' => $orden->get_id(), 'error' => $e->getMessage()]);
                return new WP_REST_Response(['error' => 'retry reconciliation'], 503);
            }
        } else {
            self::aplicar($orden, $tipo, $pago);
            if ($evento_id !== '') {
                set_transient($visto, 1, DAY_IN_SECONDS * 3);
            }
        }

        return new WP_REST_Response(['received' => true], 200);
    }

    /** @param array<string,mixed> $pago */
    private static function buscar_orden(array $pago): ?WC_Order
    {
        /*
         * DE QUE SITIO ES ESTE PAGO.
         *
         * Un id de orden solo no alcanza. Dos WooCommerce sobre la misma cuenta de ROKI -una copia
         * de prueba, dos tiendas, o una migracion con la tienda vieja todavia conectada- reciben
         * cada uno las entregas del otro: van firmadas con el mismo secreto y la firma es valida.
         * Sin comprobar de quien es el pago, la orden 1042 de alla marcaba pagada la 1042 de aca.
         *
         * La comprobacion buena es `order_key`: es un token al azar por orden, no depende del
         * dominio y sobrevive a una mudanza del sitio. El prefijo de la referencia y `site` van
         * detras, para los pagos que no lo traigan.
         */
        $meta = $pago['metadata'] ?? null;
        if (is_array($meta) && !empty($meta['order_id'])) {
            $orden = wc_get_order((int) $meta['order_id']);
            if ($orden && self::es_de_esta_tienda($orden, $meta)) {
                return $orden;
            }
            if ($orden) {
                Roki_Logger::log('webhook from another store', ['order' => (int) $meta['order_id']]);
                return null;
            }
        }

        /* Por referencia externa. Ojo: en ROKI no es unica, por eso le pusimos un prefijo propio. */
        $ref = (string) ($pago['external_reference'] ?? '');
        if ($ref !== '' && preg_match('/^wc-([a-f0-9]{6})-(\d+)$/', $ref, $m)) {
            if (!hash_equals(substr(md5(home_url()), 0, 6), $m[1])) {
                Roki_Logger::log('webhook from another site', ['referencia' => $ref]);
                return null;
            }
            $orden = wc_get_order((int) $m[2]);
            if ($orden) {
                return $orden;
            }
        }
        return null;
    }

    /**
     * Que el pago sea de ESTA tienda y de ESA orden.
     *
     * @param array<string,mixed> $meta
     */
    private static function es_de_esta_tienda(WC_Order $orden, array $meta): bool
    {
        if (!empty($meta['order_key'])) {
            return hash_equals((string) $orden->get_order_key(), (string) $meta['order_key']);
        }
        if (!empty($meta['site'])) {
            return (string) $meta['site'] === home_url();
        }
        /* Sin ninguna de las dos no se puede saber de quien es. Se deja pasar por compatibilidad
           con pagos creados por versiones anteriores, que es de donde puede venir un pago sin
           metadata; los que crea esta version siempre traen las dos. */
        return true;
    }

    /** @param array<string,mixed> $pago */
    private static function aplicar(WC_Order $orden, string $tipo, array $pago): void
    {
        Roki_Logger::log('webhook applied', ['order' => $orden->get_id(), 'tipo' => $tipo]);

        switch ($tipo) {
            case 'payment.approved':
                self::marcar_pagada($orden, $pago, __('webhook', 'roki-connect-for-woocommerce'));
                break;

            case 'payment.failed':
                /* Solo si todavia no se pago: un fallido que llega tarde no puede tumbar un cobro. */
                if (!$orden->is_paid() && !$orden->has_status('refunded')) {
                    $orden->update_status('failed', __('ROKI reported that the payment failed.', 'roki-connect-for-woocommerce'));
                }
                break;

            case 'payment.expired':
                /* Llega con varios minutos de atraso, asi que llegar despues del pago es normal. */
                if (!$orden->is_paid() && !$orden->has_status('refunded')) {
                    $orden->update_status('cancelled', __('The ROKI payment link expired.', 'roki-connect-for-woocommerce'));
                }
                break;

            case 'payment.voided':
                $orden->add_order_note(__('The transaction was voided in ROKI.', 'roki-connect-for-woocommerce'));
                if ($orden->is_paid()) {
                    $orden->update_status('refunded', __('Voided in ROKI.', 'roki-connect-for-woocommerce'));
                }
                break;

            default:
                $orden->add_order_note(sprintf(
                    /* translators: %s: ROKI event type, kept in English as ROKI sends it */
                    __('ROKI event with no specific handling: %s', 'roki-connect-for-woocommerce'),
                    $tipo
                ));
        }
        $orden->save();
    }

    /**
     * Marca la orden pagada. Idempotente a proposito: la puede llamar el webhook, la pagina de
     * retorno y la conciliacion, y las tres pueden ocurrir para el mismo pago.
     *
     * @param array<string,mixed> $pago
     */
    public static function marcar_pagada(WC_Order $orden, array $pago, string $origen): void
    {
        if ($orden->is_paid() || $orden->has_status('refunded')) {
            return;
        }

        $uuid = (string) ($pago['transaction_id'] ?? '');
        if ($uuid !== '') {
            /* Se guarda apenas existe: es el unico identificador que sirve para anular o reembolsar. */
            $orden->update_meta_data('_roki_transaction_id', $uuid);
            $orden->set_transaction_id($uuid);
        }

        $problema = self::monto_no_cubre($orden, $pago);
        if ($problema !== '') {
            /*
             * El pago es real pero no alcanza para ESTA orden. Pasa cuando el comprador abre un
             * enlace, vuelve, cambia el carrito (WooCommerce reutiliza la misma orden pendiente) y
             * despues paga el enlace VIEJO: llega un webhook firmado, de esta tienda y de esta
             * orden, por el monto anterior. Antes se marcaba pagada igual. Ahora queda en espera
             * con la explicacion, para que el comercio decida (cobrar la diferencia o reembolsar).
             */
            if (!$orden->get_meta('_roki_monto_no_coincide')) {
                $orden->update_meta_data('_roki_monto_no_coincide', '1');
                $orden->update_status('on-hold', $problema);
            }
            $orden->save();
            Roki_Logger::log('payment does not cover the order', ['order' => $orden->get_id(), 'origen' => $origen]);
            return;
        }

        $cobrado = (float) ($pago['total'] ?? 0);
        if ($cobrado > 0 && abs($cobrado - (float) $orden->get_total()) > 0.01) {
            /* Pasa cuando la comision la paga el cliente: el total cobrado supera al de la orden. */
            $orden->add_order_note(sprintf(
                /* translators: 1: amount charged by ROKI, 2: order total */
                __('ROKI charged %1$s for an order of %2$s. The difference is the fee passed on to the customer.', 'roki-connect-for-woocommerce'),
                wc_price($cobrado),
                wc_price((float) $orden->get_total())
            ));
        }

        $orden->payment_complete($uuid !== '' ? $uuid : (string) ($pago['id'] ?? ''));
        $orden->add_order_note(sprintf(
            /* translators: %s: where the confirmation came from, for example "webhook" or "reconciliation" */
            __('Payment confirmed by ROKI (%s).', 'roki-connect-for-woocommerce'),
            $origen
        ));
        $orden->save();

        Roki_Logger::log('order paid', ['order' => $orden->get_id(), 'origen' => $origen]);
    }

    /**
     * Si lo que ROKI cobro no cubre la orden, el motivo (para la nota). Vacio si esta bien.
     *
     * Se compara `amount` -el monto pedido, sin la comision trasladada ni la propina- contra el
     * total de la orden; si no viene, `total`, que nunca es menor que `amount`. Una respuesta sin
     * ninguno de los dos (la confirmacion del modo embebido no siempre los trae) no se puede
     * comprobar y se deja pasar: ese cobro lo pidio este mismo servidor con el total de la orden.
     *
     * @param array<string,mixed> $pago
     */
    public static function monto_no_cubre(WC_Order $orden, array $pago): string
    {
        $moneda = strtoupper((string) $orden->get_currency());
        $codigo = strtoupper(trim((string) ($pago['currency_code'] ?? $pago['currency'] ?? '')));
        if ($codigo !== '') {
            $numerico = Roki_Gateway::monedas()[$moneda] ?? '';
            if ($codigo !== $moneda && $codigo !== $numerico) {
                return sprintf(
                    /* translators: 1: currency of the ROKI payment, 2: order currency */
                    __('ROKI confirmed a payment in %1$s, but the order is in %2$s. It was not marked as paid: check the charge in the ROKI portal.', 'roki-connect-for-woocommerce'),
                    $codigo,
                    $moneda
                );
            }
        }

        $base = null;
        foreach (['amount', 'total'] as $campo) {
            if (isset($pago[$campo]) && is_numeric($pago[$campo])) {
                $base = (float) $pago[$campo];
                break;
            }
        }
        if ($base === null || $base <= 0) {
            return '';
        }
        $total = (float) $orden->get_total();
        if ((int) round($base * 100) >= (int) round($total * 100)) {
            return '';
        }
        return sprintf(
            /* translators: 1: amount paid in ROKI, 2: order total */
            __('ROKI confirmed a payment of %1$s, but the order totals %2$s (the cart probably changed after the payment link was created). It was not marked as paid: charge the difference or refund the payment from the ROKI portal.', 'roki-connect-for-woocommerce'),
            wp_strip_all_tags(wc_price($base, ['currency' => $moneda])),
            wp_strip_all_tags(wc_price($total, ['currency' => $moneda]))
        );
    }
}
