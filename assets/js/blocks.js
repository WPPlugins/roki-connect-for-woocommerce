/**
 * Registro de ROKI Connect en el checkout por bloques de WooCommerce.
 *
 * Sin dependencias de compilacion a proposito: usa wp.element.createElement en vez de JSX, asi el
 * archivo se lee y se edita tal cual, sin un paso de build que alguien tenga que reproducir dentro
 * de seis meses para cambiar una linea.
 *
 * Dos modos:
 *
 *  - Redireccion: el bloque solo describe el metodo. El cobro ocurre en PHP cuando WooCommerce
 *    procesa la orden, y el cliente sale hacia el checkout de ROKI.
 *  - Embebido: se monta el iframe de ROKI dentro del checkout y hay que entregarle el token a
 *    WooCommerce ANTES de que cree la orden. Eso se hace con `onPaymentSetup`, que acepta una
 *    promesa: se resuelve cuando ROKI emite el token, y lo que se devuelve en `paymentMethodData`
 *    llega al PHP dentro de $_POST, que es de donde lo lee process_payment().
 *
 * El numero de tarjeta nunca entra a este DOM: vive dentro del iframe de ROKI.
 */
(function (wc, wp) {
	'use strict';

	if (!wc || !wc.wcSettings || !wc.wcBlocksRegistry) {
		return;
	}

	var el = wp.element.createElement;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var decode = wp.htmlEntities ? wp.htmlEntities.decodeEntities : function (s) { return s; };
	var datos = wc.wcSettings.getSetting('roki_connect_data', {});

	var titulo = decode(datos.title || 'ROKI Connect');
	var embebido = !!datos.embebido;
	var textos = datos.textos || {};

	/* El titulo con el logo de ROKI al lado: el comprador reconoce con quien paga, que es lo que
	   da confianza en un medio de pago. Antes el logo viajaba en los datos y nunca se dibujaba. */
	function Etiqueta(props) {
		var PaymentMethodLabel = props.components && props.components.PaymentMethodLabel;
		var texto = PaymentMethodLabel ? el(PaymentMethodLabel, { text: titulo }) : el('span', null, titulo);
		if (!datos.icon) {
			return texto;
		}
		return el(
			'span',
			{ className: 'roki-etiqueta', style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', width: '100%', gap: '8px' } },
			texto,
			el('img', { src: datos.icon, alt: 'ROKI', width: 70, height: 26, style: { height: '22px', width: 'auto', flex: '0 0 auto' } })
		);
	}

	/* --- modo redireccion: nada que capturar --- */
	function Descripcion() {
		var texto = decode(datos.description || '');
		return texto ? el('p', null, texto) : null;
	}

	/* --- modo embebido: el iframe de ROKI y el puente con el checkout --- */
	function Campos(props) {
		var caja = useRef(null);
		var componente = useRef(null);
		var completo = useRef(false);
		var registro = props.eventRegistration || {};
		var respuesta = props.emitResponse || {};

		/* Montaje del componente de ROKI. Una sola vez: el nodo lo conserva React. */
		useEffect(function () {
			if (!caja.current || typeof window.RokiConnect !== 'function' || componente.current) {
				return;
			}
			var roki = window.RokiConnect({
				publishableKey: datos.publishableKey,
				locale: datos.locale || 'es'
			});
			componente.current = roki.createPaymentComponent({
				appearance: { theme: 'light' }
			});
			componente.current.mount(caja.current);
			componente.current.on('form_complete', function (d) {
				completo.current = !!(d && d.complete);
			});
		}, []);

		/* El puente: WooCommerce avisa que va a cobrar y espera nuestra respuesta. Se le devuelve
		   una promesa que se resuelve con el token, o que falla con un mensaje para el cliente. */
		useEffect(function () {
			if (!registro.onPaymentSetup) {
				return;
			}
			var quitar = registro.onPaymentSetup(function () {
				return new Promise(function (resolver) {
					if (!componente.current) {
						resolver({
							type: respuesta.responseTypes ? respuesta.responseTypes.ERROR : 'error',
							message: textos.error || 'No pudimos procesar la tarjeta.'
						});
						return;
					}
					if (!completo.current) {
						resolver({
							type: respuesta.responseTypes ? respuesta.responseTypes.ERROR : 'error',
							message: textos.incompleto || 'Completa los datos de la tarjeta.'
						});
						return;
					}

					/* Se escucha una sola vez por intento: si el cliente reintenta despues de un
					   rechazo, se vuelve a suscribir en el siguiente onPaymentSetup. */
					var yaRespondio = false;

					componente.current.on('payment_token_ready', function (d) {
						if (yaRespondio) { return; }
						yaRespondio = true;
						resolver({
							type: respuesta.responseTypes ? respuesta.responseTypes.SUCCESS : 'success',
							meta: {
								paymentMethodData: {
									roki_payment_token: (d && d.payment_token) || ''
								}
							}
						});
					});

					componente.current.on('payment_failed', function (d) {
						if (yaRespondio) { return; }
						yaRespondio = true;
						var bruto = d && d.Errors && d.Errors[0] && d.Errors[0].Code ? String(d.Errors[0].Code) : '';
						var codigo = /^[A-Za-z0-9_-]{1,12}$/.test(bruto) ? ' (' + bruto + ')' : '';
						resolver({
							type: respuesta.responseTypes ? respuesta.responseTypes.ERROR : 'error',
							message: (textos.rechazado || 'La tarjeta fue rechazada.') + codigo
						});
					});

					try {
						componente.current.submit();
					} catch (e) {
						if (!yaRespondio) {
							yaRespondio = true;
							resolver({
								type: respuesta.responseTypes ? respuesta.responseTypes.ERROR : 'error',
								message: textos.error || 'No pudimos procesar la tarjeta.'
							});
						}
					}
				});
			});
			return quitar;
		}, [registro.onPaymentSetup]);

		var texto = decode(datos.description || '');
		return el(
			'div',
			{ className: 'roki-embebido' },
			texto ? el('p', null, texto) : null,
			el('div', { ref: caja, className: 'roki-campos-tarjeta' })
		);
	}

	var Contenido = embebido ? Campos : Descripcion;

	wc.wcBlocksRegistry.registerPaymentMethod({
		name: 'roki_connect',
		label: el(Etiqueta, null),
		content: el(Contenido, null),
		edit: el(Descripcion, null),
		/* Siempre disponible del lado del cliente: quien decide es is_available() en PHP, que ya
		   comprobo que haya llave configurada. */
		canMakePayment: function () { return true; },
		ariaLabel: titulo,
		supports: {
			features: datos.supports || ['products'],
		},
	});
})(window.wc, window.wp);
