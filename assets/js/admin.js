/**
 * Scalyn Mail Relay admin interface.
 *
 * @package ScalynMailRelay
 */

( function() {
	'use strict';
	document.addEventListener( 'click', function( event ) {
		const toggle = event.target.closest( '.scalyn-smtp-reveal' );
		if ( ! toggle ) {
			return;
		}
		const input = document.getElementById( toggle.getAttribute( 'aria-controls' ) );
		const show = input.type === 'password';
		input.type = show ? 'text' : 'password';
		toggle.setAttribute( 'aria-pressed', String( show ) );
	} );


	/**
	 * Upper bound on how long a diagnostics request may stay pending before the
	 * UI gives up and tells the user to reload. Diagnostics perform DNS lookups
	 * and an SMTP/TLS probe, each of which has its own server-side timeout.
	 */
	const REQUEST_TIMEOUT_MS = 120000;

	/**
	 * Returns the localized settings object, or an empty object if it is missing.
	 *
	 * @return {Object} Settings passed via wp_localize_script().
	 */
	function settings() {
		return window.scalynMailRelaySettings || {};
	}

	/** Enhance wizard credential choices while keeping the native POST forms. */
	function initApiWizard() {
		document.querySelectorAll( '.scalyn-api-form' ).forEach( function( form ) {
			const action = form.querySelector( '[data-api-key-action]' );
			const replacement = form.querySelector( '[data-api-key-replacement]' );
			const removal = form.querySelector( '[data-api-key-removal]' );
			const key = form.elements.api_key;
			const confirmation = form.elements.confirm_remove;
			const wizard = form.closest( '.scalyn-wizard-body' ) || form.parentElement.parentElement;
			const next = wizard.querySelector( '[data-api-continue]' );
			const unsaved = form.querySelector( '[data-api-unsaved]' );
			const updateAction = function() {
				replacement.hidden = action.value !== 'replace';
				key.disabled = replacement.hidden;
				key.required = ! replacement.hidden;
				removal.hidden = action.value !== 'remove';
				confirmation.disabled = removal.hidden;
				confirmation.required = ! removal.hidden;
			};
			const markUnsaved = function() {
				if ( next ) {
					next.setAttribute( 'aria-disabled', 'true' );
					unsaved.hidden = false;
				}
			};
			action.addEventListener( 'change', updateAction );
			form.addEventListener( 'input', markUnsaved );
			form.addEventListener( 'change', markUnsaved );
			if ( next ) {
				next.addEventListener( 'click', function( event ) {
					if ( next.getAttribute( 'aria-disabled' ) === 'true' ) {
						event.preventDefault();
						unsaved.focus();
					}
				} );
			}
			form.addEventListener( 'submit', function( event ) {
				if ( form.getAttribute( 'aria-busy' ) === 'true' ) {
					event.preventDefault();
					return;
				}
				form.setAttribute( 'aria-busy', 'true' );
				Array.from( form.elements ).forEach( function( control ) {
					if ( control.matches( 'button[type="submit"]' ) ) {
						control.disabled = true;
						control.dataset.originalLabel = control.textContent;
						control.textContent = control.dataset.savingLabel;
					}
				} );
			} );
			// Restore submit controls if the browser returns from a cached page.
			window.addEventListener( 'pageshow', function() {
				form.removeAttribute( 'aria-busy' );
				Array.from( form.elements ).forEach( function( control ) {
					if ( control.dataset.originalLabel ) {
						control.disabled = false;
						control.textContent = control.dataset.originalLabel;
					}
				} );
			} );
			updateAction();
		} );
	}

	/**
	 * Handle "Run Diagnostics" button click.
	 * Makes a POST request to the diagnostics endpoint.
	 *
	 * Active wherever the dedicated button id is rendered (Diagnostics page and
	 * Dashboard quick actions).
	 */
	function initDiagnosticsButton() {
		const button = document.getElementById( 'scalyn-run-diagnostics' );
		if ( ! button || ! button.dataset.scalynAction || 'run-diagnostics' !== button.dataset.scalynAction ) {
			return;
		}

		const url = button.dataset.endpoint;
		if ( ! url ) {
			return;
		}

		// Convert link to a POST request; the endpoint does not accept GET.
		button.addEventListener( 'click', function( e ) {
			e.preventDefault();
			runDiagnostics( button, url );
		} );
	}

	/**
	 * Make POST request to run diagnostics endpoint.
	 *
	 * @param {HTMLElement} button The button element.
	 * @param {string}      url    The diagnostics endpoint URL.
	 */
	function runDiagnostics( button, url ) {
		// The enabled button is an <a>, which has no native disabled state, so a
		// second click during a run must be ignored explicitly. Otherwise the
		// second call would capture "Running..." as the label to restore.
		if ( 'true' === button.dataset.scalynBusy ) {
			return;
		}

		const originalText = button.textContent;
		setBusy( button, true );
		button.textContent = settings().runningLabel || 'Running...';

		const controller = ( 'AbortController' in window ) ? new AbortController() : null;
		const timer = controller ? window.setTimeout( function() {
			controller.abort();
		}, REQUEST_TIMEOUT_MS ) : null;

		fetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': settings().restNonce || '',
			},
			signal: controller ? controller.signal : undefined,
		} )
			.then( function( response ) {
				// Read as text first so a non-JSON body (PHP notice, HTML error
				// page) produces a readable error instead of an opaque parse failure.
				return response.text().then( function( text ) {
					return { response: response, text: text };
				} );
			} )
			.then( function( result ) {
				const data = parseJson( result.text );
				if ( result.response.ok && data && data.success ) {
					refreshResults( button );
					return;
				}
				throw new Error( errorMessageFor( result.response, data ) );
			} )
			.catch( function( error ) {
				let message;
				if ( error && 'AbortError' === error.name ) {
					message = settings().timeoutMessage || 'The diagnostics run is taking longer than expected. Reload the page in a moment to see the latest results.';
				} else {
					message = String( ( error && error.message ) || 'Diagnostics run failed' );
				}
				showErrorNotice( button, message );
				button.textContent = originalText;
				setBusy( button, false );
			} )
			.finally( function() {
				if ( null !== timer ) {
					window.clearTimeout( timer );
				}
			} );
	}

	/**
	 * Toggles the busy/disabled presentation of the button.
	 *
	 * @param {HTMLElement} button The button element.
	 * @param {boolean}     busy   Whether a run is in progress.
	 */
	function setBusy( button, busy ) {
		button.dataset.scalynBusy = busy ? 'true' : 'false';
		button.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
		button.setAttribute( 'aria-disabled', busy ? 'true' : 'false' );
		if ( 'disabled' in button ) {
			button.disabled = busy;
		}
		const healthPending = document.querySelector( '.scalyn-health-pending' );
		if ( healthPending ) {
			healthPending.hidden = ! busy;
		}
	}

	/**
	 * Navigates to the results view with a cache-busting parameter so the
	 * freshly persisted run is always rendered, even behind an aggressive
	 * page cache. Uses the button's redirect target when set (Dashboard),
	 * otherwise the current page (Diagnostics).
	 *
	 * @param {HTMLElement} button The button element.
	 */
	function refreshResults( button ) {
		const target = button.dataset.redirect || window.location.href;
		window.location.replace( withCacheBuster( target ) );
	}

	/**
	 * Appends/replaces a timestamp query parameter on a URL.
	 *
	 * @param {string} url Absolute or relative URL.
	 * @return {string} URL with a scalyn_refreshed parameter.
	 */
	function withCacheBuster( url ) {
		try {
			const parsed = new URL( url, window.location.href );
			parsed.searchParams.set( 'scalyn_refreshed', String( Date.now() ) );
			parsed.hash = '';
			return parsed.toString();
		} catch ( e ) {
			return url;
		}
	}

	/**
	 * Parses a JSON response body, tolerating stray output before the JSON
	 * (for example a PHP notice emitted with WP_DEBUG_DISPLAY on).
	 *
	 * @param {string} text Raw response body.
	 * @return {Object|null} Parsed object, or null when no JSON could be found.
	 */
	function parseJson( text ) {
		if ( ! text ) {
			return null;
		}
		try {
			return JSON.parse( text );
		} catch ( e ) {
			const start = text.indexOf( '{' );
			if ( start > 0 ) {
				try {
					return JSON.parse( text.slice( start ) );
				} catch ( inner ) {
					return null;
				}
			}
			return null;
		}
	}

	/**
	 * Builds a human-readable error message from a failed response.
	 *
	 * @param {Response}    response The fetch Response.
	 * @param {Object|null} data     Parsed JSON body, if any.
	 * @return {string} Error message.
	 */
	function errorMessageFor( response, data ) {
		if ( data && typeof data.message === 'string' && data.message ) {
			// WP_Error / WP_REST_Response error shape: { code, message, data }.
			return data.message;
		}
		if ( data && data.data && typeof data.data.message === 'string' && data.data.message ) {
			return data.data.message;
		}
		if ( ! response.ok ) {
			return 'Diagnostics run failed (HTTP ' + response.status + ( response.statusText ? ' ' + response.statusText : '' ) + ').';
		}
		return 'Diagnostics run failed: the server returned an unexpected response.';
	}

	/**
	 * Inserts an error notice near the button.
	 *
	 * Diagnostics page: above the first results section. Dashboard: above the
	 * Quick Actions card. Fallback: directly above the button.
	 *
	 * @param {HTMLElement} button  The button element.
	 * @param {string}      message The error message.
	 */
	function showErrorNotice( button, message ) {
		try {
			const existing = document.querySelector( '.scalyn-diagnostics-notice' );
			if ( existing && existing.parentNode ) {
				existing.parentNode.removeChild( existing );
			}
			const notice = createErrorNotice( settings().errorPrefix || 'Error running diagnostics:', message );
			const container = document.querySelector( '.scalyn-health-run' )
				|| document.querySelector( '.scalyn-diagnostics-section' )
				|| button.closest( '.scalyn-card' )
				|| button;
			if ( container && container.parentNode ) {
				container.parentNode.insertBefore( notice, container );
			}
		} catch ( e ) {
			// Never let notice rendering prevent the button from being restored.
			console.error( e );
		}
	}

	/**
	 * Creates an error notice element.
	 *
	 * @param {string} prefix   The error prefix text.
	 * @param {string} message  The error message.
	 * @return {HTMLElement} The notice element.
	 */
	function createErrorNotice( prefix, message ) {
		const notice = document.createElement( 'div' );
		notice.className = 'notice notice-error scalyn-diagnostics-notice';
		notice.setAttribute( 'role', 'status' );
		notice.setAttribute( 'aria-live', 'polite' );
		notice.innerHTML = '<p><strong>' + escapeHtml( prefix ) + '</strong> ' + escapeHtml( message ) + '</p>';
		return notice;
	}

	/**
	 * Simple HTML escape helper.
	 *
	 * @param {string} text Text to escape.
	 * @return {string} Escaped text.
	 */
	function escapeHtml( text ) {
		const map = {
			'&': '&amp;',
			'<': '&lt;',
			'>': '&gt;',
			'"': '&quot;',
			"'": '&#039;',
		};
		return String( text ).replace( /[&<>"']/g, function( char ) {
			return map[ char ];
		} );
	}

	/** Enhance existing read-only timeline links without changing their fallback. */
	function initTimelineDrawer() {
		const dialog = document.querySelector( '.scalyn-timeline-drawer' );
		if ( ! dialog || typeof dialog.showModal !== 'function' || ! window.AbortController ) {
			return;
		}
		const content = dialog.querySelector( '[data-scalyn-timeline-content]' );
		const loading = dialog.querySelector( '[data-scalyn-loading]' );
		const error = dialog.querySelector( '[data-scalyn-load-error]' );
		const fullPage = dialog.querySelector( '[data-scalyn-full-page]' );
		let controller;
		let opener;
		dialog.querySelector( '[data-scalyn-close]' ).addEventListener( 'click', function() { dialog.close(); } );
		dialog.addEventListener( 'close', function() {
			if ( controller ) { controller.abort(); }
			content.replaceChildren();
			if ( opener && opener.isConnected ) { opener.focus(); }
		} );
		document.querySelectorAll( '[data-scalyn-timeline]' ).forEach( function( link ) {
			link.addEventListener( 'click', async function( event ) {
				if ( event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) { return; }
				const url = new URL( link.href, window.location.href );
				if ( url.origin !== window.location.origin ) { return; }
				event.preventDefault();
				if ( controller ) { controller.abort(); }
				controller = new AbortController();
				const request = controller;
				opener = link;
				content.replaceChildren();
				loading.hidden = false;
				error.hidden = true;
				fullPage.href = url.href;
				dialog.showModal();
				const timer = window.setTimeout( function() { request.abort(); }, 20000 );
				try {
					// The existing admin page enforces VIEW_LOGS and escapes allowlisted data.
					const response = await fetch( url.href, { credentials: 'same-origin', cache: 'no-store', signal: request.signal } );
					if ( ! response.ok || response.redirected ) { throw new Error( 'Timeline unavailable' ); }
					const doc = new DOMParser().parseFromString( await response.text(), 'text/html' );
					const detail = doc.querySelector( '.scalyn-timeline-detail' );
					if ( ! detail ) { throw new Error( 'Timeline unavailable' ); }
					if ( request !== controller || ! dialog.open ) { return; }
					// Import only the server-rendered view, never admin chrome or scripts.
					detail.querySelectorAll( 'script, style, iframe, object, embed, [data-scalyn-full-page-only]' ).forEach( function( node ) { node.remove(); } );
					content.replaceChildren( ...Array.from( detail.children ).map( function( node ) { return document.importNode( node, true ); } ) );
				} catch ( failure ) {
					if ( request === controller && dialog.open ) { error.hidden = false; }
				} finally {
					window.clearTimeout( timer );
					if ( request === controller ) { loading.hidden = true; }
				}
			} );
		} );
	}

	function initConnectionTest() {
		var emailForm = document.getElementById( 'scalyn-test-email-form' );
		if ( emailForm ) {
			var sendButton = emailForm.querySelector( 'button[type="submit"]' );
			var sendLabel = sendButton.textContent;
			var sending = document.querySelector( '.scalyn-test-email-pending' );
			var result = document.querySelector( '.scalyn-test-email-result' );
			emailForm.addEventListener( 'submit', function ( event ) {
				if ( sendButton.disabled ) { event.preventDefault(); return; }
				sendButton.disabled = true;
				sendButton.textContent = sendButton.dataset.sendingLabel;
				emailForm.setAttribute( 'aria-busy', 'true' );
				sending.hidden = false;
				result.hidden = true;
			} );
			window.addEventListener( 'pageshow', function () {
				sendButton.disabled = false;
				sendButton.textContent = sendLabel;
				emailForm.removeAttribute( 'aria-busy' );
				sending.hidden = true;
				result.hidden = false;
			} );
		}
		var form = document.getElementById( 'scalyn-connection-test' );
		if ( ! form ) { return; }
		var button = form.querySelector( 'button[type="submit"]' );
		var label = button.querySelector( '[data-connection-button-label]' );
		var original = label.textContent;
		var pending = document.querySelector( '.scalyn-connection-pending' );
		form.addEventListener( 'submit', function ( event ) {
			if ( button.disabled ) { event.preventDefault(); return; }
			button.disabled = true;
			label.textContent = button.dataset.testingLabel;
			form.setAttribute( 'aria-busy', 'true' );
			pending.hidden = false;
		} );
		window.addEventListener( 'pageshow', function () {
			button.disabled = false;
			label.textContent = original;
			form.removeAttribute( 'aria-busy' );
			pending.hidden = true;
		} );
	}

	function initAdmin() {
		const reportScope = document.getElementById( 'report-provider-scope' );
		const reportProvider = document.getElementById( 'report-provider' );
		if ( reportScope && reportProvider ) {
			const updateReportProvider = function() {
				reportProvider.disabled = reportScope.value !== 'specific';
				reportProvider.required = reportScope.value === 'specific';
			};
			reportScope.addEventListener( 'change', updateReportProvider );
			updateReportProvider();
		}
		const auditSize = document.getElementById( 'scalyn-audit-per-page' );
		if ( auditSize && auditSize.form && typeof auditSize.form.requestSubmit === 'function' ) {
			auditSize.addEventListener( 'change', function() {
				const action = new URL( auditSize.form.action );
				action.hash = 'scalyn-audit-records';
				auditSize.form.action = action.toString();
				auditSize.form.requestSubmit();
			} );
		}
		const pageSize = document.getElementById( 'scalyn-filter-per-page' );
		if ( pageSize && pageSize.form && typeof pageSize.form.requestSubmit === 'function' ) {
			pageSize.addEventListener( 'change', function() {
				const action = new URL( pageSize.form.action );
				action.hash = 'scalyn-log-results-heading';
				pageSize.form.action = action.toString();
				pageSize.form.requestSubmit();
			} );
		}
		const routingEnabled = document.getElementById( 'scalyn-routing-enabled' );
		const routingRules = document.getElementById( 'scalyn-routing-rules' );
		const routingNotice = document.getElementById( 'scalyn-routing-disabled' );
		if ( routingEnabled && routingRules && routingNotice ) {
			const updateRouting = function() {
				routingRules.disabled = ! routingEnabled.checked;
				routingNotice.hidden = routingEnabled.checked;
			};
			routingEnabled.addEventListener( 'change', updateRouting );
			updateRouting();
		}
		initApiWizard();
		initConnectionTest();
		initDiagnosticsButton();
		initTimelineDrawer();
	}

	// Initialize when DOM is ready.
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initAdmin );
	} else {
		initAdmin();
	}
} )();
