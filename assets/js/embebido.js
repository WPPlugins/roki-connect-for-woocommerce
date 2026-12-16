/**
 * Campos de tarjeta de ROKI dentro del checkout CLASICO de WooCommerce.
 *
 * El numero de tarjeta nunca pasa por aca: vive dentro del iframe de ROKI. Lo unico que este
 * archivo maneja es un token de un solo uso.
 *
 * La parte delicada es el orden. WooCommerce envia el checkout por AJAX apenas se aprieta el boton,
 * y el token de ROKI llega despues, por un evento. Si se dejara seguir el envio, el servidor
 * recibiria la orden sin token. Entonces: se frena el envio, se pide el token, y recien cuando
 * llega se vuelve a enviar - esta vez dejandolo pasar.
 *
 * El checkout por bloques NO usa este archivo: ese es React y tiene su propio puente en blocks.js.
 */
(function ($) {
	'use strict';

	var cfg = window.rokiEmbebido || {};
	if (!cfg.publishableKey) {
		return;
	}
	/* Si el script de ROKI no cargo (bloqueador, red del celular), antes no pasaba nada: el
	   comprador veia un recuadro vacio y un boton que no respondia. Ahora se le dice. */
	if (typeof window.RokiConnect !== 'function') {
		$(function () {
			$('#roki-campos-tarjeta').text((cfg.textos && cfg.textos.sinCargar) || 'No se pudo cargar el formulario de tarjeta.');
		});
		return;
	}

	var componente = null;   // el componente de ROKI, una vez montado
	var completo = false;    // los campos de tarjeta estan llenos
	var enviando = false;    // ya pedimos el token y estamos esperandolo
	var listo = false;       // el token llego: el proximo envio pasa de largo

	function contenedor() {
		return document.getElementById('roki-campos-tarjeta');
	}

	function elegido() {
		var sel = $('input[name="payment_method"]:checked').val();
		return sel === (cfg.gateway || 'roki_connect');
	}

	/* El texto entra como TEXTO, no como HTML: parte viene del evento del iframe (el codigo de
	   rechazo del procesador), que no controlamos. Concatenado en el HTML, era una puerta abierta. */
	function aviso(texto) {
		$('.woocommerce-NoticeGroup-checkout, .woocommerce-error, .woocommerce-message').remove();
		var item = $('<li></li>').text(String(texto || ''));
		var lista = $('<ul class="woocommerce-error" role="alert"></ul>').append(item);
		$('form.checkout').prepend($('<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout"></div>').append(lista));
		$('html, body').animate({ scrollTop: $('form.checkout').offset().top - 100 }, 300);
	}

	/* El codigo de rechazo solo si es un codigo: letras, numeros y guiones. */
	function codigoDe(d) {
		var c = d && d.Errors && d.Errors[0] && d.Errors[0].Code ? String(d.Errors[0].Code) : '';
		return /^[A-Za-z0-9_-]{1,12}$/.test(c) ? ' (' + c + ')' : '';
	}

	function desbloquear() {
		enviando = false;
		$('form.checkout').removeClass('processing').unblock();
	}

	/* El contenedor se redibuja cada vez que WooCommerce actualiza el checkout (cambio de pais,
	   de envio, de cupon), y el iframe montado se pierde con el. Por eso se remonta cuando hace
	   falta, en vez de montar una sola vez al cargar. */
	function montar() {
		var caja = contenedor();
		if (!caja || !elegido()) {
			return;
		}
		if (componente && caja.getAttribute('data-roki-montado') === '1') {
			return;
		}

		var roki = window.RokiConnect({
			publishableKey: cfg.publishableKey,
			locale: cfg.locale || 'es'
		});

		componente = roki.createPaymentComponent({
			customer: {
				name: ($('#billing_first_name').val() || '') + ' ' + ($('#billing_last_name').val() || ''),
				email: $('#billing_email').val() || ''
			},
			appearance: { theme: 'light' }
		});

		componente.mount('#roki-campos-tarjeta');
		caja.setAttribute('data-roki-montado', '1');

		componente.on('form_complete', function (d) {
			completo = !!(d && d.complete);
		});

		/* Llego el token: se guarda en el campo oculto y se reenvia el checkout. */
		componente.on('payment_token_ready', function (d) {
			var token = d && d.payment_token;
			if (!token) {
				desbloquear();
				aviso(cfg.textos ? cfg.textos.error : 'No pudimos procesar la tarjeta.');
				return;
			}
			$('#roki_payment_token').val(token);
			listo = true;
			$('form.checkout').trigger('submit');
		});

		componente.on('payment_failed', function (d) {
			desbloquear();
			listo = false;
			aviso((cfg.textos ? cfg.textos.rechazado : 'La tarjeta fue rechazada.') + codigoDe(d));
		});
	}

	/* WooCommerce dispara este evento cada vez que refresca el bloque de pago. */
	$(document.body).on('updated_checkout payment_method_selected', function () {
		var caja = contenedor();
		if (caja && caja.getAttribute('data-roki-montado') !== '1') {
			componente = null;
		}
		montar();
	});

	$(function () { montar(); });

	/* El freno. Devolver false detiene el envio de WooCommerce. */
	$('form.checkout').on('checkout_place_order_' + (cfg.gateway || 'roki_connect'), function () {
		if (listo) {
			listo = false;          // este envio pasa; el proximo vuelve a pedir token
			return true;
		}
		if (enviando) {
			return false;           // ya hay un token en camino
		}
		if (!completo) {
			aviso(cfg.textos ? cfg.textos.incompleto : 'Completa los datos de la tarjeta.');
			return false;
		}
		enviando = true;
		try {
			componente.submit();
		} catch (e) {
			desbloquear();
			aviso(cfg.textos ? cfg.textos.error : 'No pudimos procesar la tarjeta.');
		}
		return false;
	});
})(jQuery);
