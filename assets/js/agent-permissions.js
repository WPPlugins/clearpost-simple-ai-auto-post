/**
 * Settings: "What you've let ClearPost do". One kind per row, Ask each time or
 * Always allow. The page reloads once the backend has saved the choice.
 */
( function () {
	document.addEventListener( 'click', function ( event ) {
		var btn = event.target.closest( '.saiap-permissions__btn' );
		if ( ! btn || btn.disabled || btn.getAttribute( 'aria-pressed' ) === 'true' ) {
			return;
		}
		var card = btn.closest( '.saiap-permissions' );
		var row = btn.closest( '.saiap-permissions__row' );
		var note = row.querySelector( '.saiap-permissions__note' );
		// Every row waits while one choice is saved: the page reloads after it.
		var buttons = card.querySelectorAll( '.saiap-permissions__btn' );
		buttons.forEach( function ( b ) {
			b.disabled = true;
		} );
		note.hidden = true;

		var body = new FormData();
		body.append( 'action', 'saiap_agent_permission_set' );
		body.append( 'nonce', card.dataset.nonce );
		body.append( 'action_type', row.dataset.type );
		body.append( 'always', btn.dataset.always );

		fetch( card.dataset.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					throw new Error( ( res && res.data && res.data.message ) || '' );
				}
				// The row and "Changed recently" beside the rules are drawn from the backend's read: reload so both show
				// the saved choice (D47), as the other Settings saves do.
				window.location.reload();
			} )
			.catch( function ( err ) {
				note.textContent = err.message || 'That did not go through, so nothing changed. Try again in a minute.';
				note.hidden = false;
				buttons.forEach( function ( b ) {
					b.disabled = b.hasAttribute( 'data-locked' );
				} );
			} );
	} );
} )();

/**
 * Settings: what a customer is worth, and how often and where I email you
 * (POST /api/site-agent/settings through admin-ajax). A value is shown as the
 * backend saved it: the page reloads after a save.
 */
( function () {
	function root( el ) {
		return el.closest( '.saiap-settings' );
	}
	function save( el, field, value ) {
		var r = root( el );
		var body = new FormData();
		body.append( 'action', 'saiap_agent_settings_save' );
		body.append( 'nonce', r.dataset.nonce );
		body.append( 'field', field );
		body.append( 'value', value );
		return fetch( r.dataset.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( res ) {
				return res.json();
			} )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					throw new Error( ( res && res.data && res.data.message ) || '' );
				}
				return res.data;
			} );
	}
	function editorFor( btn ) {
		var host = btn.closest( '.cp-conn, .cp-grp__h' );
		var next = host && host.nextElementSibling;
		return next && next.matches( 'form.saiap-settings-edit' ) ? next : null;
	}
	document.addEventListener( 'click', function ( event ) {
		// "Connect an assistant" opens the assistant's setup under its row, and closes it again.
		var assist = event.target.closest( '.saiap-settings-assistant-open' );
		if ( assist ) {
			var body = document.getElementById( assist.getAttribute( 'aria-controls' ) );
			if ( body ) {
				body.hidden = ! body.hidden;
				assist.setAttribute( 'aria-expanded', String( ! body.hidden ) );
			}
			return;
		}
		var open = event.target.closest( '.saiap-settings-open' );
		if ( open ) {
			var form = editorFor( open );
			if ( ! form ) {
				return;
			}
			form.hidden = ! form.hidden;
			open.setAttribute( 'aria-expanded', String( ! form.hidden ) );
			if ( ! form.hidden ) {
				form.querySelector( 'input' ).focus();
			}
			return;
		}
		var cancel = event.target.closest( '.saiap-settings-cancel' );
		if ( cancel ) {
			var f = cancel.closest( 'form' );
			f.hidden = true;
			var host = f.previousElementSibling;
			var b = host && host.querySelector( '.saiap-settings-open' );
			if ( b ) {
				b.setAttribute( 'aria-expanded', 'false' );
				b.focus();
			}
		}
	} );
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target.closest( 'form.saiap-settings-edit' );
		if ( ! form ) {
			return;
		}
		event.preventDefault();
		var note = form.querySelector( '.saiap-settings-edit__note' );
		// With no estimate yet the other numbers build on the average order (the backend needs it first).
		if ( '0' === form.dataset.first ) {
			note.textContent = form.closest( '.cp-grp' ).querySelector( 'form[data-first="1"] input' ).value ? 'Save the average order first.' : 'Start with the average order.';
			return;
		}
		var buttons = form.querySelectorAll( 'button' );
		buttons.forEach( function ( b ) {
			b.disabled = true;
		} );
		note.textContent = '';
		save( form, form.dataset.field, form.querySelector( 'input' ).value )
			.then( function () {
				window.location.reload();
			} )
			.catch( function ( err ) {
				note.textContent = err.message || 'That did not go through, so nothing changed.';
				buttons.forEach( function ( b ) {
					b.disabled = false;
				} );
			} );
	} );
	// Pause the agent (D3): saved, then the page shows it as the backend has it.
	document.addEventListener( 'click', function ( event ) {
		var btn = event.target.closest( '.saiap-settings-pause__btn' );
		if ( ! btn || btn.disabled ) {
			return;
		}
		var note = btn.parentNode.querySelector( '.saiap-settings-pause__note' );
		btn.disabled = true;
		note.hidden = true;
		save( btn, 'paused', btn.dataset.value )
			.then( function () {
				window.location.reload();
			} )
			.catch( function ( err ) {
				note.textContent = err.message || 'That did not go through, so nothing changed.';
				note.hidden = false;
				btn.disabled = false;
			} );
	} );
	// Publish time, and posts a week at most (D3): saved, then the page shows it as the backend has it.
	document.addEventListener( 'click', function ( event ) {
		var btn = event.target.closest( '.saiap-settings-publish__choice button' );
		if ( ! btn || btn.disabled || btn.getAttribute( 'aria-pressed' ) === 'true' ) {
			return;
		}
		var group = btn.closest( '.saiap-settings-publish__choice' );
		var note = group.parentNode.querySelector( '.saiap-settings-publish__note' );
		var buttons = group.querySelectorAll( 'button' );
		buttons.forEach( function ( b ) {
			b.disabled = true;
		} );
		note.hidden = true;
		save( btn, group.dataset.field || 'publish_time', btn.dataset.value )
			.then( function () {
				window.location.reload();
			} )
			.catch( function ( err ) {
				note.textContent = err.message || 'That did not go through, so nothing changed.';
				note.hidden = false;
				buttons.forEach( function ( b ) {
					b.disabled = false;
				} );
			} );
	} );
	document.addEventListener( 'change', function ( event ) {
		var input = event.target.closest( '.saiap-settings-cadence input[type=radio]' );
		if ( ! input ) {
			return;
		}
		var group = input.closest( '.saiap-settings-cadence' );
		var note = group.parentNode.querySelector( '.saiap-settings-cadence__note' );
		var was = group.querySelector( 'label.is-on input' );
		note.hidden = true;
		save( input, 'email_cadence', input.value )
			.then( function ( settings ) {
				group.querySelectorAll( 'label' ).forEach( function ( l ) {
					var on = l.querySelector( 'input' ).value === settings.email.cadence;
					l.classList.toggle( 'is-on', on );
					// Parity contract state (test-harness/parity/CONTRACT.md): invisible.
					l.setAttribute( 'data-cp-state', on ? 'on' : '' );
				} );
			} )
			.catch( function ( err ) {
				if ( was ) {
					was.checked = true;
				}
				note.textContent = err.message || 'That did not go through, so nothing changed.';
				note.hidden = false;
			} );
	} );
} )();
