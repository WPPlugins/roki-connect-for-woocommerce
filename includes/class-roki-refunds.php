<?php
/** Conciliación de reembolsos confirmados por ROKI para una transacción de la orden. */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Roki_Refunds
{
    public static function init(): void
    {
        add_filter('woocommerce_order_actions', [self::class, 'acciones'], 10, 2);
        add_action('woocommerce_order_action_roki_consultar_reembolso', [self::class, 'consultar']);
        add_action('woocommerce_create_refund', [self::class, 'identificar'], 10, 2);
    }

    public static function acciones(array $acciones, ?WC_Order $orden = null): array
    {
        if ($orden && $orden->get_payment_method() === 'roki_connect' && $orden->get_meta('_roki_transaction_id')) {
            $acciones['roki_consultar_reembolso'] = __('Check refund status in ROKI', 'roki-connect-for-woocommerce');
        }
        return $acciones;
    }

    public static function pendiente(WC_Order $orden, array $pago): WP_Error
    {
        $id = (int) ($pago['refund_request']['id'] ?? 0);
        if ($id <= 0) {
            return new WP_Error('roki_sin_solicitud', __('ROKI did not return the request ID. Check its status before sending it again.', 'roki-connect-for-woocommerce'));
        }

        $orden->update_meta_data('_roki_refund_request_id', $id);
        $orden->save_meta_data();
        $mensaje = __('Refund request sent to ROKI (pending approval)', 'roki-connect-for-woocommerce');
        $orden->add_order_note($mensaje . ' #' . $id);
        return new WP_Error('roki_reembolso_pendiente', sprintf(
            /* translators: 1: "Refund request sent to ROKI (pending approval)", 2: ROKI request number */
            __('%1$s. Request #%2$d. The refund will be recorded when ROKI applies it.', 'roki-connect-for-woocommerce'), $mensaje, $id
        ));
    }

    public static function consultar(WC_Order $orden): void
    {
        $uuid = (string) $orden->get_meta('_roki_transaction_id');
        if ($uuid === '' || $orden->get_payment_method() !== 'roki_connect') {
            return;
        }
        try {
            $gateway = WC()->payment_gateways()->payment_gateways()['roki_connect'] ?? null;
            $cliente = $gateway ? $gateway->client() : null;
            if (!$cliente || !method_exists($cliente, 'listRefundRequests')) {
                throw new RuntimeException(esc_html__('Update the ROKI plugins to check refund requests.', 'roki-connect-for-woocommerce'));
            }

            $lista = $cliente->listRefundRequests($uuid);
            if (!is_array($lista['data'] ?? null)) {
                throw new RuntimeException(esc_html__('ROKI returned an invalid list of requests.', 'roki-connect-for-woocommerce'));
            }
            // El listado identifica la transacción exacta. Un enlace de pago reutilizable
            // puede mostrar otra transacción y su acumulado no sirve para esta orden.
            try {
                $pago = Roki_Reconciler::pago_de_orden($cliente, $orden);
            } catch (RokiException $e) {
                // La respuesta de refund-requests sigue acreditando cada importe aplicado.
                $pago = null;
                Roki_Logger::log('could not read the refunded total', ['order' => $orden->get_id(), 'error' => $e->getMessage()]);
            }
            $acumulado = null;
            if (($pago['transaction_id'] ?? '') === $uuid && is_numeric($pago['refunded_amount'] ?? null)) {
                $acumulado = ($pago['status'] ?? '') === 'voided' ? 0.0 : (float) $pago['refunded_amount'];
            }
            self::sincronizar($orden, $uuid, $lista['data'], $acumulado);
        } catch (Exception $e) {
            /* translators: %s: error detail */
            $orden->add_order_note(sprintf(__('The refund could not be checked in ROKI. %s', 'roki-connect-for-woocommerce'), $e->getMessage()));
        }
    }

    /** El endpoint devuelve todas las solicitudes de esta transacción, de más nueva a más antigua. */
    public static function sincronizar(WC_Order $orden, string $uuid, array $solicitudes, ?float $acumulado): void
    {
        $aplicadoTotal = 0;
        foreach ($solicitudes as $solicitud) {
            if (empty($solicitud['id']) || ($solicitud['transaction_identifier'] ?? '') !== $uuid) {
                throw new RuntimeException(esc_html__('Request without the identifier of the order transaction.', 'roki-connect-for-woocommerce'));
            }
            if (($solicitud['status'] ?? '') === 'applied') {
                $aplicado = $solicitud['applied_amount'] ?? null;
                if (!is_numeric($aplicado) || $aplicado <= 0) {
                    throw new RuntimeException(esc_html__('The amount applied by ROKI is missing.', 'roki-connect-for-woocommerce'));
                }
                $aplicadoTotal += self::centavos((float) $aplicado);
            }
        }

        $tope = $acumulado === null ? $aplicadoTotal : self::centavos($acumulado);
        self::con_bloqueo($orden, function (WC_Order $orden) use ($solicitudes, $tope, $aplicadoTotal): void {
            // Diferencia correspondiente a reversos directos o anteriores a las solicitudes.
            $objetivo = max(0, $tope - $aplicadoTotal);
            if ($objetivo > 0) {
                self::registrar($orden, $objetivo, 'balance:' . $objetivo, __('Refund confirmed by ROKI.', 'roki-connect-for-woocommerce'));
            }
            $pendientes = [];
            foreach (array_reverse($solicitudes) as $solicitud) {
                $id = (int) $solicitud['id'];
                $estado = $solicitud['status'] ?? '';
                if ($estado === 'applied') {
                    $objetivo = min($tope, $objetivo + self::centavos((float) $solicitud['applied_amount']));
                    $clave = '_roki_refund_applied_' . $id;
                    if (!$orden->get_meta($clave) && $tope >= $aplicadoTotal) {
                        /* translators: %d: ROKI refund request number */
                        $nota = sprintf(__('ROKI refund request #%d applied.', 'roki-connect-for-woocommerce'), $id);
                        self::registrar($orden, $objetivo, 'request:' . $id, $nota);
                        $orden->add_order_note($nota);
                        $orden->update_meta_data($clave, 1);
                        $orden->save_meta_data();
                    }
                } elseif ($estado === 'rejected' && !$orden->get_meta('_roki_refund_rejected_' . $id)) {
                    $orden->add_order_note(sprintf(
                        /* translators: 1: ROKI refund request number, 2: rejection reason */
                        __('ROKI rejected refund request #%1$d. Reason: %2$s', 'roki-connect-for-woocommerce'),
                        $id, sanitize_text_field((string) ($solicitud['rejection_reason'] ?? ''))
                    ));
                    $orden->update_meta_data('_roki_refund_rejected_' . $id, 1);
                    $orden->save_meta_data();
                } elseif ($estado === 'pending') {
                    $pendientes[] = '#' . $id;
                }
            }
            // Un reverso directo posterior puede aumentar el saldo sin agregar una solicitud.
            self::registrar($orden, $tope, 'balance:' . $tope, __('Refund confirmed by ROKI.', 'roki-connect-for-woocommerce'));
            if ($pendientes) {
                /* translators: %s: comma-separated list of request numbers, for example #12, #15 */
                $orden->add_order_note(sprintf(__('Requests pending approval in ROKI: %s.', 'roki-connect-for-woocommerce'), implode(', ', $pendientes)));
            } elseif (!$solicitudes) {
                $orden->add_order_note(__('ROKI found no refund requests for this transaction.', 'roki-connect-for-woocommerce'));
            }
        });
    }

    public static function evento(WC_Order $orden, array $pago, string $evento): void
    {
        if (!$evento || !is_numeric($pago['refunded_amount'] ?? null) || (float) $pago['refunded_amount'] <= 0) {
            throw new RuntimeException(esc_html__('The refund event has no valid ID or cumulative amount.', 'roki-connect-for-woocommerce'));
        }
        self::con_bloqueo($orden, function (WC_Order $orden) use ($pago, $evento): void {
            $clave = '_roki_refund_event_' . md5($evento);
            if ($orden->get_meta($clave)) {
                return;
            }
            self::registrar($orden, self::centavos((float) $pago['refunded_amount']), 'event:' . $evento,
                sanitize_text_field((string) ($pago['refund_reason'] ?? __('Refund applied in ROKI.', 'roki-connect-for-woocommerce')))
            );
            $orden->update_meta_data($clave, 1);
            $orden->save_meta_data();
        });
    }

    private static function centavos(float $monto): int
    {
        return (int) round($monto * 100);
    }

    /** WooCommerce guarda la referencia en el propio reembolso antes de notificar a otros plugins. */
    public static function identificar(WC_Order_Refund $reembolso, array $args): void
    {
        if (isset($args['roki_refund_source'])) {
            $reembolso->update_meta_data('_roki_refund_source', $args['roki_refund_source']);
        }
    }

    private static function registrar(WC_Order $orden, int $objetivo, string $origen, string $motivo): void
    {
        $registrado = 0;
        foreach ($orden->get_refunds() as $reembolso) {
            $fuente = (string) $reembolso->get_meta('_roki_refund_source');
            if ($fuente === $origen) {
                return;
            }
            // Los reembolsos manuales también consumen el saldo reembolsable de la orden.
            $registrado += self::centavos((float) $reembolso->get_amount());
        }
        // La comisión trasladada al tarjetahabiente puede exceder el total de la orden.
        $faltante = min($objetivo, self::centavos((float) $orden->get_total())) - $registrado;
        if ($faltante <= 0) {
            return;
        }
        $reembolso = wc_create_refund([
            'order_id' => $orden->get_id(),
            'amount' => $faltante / 100,
            'reason' => $motivo,
            'refund_payment' => false,
            'roki_refund_source' => $origen,
        ]);
        if (is_wp_error($reembolso)) {
            throw new RuntimeException(esc_html($reembolso->get_error_message()));
        }
    }

    /** Webhooks y consultas simultáneas comparten el mismo candado, liberado al cerrar la conexión. */
    private static function con_bloqueo(WC_Order $orden, callable $accion): void
    {
        global $wpdb;
        $candado = 'roki_refund_' . md5($wpdb->prefix . ':' . DB_NAME . ':' . $orden->get_id());
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- candado de MySQL, no una consulta de datos: no hay API de WordPress ni nada que cachear.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $candado)) !== 1) {
            throw new RuntimeException(esc_html__('Another refund update is in progress. Please check again.', 'roki-connect-for-woocommerce'));
        }
        try {
            $actual = wc_get_order($orden->get_id());
            $actual->read_meta_data(true);
            $accion($actual);
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- libera el candado tomado arriba.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $candado));
        }
    }
}
