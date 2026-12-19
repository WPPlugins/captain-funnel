/**
 * Captain Funnel - Deactivation Feedback Modal Script
 */

( function ( $ ) {
	'use strict';

	$( document ).ready( function () {

		if ( typeof capfDeactivate === 'undefined' ) {
			return;
		}

		var ajaxUrl        = capfDeactivate.ajax_url;
		var nonce          = capfDeactivate.nonce;
		var deactivateHref = '';
		var isSubmitting   = false;
		var AJAX_TIMEOUT   = 3500;
		var redirectTimer  = null;

		/* ── Intercept Deactivate Link ───────────────────── */
		$( document ).on(
			'click',
			'tr[data-slug="captain-funnel"] .deactivate a, tr[data-plugin*="captain-funnel.php"] .deactivate a',
			function ( e ) {
				e.preventDefault();
				deactivateHref = $( this ).attr( 'href' );
				openModal();
			}
		);

		function openModal() {
			isSubmitting = false;
			$( '#capf-submit-btn .capf-btn-spinner' ).hide();
			$( '#capf-submit-btn .capf-btn-text' ).show();
			$( '#capf-deactivate-overlay' ).fadeIn( 160 );
		}

		function closeModal() {
			$( '#capf-deactivate-overlay' ).fadeOut( 130 );
		}

		function doRedirect() {
			if ( redirectTimer ) {
				clearTimeout( redirectTimer );
				redirectTimer = null;
			}
			closeModal();
			if ( deactivateHref ) {
				window.location.href = deactivateHref;
			}
		}

		/* ── Close handlers ─────────────────────────────── */
		$( document ).on( 'click', '#capf-modal-close', function () {
			if ( ! isSubmitting ) {
				closeModal();
			}
		} );

		$( document ).on( 'click', '#capf-deactivate-overlay', function ( e ) {
			if ( ! isSubmitting && $( e.target ).is( '#capf-deactivate-overlay' ) ) {
				closeModal();
			}
		} );

		/* ── Thumbs Toggle ───────────────────────────────── */
		$( document ).on( 'click', '.capf-thumb-card', function () {
			if ( isSubmitting ) {
				return;
			}
			$( '.capf-thumb-card' ).removeClass( 'capf-thumb-active' );
			$( this ).addClass( 'capf-thumb-active' );

			var val = $( this ).data( 'val' );

			if ( val === 'notlike' ) {
				$( '#capf-like-view' ).slideUp( 140 );
				$( '#capf-reason-view' ).slideDown( 160 );
			} else {
				$( '#capf-reason-view' ).slideUp( 140 );
				$( '#capf-like-view' ).slideDown( 160 );
				$( 'input[name="capf_reason"]' ).prop( 'checked', false );
				$( '#capf-reason-message-wrap' ).hide();
				$( '#capf-reason-message' ).val( '' );
			}
		} );

		/* ── Reason Radio Selection ─────────────────────── */
		$( document ).on( 'change', 'input[name="capf_reason"]', function () {
			var reason = $( this ).val();
			var $wrap  = $( '#capf-reason-message-wrap' );
			var $msg   = $( '#capf-reason-message' );

			var placeholders = {
				found_better:           'Which plugin did you choose? (optional)',
				could_not_work:         'What went wrong when sending messages? (optional)',
				api_key_issue:          'What issue did you face with the credentials? (optional)',
				missing_features:       'Which feature did you miss most? (optional)',
				other:                  'Please share what happened (optional)',
				temporary_deactivation: 'Want to share anything else? (optional)'
			};

			$msg.attr( 'placeholder', placeholders[ reason ] || 'Want to share anything else? (optional)' );
			$wrap.slideDown( 140 );
		} );

		/* ── Submit & Deactivate ────────────────────────── */
		$( document ).on( 'click', '#capf-submit-btn', function ( e ) {
			e.preventDefault();
			if ( isSubmitting ) {
				return;
			}
			isSubmitting = true;

			$( '#capf-submit-btn, #capf-skip-btn' ).prop( 'disabled', true );
			$( '#capf-submit-btn .capf-btn-text' ).hide();
			$( '#capf-submit-btn .capf-btn-spinner' ).show();

			var activeThumb = $( '.capf-thumb-card.capf-thumb-active' ).data( 'val' ) || 'like';
			var issueType   = '';
			var message     = '';

			if ( activeThumb === 'like' ) {
				message = $.trim( $( '#capf-like-message' ).val() );
			} else {
				var reason = $( 'input[name="capf_reason"]:checked' ).val() || '';
				issueType  = reason;
				if ( reason === 'other' ) {
					message = $.trim( $( '#capf-reason-message' ).val() );
				} else {
					message = $.trim( $( '#capf-reason-message' ).val() ) || reason;
				}
			}

			// Safety Hard-Limit: Max 1.5 seconds
			redirectTimer = setTimeout( function () {
				doRedirect();
			}, 1500 );

			$.ajax( {
				url:      ajaxUrl,
				type:     'POST',
				timeout:  AJAX_TIMEOUT,
				data: {
					action:     'capf_deactive_feedback',
					nonce:      nonce,
					like_it:    activeThumb,
					issue_type: issueType,
					message:    message,
				}
			} ).always( function () {
				doRedirect();
			} );
		} );

		/* ── Skip & Deactivate ──────────────────────────── */
		// Nothing is sent when the user skips; the plugin is simply deactivated.
		$( document ).on( 'click', '#capf-skip-btn', function ( e ) {
			e.preventDefault();
			if ( isSubmitting ) {
				return;
			}
			isSubmitting = true;
			$( '#capf-submit-btn, #capf-skip-btn' ).prop( 'disabled', true );
			doRedirect();
		} );

	} );
} )( jQuery );
