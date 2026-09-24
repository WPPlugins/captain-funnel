/**
 * Captain Funnel — Floating Chat Widget (front-end only)
 * Vanilla JS, no dependencies — kept deliberately small since this loads
 * on every front-end page view, not just inside wp-admin.
 */
( function () {
	'use strict';

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	function trackClick() {
		var cfg = window.capfChatWidget;
		if ( ! cfg || ! cfg.ajax_url ) {
			return;
		}
		var body = new FormData();
		body.append( 'action', 'capf_track_chat_widget_click' );
		body.append( 'nonce', cfg.nonce );

		// Fire-and-forget — never block the WhatsApp redirect on this.
		if ( navigator.sendBeacon ) {
			navigator.sendBeacon( cfg.ajax_url, body );
		} else {
			fetch( cfg.ajax_url, { method: 'POST', body: body, keepalive: true } );
		}

		if ( cfg.gaEnabled && typeof window.gtag === 'function' ) {
			window.gtag( 'event', 'capf_chat_widget_click' );
		}
	}

	ready( function () {
		var widget = document.querySelector( '.capf-chat-widget' );
		if ( ! widget ) {
			return;
		}

		var cfg     = window.capfChatWidget || {};
		var button  = widget.querySelector( '.capf-cw-button' );
		var popup   = widget.querySelector( '.capf-cw-popup' );
		var closeBt = widget.querySelector( '.capf-cw-popup-close' );
		var agents  = widget.querySelectorAll( '.capf-cw-agent, .capf-cw-mc-cta' );
		var timeEl  = widget.querySelector( '[data-capf-mc-time]' );

		if ( timeEl ) {
			try {
				timeEl.textContent = new Date().toLocaleTimeString( [], { hour: 'numeric', minute: '2-digit' } );
			} catch ( e ) {
				// Intl not available — leave the placeholder empty rather than error.
			}
		}

		function openPopup() {
			if ( popup ) {
				popup.hidden = false;
			}
		}
		function closePopup() {
			if ( popup ) {
				popup.hidden = true;
			}
		}

		if ( button ) {
			button.addEventListener( 'click', function () {
				var directLink = button.getAttribute( 'data-direct-link' );

				if ( directLink ) {
					// No popup configured (or only one agent, popup off) — go straight to WhatsApp.
					trackClick();
					window.open( directLink, '_blank', 'noopener' );
					return;
				}

				if ( popup ) {
					var isHidden = popup.hidden;
					isHidden ? openPopup() : closePopup();
				}
			} );
		}

		if ( closeBt ) {
			closeBt.addEventListener( 'click', closePopup );
		}

		agents.forEach( function ( link ) {
			link.addEventListener( 'click', trackClick );
		} );

		// Close popup on outside click.
		document.addEventListener( 'click', function ( e ) {
			if ( popup && ! popup.hidden && ! widget.contains( e.target ) ) {
				closePopup();
			}
		} );

		// Auto-open after a delay, once per browser session.
		if ( cfg.popupEnabled && 'delay' === cfg.popupTrigger && popup ) {
			var shownKey = 'capf_cw_popup_shown';
			try {
				if ( ! sessionStorage.getItem( shownKey ) ) {
					setTimeout( function () {
						openPopup();
						sessionStorage.setItem( shownKey, '1' );
					}, Math.max( 0, ( cfg.popupDelay || 5 ) * 1000 ) );
				}
			} catch ( e ) {
				// sessionStorage unavailable (privacy mode etc) — just skip the auto-open.
			}
		}
	} );
} )();
