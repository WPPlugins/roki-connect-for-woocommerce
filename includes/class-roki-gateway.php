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
        $this->method_description = __('Cobra con tarjeta de crédito y débito a través de ROKI, con el checkout alojado de ROKI o con los campos de tarjeta dentro de tu propia tienda. Completa los cuatro pasos de abajo.', 'roki-connect-for-woocommerce');
        $this->supports           = ['products', 'refunds'];
        /* El logo junto al medio de pago tambien en el checkout clasico (70x26, ya recortado). */
        $this->icon               = ROKI_CONNECT_URL . 'assets/img/roki-pago.png';

        $this->init_form_fields();
        $this->init_settings();

        /* Con los campos embebidos el checkout clasico tiene que dibujar algo; con la redireccion
           no hay nada que capturar y WooCommerce no debe reservar espacio. */
        $this->has_fields = $this->es_embebido();

        $titulo = trim((string) $this->get_option('title', ''));
        /* El titulo por defecto de antes de 1.2.0, sin tildes, no lo escribio el comercio. */
        if ($titulo === '' || $titulo === 'Tarjeta de credito o debito') {
            $titulo = __('Tarjeta de crédito o débito', 'roki-connect-for-woocommerce');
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
                'title'       => __('Paso 1. Conecta tu cuenta de ROKI', 'roki-connect-for-woocommerce'),
                'type'        => 'title',
                'description' => __('Las llaves están en el portal de ROKI, en la pestaña Integración API. Empieza en sandbox: con la llave sk_test_ puedes probar todo el flujo sin mover dinero.', 'roki-connect-for-woocommerce'),
            ],
            'environment' => [
                'title'       => __('Entorno', 'roki-connect-for-woocommerce'),
                'type'        => 'select',
                'options'     => [
                    'sandbox'    => __('Sandbox (pruebas, sin cobros reales)', 'roki-connect-for-woocommerce'),
                    'production' => __('Producción (cobros reales)', 'roki-connect-for-woocommerce'),
                ],
                'default'     => 'sandbox',
                'description' => __('Define cuál de las dos llaves guardadas se usa. sk_test_ es sandbox y sk_live_ es producción.', 'roki-connect-for-woocommerce'),
            ],
            'test_secret_key' => [
                'title'       => __('Llave secreta de sandbox', 'roki-connect-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Empieza con sk_test_.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],
            'live_secret_key' => [
                'title'       => __('Llave secreta de producción', 'roki-connect-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Empieza con sk_live_. Se guarda solo en tu servidor y nunca se envía al navegador.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],

            'paso_webhook' => [
                'title'       => __('Paso 2. Avisos de pago (webhook)', 'roki-connect-for-woocommerce'),
                'type'        => 'title',
                'description' => sprintf(
                    /* translators: %s: la URL del webhook de esta tienda */
                    __('Así ROKI le avisa a tu tienda cuando un pago se aprueba y la orden se marca pagada sola. En el portal de ROKI, pestaña Webhooks, registra esta dirección y pega aquí el secreto de firma que te muestre:<br><code class="roki-webhook-url">%s</code>', 'roki-connect-for-woocommerce'),
                    esc_html($webhook)
                ),
            ],
            'webhook_secret' => [
                'title'       => __('Secreto de firma del webhook', 'roki-connect-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Sin este secreto los avisos se rechazan y las órdenes solo se confirman con la revisión automática cada cinco minutos.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],

            'paso_cobro' => [
                'title'       => __('Paso 3. Cómo cobra y qué ve el cliente', 'roki-connect-for-woocommerce'),
                'type'        => 'title',
            ],
            'enabled' => [
                'title'   => __('Activar', 'roki-connect-for-woocommerce'),
                'type'    => 'checkbox',
                'label'   => __('Ofrecer el pago con tarjeta de ROKI en el checkout', 'roki-connect-for-woocommerce'),
                'default' => 'no',
            ],
            'modo' => [
                'title'       => __('Cómo cobra', 'roki-connect-for-woocommerce'),
                'type'        => 'select',
                'options'     => [
                    'redireccion' => __('Checkout de ROKI (el cliente sale de tu tienda)', 'roki-connect-for-woocommerce'),
                    'embebido'    => __('Campos de tarjeta en tu tienda', 'roki-connect-for-woocommerce'),
                ],
                'default'     => 'redireccion',
                'description' => sprintf(
                    /* translators: %s: la URL de la tienda */
                    __('Con <b>campos en tu tienda</b> el cliente no se va: ROKI dibuja los campos de tarjeta dentro de un iframe seguro y el número nunca pasa por tu servidor. Requiere la llave publicable y que tu tienda sea HTTPS (la tuya es <code>%s</code>). Haz un cobro de prueba en sandbox antes de activarlo para tus clientes.', 'roki-connect-for-woocommerce'),
                    esc_html(home_url())
                ),
            ],
            'test_publishable_key' => [
                'title'       => __('Llave publicable de sandbox', 'roki-connect-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Empieza con pk_test_. Solo hace falta con los campos en tu tienda. Va en el navegador a propósito: no sirve para cobrar por sí sola.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],
            'live_publishable_key' => [
                'title'       => __('Llave publicable de producción', 'roki-connect-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Empieza con pk_live_. Solo hace falta con los campos en tu tienda.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],
            'title' => [
                'title'       => __('Título', 'roki-connect-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Lo que ve el cliente al elegir cómo pagar.', 'roki-connect-for-woocommerce'),
                'default'     => __('Tarjeta de crédito o débito', 'roki-connect-for-woocommerce'),
                'desc_tip'    => true,
            ],
            'description' => [
                'title'       => __('Descripción', 'roki-connect-for-woocommerce'),
                'type'        => 'textarea',
                'description' => __('Déjala vacía para usar el texto recomendado del modo elegido.', 'roki-connect-for-woocommerce'),
                'default'     => '',
            ],

            'paso_opciones' => [
                'title' => __('Opciones', 'roki-connect-for-woocommerce'),
                'type'  => 'title',
            ],
            'service_fee' => [
                'title'       => __('Comisión al cliente', 'roki-connect-for-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Que el cliente cubra la comisión de procesamiento', 'roki-connect-for-woocommerce'),
                'description' => __('Solo con el checkout de ROKI: ROKI recalcula el total para que a tu tienda le quede el monto de la orden, y el cliente ve en la página de ROKI un total mayor que el de tu carrito. Con los campos de tarjeta en tu tienda no se traslada la comisión: se cobra el total de la orden.', 'roki-connect-for-woocommerce'),
                'default'     => 'no',
            ],
            'expiry_minutes' => [
                'title'             => __('Minutos hasta que vence el enlace', 'roki-connect-for-woocommerce'),
                'type'              => 'number',
                'default'           => '60',
                'custom_attributes' => ['min' => '5', 'max' => '10080', 'step' => '1'],
                'description'       => __('Entre 5 minutos y 7 días. Pasado ese tiempo el enlace deja de servir y la orden se cancela sola.', 'roki-connect-for-woocommerce'),
            ],
            'debug' => [
                'title'       => __('Registro', 'roki-connect-for-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Guardar un registro técnico', 'roki-connect-for-woocommerce'),
                'description' => __('En WooCommerce > Estado > Registros. Nunca guarda llaves ni datos de tarjeta.', 'roki-connect-for-woocommerce'),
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
        return $this->validar_llave($key, $value, 'sk_test_', __('La llave secreta de sandbox', 'roki-connect-for-woocommerce'));
    }

    /** @param string $key @param string|null $value */
    public function validate_live_secret_key_field($key, $value): string
    {
        return $this->validar_llave($key, $value, 'sk_live_', __('La llave secreta de producción', 'roki-connect-for-woocommerce'));
    }

    /** @param string $key @param string|null $value */
    public function validate_test_publishable_key_field($key, $value): string
    {
        return $this->validar_llave($key, $value, 'pk_test_', __('La llave publicable de sandbox', 'roki-connect-for-woocommerce'));
    }

    /** @param string $key @param string|null $value */
    public function validate_live_publishable_key_field($key, $value): string
    {
        return $this->validar_llave($key, $value, 'pk_live_', __('La llave publicable de producción', 'roki-connect-for-woocommerce'));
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
            /* translators: 1: nombre del campo, 2: prefijo esperado */
            __('%1$s tiene que empezar con %2$s. No se guardó ese cambio: revisa que la copiaste en el campo correcto.', 'roki-connect-for-woocommerce'),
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
            ? __('Paga con tarjeta de crédito o débito sin salir de la tienda. Los datos de tu tarjeta los protege ROKI.', 'roki-connect-for-woocommerce')
            : __('Al confirmar el pedido te llevamos a la página segura de ROKI para pagar con tarjeta de crédito o débito, y después vuelves a la tienda.', 'roki-connect-for-woocommerce');
    }

    /** Los textos por defecto de versiones anteriores: guardados tal cual, no son del comercio. */
    private const DESCRIPCIONES_VIEJAS = [
        'Pagas con tarjeta sin salir de la tienda.',
        'Vas a completar el pago en una pagina segura de ROKI.',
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
            return __('Falta la llave publicable (pk_) del entorno elegido, así que se cobra con el checkout de ROKI.', 'roki-connect-for-woocommerce');
        }
        if (!$this->tienda_es_https()) {
            return __('Tu tienda no se sirve por HTTPS. ROKI exige que las direcciones de retorno sean HTTPS, así que se cobra con el checkout de ROKI hasta que instales un certificado.', 'roki-connect-for-woocommerce');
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
                'incompleto' => __('Completa el número, la fecha de vencimiento y el código de seguridad de la tarjeta.', 'roki-connect-for-woocommerce'),
                'rechazado'  => __('El banco rechazó la tarjeta. No se hizo ningún cobro. Prueba con otra tarjeta o comunícate con tu banco.', 'roki-connect-for-woocommerce'),
                'error'      => __('No pudimos procesar la tarjeta. No se hizo ningún cobro. Inténtalo de nuevo en unos segundos.', 'roki-connect-for-woocommerce'),
                'cargando'   => __('Cargando el formulario seguro de tarjeta...', 'roki-connect-for-woocommerce'),
                'sinCargar'  => __('No se pudo cargar el formulario de tarjeta. Recarga la página o elige otro método de pago.', 'roki-connect-for-woocommerce'),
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
                /* translators: %s: codigo de la moneda de la orden */
                __('El pago con tarjeta de ROKI no está disponible para pedidos en %s. Elige otro método de pago.', 'roki-connect-for-woocommerce'),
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
            wc_add_notice(self::mensaje_para_el_cliente($e), 'error');
            $order->add_order_note(sprintf(
                /* translators: %s: mensaje de error de ROKI */
                __('ROKI no creó el enlace de pago: %s', 'roki-connect-for-woocommerce'),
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
            Roki_Logger::log('reintento al crear el pago', ['order' => $order->get_id(), 'error' => $e->getMessage()]);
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
            return __('No pudimos comunicarnos con el procesador de pagos. No se hizo ningún cobro. Inténtalo de nuevo en unos segundos.', 'roki-connect-for-woocommerce');
        }
        if (in_array($e->status, [401, 403], true)) {
            return __('El pago con tarjeta no está disponible en este momento. No se hizo ningún cobro. Elige otro método de pago o avísale a la tienda.', 'roki-connect-for-woocommerce');
        }
        return __('No pudimos iniciar el pago con tarjeta. No se hizo ningún cobro. Inténtalo de nuevo o elige otro método de pago.', 'roki-connect-for-woocommerce');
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
            wc_add_notice(__('No recibimos los datos de la tarjeta. Vuelve a completarlos. No se hizo ningún cobro.', 'roki-connect-for-woocommerce'), 'error');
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
            Roki_Logger::log('confirm sin respuesta', ['order' => $order->get_id(), 'error' => $respuesta->get_error_message()]);
            $order->update_status('pending', __('ROKI no respondió a tiempo al confirmar la tarjeta. Esperando el webhook o la conciliación.', 'roki-connect-for-woocommerce'));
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
            wc_add_notice(__('El banco rechazó la tarjeta. No se hizo ningún cobro. Prueba con otra tarjeta o comunícate con tu banco.', 'roki-connect-for-woocommerce'), 'error');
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
        wc_add_notice(__('No pudimos procesar la tarjeta. No se hizo ningún cobro. Inténtalo de nuevo o elige otro método de pago.', 'roki-connect-for-woocommerce'), 'error');
        return ['result' => 'failure'];
    }

    // ------------------------------------------------------------------ retorno

    public function receipt_page($order_id): void
    {
        $order = wc_get_order($order_id);
        if ($order) {
            echo '<p>' . esc_html__('Te estamos llevando a la página segura de pago de ROKI...', 'roki-connect-for-woocommerce') . '</p>';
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
                Roki_Webhook::marcar_pagada($order, $pago, 'consulta al volver del checkout');
                $order = wc_get_order($order->get_id());
                if ($order && $order->is_paid()) {
                    echo '<p class="roki-estado roki-estado--pagado">' . esc_html__('Tu pago con tarjeta fue aprobado. Te enviamos la confirmación por correo.', 'roki-connect-for-woocommerce') . '</p>';
                }
                return;
            }
        } catch (RokiException $e) {
            Roki_Logger::log('no se pudo consultar al volver', ['order' => $order->get_id(), 'error' => $e->getMessage()]);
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
                . esc_html__('El pago no se completó.', 'roki-connect-for-woocommerce') . '</strong> '
                . esc_html__('No se hizo ningún cobro a tu tarjeta.', 'roki-connect-for-woocommerce');
            if ($order->needs_payment()) {
                echo ' <a class="button" href="' . esc_url($order->get_checkout_payment_url()) . '">'
                    . esc_html__('Intentar de nuevo', 'roki-connect-for-woocommerce') . '</a>';
            }
            echo '</p></div>';
            return;
        }
        echo '<div class="roki-estado roki-estado--pendiente">';
        echo '<p><strong>' . esc_html__('Estamos confirmando tu pago con el banco.', 'roki-connect-for-woocommerce') . '</strong> '
            . esc_html__('Suele tardar menos de un minuto. Cuando se confirme te enviamos un correo y el pedido aparece como pagado; no hace falta que pagues de nuevo.', 'roki-connect-for-woocommerce') . '</p>';
        if ($order->needs_payment()) {
            echo '<p>' . esc_html__('Si cancelaste el pago o la tarjeta fue rechazada, puedes intentarlo otra vez:', 'roki-connect-for-woocommerce')
                . ' <a class="button" href="' . esc_url($order->get_checkout_payment_url()) . '">'
                . esc_html__('Pagar este pedido', 'roki-connect-for-woocommerce') . '</a></p>';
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
            $pago = $cliente->refundTransaction($uuid, ['amount' => round($monto, 2), 'reason' => $motivo]);
            return Roki_Refunds::pendiente($order, $pago);
        } catch (RokiException $e) {
            Roki_Logger::log('fallo el reembolso', ['order' => $order->get_id(), 'error' => $e->getMessage()]);
            return new WP_Error('roki_reverso', $e->getMessage());
        }
    }
}
