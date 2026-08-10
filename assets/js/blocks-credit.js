( function () {
	'use strict';

	if ( ! window.wc || ! window.wc.wcBlocksRegistry || ! window.wp ) {
		return;
	}

	var registerPaymentMethod = window.wc.wcBlocksRegistry.registerPaymentMethod;
	var getSetting            = window.wc.wcSettings && window.wc.wcSettings.getSetting;
	var createElement         = window.wp.element.createElement;
	var decodeEntities        = window.wp.htmlEntities.decodeEntities;

	var settings = getSetting ? getSetting( 'infinitepay_credit_data', {} ) : {};
	var label    = decodeEntities( settings.title || 'Cartão de Crédito (InfinitePay)' );

	var Label = function ( props ) {
		var PaymentMethodLabel = props.components && props.components.PaymentMethodLabel;
		if ( PaymentMethodLabel ) {
			return createElement( PaymentMethodLabel, { text: label } );
		}
		return createElement( 'span', null, label );
	};

	var Content = function () {
		return createElement( 'div', { className: 'wc-infinitepay-credit-content' },
			decodeEntities( settings.description || '' )
		);
	};

	registerPaymentMethod( {
		name: 'infinitepay_credit',
		label: createElement( Label, {} ),
		ariaLabel: label,
		content: createElement( Content, {} ),
		edit: createElement( Content, {} ),
		canMakePayment: function () { return true; },
		supports: {
			features: ( settings.supports && settings.supports.length ) ? settings.supports : [ 'products' ]
		}
	} );
} )();
