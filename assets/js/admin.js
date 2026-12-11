/**
 * WM Warp – admin page behaviour.
 *
 * Texts come translated from PHP in data attributes, so no JS translations are needed.
 */
( function () {
	'use strict';

	// Presets of media files (4.13 A, 9.2): the field of own extensions only with "Only these extensions".
	var presetsBox = function ( box ) {
		var only = box.querySelector( '[data-wm-warp-only]' );
		var custom = box.querySelector( '[data-wm-warp-only-custom]' );
		var update = function () {
			custom.hidden = 'custom' !== only.value;
		};
		only.addEventListener( 'change', update );
		update();
	};

	// Copy button: data-wm-warp-copy="<id of the field>", data-wm-warp-copied="<label after copying>".
	document.querySelectorAll( '[data-wm-warp-copy]' ).forEach( function ( button ) {
		var label = button.textContent;

		button.addEventListener( 'click', function () {
			var field = document.getElementById( button.getAttribute( 'data-wm-warp-copy' ) );

			if ( ! field ) {
				return;
			}

			var done = function () {
				button.textContent = button.getAttribute( 'data-wm-warp-copied' ) || label;
				window.setTimeout( function () {
					button.textContent = label;
				}, 2000 );
			};

			// Older way, for browsers or frames where the Clipboard API is not allowed.
			var fallback = function () {
				field.focus();
				field.select();

				try {
					if ( document.execCommand( 'copy' ) ) {
						done();
					}
				} catch ( error ) {
					// The text stays selected, the user can copy it by hand.
				}
			};

			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( field.value ).then( done, fallback );
			} else {
				fallback();
			}
		} );
	} );

	// Debug: one log entry as text for an agent (AI) — the environment of this site, the entry and the
	// other entries of the same run.
	document.querySelectorAll( '[data-wm-warp-debug]' ).forEach( function ( debug ) {
		var head = debug.querySelector( '[data-wm-warp-debug-head]' );

		var fallback = function ( text ) {
			var area = document.createElement( 'textarea' );
			area.value = text;
			area.setAttribute( 'readonly', '' );
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild( area );
			area.select();
			var done = false;
			try {
				done = document.execCommand( 'copy' );
			} catch ( e ) {
				done = false;
			}
			area.remove();
			return done ? Promise.resolve() : Promise.reject( new Error( 'copy' ) );
		};

		debug.querySelectorAll( '[data-wm-warp-copy]' ).forEach( function ( button ) {
			var label = button.innerHTML;
			button.addEventListener( 'click', function () {
				var entry = button.closest( 'li' );
				var related = entry.querySelector( '[data-wm-warp-related]' );
				var parts = [];
				if ( head ) {
					parts.push( head.textContent );
				}
				parts.push( 'Entry:', entry.querySelector( '[data-wm-warp-entry]' ).textContent );
				if ( related ) {
					parts.push( 'Other entries of the same run:', related.textContent );
				}
				var text = parts.join( String.fromCharCode( 10, 10 ) ) + String.fromCharCode( 10 );
				// The clipboard of the browser may wait for a permission that never comes: after 2 s the old way.
				var copy = navigator.clipboard && window.isSecureContext ? Promise.race( [
					navigator.clipboard.writeText( text ),
					new Promise( function ( resolve, reject ) {
						window.setTimeout( reject, 2000 );
					} ),
				] ).catch( function () {
					return fallback( text );
				} ) : fallback( text );

				copy.then( function () {
					button.textContent = debug.getAttribute( 'data-copied' );
				} ).catch( function () {
					button.textContent = debug.getAttribute( 'data-copy-failed' );
					entry.querySelector( 'details' ).open = true;
				} ).then( function () {
					window.setTimeout( function () {
						button.innerHTML = label;
					}, 2500 );
				} );
			} );
		} );
	} );

	// A filter that applies itself when changed (history of migrations).
	document.querySelectorAll( 'select[data-wm-warp-autosubmit]' ).forEach( function ( select ) {
		select.addEventListener( 'change', function () {
			select.form.submit();
		} );
	} );

	// Confirmation before submitting a form: data-wm-warp-confirm="<question>".
	document.querySelectorAll( 'form[data-wm-warp-confirm]' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			if ( ! window.confirm( form.getAttribute( 'data-wm-warp-confirm' ) ) ) {
				event.preventDefault();
			}
		} );
	} );

	// List of sites: ask every site for its current Warp version, one after another, and update its badge.
	// A site that cannot be reached keeps the badge from the last handshake.
	document.querySelectorAll( '[data-wm-warp-status]' ).forEach( function ( list ) {
		var sites = Array.prototype.slice.call( list.querySelectorAll( '[data-connection]' ) );

		var update = function ( site, status ) {
			var badge = site.querySelector( '[data-wm-warp-version]' );

			if ( ! badge ) {
				return;
			}

			badge.classList.toggle( 'wm-warp__badge--danger', ! status.reachable );

			if ( ! status.compatible ) {
				badge.textContent = list.getAttribute( 'data-incompatible' );
				badge.title = status.message;
				badge.hidden = false;
			} else if ( ! status.reachable ) {
				// Wrong server password, the site is down, Warp is off there…: the reason on hover.
				badge.textContent = list.getAttribute( 'data-unreachable' );
				badge.title = status.message;
				badge.hidden = false;
			} else if ( status.version ) {
				badge.textContent = badge.getAttribute( 'data-label' ).replace( '%s', status.version );
				badge.title = badge.getAttribute( 'data-title' );
				badge.hidden = status.version === list.getAttribute( 'data-version' );
			}
		};

		var next = function () {
			var site = sites.shift();

			if ( ! site ) {
				return;
			}

			var body = new FormData();
			body.append( 'action', list.getAttribute( 'data-action' ) );
			body.append( 'nonce', list.getAttribute( 'data-nonce' ) );
			body.append( 'connection', site.getAttribute( 'data-connection' ) );

			fetch( list.getAttribute( 'data-ajax' ), { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( result ) {
					if ( result && result.success ) {
						update( site, result.data );
					}
				} )
				.catch( function () {} )
				.then( next );
		};

		next();
	} );

	// IP address of the other server: hints about Cloudflare while the section is open.
	document.querySelectorAll( '[data-wm-warp-probe]' ).forEach( function ( section ) {
		var form = section.closest( 'form' );
		var key = form ? form.querySelector( '[name="key"]' ) : null;
		var ip = section.querySelector( '[name="ip"]' );
		var siteHint = section.querySelector( '[data-wm-warp-probe-site]' );
		var ipHint = section.querySelector( '[data-wm-warp-probe-ip]' );
		var timer = 0;
		var asked = '';

		if ( ! key || ! ip || ! siteHint || ! ipHint ) {
			return;
		}

		var probe = function () {
			var query = key.value.trim() + '\n' + ip.value.trim();

			if ( ! section.open || '' === key.value.trim() || query === asked ) {
				return;
			}

			asked = query;

			var body = new FormData();
			body.append( 'action', section.getAttribute( 'data-action' ) );
			body.append( 'nonce', section.getAttribute( 'data-nonce' ) );
			body.append( 'key', key.value.trim() );
			body.append( 'ip', ip.value.trim() );

			fetch( section.getAttribute( 'data-ajax' ), { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( result ) {
					if ( result && result.success && query === asked ) {
						siteHint.hidden = ! result.data.site;
						ipHint.hidden = ! result.data.ip;
					}
				} )
				.catch( function () {
					// Hints only; connecting works without them.
				} );
		};

		var later = function () {
			window.clearTimeout( timer );
			timer = window.setTimeout( probe, 400 );
		};

		section.addEventListener( 'toggle', probe );
		key.addEventListener( 'change', probe );
		ip.addEventListener( 'input', later );
		probe();
	} );

	// Migration: the form starts it, then the page calls the server step by step until it ends.
	document.querySelectorAll( '[data-wm-warp-migration]' ).forEach( function ( root ) {
		var form = root.querySelector( '[data-wm-warp-migration-form]' );

		if ( ! form ) {
			return;
		}

		var ajaxUrl = root.getAttribute( 'data-ajax' );
		var nonce = root.getAttribute( 'data-nonce' );
		// HTTP statuses of proxies in front of the site, and pauses before asking again after a lost connection.
		var PROXY_ERRORS = [ 502, 503, 504, 520, 521, 522, 523, 524 ];
		var RETRY_DELAYS = [ 2000, 4000, 8000, 15000, 30000 ];
		// Random mark of this page's migration: tells whether a Start whose answer got lost did start it.
		var token = '';
		// Key of this migration: Confirm and Undo work with it even when a pull logged the user out.
		var key = '';
		var running = false;
		var cancelling = false;
		var baseTitle = document.title;
		var part = function ( name ) {
			return root.querySelector( '[data-wm-warp-' + name + ']' );
		};
		var show = function ( name ) {
			[ 'progress', 'result', 'final', 'failure' ].forEach( function ( other ) {
				part( other ).hidden = other !== name;
			} );
			form.hidden = true;
			// The direction cannot change once the migration started.
			root.querySelectorAll( '.wm-warp__switch' ).forEach( function ( element ) {
				element.hidden = true;
			} );
		};
		var formError = function ( message ) {
			var box = part( 'form-error' );
			box.querySelector( 'p' ).textContent = message;
			box.hidden = false;
			// The submit bar sticks to the bottom of the screen, so the message may be out of sight.
			box.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			form.querySelectorAll( 'button[type="submit"]' ).forEach( function ( button ) {
				button.disabled = false;
				button.classList.remove( 'is-busy' );
			} );
		};

		var request = function ( command, data ) {
			var body = data || new FormData();
			body.append( 'action', 'wm_warp_migration' );
			body.append( 'command', command );
			body.append( 'nonce', nonce );
			if ( key ) {
				body.append( 'key', key );
			}

			return fetch( ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.json().catch( function () {
						var failure = new Error( 'HTTP ' + response.status );
						failure.status = response.status;
						// A proxy (e.g. Cloudflare) answered instead of this site: the connection, not PHP, failed.
						failure.network = -1 !== PROXY_ERRORS.indexOf( response.status );
						if ( failure.network ) {
							failure.message = root.getAttribute( 'data-network-command' );
						}
						throw failure;
					} );
				}, function () {
					// The browser got no answer at all ("Failed to fetch"): show a clear message instead.
					var failure = new Error( root.getAttribute( 'data-network-command' ) );
					failure.network = true;
					throw failure;
				} )
				.then( function ( json ) {
					if ( ! json || ! json.success ) {
						throw new Error( json && json.data && json.data.message ? json.data.message : 'Error' );
					}
					if ( json.data.nonce ) {
						nonce = json.data.nonce;
					}
					if ( json.data.key ) {
						key = json.data.key;
					}
					if ( 'boolean' === typeof json.data.logged_in ) {
						part( 'logged-out' ).hidden = json.data.logged_in;
					}
					return json.data;
				} );
		};

		// Stages: each item shows its label, a mark and, for screen readers, its state.
		var renderStages = function ( stages ) {
			var list = part( 'stages' );

			if ( ! list ) {
				return;
			}

			list.textContent = '';
			stages.forEach( function ( stage ) {
				var item = document.createElement( 'li' );
				item.className = 'wm-warp__stage wm-warp__stage--' + stage.status;

				var mark = document.createElement( 'span' );
				mark.className = 'wm-warp__stage-mark' + ( 'done' === stage.status ? ' dashicons dashicons-yes' : '' );
				mark.setAttribute( 'aria-hidden', 'true' );
				item.appendChild( mark );
				item.appendChild( document.createTextNode( stage.label ) );

				if ( 'pending' !== stage.status ) {
					var state = document.createElement( 'span' );
					state.className = 'screen-reader-text';
					state.textContent = ' (' + list.getAttribute( 'data-' + stage.status ) + ')';
					item.appendChild( state );
				}

				if ( 'active' === stage.status ) {
					item.setAttribute( 'aria-current', 'step' );
				}

				list.appendChild( item );
			} );
		};

		var render = function ( progress ) {
			part( 'phase' ).textContent = progress.phase;
			part( 'bar' ).value = progress.percent;
			part( 'percent' ).textContent = progress.percent + ' %';
			part( 'stats' ).textContent = progress.stats;
			renderStages( progress.stages || [] );
			document.title = progress.percent + ' % · ' + root.querySelector( 'h2' ).textContent.trim();
		};

		var finish = function ( progress ) {
			running = false;
			document.title = baseTitle;

			if ( 'done' === progress.status ) {
				var download = part( 'download' );
				if ( download && progress.download ) {
					download.href = progress.download;
					root.setAttribute( 'data-package', progress.package );
				}
				part( 'summary' ).textContent = progress.summary;
				var warnings = part( 'warnings' );
				warnings.textContent = '';
				( progress.warnings || [] ).forEach( function ( text ) {
					var item = document.createElement( 'li' );
					item.textContent = text;
					warnings.appendChild( item );
				} );
				warnings.hidden = ! warnings.children.length;
				show( 'result' );
			} else if ( 'failed' === progress.status && progress.error ) {
				root.querySelector( '[data-wm-warp-error-message]' ).textContent = progress.error.message;
				root.querySelector( '[data-wm-warp-error-where]' ).textContent = progress.error.where;
				root.querySelector( '[data-wm-warp-error-details]' ).textContent = progress.error.details;
				show( 'failure' );
			} else {
				var text = root.querySelector( '[data-wm-warp-final-text]' );
				var key = 'rolled_back' === progress.status ? 'data-rolled-back' : ( 'cancelled' === progress.status ? 'data-cancelled' : 'data-confirmed' );
				text.textContent = progress.note || text.getAttribute( key );
				show( 'final' );
			}
		};

		var networkFailure = function ( attribute ) {
			finish( { status: 'failed', error: { message: root.getAttribute( attribute ), where: '', details: '' } } );
		};

		// The connection was lost during a step: ask for the state after a pause and go on while the run runs.
		// The server lets only one step work at a time, so repeating a step that is still working is safe.
		var resume = function ( attempt ) {
			if ( attempt >= RETRY_DELAYS.length ) {
				networkFailure( 'data-network-lost' );
				return;
			}

			window.setTimeout( function () {
				var data = new FormData();
				data.append( 'interrupted', '1' );
				request( 'status', data ).then( function ( progress ) {
					render( progress );
					if ( 'running' === progress.status ) {
						step();
					} else {
						finish( progress );
					}
				} ).catch( function ( error ) {
					if ( error.network ) {
						resume( attempt + 1 );
					} else {
						finish( { status: 'failed', error: { message: error.message, where: '', details: '' } } );
					}
				} );
			}, RETRY_DELAYS[ attempt ] );
		};

		var step = function () {
			request( cancelling ? 'cancel' : 'step' ).then( function ( progress ) {
				render( progress );
				if ( progress.busy ) {
					// The previous step is still working on the server.
					window.setTimeout( step, RETRY_DELAYS[ 0 ] );
				} else if ( 'running' === progress.status ) {
					step();
				} else {
					finish( progress );
				}
			} ).catch( function ( error ) {
				if ( error.network ) {
					resume( 0 );
					return;
				}
				// PHP may have stopped the step (memory, time): show why instead of the bare HTTP status.
				// HTTP 500 means PHP ended, so the server may close the run; never repeat the step here,
				// after a timeout of a proxy it might still be running.
				var data = new FormData();
				if ( 500 === error.status ) {
					data.append( 'crashed', '1' );
				}
				request( 'status', data ).then( function ( progress ) {
					if ( 'failed' === progress.status && progress.error ) {
						render( progress );
						finish( progress );
						return;
					}
					throw error;
				} ).catch( function () {
					finish( { status: 'failed', error: { message: error.message, where: '', details: '' } } );
				} );
			} );
		};

		var rules = part( 'rules' );
		var template = root.querySelector( '[data-wm-warp-rule-template]' );

		// Find & replace is missing when there is no database, e.g. a package with files only.
		if ( rules && template && part( 'add-rule' ) ) {
			part( 'add-rule' ).addEventListener( 'click', function () {
				rules.appendChild( template.content.cloneNode( true ) );
				rules.lastElementChild.querySelector( 'input' ).focus();
			} );

			rules.addEventListener( 'click', function ( event ) {
				var remove = event.target.closest( '[data-wm-warp-remove-rule]' );
				if ( remove ) {
					remove.closest( 'tr' ).remove();
				}
			} );
		}

		// Fields of the form as the server gets them; flags of custom rows as the indexes of the rows that have them.
		var collect = function () {
			var data = new FormData( form );
			form.querySelectorAll( 'input[name="find[]"]' ).forEach( function ( input, index ) {
				var row = input.closest( 'tr' );
				[ 'case', 'regex' ].forEach( function ( flag ) {
					if ( row.querySelector( '[data-wm-warp-flag="' + flag + '"]' ).checked ) {
						data.append( flag + '[]', String( index ) );
					}
				} );
			} );
			return data;
		};

		// Saved settings (4.8) fill the form before its sections are set up: what is not saved is off.
		var savedFields = root.getAttribute( 'data-saved-fields' );
		if ( savedFields ) {
			var fields = [];
			try {
				fields = JSON.parse( savedFields );
			} catch ( e ) {
				fields = [];
			}
			var values = function ( name ) {
				return fields.filter( function ( pair ) {
					return pair[ 0 ] === name;
				} ).map( function ( pair ) {
					return pair[ 1 ];
				} );
			};
			var saved = {};
			fields.forEach( function ( pair ) {
				saved[ pair[ 0 ] ] = true;
			} );

			form.querySelectorAll( 'input[name], select[name]' ).forEach( function ( field ) {
				var name = field.name;
				if ( 'hidden' === field.type || /^(find|replace)\[\]$/.test( name ) ) {
					return;
				}
				var list = values( name );
				if ( 'checkbox' === field.type || 'radio' === field.type ) {
					// A radio group that was not saved (a new field) keeps its default, and so do the smart
					// options in settings saved before them.
					var fresh = field.hasAttribute( 'data-wm-warp-smart' ) && ! saved.smart;
					if ( ! fresh && ( 'radio' !== field.type || saved[ name ] ) ) {
						field.checked = -1 !== list.indexOf( field.value );
					}
				} else if ( 'SELECT' === field.tagName && field.multiple ) {
					Array.prototype.forEach.call( field.options, function ( option ) {
						option.selected = -1 !== list.indexOf( option.value );
					} );
				} else if ( list.length ) {
					field.value = list[ 0 ];
				}
			} );

			if ( rules && template ) {
				var cases = values( 'case[]' );
				var regexes = values( 'regex[]' );
				var replaces = values( 'replace[]' );
				values( 'find[]' ).forEach( function ( find, index ) {
					rules.appendChild( template.content.cloneNode( true ) );
					var row = rules.lastElementChild;
					row.querySelector( 'input[name="find[]"]' ).value = find;
					row.querySelector( 'input[name="replace[]"]' ).value = replaces[ index ] || '';
					row.querySelector( '[data-wm-warp-flag="case"]' ).checked = -1 !== cases.indexOf( String( index ) );
					row.querySelector( '[data-wm-warp-flag="regex"]' ).checked = -1 !== regexes.indexOf( String( index ) );
				} );
			}

		}

		// Sections with a checkbox in the legend: Database, Media, Themes, Plugins.
		form.querySelectorAll( '[data-wm-warp-group-toggle]' ).forEach( function ( toggle ) {
			var update = function () {
				var group = toggle.closest( '[data-wm-warp-group]' );
				group.querySelector( '[data-wm-warp-group-body]' ).hidden = ! toggle.checked;
				group.classList.toggle( 'is-off', ! toggle.checked );
				if ( 'database' === toggle.name ) {
					form.querySelectorAll( '[data-wm-warp-database-only]' ).forEach( function ( section ) {
						section.hidden = ! toggle.checked;
					} );
				}
			};
			toggle.addEventListener( 'change', update );
			update();
		} );

		// More options of the database: the collapsed summary lists what differs from migrating everything.
		form.querySelectorAll( '[data-wm-warp-more]' ).forEach( function ( more ) {
			var summary = more.querySelector( '[data-wm-warp-more-summary]' );
			var update = function () {
				var parts = [];
				more.querySelectorAll( 'input[type="checkbox"]' ).forEach( function ( box ) {
					if ( box.checked && box.hasAttribute( 'data-wm-warp-on' ) ) {
						parts.push( box.getAttribute( 'data-wm-warp-on' ) );
					} else if ( ! box.checked && box.hasAttribute( 'data-wm-warp-off' ) ) {
						parts.push( box.getAttribute( 'data-wm-warp-off' ) );
					}
				} );
				summary.textContent = parts.length ? parts.join( ', ' ) : summary.getAttribute( 'data-none' );
			};
			more.addEventListener( 'change', update );
			update();
		} );

		// Presets of media files (4.13 A): the field of own extensions only with "Only these extensions".
		form.querySelectorAll( '[data-wm-warp-presets]' ).forEach( presetsBox );

		form.querySelectorAll( 'input[name="uploads_mode"]' ).forEach( function ( radio ) {
			radio.addEventListener( 'change', function () {
				part( 'since' ).hidden = 'since' !== form.querySelector( 'input[name="uploads_mode"]:checked' ).value;
			} );
		} );

		// Plugins and themes: the list shows what the mode transfers; checkboxes only for selecting.
		form.querySelectorAll( '[data-wm-warp-items]' ).forEach( function ( box ) {
			var update = function () {
				var checked = box.querySelector( 'input[type="radio"]:checked' );
				var mode = checked ? checked.value : 'all';
				var visible = 0;
				box.querySelectorAll( '.wm-warp__item' ).forEach( function ( row ) {
					row.hidden = 'active' === mode && '1' !== row.getAttribute( 'data-active' );
					row.querySelector( '[data-wm-warp-item-check]' ).hidden = 'selected' !== mode && 'except' !== mode;
					visible += row.hidden ? 0 : 1;
				} );
				var list = box.querySelector( '.wm-warp__items' );
				var empty = box.querySelector( '[data-wm-warp-items-empty]' );
				if ( list && empty ) {
					list.hidden = 0 === visible;
					empty.hidden = 0 !== visible;
				}
			};
			box.querySelectorAll( 'input[type="radio"]' ).forEach( function ( radio ) {
				radio.addEventListener( 'change', update );
			} );
			update();
		} );

		form.querySelectorAll( 'input[name="mode"]' ).forEach( function ( radio ) {
			radio.addEventListener( 'change', function () {
				part( 'tables' ).hidden = 'selected' !== form.querySelector( 'input[name="mode"]:checked' ).value;
			} );
		} );

		var started = function ( progress ) {
			// The new migration confirmed the waiting one; its notice would now act on the new one.
			document.querySelectorAll( '.wm-warp__pending' ).forEach( function ( notice ) {
				notice.remove();
			} );
			running = true;
			render( progress );
			show( 'progress' );
			if ( 'running' === progress.status ) {
				step();
			} else {
				finish( progress );
			}
		};

		var randomToken = function () {
			var bytes = new Uint8Array( 16 );
			window.crypto.getRandomValues( bytes );
			return Array.prototype.map.call( bytes, function ( byte ) {
				return ( '0' + byte.toString( 16 ) ).slice( -2 );
			} ).join( '' );
		};

		// The answer to Start got lost: the run of this page goes on if the server started it.
		var recoverStart = function ( attempt ) {
			if ( attempt >= RETRY_DELAYS.length ) {
				formError( root.getAttribute( 'data-network-lost' ) );
				return;
			}

			window.setTimeout( function () {
				var data = new FormData();
				data.append( 'token', token );
				request( 'status', data ).then( function ( progress ) {
					if ( progress.token === token ) {
						started( progress );
					} else {
						formError( root.getAttribute( 'data-network-start' ) );
					}
				} ).catch( function ( error ) {
					if ( error.network ) {
						recoverStart( attempt + 1 );
					} else {
						// No run on the server: Start never arrived.
						formError( root.getAttribute( 'data-network-start' ) );
					}
				} );
			}, RETRY_DELAYS[ attempt ] );
		};

		// The button stays disabled until this script runs: a submit before it would reload the page without the plugin.
		form.querySelectorAll( '[data-wm-warp-ready]' ).forEach( function ( button ) {
			button.disabled = false;
		} );

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			part( 'form-error' ).hidden = true;
			form.querySelectorAll( 'button[type="submit"]' ).forEach( function ( button ) {
				button.disabled = true;
				button.classList.add( 'is-busy' );
			} );

			var data = collect();

			token = randomToken();
			data.append( 'token', token );

			request( 'start', data ).then( started ).catch( function ( error ) {
				if ( error.network ) {
					recoverStart( 0 );
				} else {
					formError( error.message );
				}
			} );
		} );

		// Save the settings of the form under a name; the same settings again replace the saved ones.
		var save = root.querySelector( '[data-wm-warp-save]' );
		if ( save ) {
			var saveForm = save.querySelector( '[data-wm-warp-save-form]' );
			var saveName = save.querySelector( '[data-wm-warp-save-name]' );
			var saveStatus = save.querySelector( '[data-wm-warp-save-status]' );
			var saveOpen = save.querySelector( '[data-wm-warp-save-open]' );
			var saveSubmit = save.querySelector( '[data-wm-warp-save-submit]' );

			saveOpen.addEventListener( 'click', function () {
				saveForm.hidden = false;
				saveOpen.hidden = true;
				saveOpen.setAttribute( 'aria-expanded', 'true' );
				saveName.focus();
			} );

			var sendSave = function () {
				var pairs = [];
				collect().forEach( function ( value, name ) {
					if ( 'string' === typeof value ) {
						pairs.push( [ name, value ] );
					}
				} );
				var body = new FormData();
				body.append( 'action', save.getAttribute( 'data-action' ) );
				body.append( 'nonce', save.getAttribute( 'data-nonce' ) );
				body.append( 'id', save.getAttribute( 'data-id' ) );
				body.append( 'connection', form.querySelector( 'input[name="connection"]' ).value );
				body.append( 'direction', form.querySelector( 'input[name="direction"]' ).value );
				body.append( 'name', saveName.value );
				body.append( 'fields', JSON.stringify( pairs ) );
				saveSubmit.disabled = true;
				saveStatus.classList.remove( 'is-error' );
				saveStatus.textContent = '';

				window.fetch( save.getAttribute( 'data-ajax' ), { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
					return response.json();
				} ).then( function ( answer ) {
					if ( ! answer || ! answer.success ) {
						throw new Error( answer && answer.data && answer.data.message ? answer.data.message : 'Error' );
					}
					save.setAttribute( 'data-id', answer.data.id );
					form.querySelectorAll( 'input[name="saved"]' ).forEach( function ( input ) {
						input.remove();
					} );
					var hidden = document.createElement( 'input' );
					hidden.type = 'hidden';
					hidden.name = 'saved';
					hidden.value = answer.data.id;
					form.appendChild( hidden );
					saveStatus.textContent = answer.data.message;
				} ).catch( function ( error ) {
					saveStatus.classList.add( 'is-error' );
					saveStatus.textContent = error.message;
				} ).then( function () {
					saveSubmit.disabled = false;
				} );
			};

			saveSubmit.addEventListener( 'click', sendSave );
			saveName.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					sendSave();
				}
			} );
		}

		// Filled from saved settings: the parts that follow a choice (tables, date) show it.
		if ( savedFields ) {
			form.querySelectorAll( 'input[type="radio"]:checked' ).forEach( function ( radio ) {
				radio.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
		}

		// Run of saved settings with one click from the list of sites.
		if ( root.hasAttribute( 'data-autostart' ) ) {
			form.requestSubmit();
		}

		part( 'cancel' ).addEventListener( 'click', function () {
			cancelling = true;
			part( 'cancel' ).disabled = true;
		} );

		root.querySelectorAll( '[data-wm-warp-command]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var question = button.getAttribute( 'data-confirm' );
				if ( question && ! window.confirm( question ) ) {
					return;
				}

				root.querySelectorAll( '[data-wm-warp-command]' ).forEach( function ( other ) {
					other.disabled = true;
				} );
				button.classList.add( 'is-busy' );

				request( button.getAttribute( 'data-wm-warp-command' ) ).then( finish ).catch( function ( error ) {
					finish( { status: 'failed', error: { message: error.message, where: '', details: '' } } );
				} );
			} );
		} );

		// Export: after Download the package can be deleted from the server (6.3b).
		var downloadLink = part( 'download' );
		var deleteButton = part( 'delete-package' );

		if ( downloadLink && deleteButton ) {
			downloadLink.addEventListener( 'click', function () {
				part( 'after-download' ).hidden = false;
			} );

			deleteButton.addEventListener( 'click', function () {
				if ( ! window.confirm( deleteButton.getAttribute( 'data-confirm' ) ) ) {
					return;
				}

				deleteButton.disabled = true;

				var body = new FormData();
				body.append( 'action', 'wm_warp_package' );
				body.append( 'command', 'delete' );
				body.append( 'nonce', root.getAttribute( 'data-package-nonce' ) );
				body.append( 'package', root.getAttribute( 'data-package' ) || '' );

				fetch( ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
					.then( function ( response ) {
						return response.json();
					} )
					.then( function ( json ) {
						if ( ! json || ! json.success ) {
							throw new Error( json && json.data && json.data.message ? json.data.message : 'Error' );
						}
						var text = root.querySelector( '[data-wm-warp-final-text]' );
						text.textContent = text.getAttribute( 'data-deleted' );
						show( 'final' );
					} )
					.catch( function ( error ) {
						deleteButton.disabled = false;
						window.alert( error.message );
					} );
			} );
		}

		window.addEventListener( 'beforeunload', function ( event ) {
			if ( running ) {
				event.preventDefault();
				event.returnValue = root.getAttribute( 'data-leave' );
			}
		} );
	} );

	// Import: the package is uploaded in parts (upload_max_filesize does not limit it), then the import form opens.
	document.querySelectorAll( '[data-wm-warp-upload]' ).forEach( function ( box ) {
		var inputs = box.querySelectorAll( '[data-wm-warp-upload-file]' );
		var progress = box.querySelector( '[data-wm-warp-upload-progress]' );
		var bar = progress.querySelector( 'progress' );
		var text = box.querySelector( '[data-wm-warp-upload-text]' );
		var errorBox = box.querySelector( '[data-wm-warp-upload-error]' );
		var chunk = parseInt( box.getAttribute( 'data-chunk' ), 10 ) || 1048576;
		var uploading = false;

		var fail = function ( message ) {
			uploading = false;
			inputs.forEach( function ( input ) {
				input.disabled = false;
				input.value = '';
			} );
			progress.hidden = true;
			errorBox.querySelector( 'p' ).textContent = message;
			errorBox.hidden = false;
		};

		var request = function ( body ) {
			return fetch( box.getAttribute( 'data-ajax' ), { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.json().catch( function () {
						throw new Error( 'HTTP ' + response.status );
					} );
				} )
				.then( function ( json ) {
					if ( ! json || ! json.success ) {
						var failure = new Error( json && json.data && json.data.message ? json.data.message : 'Error' );
						failure.final = true;
						throw failure;
					}
					return json.data;
				} );
		};

		// An SQL file becomes a package on the server in steps of a few seconds, then the import form opens.
		var convert = function ( file, id, attempt ) {
			var body = new FormData();
			body.append( 'action', 'wm_warp_package' );
			body.append( 'command', 'convert' );
			body.append( 'nonce', box.getAttribute( 'data-nonce' ) );
			body.append( 'package', id );
			body.append( 'name', file.name );

			request( body )
				.then( function ( data ) {
					bar.value = data.percent;
					text.textContent = data.text;

					if ( data.done ) {
						uploading = false;
						window.location.href = data.url;
						return;
					}
					convert( file, id, 0 );
				} )
				.catch( function ( error ) {
					if ( ! error.final && attempt < 3 ) {
						window.setTimeout( function () {
							convert( file, id, attempt + 1 );
						}, 2000 * ( attempt + 1 ) );
						return;
					}
					fail( error.message );
				} );
		};

		var send = function ( file, id, offset, attempt ) {
			var body = new FormData();
			body.append( 'action', 'wm_warp_package' );
			body.append( 'command', 'upload' );
			body.append( 'nonce', box.getAttribute( 'data-nonce' ) );
			body.append( 'package', id );
			body.append( 'name', file.name );
			body.append( 'offset', String( offset ) );
			body.append( 'total', String( file.size ) );
			body.append( 'chunk', file.slice( offset, offset + chunk ), 'chunk.bin' );

			var percent = Math.floor( 100 * offset / file.size );
			bar.value = percent;
			text.textContent = text.getAttribute( 'data-uploading' ).replace( '%1$s', file.name ).replace( '%2$s', percent + ' %' );

			request( body )
				.then( function ( data ) {
					if ( data.done ) {
						uploading = false;
						window.location.href = data.url;
						return;
					}

					if ( data.convert ) {
						text.textContent = text.getAttribute( 'data-checking' );
						convert( file, data.package, 0 );
						return;
					}

					if ( data.received >= file.size ) {
						text.textContent = text.getAttribute( 'data-checking' );
					}

					send( file, data.package, data.received, 0 );
				} )
				.catch( function ( error ) {
					// A network error: the same part is sent again a few times.
					if ( ! error.final && attempt < 3 ) {
						window.setTimeout( function () {
							send( file, id, offset, attempt + 1 );
						}, 2000 * ( attempt + 1 ) );
						return;
					}
					fail( error.message );
				} );
		};

		inputs.forEach( function ( input ) {
			input.addEventListener( 'change', function () {
				var file = input.files && input.files[ 0 ];

				if ( ! file ) {
					return;
				}

				errorBox.hidden = true;
				progress.hidden = false;
				bar.value = 0;
				inputs.forEach( function ( other ) {
					other.disabled = true;
				} );
				uploading = true;
				send( file, '', 0, 0 );
			} );
		} );

		// A complete backup among the packages (uploaded by FTP): its database is prepared first.
		document.querySelectorAll( '[data-wm-warp-convert]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				if ( uploading ) {
					return;
				}

				errorBox.hidden = true;
				progress.hidden = false;
				bar.value = 0;
				text.textContent = text.getAttribute( 'data-checking' );
				inputs.forEach( function ( other ) {
					other.disabled = true;
				} );
				uploading = true;
				progress.scrollIntoView( { block: 'center' } );
				convert( { name: button.getAttribute( 'data-name' ) }, button.getAttribute( 'data-wm-warp-convert' ), 0 );
			} );
		} );

		window.addEventListener( 'beforeunload', function ( event ) {
			if ( uploading ) {
				event.preventDefault();
				event.returnValue = box.getAttribute( 'data-leave' );
			}
		} );
	} );

	// Backups (9): the backup runs in steps of a few seconds; restore and delete of backups on the server.
	document.querySelectorAll( '[data-wm-warp-backups]' ).forEach( function ( root ) {
		root.querySelectorAll( '[data-wm-warp-presets]' ).forEach( presetsBox );

		var ajaxUrl = root.getAttribute( 'data-ajax' );
		var running = false;

		var post = function ( url, data ) {
			var body = new FormData();
			Object.keys( data ).forEach( function ( key ) {
				if ( Array.isArray( data[ key ] ) ) {
					data[ key ].forEach( function ( value ) {
						body.append( key + '[]', value );
					} );
				} else {
					body.append( key, data[ key ] );
				}
			} );

			return fetch( url, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.json().catch( function () {
						var broken = new Error( 'HTTP ' + response.status );
						broken.status = response.status;
						throw broken;
					} );
				} )
				.then( function ( json ) {
					if ( ! json || ! json.success ) {
						var failure = new Error( json && json.data && json.data.message ? json.data.message : 'Error' );
						failure.final = true;
						throw failure;
					}
					return json.data;
				} );
		};

		// An error page of the server instead of an answer: 500 = PHP stopped without a message of Warp
		// (repeating the step would not help); 502–504 and others of a proxy are still repeated.
		var serverError = function ( error ) {
			if ( error.status >= 500 ) {
				error.message = root.getAttribute( 'data-server-error' ).replace( '%s', error.status );
				error.final = 500 === error.status;
			}
			throw error;
		};

		var request = function ( command, data ) {
			return post( ajaxUrl, Object.assign( { action: 'wm_warp_backup', command: command, nonce: root.getAttribute( 'data-nonce' ) }, data || {} ) ).catch( serverError );
		};

		var fail = function ( box, message ) {
			box.querySelector( 'p' ).textContent = message;
			box.hidden = false;
		};

		// One backup at a time: while one runs, the other cards cannot start.
		var lock = function ( locked ) {
			root.querySelectorAll( '[data-wm-warp-ready]' ).forEach( function ( button ) {
				button.disabled = locked;
			} );
		};

		var cards = root.querySelectorAll( '[data-wm-warp-backup-card]' );

		cards.forEach( function ( card ) {
			var form = card.querySelector( '[data-wm-warp-backup-form]' );
			var progress = card.querySelector( '[data-wm-warp-backup-progress]' );
			var bar = progress.querySelector( 'progress' );
			var text = card.querySelector( '[data-wm-warp-backup-text]' );
			var result = card.querySelector( '[data-wm-warp-backup-result]' );
			var errorBox = card.querySelector( '[data-wm-warp-backup-error]' );
			var cancelButton = card.querySelector( '[data-wm-warp-backup-cancel]' );
			var cancelling = false;

			var reset = function ( message ) {
				running = false;
				progress.hidden = true;
				form.hidden = false;
				lock( false );
				if ( message ) {
					fail( errorBox, message );
				}
			};

			var done = function ( data ) {
				running = false;
				progress.hidden = true;
				card.querySelector( '[data-wm-warp-backup-summary]' ).textContent = data.text;
				card.querySelector( '[data-wm-warp-backup-download]' ).href = data.download;
				card.querySelector( '[data-wm-warp-backup-download-delete]' ).href = data.download_delete;
				result.hidden = false;
				lock( false );
			};

			var step = function ( attempt ) {
				if ( cancelling ) {
					request( 'cancel' ).then( function () {
						cancelling = false;
						reset( '' );
					} ).catch( function ( error ) {
						cancelling = false;
						reset( error.message );
					} );
					return;
				}

				request( 'step' ).then( function ( data ) {
					bar.value = data.percent;
					text.textContent = data.text;

					if ( data.done ) {
						done( data );
						return;
					}
					step( 0 );
				} ).catch( function ( error ) {
					// A network error: the step is repeated a few times (the server cuts what the lost step wrote).
					if ( ! error.final && attempt < 3 ) {
						window.setTimeout( function () {
							step( attempt + 1 );
						}, 2000 * ( attempt + 1 ) );
						return;
					}
					reset( error.message );
				} );
			};

			var showProgress = function () {
				running = true;
				lock( true );
				errorBox.hidden = true;
				form.hidden = true;
				result.hidden = true;
				progress.hidden = false;
				cancelButton.disabled = false;
			};

			// Database: the table choice.
			form.querySelectorAll( 'input[name="mode"]' ).forEach( function ( radio ) {
				radio.addEventListener( 'change', function () {
					card.querySelector( '[data-wm-warp-backup-tables]' ).hidden = 'selected' !== form.querySelector( 'input[name="mode"]:checked' ).value;
				} );
			} );

			// Files: the description of the preset, the groups of the custom choice and the presets of media.
			var preset = form.querySelector( '[data-wm-warp-backup-preset]' );
			var media = form.querySelector( '[data-wm-warp-backup-media]' );
			var mediaShown = function () {
				if ( ! media ) {
					return false;
				}
				if ( 'custom' === preset.value ) {
					var uploads = form.querySelector( 'input[name="parts"][value="uploads"]' );
					return !! uploads && uploads.checked;
				}
				return -1 !== media.getAttribute( 'data-presets' ).split( ' ' ).indexOf( preset.value );
			};
			var updateMedia = function () {
				if ( media ) {
					media.hidden = ! mediaShown();
				}
			};
			if ( preset ) {
				preset.addEventListener( 'change', function () {
					form.querySelector( '[data-wm-warp-backup-preset-description]' ).textContent = preset.selectedOptions[ 0 ].getAttribute( 'data-description' );
					form.querySelector( '[data-wm-warp-backup-parts]' ).hidden = 'custom' !== preset.value;
					updateMedia();
				} );
				form.querySelectorAll( 'input[name="parts"]' ).forEach( function ( box ) {
					box.addEventListener( 'change', updateMedia );
				} );
				updateMedia();
			}

			var collect = function () {
				var data = { note: form.querySelector( 'input[name="note"]' ).value };
				var type = form.querySelector( 'input[name="type"]' );

				// The complete backup has nothing to choose.
				if ( type && 'complete' === type.value ) {
					data.type = type.value;
					return data;
				}

				if ( type ) {
					data.type = type.value;
					data.preset = preset.value;
					data.parts = Array.prototype.map.call( form.querySelectorAll( 'input[name="parts"]:checked' ), function ( box ) {
						return box.value;
					} );
					data.excludes = form.querySelector( 'textarea[name="excludes"]' ).value;
					if ( mediaShown() ) {
						data.uploads_skip = Array.prototype.map.call( media.querySelectorAll( 'input[name="uploads_skip[]"]:checked' ), function ( box ) {
							return box.value;
						} );
						data.uploads_big_mb = media.querySelector( 'input[name="uploads_big_mb"]' ).value;
						data.uploads_only = media.querySelector( 'select[name="uploads_only"]' ).value;
						data.uploads_only_custom = media.querySelector( 'input[name="uploads_only_custom"]' ).value;
					}
					return data;
				}

				data.mode = form.querySelector( 'input[name="mode"]:checked' ).value;
				data.tables = Array.prototype.map.call( form.querySelector( 'select[name="tables[]"]' ).selectedOptions, function ( option ) {
					return option.value;
				} );
				data.compress = form.querySelector( 'input[name="compress"]' ).checked ? '1' : '';
				return data;
			};

			form.addEventListener( 'submit', function ( event ) {
				event.preventDefault();

				if ( running ) {
					return;
				}

				showProgress();
				bar.value = 0;

				request( 'start', collect() ).then( function ( data ) {
					bar.value = data.percent;
					text.textContent = data.text;

					if ( data.done ) {
						done( data );
						return;
					}
					step( 0 );
				} ).catch( function ( error ) {
					reset( error.message );
				} );
			} );

			cancelButton.addEventListener( 'click', function () {
				cancelling = true;
				cancelButton.disabled = true;
			} );

			// A backup that was running when the page was left continues.
			if ( root.getAttribute( 'data-running' ) === card.getAttribute( 'data-wm-warp-backup-card' ) ) {
				showProgress();
				step( 0 );
			}
		} );

		// The buttons stay disabled until this script runs: a submit before it would leave the page.
		if ( '' === root.getAttribute( 'data-running' ) ) {
			lock( false );
		}

		window.addEventListener( 'beforeunload', function ( event ) {
			if ( running ) {
				event.preventDefault();
				event.returnValue = root.getAttribute( 'data-leave' );
			}
		} );

		// Backups on the server.
		var restoreError = document.querySelector( '[data-wm-warp-restore-error]' );
		var restoreProgress = document.querySelector( '[data-wm-warp-restore-progress]' );

		document.querySelectorAll( '[data-wm-warp-backup-delete]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				if ( ! window.confirm( button.getAttribute( 'data-confirm' ) ) ) {
					return;
				}

				button.disabled = true;
				request( 'delete', { backup: button.getAttribute( 'data-wm-warp-backup-delete' ) } ).then( function () {
					window.location.reload();
				} ).catch( function ( error ) {
					button.disabled = false;
					fail( restoreError, error.message );
				} );
			} );
		} );

		// Restore: a database backup becomes a package by the Import of SQL, then the import form opens.
		var convert = function ( restore, attempt ) {
			post( ajaxUrl, { action: 'wm_warp_package', command: 'convert', nonce: restore.nonce, package: restore.package, name: restore.name } )
				.then( function ( data ) {
					restoreProgress.querySelector( 'progress' ).value = data.percent;
					restoreProgress.querySelector( '[data-wm-warp-restore-text]' ).textContent = data.text;

					if ( data.done ) {
						running = false;
						window.location.href = data.url;
						return;
					}
					convert( restore, 0 );
				} )
				.catch( function ( error ) {
					if ( ! error.final && attempt < 3 ) {
						window.setTimeout( function () {
							convert( restore, attempt + 1 );
						}, 2000 * ( attempt + 1 ) );
						return;
					}
					running = false;
					restoreProgress.hidden = true;
					document.querySelectorAll( '[data-wm-warp-restore]' ).forEach( function ( other ) {
						other.disabled = false;
					} );
					fail( restoreError, error.message );
				} );
		};

		document.querySelectorAll( '[data-wm-warp-restore]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				if ( running || ! window.confirm( button.getAttribute( 'data-confirm' ) ) ) {
					return;
				}

				running = true;
				restoreError.hidden = true;
				restoreProgress.hidden = false;
				document.querySelectorAll( '[data-wm-warp-restore]' ).forEach( function ( other ) {
					other.disabled = true;
				} );

				request( 'restore', { backup: button.getAttribute( 'data-wm-warp-restore' ) } ).then( function ( restore ) {
					// A ZIP of files is a package already: the import form opens at once.
					if ( restore.url ) {
						running = false;
						window.location.href = restore.url;
						return;
					}
					convert( restore, 0 );
				} ).catch( function ( error ) {
					running = false;
					restoreProgress.hidden = true;
					document.querySelectorAll( '[data-wm-warp-restore]' ).forEach( function ( other ) {
						other.disabled = false;
					} );
					fail( restoreError, error.message );
				} );
			} );
		} );
	} );

	// Prevent double submits while a connection is being made (it can take several seconds).
	document.querySelectorAll( '.wm-warp form:not([data-wm-warp-migration-form])' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			if ( event.defaultPrevented ) {
				return;
			}

			form.querySelectorAll( 'button[type="submit"]' ).forEach( function ( button ) {
				button.disabled = true;
				button.classList.add( 'is-busy' );
			} );
		} );
	} );
}() );
