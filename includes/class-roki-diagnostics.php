<?php
/**
 * El diagnostico.
 *
 * Un boton en la pantalla de configuracion que comprueba, en orden, todo lo que puede estar mal
 * antes de que un cliente lo descubra: la llave, el entorno, el webhook registrado, el secreto de
 * firma, y la moneda de la tienda.
 *
 * Existe porque la mayoria de los tickets de soporte de una pasarela son las mismas cinco cosas, y
 * porque este API tiene una particularidad que las agrava: acepta lo que no entiende y responde
 * 201. Un comercio puede creer que todo esta bien durante dias.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Roki_Diagnostics
{
    /** El identificador del script suelto, para no repetirlo en tres lugares. */
    private const HANDLE = 'roki-connect-diagnostico';

    public static function init(): void
    {
        add_action('wp_ajax_roki_connect_diagnostico', [self::class, 'ejecutar']);
        /*
         * admin_enqueue_scripts y no admin_footer.
         *
         * Antes esto imprimia la etiqueta de guion a mano en el pie del panel. La revision de
         * wordpress.org lo marco, y tienen razon: un guion escrito a mano no respeta el orden de
         * dependencias, no se puede desregistrar, no lleva version -asi que un navegador con la
         * copia vieja en cache la sigue usando despues de actualizar el plugin- y ningun otro
         * plugin puede filtrarlo. wp_add_inline_script lo cuelga de un identificador registrado y
         * todo eso pasa a funcionar.
         *
         * (El comentario evita escribir la etiqueta literal: la herramienta de revision busca por
         * texto y volveria a marcarla aunque sea una explicacion.)
         */
        add_action('admin_enqueue_scripts', [self::class, 'encolar']);
    }

    /**
     * Registra y encola el script del boton, solo en la pantalla de la pasarela.
     *
     * Se registra un identificador SIN archivo -deps vacias y src false- porque el codigo es corto
     * y depende del nonce, que cambia por usuario y por sesion: servirlo como archivo estatico
     * obligaria a inyectarle el nonce por otro lado igual. wp_add_inline_script sobre un handle
     * registrado es la forma que la propia documentacion de WordPress da para este caso.
     */
    public static function encolar(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        /*
         * Aca no hay nonce que verificar: no se procesa un formulario, se lee de la URL en que
         * pantalla estamos para decidir si se encola el script. Nada cambia de estado. La accion
         * de verdad -ejecutar()- si comprueba nonce con check_ajax_referer y capacidad.
         */
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo se lee para saber en que pantalla del panel estamos; no procesa ningun formulario.
        $seccion = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';
        if ($seccion !== 'roki_connect') {
            return;
        }

        wp_register_script(self::HANDLE, false, [], ROKI_CONNECT_VERSION, true);
        wp_enqueue_script(self::HANDLE);
        /* Los textos van por wp_localize_script para que se traduzcan por el mecanismo de
           WordPress en vez de quedar escritos adentro del JavaScript. */
        wp_localize_script(self::HANDLE, 'rokiConnectDiag', [
            'nonce'   => wp_create_nonce('roki_connect_diagnostico'),
            'titulo'  => __('Paso 4. Comprueba que todo funciona', 'roki-connect-for-woocommerce'),
            'ayuda'   => __('Guarda los cambios y presiona el botón: comprueba la llave, la moneda, el aviso de pagos y su secreto contra ROKI. Si todo sale en verde, ya puedes cobrar.', 'roki-connect-for-woocommerce'),
            'boton'   => __('Ejecutar diagnostico', 'roki-connect-for-woocommerce'),
            'espera'  => __('Comprobando...', 'roki-connect-for-woocommerce'),
            'error'   => __('No se pudo ejecutar el diagnóstico. Recarga la página e inténtalo de nuevo.', 'roki-connect-for-woocommerce'),
        ]);
        wp_add_inline_script(self::HANDLE, self::guion());
    }

    /** El guion del boton. Sale como texto y lo cuelga wp_add_inline_script. */
    private static function guion(): string
    {
        /*
         * La capacidad se comprueba ANTES de encolar nada, en encolar(), y no solo dentro de
         * ejecutar(). El gancho anterior -admin_footer- corria en CUALQUIER pantalla del panel, asi
         * que un usuario sin permisos de tienda que abriera profile.php?section=roki_connect
         * recibia impreso el nonce de 'roki_connect_diagnostico'. No podia hacer nada con el
         * -ejecutar() vuelve a exigir la capacidad y devuelve 403-, pero un nonce que no se
         * necesita no se reparte.
         */
        return <<<'JS'
        (function () {
            /* La ultima tabla: desde 1.2.0 los ajustes van en pasos, una tabla por paso, y el
               diagnostico es lo ultimo que se hace. */
            var tablas = document.querySelectorAll('.form-table');
            if (!tablas.length) { return; }
            var tabla = tablas[tablas.length - 1];
            var caja = document.createElement('div');
            /* La clase no es para estilo -el estilo va abajo, en linea-: es un asidero para poder
               apuntarle desde afuera. Sin ella, el recuadro es un div anonimo entre otros, y
               fotografiarlo o comprobarlo exige adivinar por su posicion. */
            caja.className = 'roki-connect-diagnostico';
            caja.style.cssText = 'margin:18px 0;padding:16px;border:1px solid #dcdcde;background:#fff;border-radius:6px';
            var t = window.rokiConnectDiag || {};
            var titulo = document.createElement('h3');
            titulo.style.cssText = 'margin:0 0 6px';
            titulo.textContent = t.titulo || 'Diagnostico';
            var ayuda = document.createElement('p');
            ayuda.style.cssText = 'margin:0 0 12px;color:#666';
            ayuda.textContent = t.ayuda || '';
            var boton = document.createElement('button');
            boton.type = 'button';
            boton.className = 'button';
            boton.id = 'roki-diag';
            boton.textContent = t.boton || 'Ejecutar diagnostico';
            var salida = document.createElement('div');
            salida.id = 'roki-diag-out';
            salida.style.cssText = 'margin-top:14px';
            caja.appendChild(titulo);
            caja.appendChild(ayuda);
            caja.appendChild(boton);
            caja.appendChild(salida);
            tabla.parentNode.insertBefore(caja, tabla.nextSibling);

            boton.addEventListener('click', function () {
                boton.disabled = true; boton.textContent = t.espera || 'Comprobando...';
                salida.textContent = '';
                var cuerpo = new FormData();
                cuerpo.append('action', 'roki_connect_diagnostico');
                cuerpo.append('_wpnonce', t.nonce);
                fetch(ajaxurl, { method: 'POST', body: cuerpo, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (r) {
                        boton.disabled = false; boton.textContent = t.boton || 'Ejecutar diagnostico';
                        salida.textContent = '';
                        /* Se construye con createElement y textContent, no con innerHTML: el
                           titulo y el detalle de cada punto vienen del servidor y pueden traer el
                           mensaje que devolvio el API, que no controlamos. Con innerHTML eso seria
                           HTML ejecutandose en la pantalla del comercio. */
                        (r.data || []).forEach(function (p) {
                            var fila = document.createElement('div');
                            fila.style.cssText = 'padding:5px 0;border-bottom:1px solid #f0f0f1';
                            var marca = document.createElement('span');
                            marca.style.cssText = 'font-weight:700;color:' +
                                (p.ok === true ? '#1f7a47' : (p.ok === false ? '#b32d2e' : '#8a6d1f'));
                            marca.textContent = p.ok === true ? '✓' : (p.ok === false ? '✗' : '⚠');
                            var nombre = document.createElement('b');
                            nombre.textContent = ' ' + (p.titulo || '');
                            fila.appendChild(marca);
                            fila.appendChild(nombre);
                            if (p.detalle) {
                                var det = document.createElement('div');
                                det.style.cssText = 'color:#666;font-size:12.5px;margin-left:20px';
                                det.textContent = p.detalle;
                                fila.appendChild(det);
                            }
                            salida.appendChild(fila);
                        });
                    })
                    .catch(function () {
                        boton.disabled = false; boton.textContent = t.boton || 'Ejecutar diagnostico';
                        salida.textContent = t.error || 'No se pudo ejecutar el diagnostico.';
                    });
            });
        })();
JS;
    }

    public static function ejecutar(): void
    {
        check_ajax_referer('roki_connect_diagnostico');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error([], 403);
        }

        $gateway = null;
        foreach (WC()->payment_gateways->payment_gateways() as $g) {
            if ($g instanceof Roki_Gateway) {
                $gateway = $g;
            }
        }
        if (!$gateway) {
            wp_send_json_success([['ok' => false, 'titulo' => 'No se encontro la pasarela', 'detalle' => '']]);
        }

        $r = [];
        $llave = $gateway->secret_key();
        $entorno = $gateway->get_option('environment');

        // 1. Hay llave, y del tipo correcto
        if ($llave === '') {
            $r[] = ['ok' => false, 'titulo' => 'Falta la llave secreta', 'detalle' => 'Pégala en el Paso 1 y guarda los cambios.'];
            wp_send_json_success($r);
        }
        $esPrueba = str_starts_with($llave, 'sk_test_');
        $esVivo   = str_starts_with($llave, 'sk_live_');
        if (!$esPrueba && !$esVivo) {
            $r[] = ['ok' => false, 'titulo' => 'La llave no tiene el formato esperado', 'detalle' => 'Tiene que empezar con sk_test_ o sk_live_.'];
            wp_send_json_success($r);
        }
        if ($entorno === 'production' && $esPrueba) {
            $r[] = ['ok' => false, 'titulo' => 'Entorno produccion con llave de sandbox', 'detalle' => 'Los cobros no serian reales.'];
        } elseif ($entorno === 'sandbox' && $esVivo) {
            $r[] = ['ok' => false, 'titulo' => 'Entorno sandbox con llave de produccion', 'detalle' => 'Cuidado: cobrarias de verdad al probar.'];
        } else {
            $r[] = ['ok' => true, 'titulo' => 'La llave corresponde al entorno elegido', 'detalle' => $esPrueba ? 'sandbox' : 'produccion'];
        }

        // 1b. Si se eligio cobrar con los campos en la tienda, que de verdad se pueda
        if ($gateway->get_option('modo', 'redireccion') === 'embebido') {
            $motivo = $gateway->motivo_sin_embebido();
            if ($motivo !== '') {
                /* No es un fallo del cobro - se sigue cobrando por redireccion -, pero el comercio
                   cree que eligio una cosa y esta pasando otra. Eso hay que decirlo. */
                $r[] = ['ok' => false, 'titulo' => 'Elegiste campos en tu tienda, pero no se estan usando', 'detalle' => $motivo];
            } else {
                $r[] = ['ok' => true, 'titulo' => 'Campos de tarjeta dentro de tu tienda',
                        'detalle' => 'Llave publicable cargada y tienda en HTTPS. El cliente no sale de tu sitio.'];
            }
        }

        // 2. La llave funciona contra el API
        try {
            $lista = $gateway->client()->listPayments(['per_page' => 1]);
            $r[] = ['ok' => true, 'titulo' => 'ROKI acepta la llave',
                    'detalle' => sprintf('El comercio tiene %d pago(s) en este entorno.', (int) ($lista['meta']['total'] ?? 0))];
        } catch (RokiException $e) {
            $r[] = ['ok' => false, 'titulo' => 'ROKI rechazo la llave', 'detalle' => esc_html($e->getMessage())];
            wp_send_json_success($r);
        }

        // 3. La moneda de la tienda
        $moneda = get_woocommerce_currency();
        $r[] = Roki_Gateway::moneda_admitida($moneda)
            ? ['ok' => true, 'titulo' => 'La moneda de la tienda es ' . $moneda, 'detalle' => '']
            : ['ok' => false, 'titulo' => 'La tienda cobra en ' . $moneda . ' y ROKI no se ofrece en el checkout',
               'detalle' => 'ROKI Connect cobra en lempiras (HNL). Cambia la moneda en WooCommerce > Ajustes > General, o pide a ROKI que habilite tu moneda.'];

        // 4. El webhook: que este configurado y que el sitio sea alcanzable
        $secreto = (string) $gateway->get_option('webhook_secret');
        $url = rest_url('roki/v1/webhook');
        if ($secreto === '') {
            $r[] = ['ok' => false, 'titulo' => 'Falta el secreto de firma del webhook',
                    'detalle' => 'Registra ' . esc_html($url) . ' en el portal y pega el secreto que te muestre.'];
        } else {
            /* Se firma un evento de prueba con el mismo algoritmo y se manda al propio endpoint:
               comprueba de una vez el secreto, la ruta y que el servidor entregue el cuerpo crudo. */
            $cuerpo = wp_json_encode(['type' => 'roki.diagnostic', 'id' => 'diag-' . time(), 'data' => []]);
            $ts = (string) time();
            $firma = hash_hmac('sha256', $ts . '.' . $cuerpo, $secreto);
            $resp = wp_remote_post($url, [
                'timeout' => 15,
                'headers' => [
                    'Content-Type'   => 'application/json',
                    'ROKI-Signature' => 't=' . $ts . ',v1=' . $firma,
                ],
                'body' => $cuerpo,
            ]);
            if (is_wp_error($resp)) {
                $r[] = ['ok' => false, 'titulo' => 'El endpoint del webhook no responde',
                        'detalle' => esc_html($resp->get_error_message())];
            } elseif ((int) wp_remote_retrieve_response_code($resp) === 200) {
                $r[] = ['ok' => true, 'titulo' => 'El webhook responde y la firma valida', 'detalle' => esc_html($url)];
            } else {
                $r[] = ['ok' => false, 'titulo' => 'El webhook respondio ' . (int) wp_remote_retrieve_response_code($resp),
                        'detalle' => 'Revisa que el secreto sea el del mismo entorno que la llave.'];
            }
        }

        // 5. La conciliacion programada
        $prox = wp_next_scheduled('roki_connect_reconcile');
        $r[] = $prox
            ? ['ok' => true, 'titulo' => 'La conciliacion esta programada',
               'detalle' => 'Proxima: ' . esc_html(date_i18n('H:i', $prox))]
            : ['ok' => null, 'titulo' => 'La conciliacion no esta programada',
               'detalle' => 'Desactiva y vuelve a activar el plugin para reprogramarla.'];

        wp_send_json_success($r);
    }
}
