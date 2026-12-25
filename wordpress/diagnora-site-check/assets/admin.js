/**
 * Diagnora Site Check admin script. Plain JavaScript, no jQuery.
 * Run check calls admin-ajax with the nonce from the button's data attributes.
 * Copy button uses the clipboard API with a fallback.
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

	function showMessage( box, text, isError ) {
		if ( ! box ) {
			return;
		}
		box.textContent = text;
		box.hidden = ! text;
		box.classList.toggle( 'is-error', !! isError );
	}

	function initRun() {
		var button = document.getElementById( 'wpsdc-run' );
		if ( ! button ) {
			return;
		}
		var spinner = document.getElementById( 'wpsdc-spinner' );
		var box = document.getElementById( 'wpsdc-message' );
		var target = document.getElementById( 'wpsdc-report' );

		button.addEventListener( 'click', function () {
			if ( button.disabled ) {
				return;
			}
			button.disabled = true;
			if ( spinner ) {
				spinner.classList.add( 'is-active' );
			}
			showMessage( box, button.getAttribute( 'data-running' ) || '', false );

			var body = new URLSearchParams();
			body.append( 'action', 'wpsdc_run' );
			body.append( 'nonce', button.getAttribute( 'data-nonce' ) || '' );

			fetch( button.getAttribute( 'data-ajax-url' ), {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			} )
				.then( function ( res ) {
					return res.json().catch( function () {
						throw new Error( 'bad-reply' );
					} );
				} )
				.then( function ( json ) {
					if ( json && json.success && json.data && typeof json.data.html === 'string' ) {
						// The server builds this HTML with every remote value escaped.
						target.innerHTML = json.data.html;
						showMessage( box, '', false );
					} else {
						var msg = json && json.data && json.data.message ? json.data.message : button.getAttribute( 'data-failed' );
						showMessage( box, msg, true );
					}
				} )
				.catch( function ( err ) {
					var bad = err && 'bad-reply' === err.message;
					showMessage( box, ( bad ? button.getAttribute( 'data-bad-reply' ) : button.getAttribute( 'data-failed' ) ) || '', true );
				} )
				.then( function () {
					button.disabled = false;
					if ( spinner ) {
						spinner.classList.remove( 'is-active' );
					}
				} );
		} );
	}

	function initCreate() {
		var button = document.getElementById( 'wpsdc-create' );
		var box = document.getElementById( 'wpsdc-code-box' );
		var code = document.getElementById( 'wpsdc-code' );
		var message = document.getElementById( 'wpsdc-create-message' );
		if ( ! button || ! box || ! code ) {
			return;
		}
		button.addEventListener( 'click', function () {
			if ( button.disabled ) {
				return;
			}
			button.disabled = true;
			showMessage( message, '', false );

			var body = new URLSearchParams();
			body.append( 'action', 'wpsdc_create_code' );
			body.append( 'nonce', button.getAttribute( 'data-nonce' ) || '' );

			fetch( button.getAttribute( 'data-ajax-url' ), {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			} )
				.then( function ( res ) {
					return res.json();
				} )
				.then( function ( json ) {
					if ( json && json.success && json.data && typeof json.data.code === 'string' ) {
						// The code is shown once. It is only kept in this page, never stored by the site.
						code.textContent = json.data.code;
						box.hidden = false;
					} else {
						var msg = json && json.data && json.data.message ? json.data.message : button.getAttribute( 'data-failed' );
						showMessage( message, msg, true );
					}
				} )
				.catch( function () {
					showMessage( message, button.getAttribute( 'data-failed' ) || '', true );
				} )
				.then( function () {
					button.disabled = false;
				} );
		} );
	}

	function fallbackCopy( el ) {
		var range = document.createRange();
		range.selectNodeContents( el );
		var sel = window.getSelection();
		sel.removeAllRanges();
		sel.addRange( range );
		var ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		}
		sel.removeAllRanges();
		return ok;
	}

	function initCopy() {
		var button = document.getElementById( 'wpsdc-copy' );
		var code = document.getElementById( 'wpsdc-code' );
		if ( ! button || ! code ) {
			return;
		}
		var label = button.querySelector( 'span' );
		var original = label ? label.textContent : '';

		function done( ok ) {
			if ( label ) {
				label.textContent = ok ? button.getAttribute( 'data-copied' ) : button.getAttribute( 'data-copy-failed' );
				window.setTimeout( function () {
					label.textContent = original;
				}, 2500 );
			}
		}

		button.addEventListener( 'click', function () {
			var text = code.textContent.trim();
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then(
					function () {
						done( true );
					},
					function () {
						done( fallbackCopy( code ) );
					}
				);
			} else {
				done( fallbackCopy( code ) );
			}
		} );
	}

	ready( function () {
		initRun();
		initCreate();
		initCopy();
	} );
}() );
