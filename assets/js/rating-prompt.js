/**
 * Captain Funnel - Rating Prompt Interactive Logic
 */

( function ( $ ) {
	'use strict';

	$( document ).ready( function () {
		var $card = $( '#capf-rating-card' );
		if ( ! $card.length || typeof capfRatingData === 'undefined' ) {
			return;
		}

		var ajaxUrl      = capfRatingData.ajax_url;
		var nonce        = capfRatingData.nonce;
		var selectedRate = 0;

		function closeCard() {
			$card.css( {
				transform: 'translateY(20px) scale(0.95)',
				opacity: '0',
				transition: 'all 0.22s ease',
			} );
			setTimeout( function () {
				$card.remove();
			}, 240 );
		}

		$card.on( 'click', '.capf-scale-btn', function () {
			selectedRate = parseInt( $( this ).data( 'rating' ), 10 ) || 0;
			if ( selectedRate < 1 || selectedRate > 5 ) {
				return;
			}

			var consent = $( '#capf-consent-checkbox' ).is( ':checked' ) ? '1' : '0';

			$.post( ajaxUrl, {
				action: 'capf_submit_rating',
				nonce: nonce,
				rating: selectedRate,
				consent: consent,
			} );

			$( '#capf-step-ask' ).slideUp( 160, function () {
				if ( selectedRate >= 4 ) {
					$( '#capf-step-high' ).fadeIn( 180 );
				} else {
					$( '#capf-step-low' ).fadeIn( 180 );
				}
			} );
		} );

		$card.on( 'click', '#capf-btn-submit-feedback', function () {
			var feedback = $( '#capf-feedback-text' ).val() || '';
			var consent  = $( '#capf-consent-checkbox' ).is( ':checked' ) ? '1' : '0';
			var $btn     = $( this );

			$btn.prop( 'disabled', true ).text( 'Sending...' );

			$.post( ajaxUrl, {
				action: 'capf_submit_rating',
				nonce: nonce,
				rating: selectedRate,
				consent: consent,
				feedback: feedback,
			} ).always( function () {
				$btn.text( 'Thank you! ❤️' );
				setTimeout( closeCard, 1000 );
			} );
		} );

		$card.on( 'click', '#capf-btn-wporg', function () {
			setTimeout( closeCard, 800 );
		} );

		$card.on( 'click', '#capf-btn-high-done, #capf-btn-low-done', function () {
			closeCard();
		} );

		$card.on( 'click', '#capf-rate-close, #capf-action-later', function () {
			$.post( ajaxUrl, {
				action: 'capf_dismiss_rating',
				nonce: nonce,
				type: 'later',
			} );
			closeCard();
		} );

		$card.on( 'click', '#capf-action-never', function () {
			$.post( ajaxUrl, {
				action: 'capf_dismiss_rating',
				nonce: nonce,
				type: 'never',
			} );
			closeCard();
		} );
	} );
} )( jQuery );
