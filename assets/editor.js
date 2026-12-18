/**
 * Axle Read-Only Mode in the block editor.
 *
 * - Locks Save and Publish while the site is frozen, and unlocks them when the
 *   Heartbeat reports the freeze has ended.
 * - Counts down before a planned freeze starts.
 * - Keeps what you type during a freeze: a copy waits in this browser, and when
 *   the freeze ends it is saved, unless the post changed on the server meanwhile.
 *   Then both versions are shown and you choose. Nothing is overwritten silently.
 *   The copy belongs to this site and this person, and is dropped after a few
 *   days. A copy from an earlier visit only goes into the editor when you say so.
 */
( function ( wp, $, settings ) {
	'use strict';

	var LOCK = 'axle-read-only-mode';
	var HEADS_UP = 'axle-read-only-mode-heads-up';
	var CHOICE = 'axle-read-only-mode-choice';
	var strings = settings.strings || {};
	var frozen = false;
	var announced = false;
	var upcoming = null;
	var offset = 0;
	var countdown;
	var storeTimer;
	var resolving = false;
	var keptThisVisit = false;

	function select( store ) {
		return wp.data.select( store );
	}

	function dispatch( store ) {
		return wp.data.dispatch( store );
	}

	function speak( text, politeness ) {
		if ( wp.a11y && text ) {
			wp.a11y.speak( text, politeness || 'polite' );
		}
	}

	/* The copy that waits in this browser. */

	var PREFIX = 'axle-read-only-mode:';
	var MAX_AGE = ( Number( settings.keepDays ) || 7 ) * 86400000;

	function key() {
		return PREFIX + ( settings.site || 1 ) + ':' + ( settings.user || 0 ) + ':post:' + select( 'core/editor' ).getCurrentPostId();
	}

	function parse( value ) {
		try {
			return JSON.parse( value || 'null' );
		} catch ( error ) {
			return null;
		}
	}

	function fresh( copy ) {
		return !! copy && Date.now() - Number( copy.time || 0 ) < MAX_AGE;
	}

	/**
	 * Drops copies that are too old, and moves a copy kept before copies had
	 * a site and a person to its new name. On a network that old copy cannot
	 * be told apart from another site's, so it is dropped.
	 */
	function tidy() {
		var legacy = PREFIX + 'post:' + select( 'core/editor' ).getCurrentPostId();
		var old;
		var name;
		var i;

		try {
			old = parse( window.localStorage.getItem( legacy ) );
			if ( old ) {
				window.localStorage.removeItem( legacy );
				if ( ! settings.multisite && fresh( old ) && ! window.localStorage.getItem( key() ) ) {
					window.localStorage.setItem( key(), JSON.stringify( old ) );
				}
			}

			for ( i = window.localStorage.length - 1; i >= 0; i-- ) {
				name = window.localStorage.key( i );
				if ( name && 0 === name.indexOf( PREFIX ) && ! fresh( parse( window.localStorage.getItem( name ) ) ) ) {
					window.localStorage.removeItem( name );
				}
			}
		} catch ( error ) {
			// Storage is blocked. Nothing was kept, so nothing to tidy.
		}
	}

	function readCopy() {
		var copy;

		try {
			copy = parse( window.localStorage.getItem( key() ) );
		} catch ( error ) {
			return null;
		}

		return fresh( copy ) ? copy : null;
	}

	function writeCopy( copy ) {
		try {
			window.localStorage.setItem( key(), JSON.stringify( copy ) );
		} catch ( error ) {
			// Storage is full or blocked. The edits still live in the editor.
		}
	}

	function clearCopy() {
		try {
			window.localStorage.removeItem( key() );
		} catch ( error ) {
			// Nothing to remove.
		}
	}

	function snapshot() {
		var editor = select( 'core/editor' );
		var previous = readCopy();

		return {
			title: editor.getEditedPostAttribute( 'title' ),
			excerpt: editor.getEditedPostAttribute( 'excerpt' ),
			content: editor.getEditedPostContent(),
			// What the server had when the first change was kept, so a change by someone else shows up later.
			base: previous && previous.base ? previous.base : editor.getCurrentPost().modified_gmt,
			time: Date.now(),
		};
	}

	function keepEdits() {
		window.clearTimeout( storeTimer );
		storeTimer = window.setTimeout( function () {
			if ( frozen && select( 'core/editor' ).isEditedPostDirty() ) {
				writeCopy( snapshot() );
				keptThisVisit = true;
			}
		}, 800 );
	}

	/* Resolving: the freeze is over and a copy is waiting. */

	function notify( status, message, id, actions ) {
		dispatch( 'core/notices' ).createNotice( status, message, {
			id: id,
			isDismissible: ! actions,
			actions: actions || [],
		} );
		speak( message, 'error' === status ? 'assertive' : 'polite' );
	}

	function serverModified() {
		var type = select( 'core/editor' ).getCurrentPostType();
		var id = select( 'core/editor' ).getCurrentPostId();

		return wp
			.apiFetch( { path: '/wp/v2/types/' + type + '?context=edit&_fields=rest_base' } )
			.then( function ( data ) {
				return wp.apiFetch( { path: '/wp/v2/' + data.rest_base + '/' + id + '?context=edit&_fields=modified_gmt' } );
			} )
			.then( function ( post ) {
				return post.modified_gmt;
			} );
	}

	function save() {
		dispatch( 'core/notices' ).removeNotice( CHOICE );

		return Promise.resolve( dispatch( 'core/editor' ).savePost() ).then( function () {
			if ( select( 'core/editor' ).didPostSaveRequestSucceed() ) {
				clearCopy();
				notify( 'success', strings.saved, CHOICE );
			} else {
				notify( 'error', strings.failed, CHOICE, [ { label: strings.saveNow, onClick: save } ] );
			}
		} );
	}

	/**
	 * Puts the kept copy in the editor. Without `chosen` it only does so when
	 * the editor holds no changes of its own, which is the case right after a
	 * freeze ends with the copy already open.
	 */
	function bring( copy, chosen ) {
		var editor = select( 'core/editor' );

		if ( editor.isEditedPostDirty() && ! chosen ) {
			return;
		}

		dispatch( 'core/editor' ).resetEditorBlocks( wp.blocks.parse( copy.content ) );
		dispatch( 'core/editor' ).editPost( { title: copy.title, excerpt: copy.excerpt } );
	}

	function useSaved() {
		clearCopy();
		window.location.reload();
	}

	function discard() {
		clearCopy();
		dispatch( 'core/notices' ).removeNotice( CHOICE );
	}

	/**
	 * A freeze ended and a copy waits.
	 *
	 * @param {boolean} earlier Whether the copy is from an earlier visit: then
	 *                          nothing goes into the editor until the person chooses.
	 */
	function resolve( earlier ) {
		var copy = readCopy();
		var editor = select( 'core/editor' );

		if ( ! copy || resolving ) {
			return;
		}

		// A copy this page did not keep is from an earlier visit, however the freeze ended.
		earlier = earlier || ! keptThisVisit;

		if ( ! editor.isEditedPostDirty() && copy.content === editor.getEditedPostContent() && copy.title === editor.getEditedPostAttribute( 'title' ) ) {
			clearCopy();
			return;
		}

		resolving = true;

		serverModified()
			.then( function ( modified ) {
				var when = new Date( copy.time ).toLocaleString();
				var saved = new Date( modified + 'Z' ).toLocaleString();

				if ( earlier ) {
					notify(
						'warning',
						modified === copy.base ? strings.earlier.replace( '%s', when ) : strings.earlierChanged.replace( '%1$s', when ).replace( '%2$s', saved ),
						CHOICE,
						[
							{
								label: strings.keepMine,
								onClick: function () {
									bring( copy, true );
									if ( frozen ) {
										// Still frozen: the copy is in the editor now, kept again, and saved when the freeze ends.
										dispatch( 'core/notices' ).removeNotice( CHOICE );
										keepEdits();
										return;
									}
									return save();
								},
							},
							{ label: strings.useSaved, onClick: discard },
						]
					);
					return;
				}

				if ( modified === copy.base ) {
					bring( copy );
					return save();
				}

				bring( copy );
				notify( 'warning', strings.conflict.replace( '%1$s', when ).replace( '%2$s', saved ), CHOICE, [
					{ label: strings.keepMine, onClick: save },
					{ label: strings.useSaved, onClick: useSaved },
				] );
			} )
			.catch( function () {
				notify( 'error', strings.failed, CHOICE, [
					{
						label: strings.saveNow,
						onClick: function () {
							resolve( earlier );
						},
					},
				] );
			} )
			.then( function () {
				resolving = false;
			} );
	}

	/* The freeze. */

	function whenLoaded( callback ) {
		var done = false;
		var unsubscribe = null;

		function check() {
			var editor = select( 'core/editor' );
			var post = editor.getCurrentPostId() ? editor.getCurrentPost() : null;

			if ( ! done && post && post.modified_gmt ) {
				done = true;
				if ( unsubscribe ) {
					unsubscribe();
				}
				callback();
			}
		}

		unsubscribe = wp.data.subscribe( check );
		check();
	}

	function apply( message ) {
		var editor = dispatch( 'core/editor' );
		var notices = dispatch( 'core/notices' );

		if ( message && ! frozen ) {
			editor.lockPostSaving( LOCK );
			editor.lockPostAutosaving( LOCK );
			notices.createWarningNotice( message + ' ' + strings.kept, { id: LOCK, isDismissible: false } );
			notices.removeNotice( HEADS_UP );
			speak( message, 'assertive' );
			keepEdits();
		} else if ( message && frozen ) {
			notices.createWarningNotice( message + ' ' + strings.kept, { id: LOCK, isDismissible: false } );
		} else if ( ! message && frozen ) {
			editor.unlockPostSaving( LOCK );
			editor.unlockPostAutosaving( LOCK );
			notices.removeNotice( LOCK );
			frozen = false;
			resolve( false );
		}

		frozen = !! message;
	}

	/* The countdown before a freeze starts. */

	function words( seconds ) {
		if ( seconds < 60 ) {
			return strings.under;
		}

		var minutes = Math.ceil( seconds / 60 );

		return ( 1 === minutes ? strings.one : strings.many ).replace( '%d', String( minutes ) );
	}

	function tick() {
		var notices = dispatch( 'core/notices' );

		if ( ! upcoming || frozen ) {
			window.clearInterval( countdown );
			notices.removeNotice( HEADS_UP );
			return;
		}

		var left = Math.max( 0, Math.round( ( upcoming.start * 1000 - ( Date.now() + offset ) ) / 1000 ) );
		var text = left > 0 ? ( strings[ upcoming.area ] || strings.all ).replace( '%s', words( left ) ) : strings.now;

		notices.createWarningNotice( text, { id: HEADS_UP, isDismissible: false } );

		if ( ! announced ) {
			announced = true;
			speak( text, 'assertive' );
		}

		if ( left > 0 && left < 120 && wp.heartbeat ) {
			wp.heartbeat.interval( 'fast' );
		}
	}

	function headsUp( data ) {
		upcoming = data || null;
		window.clearInterval( countdown );

		if ( ! upcoming ) {
			dispatch( 'core/notices' ).removeNotice( HEADS_UP );
			announced = false;
			return;
		}

		offset = upcoming.now * 1000 - Date.now();
		tick();
		countdown = window.setInterval( tick, 15000 );
	}

	wp.domReady( function () {
		var editor = select( 'core/editor' );
		var failed = false;

		apply( settings.message );
		headsUp( settings.upcoming );

		// A copy from an earlier visit waits until the post is loaded, then asks first.
		whenLoaded( function () {
			tidy();
			resolve( true );
		} );

		$( document ).on( 'heartbeat-send', function ( event, data ) {
			data.axle_read_only_mode = 1;
		} );

		$( document ).on( 'heartbeat-tick', function ( event, data ) {
			if ( ! data ) {
				return;
			}
			if ( 'axle_read_only_mode' in data ) {
				apply( data.axle_read_only_mode );
			}
			if ( 'axle_read_only_mode_heads_up' in data ) {
				headsUp( data.axle_read_only_mode_heads_up );
			}
		} );

		wp.data.subscribe( function () {
			if ( frozen ) {
				keepEdits();
			}

			// A save the server refused because the freeze began a moment ago: ask for the news at once.
			var now = editor.didPostSaveRequestFail();
			if ( now && ! failed && ! frozen && wp.heartbeat ) {
				wp.heartbeat.connectNow();
			}
			failed = now;
		} );
	} );
} )( window.wp, window.jQuery, window.axleReadOnlyModeEditor || { message: '', strings: {} } );
