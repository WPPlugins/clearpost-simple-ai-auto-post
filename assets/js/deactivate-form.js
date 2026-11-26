/**
 * The Deactivate link for ClearPost opens a small form: one checkbox, "Send this to ClearPost", unchecked by default.
 * Checked, the link carries saiap_send_report=1 and the plugin sends one report (includes/deactivation-hook.php). With no
 * script, the link deactivates and nothing is sent.
 */
( function () {
	var words = window.saiapDeactivateForm;
	// No <dialog> here: the link stays as it is, deactivating with nothing sent.
	if ( ! words || typeof window.HTMLDialogElement === 'undefined' ) {
		return;
	}
	var row = document.querySelector( 'tr[data-plugin="' + words.plugin + '"]' );
	var link = row && row.querySelector( '.deactivate a' );
	if ( ! link ) {
		return;
	}
	link.addEventListener( 'click', function ( event ) {
		event.preventDefault();
		var dialog = document.createElement( 'dialog' );
		dialog.setAttribute( 'aria-label', words.title );
		dialog.style.maxWidth = '440px';
		var h = document.createElement( 'h2' );
		h.textContent = words.title;
		h.style.marginTop = '0';
		var p = document.createElement( 'p' );
		p.textContent = words.what;
		var label = document.createElement( 'label' );
		var box = document.createElement( 'input' );
		box.type = 'checkbox';
		box.name = 'saiap_send_report';
		label.appendChild( box );
		label.appendChild( document.createTextNode( ' ' + words.send ) );
		var actions = document.createElement( 'p' );
		var go = document.createElement( 'a' );
		go.className = 'button button-primary';
		go.textContent = words.deactivate;
		go.href = link.href;
		go.addEventListener( 'click', function () {
			if ( box.checked ) {
				go.href = link.href + ( link.href.indexOf( '?' ) === -1 ? '?' : '&' ) + 'saiap_send_report=1';
			}
		} );
		var cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'button';
		cancel.style.marginLeft = '8px';
		cancel.textContent = words.cancel;
		cancel.addEventListener( 'click', function () {
			dialog.close();
		} );
		// Cancel or Esc: nothing left behind.
		dialog.addEventListener( 'close', function () {
			dialog.remove();
		} );
		actions.appendChild( go );
		actions.appendChild( cancel );
		[ h, p, label, actions ].forEach( function ( el ) {
			dialog.appendChild( el );
		} );
		document.body.appendChild( dialog );
		dialog.showModal();
	} );
}() );
