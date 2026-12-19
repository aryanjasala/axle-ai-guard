/**
 * Tools > AI Guard: the overview cards, kill switch toggles, the calls table and its detail dialog.
 *
 * JS hooks (through wp.hooks, read on each use so later scripts can add them):
 *
 * - filter axleAiGuard.overviewCards ( cards ): the cards on the Overview tab. Each is
 *   { id, label, value, kind } where kind is number or cost.
 * - filter axleAiGuard.callColumns ( columns ): the columns of the Calls table. Each is
 *   { key, label, render( call ) } and render returns text or a DOM node.
 * - filter axleAiGuard.formatCost ( text, micros, currency ): how a cost is shown.
 * - action axleAiGuard.killSwitchToggled ( result ): a kill switch changed; result is
 *   { scope, subject, on, changed }.
 */
( function () {
	'use strict';

	const data = window.axleAiGuardData || {};
	const __ = window.wp && window.wp.i18n ? window.wp.i18n.__ : ( text ) => text;

	function hooks() {
		return window.wp && window.wp.hooks ? window.wp.hooks : null;
	}

	function filter( name, value, ...args ) {
		const h = hooks();
		return h ? h.applyFilters( name, value, ...args ) : value;
	}

	function action( name, ...args ) {
		const h = hooks();
		if ( h ) {
			h.doAction( name, ...args );
		}
	}

	function formatCost( micros, currency ) {
		const amount = micros / 1000000;
		const decimals = 0 !== micros && Math.abs( amount ) < 0.01 ? 4 : 2;
		const text = currency + ' ' + amount.toLocaleString( undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals } );
		return filter( 'axleAiGuard.formatCost', text, micros, currency );
	}

	function el( tag, attrs, children ) {
		const node = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ key, value ] ) => {
			if ( 'text' === key ) {
				node.textContent = value;
			} else {
				node.setAttribute( key, value );
			}
		} );
		( children || [] ).forEach( ( child ) => node.append( child instanceof window.Node ? child : document.createTextNode( String( child ) ) ) );
		return node;
	}

	function renderCards() {
		const list = document.querySelector( '[data-aag-cards]' );
		if ( ! list || ! data.cards ) {
			return;
		}
		const cards = filter( 'axleAiGuard.overviewCards', data.cards.slice() );
		list.textContent = '';
		cards.forEach( ( card ) => {
			const value = 'cost' === card.kind ? formatCost( Number( card.value ) || 0, data.currency ) : Number( card.value || 0 ).toLocaleString();
			const tone = 'blocked' === String( card.id ).split( '-' ).pop() && Number( card.value ) > 0 ? ' axle-stat--warning' : '';
			list.append(
				el( 'div', { class: 'axle-stat aag-card' + tone, 'data-card': card.id }, [
					el( 'span', { class: 'axle-stat__value aag-card-value', text: value } ),
					el( 'span', { class: 'axle-stat__label aag-card-label', text: card.label } ),
				] )
			);
		} );
	}

	function announce( message ) {
		let region = document.querySelector( '.aag-live' );
		if ( ! region ) {
			region = el( 'div', { class: 'aag-live screen-reader-text', role: 'status', 'aria-live': 'polite' } );
			document.body.append( region );
		}
		region.textContent = message;
	}

	function speak( message ) {
		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( message );
		}
	}

	let confirmCount = 0;

	/**
	 * Shows the in-place confirm step after a form, and moves focus into it.
	 *
	 * @param {HTMLFormElement}  form      The form that waits for the confirm.
	 * @param {HTMLElement|null} submitter The button that submitted it, if any.
	 */
	function openConfirm( form, submitter ) {
		const old = form.parentNode.querySelector( '[data-aag-confirm-box]' );
		if ( old ) {
			old.remove();
		}
		confirmCount++;
		const id = 'aag-confirm-' + confirmCount;
		const box = el( 'div', { class: 'axle-confirm axle-confirm--danger', role: 'group', 'aria-labelledby': id, tabindex: '-1', 'data-aag-confirm-box': '1' }, [
			el( 'p', {}, [ el( 'strong', { id, text: form.dataset.confirmTitle || __( 'Are you sure?', 'axle-ai-guard' ) } ) ] ),
			el( 'p', { text: form.dataset.confirmBody || '' } ),
			el( 'p', { class: 'axle-actions' }, [
				el( 'button', { type: 'button', class: 'button axle-button--danger', 'data-aag-yes': '1', text: form.dataset.confirmYes || __( 'Continue', 'axle-ai-guard' ) } ),
				el( 'button', { type: 'button', class: 'button', 'data-aag-no': '1', text: __( 'Cancel', 'axle-ai-guard' ) } ),
			] ),
		] );
		const close = () => {
			box.remove();
			if ( submitter ) {
				submitter.focus();
			}
		};
		box.querySelector( '[data-aag-no]' ).addEventListener( 'click', close );
		box.querySelector( '[data-aag-yes]' ).addEventListener( 'click', () => {
			form.dataset.aagConfirmed = '1';
			box.remove();
			if ( form.requestSubmit ) {
				form.requestSubmit( submitter || undefined );
			} else {
				form.submit();
			}
		} );
		box.addEventListener( 'keydown', ( e ) => {
			if ( 'Escape' === e.key ) {
				close();
			}
		} );
		form.insertAdjacentElement( 'afterend', box );
		box.focus();
		speak( box.textContent );
	}

	document.addEventListener( 'submit', ( event ) => {
		const confirmForm = event.target.closest( '[data-aag-confirm]' );
		if ( confirmForm && ! confirmForm.dataset.aagConfirmed ) {
			const needsTrigger = 'deny' === confirmForm.dataset.aagConfirm;
			if ( ! needsTrigger || ( event.submitter && event.submitter.hasAttribute( 'data-aag-confirm-trigger' ) ) ) {
				event.preventDefault();
				openConfirm( confirmForm, event.submitter );
				return;
			}
		}
		if ( confirmForm ) {
			delete confirmForm.dataset.aagConfirmed;
		}

		const form = event.target.closest( '.aag-kill-form' );
		const button = form && form.querySelector( '.aag-kill-toggle' );
		if ( ! button || ! window.wp || ! window.wp.apiFetch ) {
			return;
		}
		event.preventDefault();
		button.disabled = true;
		button.setAttribute( 'aria-busy', 'true' );
		const spinner = el( 'span', { class: 'spinner is-active aag-spinner' } );
		button.after( spinner );

		window.wp
			.apiFetch( {
				path: '/axle-ai-guard/v1/kill',
				method: 'POST',
				data: { scope: button.dataset.scope, subject: button.dataset.subject, on: '1' === button.dataset.on },
			} )
			.then( ( result ) => {
				action( 'axleAiGuard.killSwitchToggled', result );
				announce( result.on ? __( 'Switched off.', 'axle-ai-guard' ) : __( 'Switched back on.', 'axle-ai-guard' ) );
				speak( result.on ? __( 'Switched off.', 'axle-ai-guard' ) : __( 'Switched back on.', 'axle-ai-guard' ) );
				// The status, the notice and the admin bar all change: load the screen again, with the notice and its Undo link.
				const url = new URL( data.screen || window.location.href, window.location.href );
				url.searchParams.set( 'done', result.on ? 'kill_on' : 'kill_off' );
				url.searchParams.set( 'k_scope', button.dataset.scope );
				url.searchParams.set( 'k_subject', button.dataset.subject );
				window.location.assign( url.toString() );
			} )
			.catch( ( error ) => {
				button.disabled = false;
				button.removeAttribute( 'aria-busy' );
				spinner.remove();
				const message = ( ( error && error.message ) || __( 'That did not work.', 'axle-ai-guard' ) ) + ' ' + __( 'Reload the page and try again.', 'axle-ai-guard' );
				announce( message );
				speak( message );
				form.after( el( 'span', { class: 'notice notice-error inline aag-error', role: 'alert', text: message } ) );
			} );
	} );

	/**
	 * The Axle tone of a call status.
	 *
	 * @param {string} status ok, error, blocked or pending.
	 */
	function statusTone( status ) {
		const tones = { ok: 'good', error: 'error', blocked: 'error', pending: 'info' };
		return tones[ status ] || 'neutral';
	}

	/**
	 * Parses the escaped <time> markup AxleUi::relative_time() printed on the server.
	 *
	 * @param {string} html The markup, or an empty value.
	 */
	function trusted( html ) {
		if ( ! html ) {
			return null;
		}
		const template = document.createElement( 'template' );
		template.innerHTML = html;
		return template.content;
	}

	function defaultColumns() {
		return [
			{ key: 'started_at', label: __( 'When', 'axle-ai-guard' ), render: ( call ) => trusted( call.when ) || call.started_at },
			{ key: 'caller', label: __( 'Caller', 'axle-ai-guard' ), render: ( call ) => el( 'code', { text: call.caller } ) },
			{ key: 'status', label: __( 'Status', 'axle-ai-guard' ), render: ( call ) => el( 'span', { class: 'axle-badge axle-badge--' + statusTone( call.status ) + ' aag-pill aag-pill-' + call.status, text: call.status + ( call.block_rule ? ': ' + call.block_rule : '' ) } ) },
			{ key: 'model', label: __( 'Provider and model', 'axle-ai-guard' ), render: ( call ) => [ call.provider, call.model ].filter( Boolean ).join( ' / ' ) || '-' },
			{ key: 'tokens', label: __( 'Tokens', 'axle-ai-guard' ), render: ( call ) => call.total_tokens.toLocaleString() + ( call.estimated ? ' ' + __( '(estimated)', 'axle-ai-guard' ) : '' ) },
			{ key: 'cost', label: __( 'Cost', 'axle-ai-guard' ), render: ( call ) => formatCost( call.cost_micros, call.currency || data.currency ) },
			{ key: 'context', label: __( 'Context', 'axle-ai-guard' ), render: ( call ) => call.context },
			{
				key: 'details',
				label: __( 'Details', 'axle-ai-guard' ),
				render: ( call ) =>
					el( 'button', { type: 'button', class: 'button button-small aag-detail-button', 'data-id': String( call.id ), 'aria-haspopup': 'dialog' }, [
						__( 'Details', 'axle-ai-guard' ),
						el( 'span', { class: 'screen-reader-text', text: ' #' + call.id } ),
					] ),
			},
		];
	}

	function renderCalls() {
		const holder = document.querySelector( '[data-aag-calls]' );
		if ( ! holder || ! data.calls ) {
			return;
		}
		// eslint-disable-next-line @wordpress/no-unused-vars-before-return -- the callColumns filter runs on every render, even with no calls, as before.
		const columns = filter( 'axleAiGuard.callColumns', defaultColumns() );
		if ( ! data.calls.length ) {
			holder.textContent = '';
			holder.classList.remove( 'axle-card' );
			holder.removeAttribute( 'aria-busy' );
			holder.append( el( 'div', { class: 'axle-empty aag-empty' }, [ el( 'p', { text: __( 'No calls match these filters. Clear a filter, or wait for a plugin to make an AI call.', 'axle-ai-guard' ) } ) ] ) );
			return;
		}
		const table = el( 'table', { class: 'widefat striped aag-table aag-calls-table' } );
		const scroll = el( 'div', { class: 'axle-scroll', tabindex: '0', role: 'region', 'aria-label': __( 'Calls', 'axle-ai-guard' ) } );
		const head = el( 'tr' );
		columns.forEach( ( column ) => head.append( el( 'th', { scope: 'col', 'data-column': column.key, text: column.label } ) ) );
		table.append( el( 'thead', {}, [ head ] ) );

		const body = el( 'tbody' );
		data.calls.forEach( ( call ) => {
			const row = el( 'tr', { 'data-id': String( call.id ) } );
			columns.forEach( ( column ) => {
				const value = column.render ? column.render( call ) : call[ column.key ];
				row.append( el( 'td', { 'data-column': column.key }, [ value instanceof window.Node ? value : String( value ?? '' ) ] ) );
			} );
			body.append( row );
		} );
		table.append( body );
		scroll.append( table );
		holder.textContent = '';
		holder.append( scroll );
		holder.removeAttribute( 'aria-busy' );
	}

	function detailList( call ) {
		const profile = call.profile || {};
		const findings = Object.entries( profile.findings || {} )
			.map( ( [ id, count ] ) => id + ': ' + count + ' (' + ( ( profile.actions || {} )[ id ] || '' ) + ')' )
			.join( ', ' );
		const redacted = Object.entries( profile.redacted || {} )
			.map( ( [ id, count ] ) => id + ': ' + count )
			.join( ', ' );
		const rows = [
			[ __( 'Status', 'axle-ai-guard' ), call.status + ( call.block_rule ? ': ' + call.block_rule : '' ) + ( call.error_code ? ' (' + call.error_code + ')' : '' ) ],
			[ __( 'Caller', 'axle-ai-guard' ), call.caller + ' (' + call.caller_type + ')' ],
			[ __( 'Attributed from', 'axle-ai-guard' ), call.caller_file || '-' ],
			[ __( 'Context and user', 'axle-ai-guard' ), call.context + ( call.user_id ? ', #' + call.user_id : '' ) ],
			[ __( 'Provider and model', 'axle-ai-guard' ), [ call.provider, call.model ].filter( Boolean ).join( ' / ' ) || '-' ],
			[ __( 'Tokens', 'axle-ai-guard' ), call.prompt_tokens + ' in, ' + call.completion_tokens + ' out, ' + call.thought_tokens + ' thought' ],
			[ __( 'Cost', 'axle-ai-guard' ), formatCost( call.cost_micros, call.currency || data.currency ) ],
			[ __( 'Timing and HTTP', 'axle-ai-guard' ), call.duration_ms + ' ms, HTTP ' + ( call.http_status || '-' ) + ', ' + call.request_bytes + ' B sent, ' + call.response_bytes + ' B received' ],
			[ __( 'Messages', 'axle-ai-guard' ), String( profile.messages ?? '-' ) + ( profile.chars ? ' (' + Object.entries( profile.chars ).map( ( [ role, n ] ) => role + ' ' + n + ' chars' ).join( ', ' ) + ')' : '' ) ],
			[ __( 'Files', 'axle-ai-guard' ), ( profile.files || [] ).map( ( file ) => file.mime + ' ' + file.bytes + ' B' ).join( ', ' ) || '-' ],
			[ __( 'Findings', 'axle-ai-guard' ), findings || '-' ],
			[ __( 'Redacted', 'axle-ai-guard' ), redacted || '-' ],
			[ __( 'Preview', 'axle-ai-guard' ), null === call.preview || undefined === call.preview ? __( 'Not stored', 'axle-ai-guard' ) : call.preview ],
		];
		const list = el( 'dl', { class: 'axle-facts aag-detail' } );
		rows.forEach( ( [ term, value ] ) => list.append( el( 'dt', { text: term } ), el( 'dd', { text: value } ) ) );
		return list;
	}

	let opener = null;

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '.aag-detail-button' );
		const dialog = document.querySelector( '.aag-modal' );
		if ( button && dialog && window.wp && window.wp.apiFetch ) {
			opener = button;
			const body = dialog.querySelector( '[data-aag-detail]' );
			body.textContent = '';
			body.setAttribute( 'aria-busy', 'true' );
			body.append( el( 'span', { class: 'spinner is-active aag-spinner' } ), ' ' + __( 'Loading the call', 'axle-ai-guard' ) );
			dialog.showModal();
			window.wp
				.apiFetch( { path: '/axle-ai-guard/v1/calls/' + button.dataset.id } )
				.then( ( call ) => {
					body.textContent = '';
					body.removeAttribute( 'aria-busy' );
					body.append( detailList( call ) );
				} )
				.catch( () => {
					body.textContent = __( 'This call could not be loaded. Close the dialog and try again, or reload the page.', 'axle-ai-guard' );
					body.removeAttribute( 'aria-busy' );
					speak( body.textContent );
				} );
			return;
		}
		if ( event.target.closest( '.aag-modal-close' ) && dialog ) {
			dialog.close();
		}
	} );

	document.addEventListener(
		'close',
		( event ) => {
			if ( event.target.classList && event.target.classList.contains( 'aag-modal' ) && opener ) {
				opener.focus();
			}
		},
		true
	);

	function start() {
		const done = document.querySelector( '.aag-done' );
		if ( done ) {
			speak( done.textContent.trim() );
		}
		renderCards();
		renderCalls();

		// A filter added later, by a script that loads after this one, redraws what it changes.
		const h = hooks();
		if ( h ) {
			h.addAction( 'hookAdded', 'axleAiGuard/redraw', ( name ) => {
				if ( 'string' === typeof name && 0 === name.indexOf( 'axleAiGuard.' ) ) {
					renderCards();
					renderCalls();
				}
			} );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
