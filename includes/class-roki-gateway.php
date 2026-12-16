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
        $this->method_description = __('Accept credit and debit cards through ROKI, with the ROKI hosted checkout or with card fields inside your own store. Complete the four steps below.', 'roki-connect-for-woocommerce');
        $this->supports           = ['products', 'refunds'];
        /* El logo junto al medio de pago tambien en el checkout clasico (70x26, ya recortado). */
        $this->icon               = ROKI_CONNECT_URL . 'assets/img/roki-pago.png';

        $this->init_form_fields();
        $this->init_settings();

        /* Con los campos embebidos el checkout clasico tiene que dibujar algo; con la redireccion
           no hay nada que capturar y WooCommerce no debe reservar espacio. */
        $this->has_fields = $this->es_embebido();

        $titulo = trim((string) $this->get_option('title', ''));
        /* Los titulos por defecto de versiones anteriores no los escribio el comercio: el de antes
           de 1.2.0 (sin tildes) y el de 1.2.0, cuando el texto fuente era espanol. Se cambian por el
           actual, que ya sale en el idioma de la tienda. */
        if ($titulo === '' || in_array($titulo, self::TITULOS_VIEJOS, true)) {
            $titulo = __('Credit or debit card', 'roki-connect-for-woocommerce');
        }
        $this->title       = $titulo;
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

        /*
         * Los campos van agrupados en los pasos en que el comercio los llena, con un titulo por
         * paso. Antes eran once campos seguidos, y el webhook -sin el cual ninguna orden se marca
         * pagada sola- quedaba en el medio, despues de las llaves publicables que la mayoria ni
         * usa. Las CLAVES de las opciones no cambian: una tienda que actualiza conserva todo.
         */
        $this->form_fields = [
            'paso_cuenta' => [
                'title'       => __('Step 1. Connect your ROKI account', 'roki-connect-for-woocommerce'),
                'type'        => 'title',
                'description' => __('Your keys are in the ROKI portal, in the API Integration tab. Start in sandbox: with the sk_test_ key you can test the whole flow without moving money.', 'roki-connect-for-woocommerce'),
            ],
            'environment' => [
                'title'       => __('Environment', 'roki-connect-for-woocommerce'),
                'type'        => 'select',
                'options'     => [
                    'sandbox'    => __('Sandbox (testing, no real charges)', 'roki-connect-for-woocommerce'),
                    'production' => __('Production (real charges)', 'roki-connect-for-woocommerce'),
                ],
                'default'     => 'sandbox',
                'description' => __('Chooses which of the two saved keys is used. sk_test_ is sandbox and sk_live_ is production.', 'roki-connect-for-woocommerce'),
            ],
            'test_secret_key' => [
                'title'       => __('Sandbox secret key', 'roki-connect-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Starts with sk_test_.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],
            'live_secret_key' => [
                'title'       => __('Production secret key', 'roki-connect-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Starts with sk_live_. It is stored only on your server and is never sent to the browser.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],

            'paso_webhook' => [
                'title'       => __('Step 2. Payment notifications (webhook)', 'roki-connect-for-woocommerce'),
                'type'        => 'title',
                'description' => sprintf(
                    /* translators: %s: webhook URL of this store */
                    __('This is how ROKI tells your store that a payment was approved, so the order is marked as paid on its own. In the ROKI portal, Webhooks tab, register this address and paste here the signing secret it shows you:<br><code class="roki-webhook-url">%s</code>', 'roki-connect-for-woocommerce'),
                    esc_html($webhook)
                ),
            ],
            'webhook_secret' => [
                'title'       => __('Webhook signing secret', 'roki-connect-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Without this secret, notifications are rejected and orders are only confirmed by the automatic check every five minutes.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],

            'paso_cobro' => [
                'title'       => __('Step 3. How you charge and what the customer sees', 'roki-connect-for-woocommerce'),
                'type'        => 'title',
            ],
            'enabled' => [
                'title'   => __('Enable', 'roki-connect-for-woocommerce'),
                'type'    => 'checkbox',
                'label'   => __('Offer ROKI card payments at checkout', 'roki-connect-for-woocommerce'),
                'default' => 'no',
            ],
            'modo' => [
                'title'       => __('How to charge', 'roki-connect-for-woocommerce'),
                'type'        => 'select',
                'options'     => [
                    'redireccion' => __('ROKI checkout (the customer leaves your store)', 'roki-connect-for-woocommerce'),
                    'embebido'    => __('Card fields in your store', 'roki-connect-for-woocommerce'),
                ],
                'default'     => 'redireccion',
                'description' => sprintf(
                    /* translators: %s: store URL */
                    __('With <b>card fields in your store</b> the customer does not leave: ROKI draws the card fields inside a secure iframe and the card number never goes through your server. It requires the publishable key and an HTTPS store (yours is <code>%s</code>). Make a test charge in sandbox before turning it on for your customers.', 'roki-connect-for-woocommerce'),
                    esc_html(home_url())
                ),
            ],
            'test_publishable_key' => [
                'title'       => __('Sandbox publishable key', 'roki-connect-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Starts with pk_test_. Only needed with the card fields in your store. It goes to the browser on purpose: it cannot charge anything on its own.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],
            'live_publishable_key' => [
                'title'       => __('Production publishable key', 'roki-connect-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Starts with pk_live_. Only needed with the card fields in your store.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],
            'title' => [
                'title'       => __('Title', 'roki-connect-for-woocommerce'),
                'type'        => 'text',
                'description' => __('What the customer sees when choosing how to pay.', 'roki-connect-for-woocommerce'),
                'default'     => __('Credit or debit card', 'roki-connect-for-woocommerce'),
                'desc_tip'    => true,
            ],
            'description' => [
                'title'       => __('Description', 'roki-connect-for-woocommerce'),
                'type'        => 'textarea',
                'description' => __('Leave it empty to use the recommended text for the chosen mode.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],

            'paso_opciones' => [
                'title' => __('Options', 'roki-connect-for-woocommerce'),
                'type'  => 'title',
            ],
            'service_fee' => [
                'title'       => __('Customer pays the fee', 'roki-connect-for-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Have the customer cover the processing fee', 'roki-connect-for-woocommerce'),
                'description' => __('Only with the ROKI checkout: ROKI recalculates the total so that your store keeps the order amount, and the customer sees a higher total on the ROKI page than in your cart. With the card fields in your store the fee is not passed on: the order total is charged.', 'roki-connect-for-woocommerce'),
                'default'     => 'no',
            ],
            'expiry_minutes' => [
                'title'             => __('Minutes until the payment link expires', 'roki-connect-for-woocommerce'),
                'type'              => 'number',
                'default'           => '60',
                'custom_attributes' => ['min' => '5', 'max' => '10080', 'step' => '1'],
                'description'       => __('Between 5 minutes and 7 days. After that the link stops working and the order is cancelled automatically.', 'roki-connect-for-woocommerce'),
            ],
            'debug' => [
                'title'       => __('Logging', 'roki-connect-for-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Keep a technical log', 'roki-connect-for-woocommerce'),
                'description' => __('In WooCommerce > Status > Logs. It never stores keys or card data.', 'roki-connect-for-woocommerce'),
                'default'     => 'no',
            ],
        ];
    }

    // ------------------------------------------------------------------ validacion al guardar

    /*
     * WooCommerce llama validate_{clave}_field() al guardar. Una llave pegada en el campo
     * equivocado -la pk_ en el de la sk_, o la de produccion en el de sandbox- antes se guardaba
     * igual y el comercio se enteraba cuando un cliente no podia pagar. Ahora no se guarda y se
     * dice por que, en la misma pantalla.
     */

    /** @param string $key @param string|null $value */
    public function validate_test_secret_key_field($key, $value): string
    {
        return $this->validar_llave($key, $value, 'sk_test_', __('The sandbox secret key', 'roki-connect-for-woocommerce'));
    }

    /** @param string $key @param string|null $value */
    public function validate_live_secret_key_field($key, $value): string
    {
        return $this->validar_llave($key, $value, 'sk_live_', __('The production secret key', 'roki-connect-for-woocommerce'));
    }

    /** @param string $key @param string|null $value */
    public function validate_test_publishable_key_field($key, $value): string
    {
        return $this->validar_llave($key, $value, 'pk_test_', __('The sandbox publishable key', 'roki-connect-for-woocommerce'));
    }

    /** @param string $key @param string|null $value */
    public function validate_live_publishable_key_field($key, $value): string
    {
        return $this->validar_llave($key, $value, 'pk_live_', __('The production publishable key', 'roki-connect-for-woocommerce'));
    }

    /** @param string $key @param string|null $value */
    public function validate_expiry_minutes_field($key, $value): string
    {
        $minutos = (int) $value;
        return (string) min(10080, max(5, $minutos > 0 ? $minutos : 60));
    }

    /**
     * Comprueba el prefijo. Si no corresponde, conserva la llave que estaba guardada y avisa.
     *
     * @param string|null $value
     */
    private function validar_llave(string $key, $value, string $prefijo, string $nombre): string
    {
        $llave = trim(sanitize_text_field((string) $value));
        if ($llave === '' || str_starts_with($llave, $prefijo)) {
            return $llave;
        }
        $error = sprintf(
            /* translators: 1: field name, for example "The sandbox secret key", 2: expected prefix, for example sk_test_ */
            __('%1$s must start with %2$s. That change was not saved: check that you pasted it into the right field.', 'roki-connect-for-woocommerce'),
            $nombre,
            $prefijo
        );
        /* WC_Admin_Settings solo existe en el panel, que es donde se guarda. Fuera de el (un
           guardado por codigo) el error queda en la propia pasarela. */
        if (class_exists('WC_Admin_Settings')) {
            WC_Admin_Settings::add_error($error);
        } else {
            $this->add_error($error);
        }
        return (string) $this->get_option($key, '');
    }

    /**
     * Las monedas en que este plugin puede cobrar.
     *
     * El checkout alojado de ROKI cobra en lempiras si no se le dice otra cosa. Una tienda en
     * dolares que activaba la pasarela creaba enlaces de L 100.00 por ordenes de $100.00: el
     * cliente pagaba casi 25 veces menos y la orden quedaba pagada. Por eso la pasarela solo se
     * ofrece en HNL. Un comercio al que ROKI le habilite otra moneda puede ampliarla con el filtro
     * `roki_connect_monedas`, y entonces se manda el codigo ISO numerico que pide el API.
     *
     * @return array<string,string> codigo alfabetico => codigo numerico ISO 4217
     */
    public static function monedas(): array
    {
        $monedas = apply_filters('roki_connect_monedas', ['HNL' => '340']);
        return is_array($monedas) ? $monedas : ['HNL' => '340'];
    }

    public static function moneda_admitida(string $moneda): bool
    {
        return array_key_exists(strtoupper($moneda), self::monedas());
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
            ? __('Pay with a credit or debit card without leaving the store. Your card details are protected by ROKI.', 'roki-connect-for-woocommerce')
            : __('When you place the order we take you to the secure ROKI page to pay with a credit or debit card, and then you come back to the store.', 'roki-connect-for-woocommerce');
    }

    /** Los textos por defecto de versiones anteriores: guardados tal cual, no son del comercio. */
    private const DESCRIPCIONES_VIEJAS = [
        'Pagas con tarjeta sin salir de la tienda.',
        'Vas a completar el pago en una pagina segura de ROKI.',
        /* 1.2.0, con la fuente en espanol */
        'Paga con tarjeta de crédito o débito sin salir de la tienda. Los datos de tu tarjeta los protege ROKI.',
        'Al confirmar el pedido te llevamos a la página segura de ROKI para pagar con tarjeta de crédito o débito, y después vuelves a la tienda.',
    ];

    /** Los titulos por defecto de versiones anteriores. */
    private const TITULOS_VIEJOS = [
        'Tarjeta de credito o debito',
        'Tarjeta de crédito o débito',
    ];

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

        if ($guardada === ''
            || $guardada === $this->descripcion_por_defecto($otro)
            || in_array($guardada, self::DESCRIPCIONES_VIEJAS, true)) {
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
            return __('The publishable key (pk_) for the chosen environment is missing, so payments go through the ROKI checkout.', 'roki-connect-for-woocommerce');
        }
        if (!$this->tienda_es_https()) {
            return __('Your store is not served over HTTPS. ROKI requires HTTPS return addresses, so payments go through the ROKI checkout until you install a certificate.', 'roki-connect-for-woocommerce');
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
        if (!self::moneda_admitida($this->moneda_actual())) {
            return false;
        }
        return parent::is_available();
    }

    /**
     * La moneda en que se va a cobrar: la de la orden si se esta pagando una ya creada (pagina
     * "pagar orden"), si no la de la tienda, filtrada por los plugins de multimoneda.
     */
    private function moneda_actual(): string
    {
        $orden_id = absint(get_query_var('order-pay'));
        if ($orden_id > 0) {
            $orden = wc_get_order($orden_id);
            if ($orden) {
                return (string) $orden->get_currency();
            }
        }
        return (string) get_woocommerce_currency();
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
                'incompleto' => __('Enter the card number, expiry date and security code.', 'roki-connect-for-woocommerce'),
                'rechazado'  => __('The bank declined the card. No charge was made. Try another card or contact your bank.', 'roki-connect-for-woocommerce'),
                'error'      => __('We could not process the card. No charge was made. Please try again in a few seconds.', 'roki-connect-for-woocommerce'),
                'cargando'   => __('Loading the secure card form...', 'roki-connect-for-woocommerce'),
                'sinCargar'  => __('The card form could not be loaded. Reload the page or choose another payment method.', 'roki-connect-for-woocommerce'),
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

        /* Segunda barrera de la moneda, por si la orden se creo en otra (multimoneda, pedido
           manual): cobrar el numero sin la moneda seria cobrar en lempiras. */
        if (!self::moneda_admitida((string) $order->get_currency())) {
            wc_add_notice(sprintf(
                /* translators: %s: order currency code, for example USD */
                __('ROKI card payments are not available for orders in %s. Please choose another payment method.', 'roki-connect-for-woocommerce'),
                esc_html((string) $order->get_currency())
            ), 'error');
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
                /* translators: %s: order number */
                __('Order %s', 'roki-connect-for-woocommerce'),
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

        /* En HNL no se manda nada, igual que siempre (es lo que ROKI asume). Otra moneda solo
           llega aca si el comercio la habilito con el filtro, y va con el codigo numerico. */
        $moneda = strtoupper((string) $order->get_currency());
        if ($moneda !== 'HNL') {
            $cuerpo['currency_code'] = (string) self::monedas()[$moneda];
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

            $pago = $this->crear_pago_con_reintento($cuerpo, $idem, $order);

            Roki_Logger::log('payment created', [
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
                Roki_Logger::log('warning: customer fee requested but ROKI returned service_fee_amount 0', [
                    'order' => $order->get_id(),
                ]);
            }

            $order->update_meta_data('_roki_payment_id', (string) ($pago['id'] ?? ''));
            $order->update_meta_data('_roki_external_reference', $referencia);
            $order->update_meta_data('_roki_environment', $this->get_option('environment'));
            $order->update_meta_data('_roki_total_charged', (string) ($pago['total'] ?? ''));
            $order->update_status('pending', __('ROKI payment link created. Waiting for confirmation.', 'roki-connect-for-woocommerce'));
            $order->save();

            if (empty($pago['checkout_url'])) {
                throw new RokiException('ROKI returned no checkout_url');
            }

            return [
                'result'   => 'success',
                'redirect' => $pago['checkout_url'],
            ];
        } catch (RokiException $e) {
            Roki_Logger::log('payment creation failed', ['order' => $order->get_id(), 'error' => $e->getMessage()]);
            wc_add_notice(self::mensaje_para_el_cliente($e), 'error');
            $order->add_order_note(sprintf(
                /* translators: %s: error message returned by ROKI */
                __('ROKI did not create the payment link: %s', 'roki-connect-for-woocommerce'),
                $e->getMessage()
            ));
            return ['result' => 'failure'];
        }
    }

    /**
     * Crea el pago y, si la red falla, lo reintenta UNA vez con la MISMA clave de idempotencia.
     *
     * Un error de red no dice si ROKI creo el pago o no. Reintentar con la misma clave es seguro:
     * si el primero llego, ROKI devuelve ese mismo pago en vez de crear otro. Antes el cliente veia
     * un error por un corte de un segundo y tenia que volver a apretar el boton.
     *
     * @param array<string,mixed> $cuerpo
     * @return array<string,mixed>
     */
    private function crear_pago_con_reintento(array $cuerpo, string $idem, WC_Order $order): array
    {
        $cliente = $this->client();
        try {
            return $cliente->createPayment($cuerpo, $idem);
        } catch (RokiException $e) {
            if ($e->status !== 0 && $e->status < 500) {
                throw $e;   // un 4xx es definitivo: repetirlo da el mismo error
            }
            Roki_Logger::log('retrying payment creation', ['order' => $order->get_id(), 'error' => $e->getMessage()]);
            return $cliente->createPayment($cuerpo, $idem);
        }
    }

    /**
     * Lo que se le dice al comprador cuando ROKI no crea el pago.
     *
     * El detalle tecnico va a la nota de la orden, para el comercio. Al comprador se le dice que
     * no se le cobro y que puede hacer, sin codigos.
     */
    public static function mensaje_para_el_cliente(RokiException $e): string
    {
        if ($e->status === 0 || $e->status >= 500) {
            return __('We could not reach the payment processor. No charge was made. Please try again in a few seconds.', 'roki-connect-for-woocommerce');
        }
        if (in_array($e->status, [401, 403], true)) {
            return __('Card payment is not available right now. No charge was made. Please choose another payment method or let the store know.', 'roki-connect-for-woocommerce');
        }
        return __('We could not start the card payment. No charge was made. Please try again or choose another payment method.', 'roki-connect-for-woocommerce');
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
            wc_add_notice(__('We did not receive the card details. Please enter them again. No charge was made.', 'roki-connect-for-woocommerce'), 'error');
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

        $respuesta = wp_remote_post('https://aura.roki.systems/api/connect/v1/embed/confirm', [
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
            Roki_Logger::log('confirm got no response', ['order' => $order->get_id(), 'error' => $respuesta->get_error_message()]);
            $order->update_status('pending', __('ROKI did not answer in time while confirming the card. Waiting for the webhook or reconciliation.', 'roki-connect-for-woocommerce'));
            /*
             * Antes se devolvia 'failure' y el comprador quedaba en el checkout con los campos
             * vacios: lo natural era volver a pagar, y si el primer cobro si habia pasado, eso era
             * un DOBLE cobro. Ahora va a la pagina de la orden, que explica que el pago se esta
             * confirmando y ofrece pagar de nuevo solo si la orden sigue sin pagarse.
             */
            $order->update_meta_data('_roki_confirmacion_incierta', '1');
            $order->save();
            WC()->cart->empty_cart();
            return ['result' => 'success', 'redirect' => $vuelta];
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
            Roki_Webhook::marcar_pagada($order, $datos, __('embedded card fields confirmation', 'roki-connect-for-woocommerce'));
            WC()->cart->empty_cart();
            return ['result' => 'success', 'redirect' => $vuelta];
        }

        if ($estado === 'pending') {
            $desafio = (string) ($datos['authentication_url'] ?? '');
            if ($desafio === '') {
                /* Pendiente sin a donde mandarlo: no es un fallo, lo resuelve el webhook. */
                $order->update_status('pending', __('The bank is authenticating the payment. Waiting for confirmation.', 'roki-connect-for-woocommerce'));
                WC()->cart->empty_cart();
                return ['result' => 'success', 'redirect' => $vuelta];
            }
            $order->update_status('pending', __('The bank asked to authenticate the card. The customer was sent to complete it.', 'roki-connect-for-woocommerce'));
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
            Roki_Logger::log('card declined', [
                'order' => $order->get_id(),
                'iso'   => (string) ($datos['IsoResponseCode'] ?? ''),
                'code'  => $codigoRechazo,
            ]);
            $order->add_order_note(sprintf(
                /* translators: 1: ISO response code from the processor, 2: error code */
                __('ROKI declined the card (ISO %1$s, code %2$s).', 'roki-connect-for-woocommerce'),
                (string) ($datos['IsoResponseCode'] ?? '-'),
                $codigoRechazo !== '' ? $codigoRechazo : '-'
            ));
            wc_add_notice(__('The bank declined the card. No charge was made. Try another card or contact your bank.', 'roki-connect-for-woocommerce'), 'error');
            return ['result' => 'failure'];
        }

        /* Cualquier otra cosa: se dice lo que paso sin inventar un diagnostico. */
        Roki_Logger::log('confirm returned an unexpected response', [
            'order' => $order->get_id(), 'http' => $codigo, 'body' => substr((string) wp_remote_retrieve_body($respuesta), 0, 300),
        ]);
        $order->add_order_note(sprintf(
            /* translators: %d: HTTP status code returned by ROKI */
            __('ROKI returned a response this plugin does not recognize (HTTP %d).', 'roki-connect-for-woocommerce'),
            $codigo
        ));
        wc_add_notice(__('We could not process the card. No charge was made. Please try again or choose another payment method.', 'roki-connect-for-woocommerce'), 'error');
        return ['result' => 'failure'];
    }

    // ------------------------------------------------------------------ retorno

    public function receipt_page($order_id): void
    {
        $order = wc_get_order($order_id);
        if ($order) {
            echo '<p>' . esc_html__('Taking you to the secure ROKI payment page...', 'roki-connect-for-woocommerce') . '</p>';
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
            if ($pago !== null && ($pago['status'] ?? '') === 'paid') {
                Roki_Webhook::marcar_pagada($order, $pago, __('check when the customer returned from checkout', 'roki-connect-for-woocommerce'));
                $order = wc_get_order($order->get_id());
                if ($order && $order->is_paid()) {
                    echo '<p class="roki-estado roki-estado--pagado">' . esc_html__('Your card payment was approved. We have emailed you the confirmation.', 'roki-connect-for-woocommerce') . '</p>';
                }
                return;
            }
        } catch (RokiException $e) {
            Roki_Logger::log('status check on return failed', ['order' => $order->get_id(), 'error' => $e->getMessage()]);
        }
        self::pintar_pago_en_confirmacion($order);
    }

    /**
     * El comprador volvio y la orden todavia no esta pagada. Se le dice que pasa y que puede
     * hacer, en vez de dejarlo frente a una pagina de "gracias" que no dice si pago o no.
     */
    private static function pintar_pago_en_confirmacion(WC_Order $order): void
    {
        if ($order->has_status(['failed', 'cancelled'])) {
            echo '<div class="roki-estado roki-estado--fallido"><p><strong>'
                . esc_html__('The payment was not completed.', 'roki-connect-for-woocommerce') . '</strong> '
                . esc_html__('Your card was not charged.', 'roki-connect-for-woocommerce');
            if ($order->needs_payment()) {
                echo ' <a class="button" href="' . esc_url($order->get_checkout_payment_url()) . '">'
                    . esc_html__('Try again', 'roki-connect-for-woocommerce') . '</a>';
            }
            echo '</p></div>';
            return;
        }
        echo '<div class="roki-estado roki-estado--pendiente">';
        echo '<p><strong>' . esc_html__('We are confirming your payment with the bank.', 'roki-connect-for-woocommerce') . '</strong> '
            . esc_html__('It usually takes less than a minute. Once it is confirmed we will email you and the order will show as paid; there is no need to pay again.', 'roki-connect-for-woocommerce') . '</p>';
        if ($order->needs_payment()) {
            echo '<p>' . esc_html__('If you cancelled the payment or the card was declined, you can try again:', 'roki-connect-for-woocommerce')
                . ' <a class="button" href="' . esc_url($order->get_checkout_payment_url()) . '">'
                . esc_html__('Pay for this order', 'roki-connect-for-woocommerce') . '</a></p>';
        }
        echo '</div>';
    }

    // ------------------------------------------------------------------ reversos

    /**
     * Reembolso desde el panel de WooCommerce.
     *
     * Se intenta anular primero, que es lo correcto mientras la transaccion no haya liquidado:
     * una anulacion no llega al estado de cuenta del cliente. Si ya no se puede anular, se
     * solicita el reembolso. Los dos van contra el transaction_id (UUID), no contra el id numerico.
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
            return new WP_Error('roki_sin_orden', __('The order does not exist.', 'roki-connect-for-woocommerce'));
        }

        $uuid = (string) $order->get_meta('_roki_transaction_id');
        if ($uuid === '') {
            return new WP_Error(
                'roki_sin_transaccion',
                __('This order has no ROKI transaction. Only payments that have been credited can be reversed.', 'roki-connect-for-woocommerce')
            );
        }

        $total   = (float) $order->get_total();
        $monto   = $amount === null ? $total : (float) $amount;
        $parcial = $monto + 0.0001 < $total;
        $cliente = $this->client();
        $motivo  = $reason !== '' ? $reason : __('Refund from WooCommerce', 'roki-connect-for-woocommerce');

        /* Una anulacion es siempre por el total: para un reverso parcial corresponde reembolso. */
        if (!$parcial) {
            try {
                $cliente->voidTransaction($uuid, ['reason' => $motivo]);
                $order->add_order_note(__('Transaction voided in ROKI. A void does not appear on the customer\'s statement.', 'roki-connect-for-woocommerce'));
                Roki_Logger::log('voided', ['order' => $order->get_id()]);
                return true;
            } catch (RokiException $e) {
                Roki_Logger::log('void failed, trying refund', [
                    'order' => $order->get_id(), 'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            /* refund EXIGE amount: sin cuerpo devuelve 422 siempre. */
            $pago = $cliente->refundTransaction($uuid, ['amount' => round($monto, 2), 'reason' => $motivo]);
            return Roki_Refunds::pendiente($order, $pago);
        } catch (RokiException $e) {
            Roki_Logger::log('refund failed', ['order' => $order->get_id(), 'error' => $e->getMessage()]);
            return new WP_Error('roki_reverso', $e->getMessage());
        }
    }
}
