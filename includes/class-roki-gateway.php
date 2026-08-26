<?php
/**
 * La pasarela.
 *
 * Modo 1 de ROKI Connect: se crea el pago con el total del carrito y se manda al cliente al
 * checkout alojado. Tres decisiones que vienen de como se comporta este API de verdad:
 *
 *  - El monto va en unidades decimales, no en centavos. WooCommerce ya trabaja asi, pero quien
 *    viene de Stripe convierte por costumbre y cobra cien veces de mas.
 *  - Volver del checkout NO es prueba de pago. La orden solo se marca pagada desde el webhook o
 *    desde la conciliacion; la pagina de retorno se limita a informar.
 *  - Anular y reembolsar van contra el `transaction_id` (UUID), nunca contra el `id` numerico.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Roki_Gateway extends WC_Payment_Gateway
{
    public function __construct()
    {
        $this->id                 = 'roki_connect';
        $this->method_title       = __('ROKI Connect', 'roki-connect-for-woocommerce');
        $this->method_description = __('Cobra con tarjeta de credito y debito a traves de ROKI, con el checkout alojado de ROKI o con los campos de tarjeta dentro de tu propia tienda.', 'roki-connect-for-woocommerce');
        $this->supports           = ['products', 'refunds'];

        $this->init_form_fields();
        $this->init_settings();

        /* Con los campos embebidos el checkout clasico tiene que dibujar algo; con la redireccion
           no hay nada que capturar y WooCommerce no debe reservar espacio. */
        $this->has_fields = $this->es_embebido();

        $this->title       = $this->get_option('title', __('Tarjeta de credito o debito', 'roki-connect-for-woocommerce'));
        $this->description = $this->descripcion_para_el_modo();
        $this->enabled     = $this->get_option('enabled', 'no');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_receipt_' . $this->id, [$this, 'receipt_page']);
        add_action('woocommerce_thankyou_' . $this->id, [$this, 'thankyou_page']);
        add_action('wp_enqueue_scripts', [$this, 'encolar_scripts']);
    }

    // ------------------------------------------------------------------ configuracion

    public function init_form_fields(): void
    {
        $webhook = rest_url('roki/v1/webhook');

        $this->form_fields = [
            'enabled' => [
                'title'   => __('Activar', 'roki-connect-for-woocommerce'),
                'type'    => 'checkbox',
                'label'   => __('Aceptar pagos con ROKI Connect', 'roki-connect-for-woocommerce'),
                'default' => 'no',
            ],
            'title' => [
                'title'       => __('Titulo', 'roki-connect-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Lo que ve el cliente al elegir como pagar.', 'roki-connect-for-woocommerce'),
                'default'     => __('Tarjeta de credito o debito', 'roki-connect-for-woocommerce'),
                'desc_tip'    => true,
            ],
            'description' => [
                'title'   => __('Descripcion', 'roki-connect-for-woocommerce'),
                'type'    => 'textarea',
                'default' => __('Vas a completar el pago en una pagina segura de ROKI.', 'roki-connect-for-woocommerce'),
            ],
            'modo' => [
                'title'       => __('Como cobra', 'roki-connect-for-woocommerce'),
                'type'        => 'select',
                'options'     => [
                    'redireccion' => __('Checkout de ROKI (el cliente sale de tu tienda)', 'roki-connect-for-woocommerce'),
                    'embebido'    => __('Campos de tarjeta en tu tienda', 'roki-connect-for-woocommerce'),
                ],
                'default'     => 'redireccion',
                'description' => sprintf(
                    /* translators: %s: la URL de la tienda */
                    __('Con <b>campos en tu tienda</b> el cliente no se va: ROKI dibuja los campos de tarjeta dentro de un iframe seguro y el numero nunca pasa por tu servidor. Requiere la llave publicable y que tu tienda sea HTTPS (la tuya es <code>%s</code>). Proba un cobro con una llave sk_test_ antes de activarlo para tus clientes.', 'roki-connect-for-woocommerce'),
                    esc_html(home_url())
                ),
            ],
            'environment' => [
                'title'       => __('Entorno', 'roki-connect-for-woocommerce'),
                'type'        => 'select',
                'options'     => [
                    'sandbox'    => __('Sandbox (pruebas)', 'roki-connect-for-woocommerce'),
                    'production' => __('Produccion (cobros reales)', 'roki-connect-for-woocommerce'),
                ],
                'default'     => 'sandbox',
                'description' => __('El entorno lo decide la llave que uses: sk_test_ es sandbox y sk_live_ es produccion. Esta opcion solo define cual de las dos llaves guardadas se usa.', 'roki-connect-for-woocommerce'),
            ],
            'test_secret_key' => [
                'title'       => __('Llave secreta de sandbox', 'roki-connect-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Empieza con sk_test_. Se toma de la pestaña Integracion API del portal.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],
            'live_secret_key' => [
                'title'       => __('Llave secreta de produccion', 'roki-connect-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Empieza con sk_live_. Nunca la publiques ni la pongas en el frontend.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],
            'test_publishable_key' => [
                'title'       => __('Llave publicable de sandbox', 'roki-connect-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Empieza con pk_test_. Solo hace falta con los campos en tu tienda. Va en el navegador a proposito: no sirve para cobrar por si sola.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],
            'live_publishable_key' => [
                'title'       => __('Llave publicable de produccion', 'roki-connect-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Empieza con pk_live_. Solo hace falta con los campos en tu tienda.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],
            'webhook_secret' => [
                'title'       => __('Secreto de firma del webhook', 'roki-connect-for-woocommerce'),
                'type'        => 'password',
                'description' => sprintf(
                    /* translators: %s: la URL del webhook de esta tienda */
                    __('Registra esta URL en el portal, en la pestaña Webhooks, y pega aca el secreto que te muestre:<br><code>%s</code>', 'roki-connect-for-woocommerce'),
                    esc_html($webhook)
                ),
                'default'     => '',
            ],
            'service_fee' => [
                'title'       => __('Comision al cliente', 'roki-connect-for-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Que el cliente cubra la comision de procesamiento', 'roki-connect-for-woocommerce'),
                'description' => __('ROKI recalcula el total hacia atras para que a tu tienda le quede el monto de la orden. El cliente ve un total mayor en la pagina de ROKI que el de tu carrito.', 'roki-connect-for-woocommerce'),
                'default'     => 'no',
            ],
            'expiry_minutes' => [
                'title'       => __('Minutos hasta que vence el enlace', 'roki-connect-for-woocommerce'),
                'type'        => 'number',
                'default'     => '60',
                'description' => __('Pasado ese tiempo el enlace deja de servir y la orden se cancela sola.', 'roki-connect-for-woocommerce'),
            ],
            'debug' => [
                'title'       => __('Registro', 'roki-connect-for-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Guardar un registro tecnico', 'roki-connect-for-woocommerce'),
                'description' => __('En WooCommerce > Estado > Registros. Nunca guarda llaves ni datos de tarjeta.', 'roki-connect-for-woocommerce'),
                'default'     => 'no',
            ],
        ];
    }

    /** La llave que corresponde al entorno elegido. */
    public function secret_key(): string
    {
        return $this->get_option('environment') === 'production'
            ? trim((string) $this->get_option('live_secret_key'))
            : trim((string) $this->get_option('test_secret_key'));
    }

    /** El texto por defecto de cada modo. Se comparan para saber si el comercio lo personalizo. */
    private function descripcion_por_defecto(string $modo): string
    {
        return $modo === 'embebido'
            ? __('Pagas con tarjeta sin salir de la tienda.', 'roki-connect-for-woocommerce')
            : __('Vas a completar el pago en una pagina segura de ROKI.', 'roki-connect-for-woocommerce');
    }

    /**
     * La descripcion que ve el cliente, acorde al modo.
     *
     * Si el comercio la escribio el, se respeta tal cual. Pero si nunca la toco, la que quedo
     * guardada es la del modo anterior - y "vas a completar el pago en una pagina segura de ROKI"
     * es directamente falso cuando los campos estan en su propia tienda.
     */
    private function descripcion_para_el_modo(): string
    {
        $guardada = trim((string) $this->get_option('description', ''));
        $modo     = $this->get_option('modo', 'redireccion') === 'embebido' ? 'embebido' : 'redireccion';
        $otro     = $modo === 'embebido' ? 'redireccion' : 'embebido';

        if ($guardada === '' || $guardada === $this->descripcion_por_defecto($otro)) {
            return $this->descripcion_por_defecto($modo);
        }
        return $guardada;
    }

    /** La llave publicable del entorno elegido. Solo se usa en el modo embebido. */
    public function publishable_key(): string
    {
        return $this->get_option('environment') === 'production'
            ? trim((string) $this->get_option('live_publishable_key'))
            : trim((string) $this->get_option('test_publishable_key'));
    }

    /**
     * Si el cobro va con los campos dentro de la tienda.
     *
     * Se exigen las tres condiciones y no solo la opcion elegida: sin llave publicable el iframe
     * no monta, y sin HTTPS el propio API rechaza la peticion - valida las URLs de retorno ANTES
     * que el token, asi que una tienda en http falla siempre, con un mensaje que encima habla de
     * una excepcion para desarrollo local que no existe. Mejor no ofrecer el modo que ofrecer uno
     * que no puede funcionar.
     */
    public function es_embebido(): bool
    {
        return $this->get_option('modo', 'redireccion') === 'embebido'
            && $this->publishable_key() !== ''
            && $this->tienda_es_https();
    }

    /** La tienda se sirve por HTTPS, que es lo que exigen las URLs de retorno del modo embebido. */
    public function tienda_es_https(): bool
    {
        return wp_parse_url(home_url(), PHP_URL_SCHEME) === 'https';
    }

    /** Por que el modo embebido no esta disponible, para decirlo en la pantalla de ajustes. */
    public function motivo_sin_embebido(): string
    {
        if ($this->get_option('modo', 'redireccion') !== 'embebido') {
            return '';
        }
        if ($this->publishable_key() === '') {
            return __('Falta la llave publicable (pk_) del entorno elegido, asi que se cobra con el checkout de ROKI.', 'roki-connect-for-woocommerce');
        }
        if (!$this->tienda_es_https()) {
            return __('Tu tienda no se sirve por HTTPS. ROKI exige que las URLs de retorno sean HTTPS, asi que se cobra con el checkout de ROKI hasta que instales un certificado.', 'roki-connect-for-woocommerce');
        }
        return '';
    }

    public function client(): RokiConnect
    {
        return new RokiConnect($this->secret_key(), 'https://aura.roki.systems/api/connect/v1', 30, true, 'es');
    }

    /** No se puede ofrecer la pasarela sin llave: seria un boton que falla al apretarlo. */
    public function is_available(): bool
    {
        if ('yes' !== $this->enabled) {
            return false;
        }
        if ($this->secret_key() === '') {
            return false;
        }
        return parent::is_available();
    }

    // ------------------------------------------------------------------ campos en el checkout clasico

    /**
     * Lo que ve el cliente en el checkout clasico cuando elige ROKI.
     *
     * Con la redireccion es solo la descripcion. Con los campos embebidos, el contenedor donde el
     * SDK monta su iframe y el campo oculto donde deja el token de un solo uso. El numero de
     * tarjeta nunca entra a este DOM: vive dentro del iframe de ROKI.
     */
    public function payment_fields(): void
    {
        $texto = trim((string) $this->description);
        if ($texto !== '') {
            echo '<p>' . esc_html($texto) . '</p>';
        }
        if (!$this->es_embebido()) {
            return;
        }
        echo '<div class="roki-embebido">'
            . '<div id="roki-campos-tarjeta"></div>'
            . '<input type="hidden" name="roki_payment_token" id="roki_payment_token" value="">'
            . '</div>';
    }

    /** El SDK de ROKI y nuestro puente, solo en el checkout y solo si el modo lo necesita. */
    public function encolar_scripts(): void
    {
        if (!$this->es_embebido() || !function_exists('is_checkout') || !is_checkout()) {
            return;
        }
        /* La version que se le cuelga al SDK de ROKI es la NUESTRA a proposito. El archivo es de
           ROKI y se sirve desde una ruta fija, asi que si lo cambian en su servidor un navegador
           con la copia cacheada sigue con la vieja. Colgandole ROKI_CONNECT_VERSION, actualizar
           este plugin obliga a volver a bajarlo: es la unica forma que tenemos de que una version
           nuestra que necesita un SDK nuevo no corra contra uno viejo guardado en el navegador. */
        wp_enqueue_script(
            'roki-sdk',
            'https://aura.roki.systems/connect/components/v1/roki.js',
            [],
            ROKI_CONNECT_VERSION,
            true
        );
        wp_enqueue_script(
            'roki-embebido',
            ROKI_CONNECT_URL . 'assets/js/embebido.js',
            ['jquery', 'roki-sdk'],
            ROKI_CONNECT_VERSION,
            true
        );
        wp_localize_script('roki-embebido', 'rokiEmbebido', $this->datos_para_el_navegador());
    }

    /**
     * Lo unico que el navegador necesita saber. La llave publicable va aca a proposito: esta hecha
     * para el frontend y no sirve para cobrar. La secreta NUNCA sale del servidor.
     *
     * @return array<string,mixed>
     */
    public function datos_para_el_navegador(): array
    {
        return [
            'publishableKey' => $this->publishable_key(),
            'locale'         => 'es',
            'gateway'        => $this->id,
            'textos'         => [
                'incompleto' => __('Completa los datos de la tarjeta.', 'roki-connect-for-woocommerce'),
                'rechazado'  => __('La tarjeta fue rechazada. Proba con otra.', 'roki-connect-for-woocommerce'),
                'error'      => __('No pudimos procesar la tarjeta. Intenta de nuevo.', 'roki-connect-for-woocommerce'),
            ],
        ];
    }

    // ------------------------------------------------------------------ cobro

    /**
     * @param int $order_id
     * @return array<string,string>
     */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return ['result' => 'failure'];
        }

        if ($this->es_embebido()) {
            return $this->cobrar_embebido($order);
        }

        $minutos = max(5, (int) $this->get_option('expiry_minutes', '60'));
        $vence   = new DateTimeImmutable('now', new DateTimeZone('America/Tegucigalpa'));
        $vence   = $vence->modify("+{$minutos} minutes");

        /*
         * external_reference NO es unico en ROKI: dos ordenes distintas podrian compartirlo si uno
         * manda solo el numero. Se le agrega el prefijo del sitio y el id, para que la conciliacion
         * no sea ambigua.
         */
        $referencia = sprintf('wc-%s-%d', substr(md5(home_url()), 0, 6), $order->get_id());

        $cuerpo = [
            'amount'             => (float) $order->get_total(),   // unidades decimales, NUNCA centavos
            'external_reference' => $referencia,
            'name'               => sprintf(
                /* translators: %s: numero de la orden */
                __('Orden %s', 'roki-connect-for-woocommerce'),
                $order->get_order_number()
            ),
            'expires_at'         => $vence->format('Y-m-d H:i:s'),
            'success_url'        => $this->get_return_url($order),
            'cancel_url'         => $order->get_cancel_order_url_raw(),
            'metadata'           => [
                'order_id'   => (string) $order->get_id(),
                'order_key'  => $order->get_order_key(),
                'site'       => home_url(),
            ],
        ];

        if ('yes' === $this->get_option('service_fee')) {
            $cuerpo['service_fee_enabled'] = true;
        }

        /* El prefill del cliente. ROKI lo devuelve tal cual, asi que sirve para confirmar que se aplico. */
        $cliente = array_filter([
            'name'  => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'email' => $order->get_billing_email(),
            'phone' => $order->get_billing_phone(),
        ]);
        if ($cliente) {
            $cuerpo['customer'] = $cliente;
        }

        try {
            /* La clave de idempotencia sale del CONTENIDO, no solo del id: si el cliente cambia el
               carrito y reintenta, tiene que ser un pago nuevo y no el anterior. */
            $idem = 'wc-' . substr(hash('sha256', $referencia . '|' . $order->get_total() . '|' . $order->get_currency()), 0, 40);

            $pago = $this->client()->createPayment($cuerpo, $idem);

            Roki_Logger::log('pago creado', [
                'order' => $order->get_id(),
                'roki_id' => $pago['id'] ?? null,
                'total_wc' => $order->get_total(),
                'total_roki' => $pago['total'] ?? null,
            ]);

            /*
             * Se comprueba lo que ROKI devolvio contra lo que se pidio. Este API acepta campos que
             * no existe y responde 201 igual, asi que un 201 no prueba que la configuracion se
             * haya aplicado: el eco si.
             */
            if ('yes' === $this->get_option('service_fee') && (float) ($pago['service_fee_amount'] ?? 0) <= 0) {
                Roki_Logger::log('aviso: se pidio comision al cliente y ROKI devolvio service_fee_amount en cero', [
                    'order' => $order->get_id(),
                ]);
            }

            $order->update_meta_data('_roki_payment_id', (string) ($pago['id'] ?? ''));
            $order->update_meta_data('_roki_external_reference', $referencia);
            $order->update_meta_data('_roki_environment', $this->get_option('environment'));
            $order->update_meta_data('_roki_total_charged', (string) ($pago['total'] ?? ''));
            $order->update_status('pending', __('Enlace de pago de ROKI creado. Esperando la confirmacion.', 'roki-connect-for-woocommerce'));
            $order->save();

            if (empty($pago['checkout_url'])) {
                throw new RokiException('ROKI no devolvio checkout_url');
            }

            return [
                'result'   => 'success',
                'redirect' => $pago['checkout_url'],
            ];
        } catch (RokiException $e) {
            Roki_Logger::log('fallo al crear el pago', ['order' => $order->get_id(), 'error' => $e->getMessage()]);
            wc_add_notice(
                __('No pudimos iniciar el pago con ROKI. Intenta de nuevo o elegi otro metodo.', 'roki-connect-for-woocommerce'),
                'error'
            );
            $order->add_order_note(sprintf(
                /* translators: %s: mensaje de error de ROKI */
                __('ROKI rechazo la creacion del pago: %s', 'roki-connect-for-woocommerce'),
                $e->getMessage()
            ));
            return ['result' => 'failure'];
        }
    }

    /**
     * Cobro con los campos embebidos: se confirma el token contra ROKI desde el servidor.
     *
     * Tres cosas de este endpoint estan puestas a proposito y no hay que "simplificarlas":
     *
     *  1. La respuesta buena puede ser 202, no 200. Un `if ($status !== 200) fallar()` rechaza un
     *     pago que solo esta esperando la autenticacion, y el cliente puede completarla igual: la
     *     orden queda fallida mientras la plata se mueve.
     *  2. Trae `error_code` y `error_message` AUNQUE no haya fallado nada. Se ramifica por
     *     `status` - approved / declined / pending -, nunca por la presencia de error_code.
     *  3. La `authentication_url` viene firmada y vence (se observaron 15 minutos). Se manda al
     *     cliente ahi de inmediato y con una redireccion de pagina completa: en un iframe oculto
     *     el desafio no se puede completar y el pago nunca avanza.
     *
     * @param WC_Order $order
     * @return array<string,string>
     */
    private function cobrar_embebido(WC_Order $order): array
    {
        /*
         * El nonce de este formulario YA se verifico, y no aca.
         *
         * process_payment() no es un endpoint: solo lo llama WooCommerce. En el checkout clasico
         * lo hace WC_Checkout::process_checkout(), que antes comprueba
         * 'woocommerce-process_checkout' y corta si no valida; en el checkout por bloques lo hace
         * la Store API, que exige su propio nonce. Poner otro nonce aca no agrega ninguna
         * comprobacion: agrega un campo mas que el checkout por bloques no enviaria nunca, y con
         * eso se cae el cobro embebido entero.
         *
         * Y el token en si no es una credencial: es de un solo uso, lo emite el iframe de ROKI y
         * se confirma contra ROKI con la llave secreta. Uno inventado no cobra nada, devuelve un
         * fallo del /confirm.
         */
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce ya verifico el nonce del checkout antes de llamar a process_payment(); ver el comentario de arriba.
        $token = isset($_POST['roki_payment_token']) ? sanitize_text_field(wp_unslash((string) $_POST['roki_payment_token'])) : '';

        if ($token === '') {
            wc_add_notice(__('No recibimos los datos de la tarjeta. Volve a completarlos.', 'roki-connect-for-woocommerce'), 'error');
            return ['result' => 'failure'];
        }

        $referencia = sprintf('wc-%s-%d', substr(md5(home_url()), 0, 6), $order->get_id());
        $vuelta     = $this->get_return_url($order);

        $cuerpo = [
            'amount'               => (float) $order->get_total(),
            'currency_code'        => $order->get_currency(),
            'external_reference'   => $referencia,
            'payment_token'        => $token,
            'publishable_key'      => $this->publishable_key(),
            /* Solo se usan si el banco pide el desafio, pero el API las valida siempre y antes
               que el token: si estan mal, el error habla de la URL y no de la tarjeta. */
            'success_redirect_url' => $vuelta,
            'failed_redirect_url'  => $order->get_cancel_order_url_raw(),
        ];

        $respuesta = wp_remote_post('https://aura.roki.systems/api/connect/embed/confirm', [
            'timeout' => 45,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->secret_key(),
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
            'body'    => wp_json_encode($cuerpo),
        ]);

        if (is_wp_error($respuesta)) {
            /* Un tiempo de espera agotado NO es un pago fallido: puede haberse cobrado. Se deja
               la orden pendiente para que el webhook o la conciliacion decidan. */
            Roki_Logger::log('confirm sin respuesta', ['order' => $order->get_id(), 'error' => $respuesta->get_error_message()]);
            $order->update_status('pending', __('ROKI no respondio a tiempo al confirmar la tarjeta. Esperando el webhook.', 'roki-connect-for-woocommerce'));
            wc_add_notice(__('Estamos confirmando tu pago. Si ya se te cobro, vas a recibir el correo en unos minutos.', 'roki-connect-for-woocommerce'), 'notice');
            return ['result' => 'failure'];
        }

        $codigo = (int) wp_remote_retrieve_response_code($respuesta);
        $datos  = json_decode((string) wp_remote_retrieve_body($respuesta), true);
        $datos  = is_array($datos) ? $datos : [];
        $estado = (string) ($datos['status'] ?? '');

        Roki_Logger::log('confirm', [
            'order'  => $order->get_id(),
            'http'   => $codigo,
            'status' => $estado,
            /* El detalle financiero de una aprobacion es comercialmente sensible: no se registra. */
        ]);

        $uuid = (string) ($datos['transaction_id'] ?? '');
        if ($uuid !== '') {
            $order->update_meta_data('_roki_transaction_id', $uuid);
        }
        $order->update_meta_data('_roki_external_reference', $referencia);
        $order->update_meta_data('_roki_environment', (string) $this->get_option('environment'));
        $order->update_meta_data('_roki_modo', 'embebido');
        $order->save();

        if ($estado === 'approved') {
            Roki_Webhook::marcar_pagada($order, $datos, 'confirmacion de los campos embebidos');
            WC()->cart->empty_cart();
            return ['result' => 'success', 'redirect' => $vuelta];
        }

        if ($estado === 'pending') {
            $desafio = (string) ($datos['authentication_url'] ?? '');
            if ($desafio === '') {
                /* Pendiente sin a donde mandarlo: no es un fallo, lo resuelve el webhook. */
                $order->update_status('pending', __('El banco esta autenticando el pago. Esperando la confirmacion.', 'roki-connect-for-woocommerce'));
                WC()->cart->empty_cart();
                return ['result' => 'success', 'redirect' => $vuelta];
            }
            $order->update_status('pending', __('El banco pidio autenticar la tarjeta. Se envio al cliente a completarla.', 'roki-connect-for-woocommerce'));
            WC()->cart->empty_cart();
            /* Pagina completa, nunca un iframe: en un iframe oculto el desafio no se completa. */
            return ['result' => 'success', 'redirect' => $desafio];
        }

        if ($estado === 'declined') {
            /* El procesador manda sus propios campos, capitalizados como el los manda. Se ramifica
               por el codigo, no por el texto, que cambia y viene traducido. */
            $codigoRechazo = '';
            if (isset($datos['Errors'][0]['Code'])) {
                $codigoRechazo = (string) $datos['Errors'][0]['Code'];
            }
            Roki_Logger::log('tarjeta rechazada', [
                'order' => $order->get_id(),
                'iso'   => (string) ($datos['IsoResponseCode'] ?? ''),
                'code'  => $codigoRechazo,
            ]);
            $order->add_order_note(sprintf(
                /* translators: 1: codigo ISO del procesador, 2: codigo de error */
                __('ROKI rechazo la tarjeta (ISO %1$s, codigo %2$s).', 'roki-connect-for-woocommerce'),
                (string) ($datos['IsoResponseCode'] ?? '-'),
                $codigoRechazo !== '' ? $codigoRechazo : '-'
            ));
            wc_add_notice(__('La tarjeta fue rechazada. Proba con otra.', 'roki-connect-for-woocommerce'), 'error');
            return ['result' => 'failure'];
        }

        /* Cualquier otra cosa: se dice lo que paso sin inventar un diagnostico. */
        Roki_Logger::log('confirm con respuesta inesperada', [
            'order' => $order->get_id(), 'http' => $codigo, 'body' => substr((string) wp_remote_retrieve_body($respuesta), 0, 300),
        ]);
        $order->add_order_note(sprintf(
            /* translators: %d: codigo HTTP devuelto por ROKI */
            __('ROKI devolvio una respuesta que este plugin no reconoce (HTTP %d).', 'roki-connect-for-woocommerce'),
            $codigo
        ));
        wc_add_notice(__('No pudimos procesar la tarjeta. Intenta de nuevo o elegi otro metodo.', 'roki-connect-for-woocommerce'), 'error');
        return ['result' => 'failure'];
    }

    // ------------------------------------------------------------------ retorno

    public function receipt_page($order_id): void
    {
        $order = wc_get_order($order_id);
        if ($order) {
            echo '<p>' . esc_html__('Te estamos enviando a la pagina de pago de ROKI...', 'roki-connect-for-woocommerce') . '</p>';
        }
    }

    /**
     * La pagina de gracias. Deliberadamente NO marca la orden como pagada: volver de ROKI
     * significa que el navegador volvio, no que el dinero se movio. Se consulta el estado para
     * informar, y quien decide es el webhook.
     */
    public function thankyou_page($order_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order || $order->is_paid()) {
            return;
        }

        /* Se resuelve igual que en la conciliacion: en el modo embebido no hay id numerico, y
           pedirlo aca dejaba a esas ordenes sin ninguna de las dos redes de seguridad. */
        if (!$order->get_meta('_roki_payment_id') && !$order->get_meta('_roki_external_reference')) {
            return;
        }

        try {
            $pago = Roki_Reconciler::pago_de_orden($this->client(), $order);
            if ($pago === null) {
                return;
            }
            if (($pago['status'] ?? '') === 'paid') {
                Roki_Webhook::marcar_pagada($order, $pago, 'consulta al volver del checkout');
                return;
            }
            echo '<p>' . esc_html__('Tu pago se esta confirmando. Vas a recibir un correo apenas se acredite.', 'roki-connect-for-woocommerce') . '</p>';
        } catch (RokiException $e) {
            Roki_Logger::log('no se pudo consultar al volver', ['order' => $order->get_id(), 'error' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------------ reversos

    /**
     * Reembolso desde el panel de WooCommerce.
     *
     * Se intenta anular primero, que es lo correcto mientras la transaccion no haya liquidado:
     * una anulacion no llega al estado de cuenta del cliente. Si ya no se puede anular, se
     * reembolsa. Los dos van contra el transaction_id (UUID), no contra el id numerico.
     *
     * @param int        $order_id
     * @param float|null $amount
     * @param string     $reason
     * @return bool|WP_Error
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return new WP_Error('roki_sin_orden', __('No existe la orden.', 'roki-connect-for-woocommerce'));
        }

        $uuid = (string) $order->get_meta('_roki_transaction_id');
        if ($uuid === '') {
            return new WP_Error(
                'roki_sin_transaccion',
                __('Esta orden no tiene transaccion de ROKI. Solo se pueden revertir pagos ya acreditados.', 'roki-connect-for-woocommerce')
            );
        }

        $total   = (float) $order->get_total();
        $monto   = $amount === null ? $total : (float) $amount;
        $parcial = $monto + 0.0001 < $total;
        $cliente = $this->client();
        $motivo  = $reason !== '' ? $reason : __('Reembolso desde WooCommerce', 'roki-connect-for-woocommerce');

        /* Una anulacion es siempre por el total: para un reverso parcial corresponde reembolso. */
        if (!$parcial) {
            try {
                $cliente->voidTransaction($uuid, ['reason' => $motivo]);
                $order->add_order_note(__('Transaccion anulada en ROKI. La anulacion no aparece en el estado de cuenta del cliente.', 'roki-connect-for-woocommerce'));
                Roki_Logger::log('anulada', ['order' => $order->get_id()]);
                return true;
            } catch (RokiException $e) {
                Roki_Logger::log('no se pudo anular, se intenta reembolso', [
                    'order' => $order->get_id(), 'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            /* refund EXIGE amount: sin cuerpo devuelve 422 siempre. */
            $cliente->refundTransaction($uuid, ['amount' => round($monto, 2), 'reason' => $motivo]);
            $order->add_order_note(sprintf(
                /* translators: %s: monto reembolsado */
                __('Reembolsado %s en ROKI.', 'roki-connect-for-woocommerce'),
                wc_price($monto)
            ));
            Roki_Logger::log('reembolsada', ['order' => $order->get_id(), 'monto' => $monto]);
            return true;
        } catch (RokiException $e) {
            Roki_Logger::log('fallo el reembolso', ['order' => $order->get_id(), 'error' => $e->getMessage()]);
            return new WP_Error('roki_reverso', $e->getMessage());
        }
    }
}
