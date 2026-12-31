/**
 * What the server will make of a cueflag/player block, so the editor can say so before saving.
 * Each helper mirrors PHP, and tests/fixtures/editor-parity.json holds both sides to the same cases
 * (tests/php/EditorParityTest.php, tests/js/parity.test.ts): change them together.
 *
 *   idFrom()         Resolver::resolve( [ 'playback_id' => … ] ), '' where it returns null
 *   videoSource()    VideoSource::parse(), null where it returns null (the hash of a file's key aside)
 *   toSeconds()      Time::to_seconds()
 *   chapterSummary() Chapters::normalize( Chapters::rows_from_lines() ), counted
 *   titleFieldVisible() 'custom' === Settings::effective( [ 'title_display' => … ] )['title_display']
 *   shownControls()  what Render::player(), Settings::effective() and FluentCommunity::requirement() can
 *                    make of each setting (tests/js/side-panel.test.ts)
 *   languageHint()   TrackPolicy::language_hint() (its cases are in tests/js/editor-mux-captions.test.ts)
 *   POST_DATA        Fields::POST_DATA, by attribute (tests/js/editor-fields.test.ts)
 *   previewImage()   the editor's preview: for a signed video, Render::own_poster() (tested in
 *                    tests/js/editor-preview.test.ts, not the parity fixture)
 *
 * A classic script, no build step: it attaches to window.cueflagBlockHelpers, and editor.js reads it.
 */
( function ( window ) {
	'use strict';

	/** PHP's trim(): not String#trim(), which also strips U+00A0 and the other Unicode spaces. */
	const phpTrim = ( s ) => s.replace( /^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '' );

	/** PCRE's \s under /u (Unicode White_Space, plus U+180E, which PCRE2 still counts). JavaScript's \s differs: no U+0085, plus U+FEFF. */
	const WS = '\\t\\n\\v\\f\\r \\x85\\xa0\\u1680\\u180e\\u2000-\\u200a\\u2028\\u2029\\u202f\\u205f\\u3000';
	/** \s without /u, as Chapters' tag patterns use it: ASCII only. */
	const ASCII_WS = '\\t\\n\\v\\f\\r ';

	const MAX_SECONDS = 86400 * 7; // Time::MAX_SECONDS
	const STREAM_PREFIX = 'https://stream.mux.com/';

	/**
	 * The playback ID the server will play, or ''. A value starting http:// or https:// (any case)
	 * must be a stream.mux.com URL over https, whose scheme and host match in any case but whose
	 * ".m3u8" doesn't (Resolver::playback_id_from_url()); anything else must be the ID itself.
	 */
	function idFrom( value ) {
		const v = phpTrim( String( value == null ? '' : value ) );
		if ( /^https?:\/\//i.test( v ) ) {
			const prefix = v.slice( 0, STREAM_PREFIX.length ).replace( /[A-Z]/g, ( c ) => c.toLowerCase() ); // ASCII only, like (?i:)
			const m = prefix === STREAM_PREFIX && /^([A-Za-z0-9]+)(?:\.m3u8)?(?:[/?#][^\n]*)?$/.exec( v.slice( STREAM_PREFIX.length ) );
			return m ? m[ 1 ] : '';
		}
		return /^[A-Za-z0-9]+$/.test( v ) ? v : '';
	}

	// VideoSource.php's patterns. A path or query holds no control character, space, quote or bracket.
	const SOURCE_URL = /^https:\/\/([a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)(:[0-9]{1,5})?(\/[^\x00-\x20"'<>\\?#`{}|^\[\]]*)(\?[^\x00-\x20"'<>\\#`{}|^\[\]]*)?(?:#[^\x00-\x20]*)?$/i;
	const BUNNY_ID = '([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})';
	const BUNNY_PATH = new RegExp( '^/' + BUNNY_ID + '(?:/(?:playlist\\.m3u8|play_[0-9]+p\\.mp4|original|preview\\.webp|thumbnail[^/]*|(?:captions|seek|[0-9]+x[0-9]+)/.*)?)?$', 'i' );
	const BUNNY_EMBED_PATH = new RegExp( '^/(?:embed|play)/[0-9]+/' + BUNNY_ID + '/?$', 'i' );
	const BUNNY_ZONE = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;
	const YOUTUBE_HOST = /^(?:(?:www\.|m\.|music\.)?youtube\.com|(?:www\.)?youtube-nocookie\.com)$/;
	const YOUTUBE_PATH = /^\/(?:embed|shorts|live|v)\/(?!(?:videoseries|live_stream)(?:\/|$))([A-Za-z0-9_-]{11})\/?$/;
	const VIMEO_PATH = /^\/(?:channels\/[^/]+\/|groups\/[^/]+\/videos\/|(?:album|showcase)\/[0-9]+\/video\/)?([0-9]{1,12})(?:\/([0-9a-f]{6,20}))?\/?$/;
	/** VideoSource::embed(). */
	function embedSource( host, path, query ) {
		const youtube = 'youtu.be' === host ? /^\/([A-Za-z0-9_-]{11})\/?$/.exec( path )
			: YOUTUBE_HOST.test( host ) && ( YOUTUBE_PATH.exec( path ) || ( /^\/watch\/?$/.test( path ) && /[?&]v=([A-Za-z0-9_-]{11})(?:&|$)/.exec( query ) ) );
		if ( youtube ) {
			const id = youtube[ 1 ];
			return { provider: 'youtube', name: id, src: 'https://www.youtube-nocookie.com/embed/' + id, hls: false, thumbnail: 'https://i.ytimg.com/vi/' + id + '/hqdefault.jpg' };
		}
		const vimeo = 'player.vimeo.com' === host ? /^\/video\/([0-9]{1,12})\/?$/.exec( path ) : /^(?:www\.)?vimeo\.com$/.test( host ) && VIMEO_PATH.exec( path );
		if ( ! vimeo ) {
			return null;
		}
		const hash = vimeo[ 2 ] || ( /[?&]h=([0-9a-f]{6,20})(?:&|$)/.exec( query ) || [] )[ 1 ];
		return { provider: 'vimeo', name: vimeo[ 1 ], src: 'https://vimeo.com/' + vimeo[ 1 ] + ( hash ? '/' + hash : '' ), hls: false, thumbnail: '' };
	}
	/** The address WordPress asks a service about its video by, or '' for a video that isn't at YouTube or Vimeo. */
	function embedLink( source ) {
		const provider = source ? source.provider : '';
		return 'youtube' === provider ? 'https://www.youtube.com/watch?v=' + source.name : ( 'vimeo' === provider ? source.src : '' );
	}
	const VIMEO_FREE = [ '', 'basic', 'free' ]; // Embed::FREE
	/** What WordPress's embed lookup says of a video: its title, picture, and whether the owner's plan lets Cueflag's controls show. */
	function embedDetails( source, answer ) {
		const a = answer && 'object' === typeof answer ? answer : {};
		return {
			title: 'string' === typeof a.title ? a.title.trim() : '',
			thumbnail: 'string' === typeof a.thumbnail_url && /^https:\/\/i\.(?:vimeocdn|ytimg)\.com\//.test( a.thumbnail_url ) ? a.thumbnail_url : '',
			controls: 'vimeo' === source.provider && 'string' === typeof a.account_type && ! VIMEO_FREE.includes( a.account_type.toLowerCase() ),
		};
	}
	/** 'youtube', 'vimeo', or 'vimeo-framed' for one that keeps Vimeo's own controls; '' for any other video. `details`: null until known. */
	function embedKind( source, details ) {
		return ! embedLink( source ) ? '' : ( 'youtube' === source.provider ? 'youtube' : ( details && ! details.controls ? 'vimeo-framed' : 'vimeo' ) );
	}
	/** What a YouTube or Vimeo video does differently, for the author. */
	function embedNote( kind, i18n ) {
		const __ = i18n.__;
		return 'youtube' === kind ? __( 'Plays in YouTube’s own player: Cueflag’s controls, search, and mini player aren’t shown over it, and it never counts toward lesson completion.', 'cueflag' )
			: 'vimeo-framed' === kind ? __( 'Plays with Vimeo’s own controls: only a video on a paid Vimeo plan can have Cueflag’s.', 'cueflag' ) : '';
	}
	/** PHP's strlen(): a string's length in UTF-8 bytes. */
	const byteLength = ( s ) => s.replace( /[^\x00-\x7f]/gu, ( c ) => 'x'.repeat( c.length > 1 ? 4 : ( c > '\u07ff' ? 3 : 2 ) ) ).length;
	const isBunnyEmbed = ( value ) => /^https:\/\/(?:iframe|player)\.mediadelivery\.net\/(?:embed|play)\//i.test( phpTrim( String( value == null ? '' : value ) ) );

	/**
	 * The video a link names when it isn't on Mux, as VideoSource::parse() reads it, or null.
	 * `name` is for people: a file's name, or the video's ID at Bunny, YouTube or Vimeo.
	 *
	 * @param {*}      value
	 * @param {string} zone  the site's Bunny pull zone, for the links that don't name one
	 * @return {{provider: string, name: string, src: string, hls: boolean, thumbnail: string}|null}
	 */
	function videoSource( value, zone ) {
		const url = phpTrim( String( value == null ? '' : value ) );
		const m = byteLength( url ) <= 2000 && ! idFrom( url ) ? SOURCE_URL.exec( url ) : null;
		if ( ! m ) {
			return null;
		}
		const host = m[ 1 ].toLowerCase();
		const path = m[ 3 ];
		const bunny = ( pull, id ) => {
			if ( ! BUNNY_ZONE.test( pull || '' ) ) {
				return null;
			}
			const base = 'https://' + pull + '.b-cdn.net/' + id.toLowerCase();
			return { provider: 'bunny', name: id.toLowerCase(), src: base + '/playlist.m3u8', hls: true, thumbnail: base + '/thumbnail.jpg' };
		};
		if ( ! m[ 2 ] || ':443' === m[ 2 ] ) {
			const own = host.endsWith( '.b-cdn.net' ) && BUNNY_PATH.exec( path );
			if ( own ) {
				return bunny( host.slice( 0, -'.b-cdn.net'.length ), own[ 1 ] );
			}
			const embed = isBunnyEmbed( url ) && BUNNY_EMBED_PATH.exec( path );
			if ( embed ) {
				return bunny( zone, embed[ 1 ] );
			}
			const framed = embedSource( host, path, m[ 4 ] || '' );
			if ( framed ) {
				return framed;
			}
		}
		const type = /\.(mp4|m4v|mov|webm|m3u8)$/i.exec( path );
		if ( ! type || 'mux.com' === host || host.endsWith( '.mux.com' ) ) {
			return null;
		}
		let name = path.slice( path.lastIndexOf( '/' ) + 1 );
		try {
			name = decodeURIComponent( name );
		} catch ( e ) {} // a stray %: as it is
		return { provider: 'file', name, src: url, hls: 'm3u8' === type[ 1 ].toLowerCase(), thumbnail: '' };
	}

	/** "62:41", "1:02:41", "95", "0:04.5" → seconds, or null: Time::to_seconds() for a string. */
	function toSeconds( value ) {
		const parts = phpTrim( String( value ) ).split( ':' );
		if ( parts.length > 3 ) {
			return null;
		}
		const last = parts.length - 1;
		for ( let i = 0; i < parts.length; i++ ) {
			// JavaScript's $ (no m flag) is the very end, like PHP's /D: "1\n" doesn't pass.
			if ( ! ( i === last ? /^[0-9]+(?:\.[0-9]+)?$/ : /^[0-9]+$/ ).test( parts[ i ] ) ) {
				return null;
			}
		}
		const seconds = parseFloat( parts.pop() );
		if ( parts.length && seconds >= 60 ) {
			return null;
		}
		const minutes = parts.length ? parseInt( parts.pop(), 10 ) : 0;
		if ( parts.length && minutes >= 60 ) {
			return null;
		}
		const hours = parts.length ? parseInt( parts.pop(), 10 ) : 0;
		const total = hours * 3600 + minutes * 60 + seconds;
		return total <= MAX_SECONDS ? total : null;
	}

	/** preg_split( '/\R/u' ). */
	const LINE_BREAK = /\r\n|[\n\v\f\r\x85\u2028\u2029]/;
	/**
	 * rows_from_lines()' /^\s*([\d:.]++)\s*+(?:[-–—]\s*)?+(.+?)\s*$/u. JavaScript has no possessive
	 * quantifiers; a lookahead that captures, then a backreference to it, is atomic in the same way.
	 */
	const LINE = new RegExp(
		'^[' + WS + ']*(?=([\\p{Nd}:.]+))\\1(?=([' + WS + ']*))\\2(?=((?:[-–—][' + WS + ']*)?))\\3(.+?)[' + WS + ']*$',
		'u'
	);
	const BLANK = new RegExp( '^[' + WS + ']*$' );
	const BR = new RegExp( '<br[' + ASCII_WS + ']*/?>', 'gi' );
	const TAG = new RegExp( '</?[a-z][a-z0-9-]*(?:[' + ASCII_WS + '][^<>]*)?/?>', 'gi' );

	/**
	 * html_entity_decode( ENT_QUOTES | ENT_HTML5 ) only matters here for entities that decode to
	 * white space, which the title clean-up then removes. PHP leaves &#11;, &#13; and &#133; as
	 * they are, and names are case-sensitive. Every other entity leaves something behind, decoded
	 * or not, so it can stay as it is.
	 */
	const WS_ENTITY = /&(?:(Tab|NewLine|nbsp|NonBreakingSpace|ensp|emsp|emsp13|emsp14|numsp|puncsp|thinsp|ThinSpace|hairsp|VeryThinSpace|MediumSpace|ThickSpace);|#[xX]([0-9a-fA-F]+);|#([0-9]+);)/g;
	const isDecodedSpace = ( cp ) =>
		cp === 9 || cp === 10 || cp === 12 || cp === 32 || cp === 0xa0 || cp === 0x1680 || cp === 0x180e ||
		( cp >= 0x2000 && cp <= 0x200a ) || cp === 0x2028 || cp === 0x2029 || cp === 0x202f || cp === 0x205f || cp === 0x3000;

	/** Chapters::clean_title() returns '': nothing but tags, <br>s and white space (entities included). */
	function isBlankTitle( raw ) {
		const text = raw.replace( BR, ' ' ).replace( TAG, '' ).replace( WS_ENTITY, ( match, name, hex, dec ) => {
			if ( name ) {
				return ' ';
			}
			return isDecodedSpace( hex ? parseInt( hex, 16 ) : parseInt( dec, 10 ) ) ? ' ' : match;
		} );
		return new RegExp( '^[' + WS + '\\0]*$' ).test( text ); // trim() also strips NUL
	}

	/**
	 * normalize()'s first-wins key, sprintf( '%.3F' ). That rounds an exact tie (only an odd number
	 * of sixteenths can be one) to even, where toFixed() rounds it up.
	 */
	function timeKey( t ) {
		const sixteenths = t * 16;
		if ( Number.isInteger( sixteenths ) && sixteenths % 2 === 1 ) {
			const down = Math.floor( t * 1000 );
			return ( ( down % 2 === 0 ? down : down + 1 ) / 1000 ).toFixed( 3 );
		}
		return t.toFixed( 3 );
	}

	/**
	 * How many chapters the server keeps from the block's text, and how many non-blank lines it
	 * drops (not a chapter, a bad time, an empty title, or a time already taken).
	 */
	function chapterSummary( text ) {
		const seen = new Set();
		let lines = 0;
		for ( const line of String( text == null ? '' : text ).split( LINE_BREAK ) ) {
			if ( BLANK.test( line ) ) {
				continue;
			}
			lines++;
			const m = LINE.exec( line );
			const time = m ? toSeconds( m[ 1 ] ) : null;
			if ( null === time || isBlankTitle( m[ 4 ] ) ) {
				continue;
			}
			seen.add( timeKey( time ) );
		}
		return { kept: seen.size, skipped: lines - seen.size };
	}

	const TITLE_DISPLAYS = [ 'hide', 'mux', 'custom' ];
	/**
	 * Settings::title_display(): one of the modes (trimmed, any case), else null. PHP's trim() and
	 * strtolower(): a value padded with U+00A0 or another Unicode space isn't a mode on the server.
	 */
	const titleMode = ( value ) => {
		const v = typeof value === 'string' ? phpTrim( value ).replace( /[A-Z]/g, ( c ) => c.toLowerCase() ) : '';
		return TITLE_DISPLAYS.includes( v ) ? v : null;
	};

	/**
	 * Whether the block's Title field shows: only when the effective title display is custom,
	 * the block's own mode or, for "Site default" (or anything unknown), the site's, then hide. A
	 * video that isn't on Mux has no Mux title: "Mux title" shows its own, so the field shows then too.
	 */
	function titleFieldVisible( blockValue, siteDefault, elsewhere ) {
		const mode = titleMode( blockValue ) ?? titleMode( siteDefault ) ?? 'hide';
		return 'custom' === mode || ( !! elsewhere && 'mux' === mode );
	}

	// ---- The side panel: which controls can do anything, and what "Site default" means ----

	/** A saved value: anything but empty. */
	const isSaved = ( v ) => v !== undefined && v !== null && phpTrim( String( v ) ) !== '';
	/** An on/off word as Settings::override_bool() reads it; null for anything else. */
	const onOff = ( v ) => {
		const word = phpTrim( String( v ?? '' ) ).toLowerCase();
		return /^(1|true|yes|on)$/.test( word ) ? true : ( /^(0|false|no|off)$/.test( word ) ? false : null );
	};
	// A live player has no timeline: Render::player() turns these off for it, and has no captions to search.
	const NOT_LIVE = [ 'transcript', 'chapters', 'transcriptBelow', 'transcriptLoad', 'search', 'captionsFile', 'loop', 'backToStart', 'resume' ];

	/**
	 * Whether each setting that may be hidden shows. One that can't change anything is hidden, unless the
	 * block has a value saved in it, or it's the one just changed (`last`: clearing a value must not take
	 * the control away from under the keyboard). Hiding never clears a value.
	 *
	 * @param {Object}  a      the block's attributes
	 * @param {Object}  site   the site's settings (Block::register()); one that's missing hides nothing
	 * @param {boolean} lesson in FluentCommunity's lesson editor
	 * @param {string}  last   the attribute changed last, or ''
	 * @param {boolean|string} elsewhere the video isn't on Mux (videoSource()): no signing and no Mux Data. For one
	 *                      at YouTube or Vimeo, embedKind()'s word: what that player leaves Cueflag no say in.
	 */
	function shownControls( a, site, lesson, last, elsewhere ) {
		const settings = site || {};
		const live = 'live' === phpTrim( String( a.mode ?? '' ) ).toLowerCase();
		const counts = lesson && ! live && false !== ( onOff( a.completion ) ?? settings.fc_require_end );
		const own = phpTrim( String( a.completionMode ?? '' ) ).toLowerCase();
		const measure = [ 'playhead', 'seconds' ].includes( own ) ? own : settings.fc_completion;
		const useful = {
			completion: lesson && ! live,
			completionMode: counts,
			completionThreshold: counts && 'playhead' !== measure,
			signed: ! elsewhere,
			muxData: ! elsewhere,
			muxDataCookies: ! elsewhere && false !== settings.mux_data_cookies, // a player can only turn them off
			muxDataConsent: ! elsewhere && true !== settings.mux_data_consent, // a player can only ask to wait
		};
		NOT_LIVE.forEach( ( name ) => {
			useful[ name ] = ! live;
		} );
		const embed = 'string' === typeof elsewhere && '' !== elsewhere;
		const framed = 'youtube' === elsewhere || 'vimeo-framed' === elsewhere;
		useful.mode = useful.autoplay = ! embed;
		useful.sticky = useful.captions = ! framed;
		if ( framed ) {
			useful.search = useful.captionsFile = useful.backToStart = false;
		}
		if ( 'youtube' === elsewhere ) { // its rules: watching a video must never be a condition
			useful.completion = useful.completionMode = useful.completionThreshold = false;
		}
		const shown = {};
		Object.keys( useful ).forEach( ( name ) => {
			shown[ name ] = useful[ name ] || name === last || isSaved( a[ name ] );
		} );
		return shown;
	}

	/** "Site default (On)": `value` is the site's, a boolean or a key of `names`. Unknown: "Site default". */
	function siteDefaultLabel( value, names, i18n ) {
		const { __, sprintf } = i18n;
		const name = 'boolean' === typeof value ? ( value ? __( 'On', 'cueflag' ) : __( 'Off', 'cueflag' ) ) : ( names || {} )[ value ];
		/* translators: %s: what the site's setting is, such as "On" or "When opened" */
		return name ? sprintf( __( 'Site default (%s)', 'cueflag' ), name ) : __( 'Site default', 'cueflag' );
	}

	/**
	 * The image the editor shows for the block, or '' for none. Unsigned: the poster, else the Mux
	 * thumbnail. Signed: a Mux image needs a token the editor doesn't have, so only an author's poster
	 * that isn't on mux.com or a subdomain of it (Render::own_poster()), else none.
	 */
	function previewImage( poster, id, signed ) {
		const own = typeof poster === 'string' ? phpTrim( poster ) : '';
		if ( ! signed ) {
			return own || ( id ? 'https://image.mux.com/' + id + '/thumbnail.jpg?width=640' : '' );
		}
		if ( ! own ) {
			return '';
		}
		let host;
		try {
			host = new URL( own, 'https://editor.invalid/' ).hostname.toLowerCase().replace( /\.$/, '' );
		} catch ( e ) {
			return '';
		}
		return 'mux.com' === host || host.endsWith( '.mux.com' ) ? '' : own;
	}

	/*
	 * The Mux picker (editor.js is the wiring; these are the decisions, so tests can run them).
	 * Strings come in through `i18n` ({ __, _n, sprintf }): this file stays free of the editor's
	 * globals. A Mux title is plain text, never HTML: it only ever goes into an element's children.
	 */
	const LOOKUP_ID = /^[A-Za-z0-9]{1,128}$/;
	const API = '/cueflag/v1/mux/';
	const MAX_WAIT = 300;
	const DEFAULT_WAIT = 5;

	/** Any policy but "public" needs a token, an unknown one included: no image.mux.com request for it. */
	const needsToken = ( policy ) => 'public' !== policy;
	const idsOf = ( item ) => ( item && Array.isArray( item.playback_ids ) ? item.playback_ids : [] );
	const titleOf = ( item ) => ( item && typeof item.title === 'string' ? item.title.trim() : '' );

	/** "1 hour 4 minutes", "4 minutes 12 seconds", "45 seconds"; '' when the length isn't known. */
	function formatDuration( seconds, i18n ) {
		const total = Math.round( Number( seconds ) );
		if ( ! ( total > 0 ) ) {
			return '';
		}
		const { _n, sprintf } = i18n;
		const unit = {
			h: ( n ) => sprintf( /* translators: %d: hours */ _n( '%d hour', '%d hours', n, 'cueflag' ), n ),
			m: ( n ) => sprintf( /* translators: %d: minutes */ _n( '%d minute', '%d minutes', n, 'cueflag' ), n ),
			s: ( n ) => sprintf( /* translators: %d: seconds */ _n( '%d second', '%d seconds', n, 'cueflag' ), n ),
		};
		const hours = Math.floor( total / 3600 );
		const minutes = Math.floor( ( total % 3600 ) / 60 );
		const secs = total % 60;
		const parts = hours ? [ unit.h( hours ), minutes && unit.m( minutes ) ] : [ minutes && unit.m( minutes ), secs && unit.s( secs ) ];
		return parts.filter( Boolean ).join( ' ' );
	}

	const isSignedItem = ( item ) => idsOf( item ).some( ( p ) => needsToken( p.policy ) );
	const isChoosable = ( item ) => !! item && 'ready' === item.status && idsOf( item ).length > 0;

	/** A status Mux gave, in words (unknown ones as Mux spells them). */
	function statusText( status, i18n ) {
		const known = { preparing: i18n.__( 'preparing', 'cueflag' ), errored: i18n.__( 'errored', 'cueflag' ) };
		return Object.prototype.hasOwnProperty.call( known, status ) ? known[ status ] : String( status || '' );
	}

	/** The row's full name for assistive technology: "Training 12, 1 hour 4 minutes, signed". */
	function rowName( item, i18n, formatDate ) {
		const parts = [ titleOf( item ) || i18n.__( 'Untitled', 'cueflag' ) ];
		const length = formatDuration( item.duration, i18n );
		if ( length ) {
			parts.push( length );
		}
		// Everything the row shows is in its name (label in name): the date too, when the caller can write it.
		if ( formatDate && item.created_at > 0 ) {
			parts.push( formatDate( item.created_at ) );
		}
		if ( isSignedItem( item ) ) {
			parts.push( i18n.__( 'signed', 'cueflag' ) );
		}
		if ( ! isChoosable( item ) ) {
			parts.push( statusText( item.status, i18n ) || i18n.__( 'no playback ID', 'cueflag' ), i18n.__( 'not available yet', 'cueflag' ) );
		}
		return parts.join( ', ' );
	}

	/** 160 px thumbnail of the first PUBLIC playback ID, or ''. Signed and DRM IDs would need a token. */
	function thumbnailUrl( item ) {
		const open = idsOf( item ).find( ( p ) => p && 'public' === p.policy && LOOKUP_ID.test( String( p.id ) ) );
		return open ? 'https://image.mux.com/' + open.id + '/thumbnail.webp?width=160' : '';
	}

	/**
	 * What a row shows, as children for `el` (createElement). Text only: the title is a string child.
	 * The button carries the full name (aria-label), so the image is decorative: empty alt.
	 */
	function rowContent( el, item, i18n, formatDate ) {
		const thumb = thumbnailUrl( item );
		const meta = [ formatDuration( item.duration, i18n ) ];
		if ( item.created_at > 0 ) {
			meta.push( formatDate( item.created_at ) );
		}
		if ( isSignedItem( item ) ) {
			meta.push( i18n.__( 'Signed', 'cueflag' ) );
		}
		if ( ! isChoosable( item ) ) {
			meta.push( statusText( item.status, i18n ) );
		}
		return [
			thumb ? el( 'img', { src: thumb, alt: '', width: 80, height: 45, loading: 'lazy', className: 'cueflag-picker-thumb', style: { flex: 'none', objectFit: 'cover', background: '#f0f0f0' } } ) : null,
			el( 'span', { className: 'cueflag-picker-text', style: { display: 'flex', flexDirection: 'column', gap: '2px', minWidth: 0 } },
				el( 'span', { className: 'cueflag-picker-title', style: { fontWeight: 600, overflowWrap: 'anywhere' } }, titleOf( item ) || i18n.__( 'Untitled', 'cueflag' ) ),
				el( 'span', { className: 'cueflag-picker-meta' }, meta.filter( Boolean ).join( ' · ' ) )
			),
		];
	}

	/** The REST path for a page: no cursor (or an empty one) is the first page. A cursor may hold + / = : always encoded. */
	function assetsPath( cursor ) {
		return API + 'assets' + ( typeof cursor === 'string' && cursor ? '?cursor=' + encodeURIComponent( cursor ) : '' );
	}
	const playbackPath = ( id ) => API + 'playback/' + encodeURIComponent( id );

	/**
	 * Whether picking this media library file should fill the Chapters box from it: the box is
	 * empty (blank lines count as empty) and the file is a .json, by MIME type or name. A .vtt has
	 * no chapters, so it isn't asked about.
	 */
	function shouldFillChapters( chapters, media ) {
		if ( String( chapters == null ? '' : chapters ).trim() !== '' || ! media || ! /^[1-9][0-9]{0,17}$/.test( String( media.id ) ) ) {
			return false;
		}
		const name = String( media.filename || media.url || '' ).replace( /[?#].*$/, '' );
		return media.mime === 'application/json' || media.subtype === 'json' || /\.json$/i.test( name );
	}
	const chaptersPath = ( id ) => '/cueflag/v1/transcript-chapters/' + encodeURIComponent( String( id ) );

	/** The lines from a /transcript-chapters answer, or '' when there are none to fill in. */
	function filledChapters( answer ) {
		return answer && typeof answer.chapters === 'string' && answer.chapters.trim() !== '' ? answer.chapters : '';
	}

	/**
	 * Whether lines that just arrived for the transcript `picked` still go in: there are some, the
	 * Chapters box is still empty and the Transcript field still names that file. Otherwise the
	 * author typed chapters or chose another file while it loaded, and theirs stands.
	 */
	function shouldApplyChapters( attributes, picked, lines ) {
		const a = attributes || {};
		return !! lines && String( a.chapters == null ? '' : a.chapters ).trim() === '' && String( a.transcript == null ? '' : a.transcript ).trim() === picked;
	}

	/** The ID to look up for a field value, or '' (not worth a request): [A-Za-z0-9]{1,128}. */
	function lookupId( value ) {
		const id = idFrom( value );
		return LOOKUP_ID.test( id ) ? id : '';
	}

	/** A Retry-After header (seconds or an HTTP date) as whole seconds from 1 to 300, or null. */
	function retryAfterSeconds( header, now ) {
		const v = typeof header === 'string' ? header.trim() : '';
		let seconds;
		if ( /^[0-9]+$/.test( v ) ) {
			seconds = parseInt( v, 10 );
		} else if ( v && ! /^[-+.0-9]+$/.test( v ) && ! isNaN( Date.parse( v ) ) ) {
			seconds = Math.ceil( ( Date.parse( v ) - now ) / 1000 );
		} else {
			return null;
		}
		return Math.min( MAX_WAIT, Math.max( 1, seconds ) );
	}

	/**
	 * What a failed request means. apiFetch with parse:false rejects with the Response itself; a
	 * network error or a body that isn't JSON is anything else. Only 429, or 503 with a Retry-After
	 * (503 cueflag_mux_off has none), is "wait"; the rest is an ordinary failure.
	 */
	function failure( err, now ) {
		const status = err && typeof err === 'object' ? err.status : 0;
		const headers = err && typeof err === 'object' ? err.headers : null;
		const header = headers && typeof headers.get === 'function' ? headers.get( 'Retry-After' ) : null;
		if ( 429 === status || ( 503 === status && null !== header && undefined !== header ) ) {
			const wait = retryAfterSeconds( header, now === undefined ? Date.now() : now );
			return { rateLimited: true, retryAfter: null === wait ? DEFAULT_WAIT : wait };
		}
		return { rateLimited: false, retryAfter: 0 };
	}

	const MIN_LOOKUP = 8; // Mux playback IDs are longer; a shorter one is a half-typed ID

	/**
	 * Whether to ask Mux about this ID: only a plausible one (what lookupId() returned, 8+ characters),
	 * and not the ID the block already had when the editor opened (`initial`, or null once the
	 * author has changed it): a stored ID is detected on the server at render time, and a lookup on
	 * load would change the post (and spend the author's lookups) without anyone touching it.
	 */
	function shouldLookUp( key, initial ) {
		return typeof key === 'string' && key.length >= MIN_LOOKUP && key !== initial;
	}

	/** One page of results added to what's loaded: no asset twice, within the page or across pages. */
	function mergeItems( old, incoming, replace ) {
		const out = replace ? [] : old.slice();
		const seen = new Set( out.map( ( i ) => i.asset_id ) );
		for ( const item of incoming ) {
			if ( ! seen.has( item.asset_id ) ) {
				seen.add( item.asset_id );
				out.push( item );
			}
		}
		return out;
	}

	/** The message under a failed load: the wait only while there is one, else the plain failure. */
	function failureText( failed, secondsLeft, i18n ) {
		if ( ! failed || ! failed.rateLimited || ! ( secondsLeft > 0 ) ) {
			return i18n.__( 'We couldn\u2019t load your Mux videos. Please try again.', 'cueflag' );
		}
		return i18n.sprintf(
			/* translators: %d: seconds to wait */
			i18n._n( 'Mux asked us to slow down. Try again in %d second.', 'Mux asked us to slow down. Try again in %d seconds.', secondsLeft, 'cueflag' ),
			secondsLeft
		);
	}

	/** The attributes to set when a row's playback ID is chosen: the ID, the title only if empty, and signed as Mux has it (a public ID with a token doesn't play). */
	function chooseAttributes( attributes, item, playbackId ) {
		const out = { playbackId };
		const title = titleOf( item );
		if ( title && ! String( attributes.title == null ? '' : attributes.title ).trim() ) {
			out.title = title;
		}
		const chosen = idsOf( item ).find( ( p ) => p.id === playbackId );
		if ( chosen && needsToken( chosen.policy ) ) {
			out.signed = 'on';
		} else if ( chosen && 'public' === chosen.policy && attributes.signed ) {
			out.signed = '';
		}
		return out;
	}

	/**
	 * What a single-ID lookup answer changes: { attributes, notice } or null. Signed and DRM turn
	 * signed on, public turns it off; the notice is for what the author wouldn't see: a change, or DRM.
	 */
	function lookupResult( answer, signedNow ) {
		const policy = answer && typeof answer === 'object' ? answer.policy : '';
		if ( 'drm' === policy ) {
			return { attributes: signedNow ? {} : { signed: 'on' }, notice: 'drm' };
		}
		if ( 'signed' === policy && ! signedNow ) {
			return { attributes: { signed: 'on' }, notice: 'signed' };
		}
		if ( 'public' === policy && signedNow ) {
			return { attributes: { signed: '' }, notice: 'public' };
		}
		return null;
	}

	function lookupNotice( kind, i18n ) {
		if ( 'public' === kind ) {
			return i18n.__( 'This playback ID is public: Signed playback is off.', 'cueflag' );
		}
		return 'drm' === kind
			? i18n.__( 'DRM playback IDs aren’t supported. Signed playback is on, but this video may not play.', 'cueflag' )
			: i18n.__( 'This playback ID is signed: Signed playback is on.', 'cueflag' );
	}

	/** The loaded items whose title, playback ID or asset ID contains the query (case-insensitive). */
	function filterItems( items, query ) {
		const q = String( query == null ? '' : query ).trim().toLowerCase();
		if ( ! q ) {
			return items;
		}
		return items.filter( ( item ) =>
			[ titleOf( item ), String( item.asset_id || '' ) ].concat( idsOf( item ).map( ( p ) => String( p.id ) ) )
				.some( ( text ) => text.toLowerCase().includes( q ) )
		);
	}

	/**
	 * Whether the picker may move focus once a page of the library has landed (Load more → the first new
	 * row, Try again → the search field). Only when focus is still where the click left it, or has fallen
	 * out of every control (the button went away with the last page: the page, the modal): an author who
	 * moved into the search field or onto a row while the page was loading keeps it there.
	 *
	 * @param {Element|null} active  the document's active element
	 */
	function mayMoveFocus( active ) {
		if ( ! active || ! active.tagName ) {
			return true;
		}
		if ( active.hasAttribute && active.hasAttribute( 'data-cueflag-pager' ) ) {
			return true; // the paging button that started the load (kept focus while disabled)
		}
		return ! /^(input|textarea|select|button|a)$/i.test( active.tagName );
	}

	// ---- The Captions panel (Mux caption tracks): see TrackRoutes, Tracks and TrackPolicy ----

	const POLL_EVERY = 5000; // ms between list calls while a track is preparing
	const POLL_FOR = 180000; // ms: 3 minutes, then the author refreshes by hand
	const BUSY_WAIT = 5; // s, when a 409 busy has no Retry-After
	const SLOW_WAIT = 30; // s, when a 429 has none
	const NAME_MAX = 64; // Tracks::NAME_MAX
	const MAX_REPLACE = 5; // Tracks::MAX_REPLACE
	const OTHER_LANGUAGE = '__other';
	/** Client::LANGUAGE */
	const LANGUAGE = /^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/;
	// TrackPolicy::language_hint()'s tables.
	const HINT_REGIONS = new Set( 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW'.split( ' ' ) );
	const HINT_AREAS = new Set( '001 002 003 005 009 011 013 014 015 017 018 019 021 029 030 034 035 039 053 054 057 061 142 143 145 150 151 154 155 419'.split( ' ' ) );
	const HINT_SCRIPTS = new Set( 'Arab Armn Beng Cyrl Deva Ethi Geor Grek Gujr Guru Hans Hant Hebr Jpan Khmr Knda Kore Laoo Latn Mlym Mong Mymr Orya Sinh Taml Telu Thaa Thai Tibt'.split( ' ' ) );
	const HINT_LANGUAGES = new Set( 'aa ab ae af ak am an ar as av ay az ba be bg bh bi bm bn bo br bs ca ce ch co cr cs cu cv cy da de dv dz ee el en eo es et eu fa ff fi fj fo fr fy ga gd gl gn gu gv ha he hi ho hr ht hu hy hz ia id ie ig ii ik io is it iu ja jv ka kg ki kj kk kl km kn ko kr ks ku kv kw ky la lb lg li ln lo lt lu lv mg mh mi mk ml mn mr ms mt my na nb nd ne ng nl nn no nr nv ny oc oj om or os pa pi pl ps pt qu rm rn ro ru rw sa sc sd se sg si sk sl sm sn so sq sr ss st su sv sw ta te tg th ti tk tl tn to tr ts tt tw ty ug uk ur uz ve vi vo wa wo xh yi yo za zh zu'.split( ' ' ) );
	const COMMON_LANGUAGES = [ 'en', 'es', 'fr', 'de', 'it', 'pt', 'nl', 'sv', 'da', 'no', 'pl', 'ru', 'uk', 'tr', 'ar', 'he', 'hi', 'ja', 'ko', 'zh' ];

	const tracksPath = ( id, post ) => API + 'tracks/' + encodeURIComponent( id ) + ( /^[1-9][0-9]{0,17}$/.test( String( post ) ) ? '?post=' + post : '' );
	const trackPath = ( id, trackId, post ) => API + 'tracks/' + encodeURIComponent( id ) + '/' + encodeURIComponent( trackId ) + '?post=' + encodeURIComponent( String( post ) );

	/** The playback ID the Captions panel asks about: a plausible one (8+ characters, as the lookup), else ''. */
	function captionsId( value ) {
		const id = lookupId( value );
		return id.length >= MIN_LOOKUP ? id : '';
	}

	/** Whether an answer still belongs on screen: same video and same request as the panel is waiting for. */
	function isCurrentAnswer( sent, now ) {
		return !! sent && !! now && sent.id === now.id && sent.seq === now.seq;
	}

	/** A /mux/tracks list answer, rebuilt (strings are strings, flags are booleans), or null when it isn't one. */
	function listAnswer( data ) {
		if ( ! data || typeof data !== 'object' || ! Array.isArray( data.tracks ) ) {
			return null;
		}
		const str = ( v ) => ( typeof v === 'string' ? v : '' );
		const tracks = data.tracks.filter( ( t ) => t && typeof t === 'object' && /^[A-Za-z0-9]{1,128}$/.test( str( t.id ) ) ).map( ( t ) => ( {
			id: t.id, name: str( t.name ), language_code: str( t.language_code ), closed_captions: true === t.closed_captions,
			status: str( t.status ), origin: str( t.origin ), passthrough: str( t.passthrough ), problem: str( t.problem ),
		} ) );
		return {
			tracks, can_add: true === data.can_add, live: true === data.live, can_edit: true === data.can_edit,
			write: [ 'yes', 'no' ].includes( data.write ) ? data.write : 'unknown',
		};
	}

	function originLabel( origin, i18n ) {
		switch ( origin ) {
			case 'cueflag':
				return i18n.__( 'Added in WordPress', 'cueflag' );
			case 'generated':
				return i18n.__( 'Auto-generated by Mux', 'cueflag' );
			case 'embedded':
				return i18n.__( 'Embedded in the video', 'cueflag' );
			default:
				return i18n.__( 'Uploaded elsewhere', 'cueflag' );
		}
	}

	function trackStatusLabel( status, i18n ) {
		switch ( status ) {
			case 'ready':
				return i18n.__( 'Ready', 'cueflag' );
			case 'preparing':
				return i18n.__( 'Processing', 'cueflag' );
			case 'errored':
			case 'skipped':
				return i18n.__( 'Failed', 'cueflag' );
			default:
				return i18n.__( 'Unknown', 'cueflag' );
		}
	}

	/** What to do about a track Mux couldn't download, or '' for any other. Only for one sent from this site: Mux fetched it here. */
	function trackProblemText( track, i18n ) {
		return track && 'errored' === track.status && 'download_failed' === track.problem && 'cueflag' === track.origin
			? i18n.sprintf( /* translators: %s: the name Mux's requests give, curl/7.43.0 (Mux) */ i18n.__( 'Mux couldn’t download this file from your site. A firewall may be blocking it: allow requests from “%s”, then delete this track and add the file again.', 'cueflag' ), 'curl/7.43.0 (Mux)' )
			: '';
	}

	const hasPreparing = ( tracks ) => ( tracks || [] ).some( ( t ) => t && 'preparing' === t.status );

	/** Tracks::same_language(): the primary subtags match ("en" meets "en-US"). */
	function sameLanguage( a, b ) {
		const first = ( v ) => String( v == null ? '' : v ).toLowerCase().split( '-' )[ 0 ];
		return String( a == null ? '' : a ) !== '' && String( b == null ? '' : b ) !== '' && first( a ) === first( b );
	}

	/** The tracks (and `extra`, the server's own) whose language meets `language`, each once. */
	function conflictsFor( language, tracks, extra ) {
		const seen = new Set();
		return ( tracks || [] ).concat( extra || [] ).filter( ( t ) => {
			if ( ! t || seen.has( t.id ) || ! sameLanguage( t.language_code, language ) ) {
				return false;
			}
			seen.add( t.id );
			return true;
		} );
	}

	/** TrackPolicy::language_hint(): the language a captions file's name ends in, or null. */
	function languageHint( name ) {
		// WordPress renames lesson.es.vtt to lesson.es_.vtt on upload: ignore that underscore.
		const stem = String( name ).replace( /\.[A-Za-z0-9]{1,8}$/, '' ).replace( /_+$/, '' );
		let m = /(?:^|[._])([A-Za-z]{2})[-_]([A-Za-z]{2}|[0-9]{3}|[A-Za-z]{4})$/.exec( stem );
		if ( m && HINT_LANGUAGES.has( m[ 1 ].toLowerCase() ) ) {
			let sub = m[ 2 ];
			let known = HINT_AREAS;
			if ( 2 === sub.length ) {
				sub = sub.toUpperCase();
				known = HINT_REGIONS;
			} else if ( 4 === sub.length ) {
				sub = sub.charAt( 0 ).toUpperCase() + sub.slice( 1 ).toLowerCase();
				known = HINT_SCRIPTS;
			}
			if ( known.has( sub ) ) {
				return m[ 1 ].toLowerCase() + '-' + sub;
			}
		}
		m = /(?:^|[._])([A-Za-z]{2})$/.exec( stem );
		return m && HINT_LANGUAGES.has( m[ 1 ].toLowerCase() ) ? m[ 1 ].toLowerCase() : null;
	}

	/** Whether the server will take this language tag (Client::LANGUAGE). */
	const validLanguage = ( code ) => LANGUAGE.test( String( code == null ? '' : code ) );

	/** What an author typed as a language tag, as the server wants it (only "_" and the case of the first part are fixed), or ''. */
	function normalizeLanguage( typed ) {
		const parts = String( typed == null ? '' : typed ).trim().replace( /_/g, '-' ).split( '-' );
		parts[ 0 ] = parts[ 0 ].toLowerCase();
		const code = parts.join( '-' );
		return validLanguage( code ) ? code : '';
	}

	/** The language a new row starts with: the file name's hint, else the site's default, else English. */
	function initialLanguage( filename, siteDefault ) {
		return languageHint( filename ) || ( validLanguage( siteDefault ) ? siteDefault : 'en' );
	}

	/** A language's name in the reader's language (Intl.DisplayNames), or the code when the browser can't. */
	function languageName( code, locale ) {
		const c = String( code == null ? '' : code );
		try {
			const name = new Intl.DisplayNames( locale ? [ locale ] : undefined, { type: 'language' } ).of( c );
			return name && name !== c ? name : c;
		} catch ( e ) {
			return c;
		}
	}

	/** A language's name in that language, capitalised: "English", "Español", "Deutsch". What a new track is named, since viewers see it in their CC menu. */
	function endonym( code ) {
		const name = languageName( code, code );
		try {
			return name ? name.charAt( 0 ).toLocaleUpperCase( code ) + name.slice( 1 ) : name;
		} catch ( e ) {
			return name;
		}
	}

	const sameCode = ( a, b ) => String( a ).toLowerCase() === String( b ).toLowerCase();

	/** The Language select's options: the codes in play first, then the common ones, then "Other…". */
	function languageOptions( inPlay, i18n, locale ) {
		const codes = [];
		for ( const c of ( inPlay || [] ).concat( COMMON_LANGUAGES ) ) {
			if ( c && validLanguage( c ) && ! codes.some( ( x ) => sameCode( x, c ) ) ) {
				codes.push( c );
			}
		}
		return codes.map( ( c ) => {
			const name = languageName( c, locale );
			return { label: name === c ? c : name + ' (' + c + ')', value: c };
		} ).concat( [ { label: i18n.__( 'Other…', 'cueflag' ), value: OTHER_LANGUAGE } ] );
	}

	/** A track's name for a button or a sentence: its name, else its language's. Text only. */
	function trackLabel( track, i18n, locale ) {
		const name = String( ( track && track.name ) || '' ).trim();
		return name || languageName( track && track.language_code, locale ) || i18n.__( 'Untitled track', 'cueflag' );
	}

	const clip = ( text, room ) => Array.from( text ).slice( 0, Math.max( 0, room ) ).join( '' );
	const taken = ( names, name ) => names.some( ( n ) => String( n ).trim().toLowerCase() === name.trim().toLowerCase() );

	/** "English (2)", then "(3)": the first of those no name on the video has (compared without case). */
	function keepBothName( base, names ) {
		for ( let n = 2; ; n++ ) {
			const suffix = ' (' + n + ')';
			const candidate = clip( base, NAME_MAX - suffix.length ) + suffix;
			if ( ! taken( names, candidate ) ) {
				return candidate;
			}
		}
	}

	/** The name itself when free, else the next "(n)". */
	function freeName( base, names ) {
		const name = clip( base, NAME_MAX );
		return taken( names, name ) ? keepBothName( base, names ) : name;
	}

	/**
	 * The name a row starts with: its language's, "(2)" for Keep both, and never one already on the
	 * video (a track about to be replaced frees its name) or in another row.
	 */
	function suggestName( row, tracks, otherNames ) {
		const base = endonym( row.language ) || 'Captions';
		const conflicts = conflictsFor( row.language, tracks, row.extra );
		const replaced = 'replace' === row.choice ? new Set( conflicts.map( ( t ) => t.id ) ) : new Set();
		const names = ( tracks || [] ).filter( ( t ) => ! replaced.has( t.id ) ).map( ( t ) => t.name ).concat( otherNames || [] );
		return 'keep' === row.choice ? keepBothName( base, names ) : freeName( base, names );
	}

	function recomputeNames( rows, tracks ) {
		const out = rows.slice();
		out.forEach( ( row, i ) => {
			if ( row.nameEdited || row.done ) {
				return;
			}
			const others = out.filter( ( r, j ) => j < i && 'skip' !== r.choice ).map( ( r ) => r.name ); // an earlier row keeps its name; later ones get the suffix
			out[ i ] = Object.assign( {}, row, { name: suggestName( row, tracks, others ) } );
		} );
		return out;
	}

	/** New dialog rows for the picked media: language from the file name's hint, else the default. */
	function rowsFromMedia( medias, siteDefault, tracks ) {
		const list = ( Array.isArray( medias ) ? medias : [ medias ] ).filter( ( m ) => m && /^[1-9][0-9]{0,17}$/.test( String( m.id ) ) );
		const rows = list.map( ( m, i ) => {
			const filename = String( m.filename || String( m.url || '' ).replace( /[?#].*$/, '' ).split( '/' ).pop() || '' );
			return {
				key: i, attachment: parseInt( m.id, 10 ), filename, language: initialLanguage( filename, siteDefault ), custom: false, typed: '',
				sdh: false, name: '', nameEdited: false, choice: '', extra: [], done: false, error: '',
			};
		} );
		return recomputeNames( rows, tracks );
	}

	/** One row changed (an edit clears its old error); names that weren't typed are suggested again. */
	function updateRow( rows, key, changes, tracks ) {
		const next = rows.map( ( r ) => ( r.key === key ? Object.assign( {}, r, { error: '' }, changes ) : r ) );
		return recomputeNames( next, tracks );
	}

	/** The row's changes for a pick in the Language select (Other… opens the code field). */
	function languageChange( value ) {
		return OTHER_LANGUAGE === value ? { custom: true, typed: '', language: '', choice: '' } : { custom: false, typed: '', language: value, choice: '' };
	}
	const typedLanguageChange = ( typed ) => ( { custom: true, typed, language: normalizeLanguage( typed ), choice: '' } );

	/**
	 * What a row meets in its language: the video's tracks (and the server's fresh ones), and any
	 * earlier row in this dialog that will be sent in the same language (`synthetic`: it isn't on the
	 * video yet, so it can be kept beside but not replaced).
	 */
	function rowConflicts( row, rows, tracks ) {
		const earlier = [];
		for ( const r of rows ) {
			if ( r.key === row.key ) {
				break;
			}
			if ( ! r.done && 'skip' !== r.choice && sameLanguage( r.language, row.language ) ) {
				earlier.push( { id: 'row' + r.key, name: r.name, language_code: r.language, origin: 'cueflag', status: 'preparing', synthetic: true } );
			}
		}
		return conflictsFor( row.language, tracks, row.extra ).concat( earlier );
	}

	const canReplace = ( conflicts ) => conflicts.length > 0 && conflicts.length <= MAX_REPLACE && ! conflicts.some( ( t ) => t.synthetic );
	const CONTROLS = /[\u0000-\u001F\u007F-\u009F\u202A-\u202E\u2066-\u2069]/; // Tracks::CONTROLS

	/**
	 * What a row still needs from the author before it can be sent, or ''. `rows` is the whole
	 * dialog: another row's name counts as taken, and an earlier row in the same language as a conflict.
	 */
	function rowProblem( row, tracks, i18n, rows ) {
		if ( row.done || 'skip' === row.choice ) {
			return '';
		}
		const all = rows || [ row ];
		if ( ! validLanguage( row.language ) ) {
			return i18n.__( 'Choose a language, or type a code such as en or pt-BR.', 'cueflag' );
		}
		const name = String( row.name ).trim();
		if ( ! name || Array.from( name ).length > NAME_MAX ) {
			return i18n.__( 'Give the track a name of up to 64 characters.', 'cueflag' );
		}
		if ( CONTROLS.test( name ) ) {
			return i18n.__( 'A track name can\u2019t contain control or text-direction characters.', 'cueflag' );
		}
		const conflicts = rowConflicts( row, all, tracks );
		if ( conflicts.length && ! row.choice ) {
			return i18n.__( 'Choose what to do with the captions already in that language.', 'cueflag' );
		}
		if ( 'replace' === row.choice && ! canReplace( conflicts ) ) {
			return i18n.__( 'Those captions can\u2019t be replaced: choose Keep both or Skip this file.', 'cueflag' );
		}
		const replaced = new Set( 'replace' === row.choice ? conflicts.map( ( t ) => t.id ) : [] );
		const names = ( tracks || [] ).filter( ( t ) => ! replaced.has( t.id ) ).map( ( t ) => t.name )
			.concat( all.slice( 0, Math.max( 0, all.findIndex( ( r ) => r.key === row.key ) ) ).filter( ( r ) => 'skip' !== r.choice ).map( ( r ) => r.name ) ); // the duplicate is the later row's
		if ( taken( names, name ) ) {
			return i18n.__( 'This video already has a captions track with that name. Choose another name.', 'cueflag' );
		}
		return '';
	}

	/** The rows that will go out: not sent yet, not skipped. */
	const rowsToSend = ( rows ) => rows.filter( ( r ) => ! r.done && 'skip' !== r.choice );
	const canSend = ( rows, tracks, i18n ) => rowsToSend( rows ).length > 0 && rows.every( ( r ) => '' === rowProblem( r, tracks, i18n, rows ) );

	/** The POST body for the dialog's rows. Replace names the video's tracks the row's choice replaces; Keep both says so. */
	function buildRequest( post, rows, tracks ) {
		return {
			post,
			files: rowsToSend( rows ).map( ( r ) => {
				const conflicts = rowConflicts( r, rows, tracks );
				return {
					attachment: r.attachment, language: r.language, name: String( r.name ).trim(), sdh: !! r.sdh,
					replace: 'replace' === r.choice ? conflicts.filter( ( t ) => ! t.synthetic ).map( ( t ) => t.id ) : [],
					keep_both: 'keep' === r.choice && conflicts.length > 0,
				};
			} ),
		};
	}

	/**
	 * A file's message, by its code: never the server's own words. The deleted_* codes name the
	 * track(s) deleted from the list the author was shown (`names`: track ID => name).
	 */
	function fileMessage( result, names, i18n ) {
		const { __ } = i18n;
		const code = result && typeof result.code === 'string' ? result.code : '';
		if ( 'deleted_not_added' === code || 'deleted_unconfirmed' === code ) {
			const gone = ( Array.isArray( result.deleted ) ? result.deleted : [] ).map( ( id ) => ( names && names[ id ] ) || '' ).filter( Boolean );
			const list = gone.join( ', ' );
			if ( 'deleted_not_added' === code ) {
				return gone.length > 1
					/* translators: %s: names of the tracks that were deleted, such as "English, English (2)" */
					? i18n.sprintf( __( 'The old %s tracks were deleted, and Mux didn’t accept the new file.', 'cueflag' ), list )
					: gone.length
						/* translators: %s: the name of the track that was deleted, such as "English" */
						? i18n.sprintf( __( 'The old %s track was deleted, and Mux didn’t accept the new file.', 'cueflag' ), list )
						: __( 'The old track was deleted, and Mux didn’t accept the new file.', 'cueflag' );
			}
			return gone.length > 1
				/* translators: %s: names of the tracks that were deleted, such as "English, English (2)" */
				? i18n.sprintf( __( 'The old %s tracks were deleted. Mux didn’t confirm the new file: refresh the list to check.', 'cueflag' ), list )
				: gone.length
					/* translators: %s: the name of the track that was deleted, such as "English" */
					? i18n.sprintf( __( 'The old %s track was deleted. Mux didn’t confirm the new file: refresh the list to check.', 'cueflag' ), list )
					: __( 'The old track was deleted. Mux didn’t confirm the new file: refresh the list to check.', 'cueflag' );
		}
		const messages = {
			added: __( 'Sent to Mux. Processing…', 'cueflag' ),
			not_found: __( 'That captions file or video can’t be found.', 'cueflag' ),
			type: __( 'Only .vtt and .srt captions files can be sent to Mux.', 'cueflag' ),
			private: __( 'That captions file is private, so it can’t be sent to Mux.', 'cueflag' ),
			unreachable: __( 'Mux can’t download files from this site.', 'cueflag' ),
			bad_name: __( 'That captions file’s name can’t be sent to Mux. Rename it without %, ? or # and upload it again.', 'cueflag' ),
			too_large: __( 'That captions file is larger than 2 MB.', 'cueflag' ),
			encoding: __( 'Save the file as UTF-8 and pick it again.', 'cueflag' ),
			unparsable: __( 'That file isn’t a WebVTT or SRT captions file.', 'cueflag' ),
			no_cues: __( 'That captions file has no captions in it.', 'cueflag' ),
			not_allowed: __( 'You can’t add or delete captions on this video.', 'cueflag' ),
			bad_request: __( 'Those captions details can’t be read, so nothing was sent.', 'cueflag' ),
			busy: __( 'Someone else is changing this video’s captions. Try again in a moment.', 'cueflag' ),
			live_stream: __( 'Captions can’t be added to a live stream here.', 'cueflag' ),
			not_ready: __( 'Mux is still processing this video. Add captions once it’s ready.', 'cueflag' ),
			asset_errored: __( 'Mux couldn’t process this video, so captions can’t be added.', 'cueflag' ),
			conflict: __( 'This video’s captions changed. Choose what to do with the captions already in that language.', 'cueflag' ),
			name_taken: __( 'This video already has a captions track with that name. Choose another name.', 'cueflag' ),
			track_not_found: __( 'The captions track to replace isn’t on this video any more. Check the list and try again.', 'cueflag' ),
			not_tried: __( 'Not sent: try this file again.', 'cueflag' ),
			rate_limited: __( 'Mux asked us to slow down. Try again in a minute.', 'cueflag' ),
			unauthorized: __( 'Mux didn’t accept this site’s API token.', 'cueflag' ),
			forbidden: __( 'Mux didn’t accept this site’s API token.', 'cueflag' ),
			read_only: __( 'To add or delete captions from WordPress, replace the Mux token with one that has Read and Write permission.', 'cueflag' ),
			unavailable: __( 'Mux isn’t answering. Try again in a moment.', 'cueflag' ),
			rejected: __( 'Mux didn’t accept that captions file.', 'cueflag' ),
			bad_track: __( 'Those captions details can’t be sent to Mux.', 'cueflag' ),
			not_configured: __( 'The Mux API isn’t set up on this site.', 'cueflag' ),
		};
		return Object.prototype.hasOwnProperty.call( messages, code ) ? messages[ code ] : __( 'Mux couldn’t add this file. Try again.', 'cueflag' );
	}

	/** Track ID => name, for naming what a replace deleted. */
	function trackNames( tracks, rows ) {
		const all = ( tracks || [] ).concat( ...( rows || [] ).map( ( r ) => r.extra || [] ) );
		return all.reduce( ( out, t ) => ( Object.prototype.hasOwnProperty.call( out, t.id ) ? out : Object.assign( out, { [ t.id ]: t.name } ) ), {} );
	}

	/**
	 * The dialog's rows after the server's answer, one result per sent row in order. Added: the row
	 * is done. A conflict reopens the row with the fresh tracks and no choice. Any other code is the
	 * row's message. A missing result counts as a failure.
	 *
	 * @return {{rows: Array, sent: number, left: number}}
	 */
	function applyResults( rows, sentRows, results, names, i18n ) {
		const byKey = new Map();
		sentRows.forEach( ( row, i ) => {
			const r = Array.isArray( results ) ? results[ i ] : null;
			byKey.set( row.key, r && typeof r === 'object' ? r : { ok: false, code: 'bad_response' } );
		} );
		let sent = 0;
		const next = rows.map( ( row ) => {
			const r = byKey.get( row.key );
			if ( ! r ) {
				return row;
			}
			if ( true === r.ok && 'added' === r.code ) {
				sent++;
				return Object.assign( {}, row, { done: true, error: '' } );
			}
			const extra = 'conflict' === r.code && Array.isArray( r.tracks ) ? ( listAnswer( { tracks: r.tracks } ) || { tracks: [] } ).tracks : row.extra;
			return Object.assign( {}, row, { error: fileMessage( r, names, i18n ), extra, choice: 'conflict' === r.code ? '' : row.choice } );
		} );
		return { rows: next, sent, left: next.filter( ( r ) => ! r.done && 'skip' !== r.choice ).length };
	}

	/** The message for a whole request that failed: its REST error code (the body's `code`). */
	function requestMessage( kind, restCode, i18n ) {
		const { __ } = i18n;
		if ( 'busy' === kind ) {
			return __( 'Someone else is changing this video’s captions. Try again in a moment.', 'cueflag' );
		}
		const messages = {
			cueflag_bad_request: __( 'Those captions details can\u2019t be read, so nothing was sent.', 'cueflag' ),
			cueflag_mux_busy: __( 'Someone else is changing this video\u2019s captions. Try again in a moment.', 'cueflag' ),
			cueflag_mux_bad_response: __( 'Mux sent an answer Cueflag can\u2019t read. Try again in a moment.', 'cueflag' ),
			cueflag_mux_bad_track: __( 'Those captions details can\u2019t be sent to Mux.', 'cueflag' ),
			rest_invalid_param: __( 'Those captions details can\u2019t be read, so nothing was sent.', 'cueflag' ),
			rest_missing_callback_param: __( 'Those captions details can\u2019t be read, so nothing was sent.', 'cueflag' ),
			rest_cookie_invalid_nonce: __( 'Your session expired. Reload the editor and try again.', 'cueflag' ),
			rest_forbidden: __( 'You can\u2019t add or delete captions on this video.', 'cueflag' ),
			cueflag_mux_slow_down: __( 'Too many captions requests. Try again in a few minutes.', 'cueflag' ),
			cueflag_mux_rate_limited: __( 'Mux asked us to slow down. Try again in a minute.', 'cueflag' ),
			cueflag_mux_read_only: __( 'To add or delete captions from WordPress, replace the Mux token with one that has Read and Write permission.', 'cueflag' ),
			cueflag_forbidden: __( 'You can’t add or delete captions on this video.', 'cueflag' ),
			cueflag_login: __( 'Log in again to change captions.', 'cueflag' ),
			cueflag_mux_live_stream: __( 'Captions can’t be added to a live stream here.', 'cueflag' ),
			cueflag_mux_not_ready: __( 'Mux is still processing this video. Add captions once it’s ready.', 'cueflag' ),
			cueflag_mux_asset_errored: __( 'Mux couldn’t process this video, so captions can’t be added.', 'cueflag' ),
			cueflag_mux_track_not_found: __( 'That captions track isn’t on this video any more.', 'cueflag' ),
			cueflag_mux_not_found: __( 'Mux can’t find this video.', 'cueflag' ),
			cueflag_mux_off: __( 'The Mux API isn’t set up on this site.', 'cueflag' ),
			cueflag_mux_unauthorized: __( 'Mux didn’t accept this site’s API token.', 'cueflag' ),
			cueflag_mux_forbidden: __( 'Mux didn’t accept this site’s API token.', 'cueflag' ),
			cueflag_mux_unavailable: __( 'Mux isn’t answering. Try again in a moment.', 'cueflag' ),
			cueflag_mux_rejected: __( 'Mux didn’t accept that request.', 'cueflag' ),
		};
		if ( 'slow' === kind && ! Object.prototype.hasOwnProperty.call( messages, restCode ) ) {
			return __( 'Mux asked us to slow down. Try again in a moment.', 'cueflag' );
		}
		return Object.prototype.hasOwnProperty.call( messages, restCode ) ? messages[ restCode ] : __( 'Something went wrong talking to Mux. Please try again.', 'cueflag' );
	}

	/**
	 * What a failed Captions request asks of the panel. 409 busy and 429 (or a 503 with a
	 * Retry-After) mean wait: resume after the Retry-After (clamped), never sooner than the poll's own
	 * pace. Anything else is an ordinary failure and polling stops.
	 *
	 * @param {number} status      the HTTP status, 0 for a network error
	 * @param {string} restCode    the error body's `code`
	 * @param {string|null} retry  the Retry-After header
	 * @param {number} [now]
	 * @return {{kind: 'busy'|'slow'|'other', resume: boolean, delay: number}} delay in ms
	 */
	function trackFailure( status, restCode, retry, now ) {
		const wait = retryAfterSeconds( retry, now === undefined ? Date.now() : now );
		if ( 409 === status && 'cueflag_mux_busy' === restCode ) {
			return { kind: 'busy', resume: true, delay: Math.max( POLL_EVERY, 1000 * ( null === wait ? BUSY_WAIT : wait ) ) };
		}
		if ( 429 === status || ( 503 === status && null !== wait ) ) {
			return { kind: 'slow', resume: true, delay: Math.max( POLL_EVERY, 1000 * ( null === wait ? SLOW_WAIT : wait ) ) };
		}
		return { kind: 'other', resume: false, delay: 0 };
	}

	/** The IDs of the tracks an add created (its ok results), to wait for until the list shows them. */
	function addedIds( results ) {
		return ( Array.isArray( results ) ? results : [] )
			.filter( ( r ) => r && true === r.ok && r.track && 'string' === typeof r.track.id )
			.map( ( r ) => r.track.id );
	}
	/** Those of `awaiting` the list doesn't show yet. */
	const stillAwaiting = ( awaiting, tracks ) => ( awaiting || [] ).filter( ( id ) => ! ( tracks || [] ).some( ( t ) => t.id === id ) );
	/** Whether the list is still changing: a track is preparing, or one that was just added isn't listed yet. */
	const isPending = ( tracks, awaiting ) => hasPreparing( tracks ) || stillAwaiting( awaiting, tracks ).length > 0;

	/**
	 * Whether to call the list again, and after how long: every 5 s while a track is preparing, for
	 * up to 3 minutes from `startedAt`; `wait` (ms, from trackFailure) lengthens the pause.
	 *
	 * @return {{poll: boolean, delay: number, reason?: 'idle'|'expired'}}
	 */
	function nextPoll( tracks, startedAt, now, wait, awaiting ) {
		if ( ! isPending( tracks, awaiting ) ) {
			return { poll: false, delay: 0, reason: 'idle' };
		}
		const delay = Math.max( POLL_EVERY, wait || 0 );
		if ( now + delay > startedAt + POLL_FOR ) {
			return { poll: false, delay: 0, reason: 'expired' };
		}
		return { poll: true, delay };
	}

	/** Which tracks went from preparing to ready or failed between two lists, by name, for a polite announcement. */
	function finishedTracks( before, after, i18n, locale ) {
		const was = new Map( ( before || [] ).map( ( t ) => [ t.id, t.status ] ) );
		const out = { ready: [], failed: [] };
		for ( const t of after || [] ) {
			if ( 'preparing' === was.get( t.id ) && 'ready' === t.status ) {
				out.ready.push( trackLabel( t, i18n, locale ) );
			} else if ( 'preparing' === was.get( t.id ) && ( 'errored' === t.status || 'skipped' === t.status ) ) {
				out.failed.push( trackLabel( t, i18n, locale ) );
			}
		}
		return out;
	}

	/**
	 * What the panel shows. Until the list has loaded: neither the read-only note nor Add and Delete
	 * (the spinner covers it). After: the list's own per-post can_edit and write. Adding also needs the video ready; neither
	 * works on a live stream or with a token that can't write ('unknown' too: the probe didn't settle).
	 */
	function captionsAccess( list ) {
		if ( ! list ) {
			return { loaded: false, canAdd: false, canDelete: false, readOnly: false, unknown: false, live: false, mayChange: false };
		}
		const change = list.can_edit && 'yes' === list.write && ! list.live;
		return {
			loaded: true, canAdd: change && list.can_add, canDelete: change, live: list.live,
			readOnly: list.can_edit && 'no' === list.write, unknown: list.can_edit && 'unknown' === list.write && ! list.live, mayChange: change,
		};
	}

	// ---- Bunny Stream (Bunny\Routes): the library list, one video's details, and uploads ----

	const BUNNY_API = '/cueflag/v1/bunny/';
	const BUNNY_VIDEO_ID = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/;
	const BUNNY_LANGUAGE = /^[a-z]{2}$/; // Client::LANGUAGE
	const BUNNY_TITLE_MAX = 255; // Client::TITLE_MAX
	const BUNNY_UPLOADS_PATH = BUNNY_API + 'uploads';

	/** The REST path for a page of the library, newest first; `search` is matched by Bunny against titles. */
	function bunnyVideosPath( page, search ) {
		const wanted = String( search == null ? '' : search ).trim();
		return BUNNY_API + 'videos?page=' + ( page > 1 ? page : 1 ) + ( wanted ? '&search=' + encodeURIComponent( wanted ) : '' );
	}

	/** The path that says what this site's own library knows of a video, or '': another library's, a file or a Mux ID. */
	function bunnyVideoPath( value, zone ) {
		const source = videoSource( value, zone );
		return source && 'bunny' === source.provider && zone && source.src.startsWith( 'https://' + zone + '.b-cdn.net/' )
			? BUNNY_API + 'videos/' + source.name : '';
	}

	/** "4 minutes 12 seconds · 3 chapters": a Bunny video's facts, for a list row or under the block's video. */
	function bunnyFacts( item, i18n, formatDate ) {
		const facts = [ formatDuration( item.duration, i18n ) ];
		if ( formatDate && item.created_at > 0 ) {
			facts.push( formatDate( item.created_at ) );
		}
		if ( item.chapters > 0 ) {
			/* translators: %d: number of chapters */
			facts.push( i18n.sprintf( i18n._n( '%d chapter', '%d chapters', item.chapters, 'cueflag' ), item.chapters ) );
		}
		if ( Array.isArray( item.captions ) && item.captions.length ) {
			/* translators: %s: language codes, such as "en, fr" */
			facts.push( i18n.sprintf( i18n.__( 'captions: %s', 'cueflag' ), item.captions.join( ', ' ) ) );
		}
		return facts.filter( Boolean );
	}

	/** What is wrong with a Bunny video, if anything: '' once it plays. */
	function bunnyProblem( item, i18n ) {
		const __ = i18n.__;
		switch ( item && item.status ) {
			case 'waiting':
				return __( 'Bunny is still waiting for this video’s file.', 'cueflag' );
			case 'processing':
				return item.progress > 0
					/* translators: %d: percent done */
					? i18n.sprintf( __( 'Bunny is still encoding this video (%d%%). It will play once that is done.', 'cueflag' ), item.progress )
					: __( 'Bunny is still encoding this video. It will play once that is done.', 'cueflag' );
			case 'failed':
				return __( 'Bunny couldn’t process this video. Check it in your Bunny library.', 'cueflag' );
			default:
				return '';
		}
	}

	/** The attributes for a chosen Bunny video: its address, and its title if the block has none. */
	function chooseBunny( attributes, item ) {
		return chooseAttributes( attributes, { title: item.title, playback_ids: [ { id: item.address, policy: 'public' } ] }, item.address );
	}

	/** The message under a failed list. */
	function bunnyFailureText( failed, secondsLeft, i18n ) {
		if ( failed && failed.rateLimited && secondsLeft > 0 ) {
			return i18n.sprintf(
				/* translators: %d: seconds to wait */
				i18n._n( 'Too many requests to Bunny. Try again in %d second.', 'Too many requests to Bunny. Try again in %d seconds.', secondsLeft, 'cueflag' ), secondsLeft );
		}
		return i18n.__( 'We couldn’t load your Bunny videos. Please try again.', 'cueflag' );
	}

	/** Whether to ask again about a video after a failed lookup: not for one Bunny doesn't have or this user may not see, and not for ever. */
	function bunnyLookupAgain( err, misses ) {
		const status = err && err.data && err.data.status;
		return misses <= 10 && ! [ 400, 401, 403, 404 ].includes( status );
	}

	/** Who will be able to play an upload, as far as this site knows: only Settings → Check asks Bunny itself. */
	function bunnyPrivacyText( setting, i18n ) {
		const __ = i18n.__;
		return 'yes' === setting ? __( 'This library is set up here as private: with token authentication on at Bunny, the video plays only for people who can see a page it is on.', 'cueflag' )
			: 'broken' === setting ? __( 'This site’s Bunny token key can’t be used, so the video won’t play here yet. See Settings → Cueflag → Other sources.', 'cueflag' )
				: __( 'This library isn’t set up here as private: anyone with the video’s address can play it.', 'cueflag' );
	}

	/** The body of POST /bunny/uploads. */
	function bunnyStartBody( where, size, fields ) {
		const body = where.lesson > 0 ? { lesson: where.lesson } : { post: where.post };
		body.size = size;
		body.title = String( fields.title || '' ).trim();
		if ( fields.captions && BUNNY_LANGUAGE.test( fields.captionsLanguage ) ) {
			body.captions = fields.captionsLanguage;
		}
		return body;
	}

	/** Why an upload to Bunny can't start, or ''. */
	function bunnyFieldProblem( fields, i18n ) {
		if ( ! String( fields.title || '' ).trim() ) {
			return i18n.__( 'Bunny needs a title for the video.', 'cueflag' );
		}
		if ( codePoints( fields.title ) > BUNNY_TITLE_MAX ) {
			return i18n.__( 'The title is longer than 255 characters.', 'cueflag' );
		}
		return fields.captions && ! BUNNY_LANGUAGE.test( fields.captionsLanguage )
			? i18n.__( 'Give the captions language as two small letters, for example en.', 'cueflag' ) : '';
	}

	/** A status answer of ours in uploadOutcome()'s words: the video exists from the start, so its address is its ID. */
	function bunnyOutcome( answer ) {
		const address = answer && typeof answer === 'object' && videoSource( answer.address ) ? answer.address : '';
		const kinds = { waiting: 'waiting', processing: 'asset', ready: 'ready', failed: 'asset_errored' };
		return address && Object.prototype.hasOwnProperty.call( kinds, answer.status )
			? Object.assign( { kind: kinds[ answer.status ], playbackId: address, policy: 'public' }, 'refused' === answer.captions || 'unsure' === answer.captions ? { trouble: 'captions_' + answer.captions } : {} ) : { kind: 'bad' };
	}

	/** Bunny's REST error codes as the Mux upload's, whose rules they share. */
	function uploadCode( restCode ) {
		const code = String( restCode || '' );
		return 'cueflag_bunny_not_configured' === code ? 'cueflag_mux_off' : code.replace( /^cueflag_bunny_/, 'cueflag_mux_' );
	}

	/** uploadMessage() for an upload to Bunny: the messages that would name Mux, in their own words. */
	function bunnyUploadMessage( key, i18n, field ) {
		const __ = i18n.__;
		const own = {
			receiving: __( 'Bunny is receiving the video…', 'cueflag' ),
			captions_unsure: __( 'The video is ready, but Bunny didn’t confirm the request for captions. Look at the video in Bunny’s dashboard before asking again: Bunny charges each time.', 'cueflag' ),
			captions_refused: __( 'The video is ready, but Bunny didn’t accept the request for captions. You can make them in Bunny’s dashboard, or add a captions file here.', 'cueflag' ),
			asset: __( 'Bunny is encoding the video…', 'cueflag' ),
			asset_errored: __( 'Bunny couldn’t process this file. It’s still listed in your Bunny library.', 'cueflag' ),
			still_processing: __( 'Bunny is still encoding the video. It will play once Bunny finishes; you can save now.', 'cueflag' ),
			lost: __( 'Cueflag lost track of this upload. If it finished, the video is in your Bunny library: check there before uploading again.', 'cueflag' ),
			not_found_asset: __( 'Bunny hasn’t confirmed this upload yet. Check your Bunny library in a few minutes.', 'cueflag' ),
			cancel_unconfirmed: __( 'Cueflag stopped sending the file, but couldn’t confirm the cancel with Bunny. If the video appears in your Bunny library, you can delete it there.', 'cueflag' ),
			read_only: __( 'The Bunny API key can’t upload videos. It needs write access.', 'cueflag' ),
			unauthorized: __( 'Bunny refused the API key. Check it in Settings → Cueflag.', 'cueflag' ),
			mux_busy: __( 'Bunny is busy. Please try again in a moment.', 'cueflag' ),
			moved_on: __( 'The upload finished, but this block now uses another video. The uploaded video is in your Bunny library.', 'cueflag' ),
			moved_on_errored: __( 'Bunny couldn’t process the uploaded file, and this block now uses another video. The file is still listed in your Bunny library.', 'cueflag' ),
			off: __( 'Cueflag isn’t connected to Bunny. Add the library and its API key first.', 'cueflag' ),
			unavailable: __( 'We couldn’t reach Bunny. Please try again.', 'cueflag' ),
		};
		return Object.prototype.hasOwnProperty.call( own, key ) ? own[ key ] : uploadMessage( key, i18n, field );
	}

	// ---- Uploading a video to Mux (UploadRoutes): the dialog's checks, the requests, and what each answer means ----

	/** UploadRoutes::TEXT_MAX, in code points. */
	const UPLOAD_TEXT_MAX = { title: 512, creator_id: 128, external_id: 128 };
	const UPLOAD_GB = 1024 * 1024 * 1024; // Uploads::max_bytes() counts a gigabyte as 1024^3
	const FIND_EVERY = 2000; // ms between status reads while waiting for the asset
	const FIND_FOR = 120000; // 2 minutes
	const PROCESS_EVERY = 5000; // ms between status reads while Mux prepares the asset
	const PROCESS_FOR = 900000; // 15 minutes
	const UPLOAD_ID = /^[A-Za-z0-9]{1,128}$/;
	const MILESTONES = [ 25, 50, 75, 100 ];

	/** The file name without its last extension: "lesson-1.final.mp4" is "lesson-1.final". A name with no extension, or dots only, stays. */
	function titleFromFileName( name ) {
		const n = String( name == null ? '' : name );
		const dot = n.lastIndexOf( '.' );
		const base = dot > 0 ? n.slice( 0, dot ) : n;
		return /[^.]/.test( base ) ? base : n;
	}

	/** A string's length in code points: an emoji counts once, as Mux (and mb_strlen) count it. */
	const codePoints = ( value ) => Array.from( String( value == null ? '' : value ) ).length;

	/** "1.5 GB", "320 MB" or "12 KB": a file's size for the dialog. */
	function sizeText( bytes, i18n ) {
		const n = Math.max( 0, Number( bytes ) || 0 );
		const round = ( v ) => String( Math.round( v * 10 ) / 10 );
		if ( n >= UPLOAD_GB ) {
			/* translators: %s: a size in gigabytes, such as 1.5 */
			return i18n.sprintf( i18n.__( '%s GB', 'cueflag' ), round( n / UPLOAD_GB ) );
		}
		if ( n >= 1048576 ) {
			/* translators: %s: a size in megabytes, such as 320 */
			return i18n.sprintf( i18n.__( '%s MB', 'cueflag' ), round( n / 1048576 ) );
		}
		/* translators: %s: a size in kilobytes, such as 12 */
		return i18n.sprintf( i18n.__( '%s KB', 'cueflag' ), String( Math.max( 1, Math.round( n / 1024 ) ) ) );
	}

	/** Why a file can't be sent, or '': too big for the limit set in Settings → Cueflag (in GB), or empty. */
	function sizeProblem( size, maxBytes, i18n ) {
		if ( ! ( size > 0 ) ) {
			return i18n.__( 'This file is empty.', 'cueflag' );
		}
		if ( maxBytes > 0 && size > maxBytes ) {
			const gb = Math.round( ( maxBytes / UPLOAD_GB ) * 10 ) / 10;
			return i18n.sprintf(
				/* translators: %s: the limit in gigabytes, such as 10 */
				i18n.__( 'This file is larger than the %s GB limit set in Settings → Cueflag.', 'cueflag' ), String( gb ) );
		}
		return '';
	}

	/** Why the Title, Creator ID or External ID is too long (in code points), or ''. */
	function fieldProblem( fields, i18n ) {
		const labels = {
			title: i18n.__( 'The title is longer than 512 characters.', 'cueflag' ),
			creator_id: i18n.__( 'The creator ID is longer than 128 characters.', 'cueflag' ),
			external_id: i18n.__( 'The external ID is longer than 128 characters.', 'cueflag' ),
		};
		const field = Object.keys( UPLOAD_TEXT_MAX ).find( ( f ) => codePoints( fields[ f ] ) > UPLOAD_TEXT_MAX[ f ] );
		return field ? labels[ field ] : '';
	}

	/**
	 * The body of POST /mux/uploads: `lesson` wins over `post` (FluentCommunity's lesson editor has a
	 * dummy post), blank text fields are left out, `mp4` and `captions` only when asked for.
	 */
	function uploadStartBody( where, size, fields ) {
		const body = {};
		const lesson = Number( where && where.lesson ) || 0;
		const post = Number( where && where.post ) || 0;
		if ( lesson > 0 ) {
			body.lesson = lesson;
		} else if ( post > 0 ) {
			body.post = post;
		}
		body.origin = where && where.origin ? where.origin : '';
		body.size = size;
		for ( const f of Object.keys( UPLOAD_TEXT_MAX ) ) {
			const v = String( fields[ f ] == null ? '' : fields[ f ] ).trim();
			if ( v ) {
				body[ f ] = v;
			}
		}
		body.policy = 'signed' === fields.policy ? 'signed' : 'public';
		body.quality = 'plus' === fields.quality ? 'plus' : 'basic';
		if ( fields.mp4 ) {
			body.mp4 = true;
		}
		if ( fields.captions && fields.captionsLanguage ) {
			body.captions = fields.captionsLanguage;
		}
		return body;
	}

	/** The captions language the dialog starts with: the default if Mux lists it, else "auto" (detect). */
	function uploadCaptionsLanguage( wanted, languages ) {
		return ( languages || [] ).includes( wanted ) ? wanted : 'auto';
	}

	/** The Language select's options: "Detect the language" first, then each language by its own name. */
	function uploadLanguageOptions( languages, i18n ) {
		const rest = ( languages || [] ).filter( ( c ) => 'auto' !== c ).map( ( c ) => ( { label: endonym( c ), value: c } ) );
		return ( ( languages || [] ).includes( 'auto' ) ? [ { label: i18n.__( 'Detect the language', 'cueflag' ), value: 'auto' } ] : [] ).concat( rest );
	}

	/**
	 * The upload route for one upload, under a REST root as rest_url() gives it: "…/wp-json/",
	 * "…/?rest_route=/", and either with more query ("?lang=fr", "&lang=fr"), which stays. '' for an ID that isn't one.
	 * `service` is 'bunny' for an upload to Bunny.
	 */
	function uploadUrl( restRoot, id, service ) {
		const path = uploadPath( id, service );
		if ( ! path || typeof restRoot !== 'string' || ! restRoot ) {
			return '';
		}
		const route = path.slice( 1 );
		const hash = restRoot.indexOf( '#' );
		const root = hash < 0 ? restRoot : restRoot.slice( 0, hash );
		if ( /[?&]rest_route=/.test( root ) ) {
			// Plain permalinks: the route is the value of rest_route.
			return root.replace( /([?&]rest_route=)([^&]*)/, ( m, key, value ) => key + value.replace( /(\/|%2F)*$/i, '' ) + '/' + route );
		}
		const q = root.indexOf( '?' );
		const base = q < 0 ? root : root.slice( 0, q );
		return base + ( base.endsWith( '/' ) ? '' : '/' ) + route + ( q < 0 ? '' : root.slice( q ) );
	}
	/** The same route as an apiFetch path (apiFetch adds the root). */
	const uploadPath = ( id, service ) => ( 'bunny' === service
		? ( BUNNY_VIDEO_ID.test( String( id ) ) ? BUNNY_API + 'uploads/' + id : '' )
		: ( UPLOAD_ID.test( String( id ) ) ? API + 'uploads/' + id : '' ) );
	const UPLOADS_PATH = API + 'uploads';

	/** The 25, 50, 75 or 100 percent mark passed between two progress readings, or 0. */
	function milestone( before, after ) {
		return MILESTONES.filter( ( m ) => before < m && after >= m ).pop() || 0;
	}

	/**
	 * Whether to read the upload's status again, and after how long: every 2 s for up to 2 minutes
	 * while waiting for the asset ('find'), then every 5 s for up to 15 minutes while Mux prepares it
	 * ('process'). `wait` (ms, from a Retry-After) lengthens the pause and the window alike: time
	 * spent waiting isn't counted, so a wait never ends the window by itself. `startedAt` comes back
	 * moved on by the wait, for the next call. Times are ms.
	 *
	 * @return {{poll: boolean, delay: number, startedAt: number, reason?: 'expired'}}
	 */
	function uploadPoll( phase, startedAt, now, wait ) {
		const find = 'find' === phase;
		const extra = wait > 0 ? wait : 0;
		const delay = Math.max( find ? FIND_EVERY : PROCESS_EVERY, extra );
		const start = startedAt + extra;
		if ( now + delay > start + ( find ? FIND_FOR : PROCESS_FOR ) ) {
			return { poll: false, delay: 0, startedAt, reason: 'expired' };
		}
		return { poll: true, delay, startedAt: start };
	}

	/**
	 * What a status answer means: { kind, playbackId?, policy? }, kind being waiting (keep polling),
	 * asset (the asset exists and is still preparing), ready, asset_errored, errored, timed_out,
	 * cancelled, or bad (not an answer of ours).
	 */
	function uploadOutcome( answer ) {
		const state = answer && typeof answer === 'object' ? answer.status : '';
		if ( 'errored' === state || 'timed_out' === state || 'cancelled' === state ) {
			return { kind: state };
		}
		if ( 'waiting' === state ) {
			return { kind: 'waiting' };
		}
		if ( 'asset_created' !== state ) {
			return { kind: 'bad' };
		}
		const asset = answer.asset_status;
		if ( 'errored' === asset ) {
			return { kind: 'asset_errored' };
		}
		if ( 'ready' !== asset && 'preparing' !== asset ) {
			return { kind: 'bad' };
		}
		const id = typeof answer.playback_id === 'string' && UPLOAD_ID.test( answer.playback_id ) ? answer.playback_id : '';
		if ( ! id || ! [ 'public', 'signed' ].includes( answer.policy ) ) {
			return { kind: 'waiting' }; // the asset has no usable playback ID yet
		}
		return { kind: 'ready' === asset ? 'ready' : 'asset', playbackId: id, policy: answer.policy };
	}

	/** The attributes for a finished upload: the ID, the title if the block's is blank, signed on for a signed policy. */
	function uploadAttributes( attributes, outcome, title ) {
		const item = { title: title || '', playback_ids: [ { id: outcome.playbackId, policy: outcome.policy } ] };
		return chooseAttributes( attributes, item, outcome.playbackId );
	}

	/** Our own words for each stage and failure: never Mux's or UpChunk's. `field` names the text field that was too long. */
	function uploadMessage( key, i18n, field ) {
		const __ = i18n.__;
		switch ( key ) {
			case 'receiving':
				return __( 'Mux is receiving the video…', 'cueflag' );
			case 'asset':
				return __( 'Mux is processing the video…', 'cueflag' );
			case 'ready':
				return __( 'Ready.', 'cueflag' );
			case 'asset_errored':
				return __( 'Mux couldn’t process this file. It’s still listed in your Mux account.', 'cueflag' );
			case 'still_processing':
				return __( 'Mux is still processing the video. It will play once Mux finishes; you can save now.', 'cueflag' );
			case 'lost':
				return __( 'Cueflag lost track of this upload. If it finished, the video is in your Mux library: check there before uploading again.', 'cueflag' );
			case 'not_found_asset':
				return __( 'Mux hasn’t made a video from this upload yet. Check your Mux library in a few minutes.', 'cueflag' );
			case 'timed_out':
				return __( 'The upload took too long and Mux closed it. Please try again.', 'cueflag' );
			case 'cancelled':
				return __( 'The upload was cancelled.', 'cueflag' );
			case 'cancel_unconfirmed':
				return __( 'Cueflag stopped sending the file, but couldn’t confirm the cancel with Mux. If the video appears in your Mux library, you can delete it there.', 'cueflag' );
			case 'errored':
				return __( 'Mux couldn’t accept this file. Please try another.', 'cueflag' );
			case 'upload_failed':
				return __( 'The upload failed. Please check your connection and try again.', 'cueflag' );
			case 'too_large':
				return __( 'This file is larger than the limit set in Settings → Cueflag.', 'cueflag' );
			case 'read_only':
				return __( 'The Mux access token can’t upload videos. It needs write access.', 'cueflag' );
			case 'too_long':
				return 'title' === field ? __( 'The title is too long.', 'cueflag' )
					: 'creator_id' === field ? __( 'The creator ID is too long.', 'cueflag' )
						: 'external_id' === field ? __( 'The external ID is too long.', 'cueflag' )
							: __( 'One of the fields is too long.', 'cueflag' );
			case 'bad_origin':
				return __( 'This page’s address isn’t one Mux may accept uploads from. Please reload the editor.', 'cueflag' );
			case 'no_signing_key':
				return __( 'Signed playback needs a signing key (Settings → Cueflag).', 'cueflag' );
			case 'not_kept':
				return __( 'Cueflag couldn’t keep track of the upload, so it was cancelled. Try again.', 'cueflag' ); // Uploads::message( 'not_kept' )
			case 'not_allowed':
				return __( 'You can’t upload videos here.', 'cueflag' );
			case 'unauthorized':
				return __( 'Mux refused the access token. Check it in Settings → Cueflag.', 'cueflag' );
			case 'mux_busy':
				return __( 'Mux is busy. Please try again in a moment.', 'cueflag' );
			case 'moved_on':
				return __( 'The upload finished, but this block now uses another video. The uploaded video is in your Mux library.', 'cueflag' );
			case 'moved_on_errored':
				return __( 'Mux couldn’t process the uploaded file, and this block now uses another video. The file is still listed in your Mux account.', 'cueflag' );
			case 'off':
				return __( 'Cueflag isn’t connected to Mux. Add the Mux access token first.', 'cueflag' );
			case 'unavailable':
				return __( 'We couldn’t reach Mux. Please try again.', 'cueflag' );
			default:
				return __( 'Something went wrong with the upload. Please try again.', 'cueflag' );
		}
	}

	/** A failed route call to a message key, from its REST error code. */
	function uploadFailureKey( restCode ) {
		const keys = {
			cueflag_mux_read_only: 'read_only', cueflag_mux_too_large: 'too_large', cueflag_mux_too_long: 'too_long',
			cueflag_mux_bad_origin: 'bad_origin', cueflag_mux_no_signing_key: 'no_signing_key', cueflag_mux_not_kept: 'not_kept',
			cueflag_forbidden: 'not_allowed', cueflag_login: 'not_allowed', cueflag_mux_off: 'off',
			cueflag_mux_unavailable: 'unavailable', cueflag_mux_unauthorized: 'unauthorized', cueflag_mux_forbidden: 'unauthorized',
			cueflag_mux_rate_limited: 'mux_busy',
		};
		return keys[ restCode ] || 'generic';
	}

	/**
	 * A failed status read to a message key. Cueflag's record of an upload it was following is gone
	 * (cueflag_mux_not_found): its own message, not the generic one, which invites a second upload.
	 * Everything else is uploadFailureKey()'s.
	 */
	function uploadReadKey( restCode ) {
		return 'cueflag_mux_not_found' === restCode ? 'lost' : uploadFailureKey( restCode );
	}

	/**
	 * What a failed status read means: 'retry' (a dropped connection, a 5xx, Mux unavailable or
	 * answering oddly: try again within the polling window) or 'stop' (not allowed, logged out, Mux off,
	 * the upload not found, the token refused, or anything else a retry won't change).
	 */
	function uploadReadFailure( status, restCode ) {
		const stop = [ 'cueflag_forbidden', 'cueflag_login', 'cueflag_mux_off', 'cueflag_mux_not_found', 'cueflag_mux_unauthorized', 'cueflag_mux_forbidden' ];
		if ( stop.includes( restCode ) ) {
			return 'stop';
		}
		if ( ! ( status > 0 ) || status >= 500 || 'cueflag_mux_unavailable' === restCode || 'cueflag_mux_bad_response' === restCode ) {
			return 'retry';
		}
		return 'stop';
	}

	/**
	 * What a cancel's DELETE answered, as a message key: 'too_late' (the file is in: follow the
	 * asset), 'cancelled' (Mux cancelled it), or 'cancel_unconfirmed' for any other failure (a 5xx,
	 * a rate limit, a dropped connection, or Cueflag's record of the upload gone): the file stopped
	 * going, but Mux may still have it.
	 */
	function uploadCancelKey( answer ) {
		if ( answer && 'cueflag_mux_too_late' === answer.code ) {
			return 'too_late';
		}
		return answer && true === answer.ok ? 'cancelled' : 'cancel_unconfirmed';
	}

	/** Whether the block now holds another playback ID than the one this upload is expecting (blank until the asset is found). */
	const uploadMovedOn = ( blockId, expected ) => String( blockId ) !== String( expected );

	/** What uploadMovedOn() compares: the block's Mux ID, or any link, one this can't play included: the author put it there. */
	const heldVideo = ( value ) => {
		const v = phpTrim( String( value == null ? '' : value ) );
		return idFrom( v ) || ( v.includes( '://' ) ? v : '' );
	};

	/** The wait after starting too many uploads (cueflag_mux_slow_down). */
	function uploadStartSlowText( secondsLeft, i18n ) {
		return i18n.sprintf(
			/* translators: %d: seconds to wait */
			i18n._n( 'You’ve started several uploads in the last few minutes. Try again in %d second.', 'You’ve started several uploads in the last few minutes. Try again in %d seconds.', secondsLeft, 'cueflag' ),
			secondsLeft
		);
	}

	/**
	 * The text under a rate-limited status read: the wait, in seconds. Neutral, since the limit may
	 * be Cueflag's own per-user one (cueflag_mux_slow_down) or Mux's (cueflag_mux_rate_limited).
	 */
	function uploadSlowText( secondsLeft, i18n ) {
		return i18n.sprintf(
			/* translators: %d: seconds to wait */
			i18n._n( 'Pausing the status checks for a moment. Checking again in %d second.', 'Pausing the status checks for a moment. Checking again in %d seconds.', secondsLeft, 'cueflag' ),
			secondsLeft
		);
	}


	/**
	 * The picked file as this window's own File. The block's file input lives in the editor canvas's
	 * iframe, so its File belongs to that frame's realm, and UpChunk's `file instanceof File` refuses
	 * it. A new File over the same Blob reads nothing and copies nothing.
	 */
	function ownFile( file ) {
		if ( ! file || 'function' !== typeof File || file instanceof File ) {
			return file;
		}
		return new File( [ file ], file.name, { type: file.type, lastModified: file.lastModified } );
	}

	// ---- "Custom fields": which field of the post each value comes from (Fields.php) ----

	/** The post's own data each attribute can take, besides fields. */
	const POST_DATA = {
		title: [ 'post:title', 'post:author', 'post:date' ],
		poster: [ 'post:featured_image' ],
	};

	/** The ACF field types worth offering for each attribute. A field of no known type is always offered. */
	const FIELD_TYPES = {
		playbackId: [ 'cueflag_video', 'text', 'url', 'link', 'file', 'select', 'radio', 'button_group' ],
		title: [ 'text', 'textarea', 'select', 'radio', 'button_group', 'number' ],
		poster: [ 'image', 'url', 'text', 'link', 'file' ],
		transcript: [ 'file', 'url', 'text', 'link' ],
		captionsFile: [ 'file', 'url', 'text', 'link' ],
		chapters: [ 'textarea', 'repeater', 'text' ],
		signed: [ 'true_false', 'text', 'select', 'radio', 'button_group' ],
		autoplay: [ 'true_false', 'text', 'select', 'radio', 'button_group' ],
		loop: [ 'true_false', 'text', 'select', 'radio', 'button_group' ],
	};

	/** `fields` with one attribute's source set, or taken out when it's blank. A new object, as setAttributes needs. */
	function withField( fields, attribute, source ) {
		const next = Object.assign( {}, fields );
		const name = phpTrim( String( source == null ? '' : source ) );
		if ( name ) {
			next[ attribute ] = name;
		} else {
			delete next[ attribute ];
		}
		return next;
	}

	/**
	 * Whether Fields.php refuses this source by its name alone: its NAME (no spaces, no "_" first), or an
	 * ACF field key. A blank one isn't refused; it's no source.
	 */
	function fieldNameRefused( attribute, source ) {
		return '' !== source && ! ( POST_DATA[ attribute ] || [] ).includes( source )
			&& ( ! /^[A-Za-z0-9][A-Za-z0-9_-]{0,190}$/.test( source ) || source.startsWith( 'field_' ) );
	}

	function postDataLabel( source, { __ } ) {
		return {
			'post:title': __( 'Post title', 'cueflag' ),
			'post:author': __( 'Post author', 'cueflag' ),
			'post:date': __( 'Post date', 'cueflag' ),
			'post:featured_image': __( 'Featured image', 'cueflag' ),
		}[ source ] || '';
	}

	/** One attribute's choices: post data, then fields of a fitting type, as "Group: Label (name)". */
	function fieldOptions( attribute, list, i18n ) {
		const types = FIELD_TYPES[ attribute ] || [];
		return ( POST_DATA[ attribute ] || [] ).map( ( value ) => ( { value, label: postDataLabel( value, i18n ) } ) ).concat(
			( list || [] ).filter( ( f ) => ! f.type || types.includes( f.type ) ).map( ( f ) => ( {
				value: f.name,
				label: ( f.group ? f.group + ': ' : '' ) + f.label + ( f.label === f.name ? '' : ' (' + f.name + ')' ),
			} ) )
		);
	}

	/** Whether `fields` takes the post's Cueflag video and has a source for all that comes with it (Integrations\Acf::BLOCK_FIELDS). */
	function readsPostFields( fields, postFields ) {
		const f = fields || {};
		return f.playbackId === ( postFields || {} ).playbackId && Object.keys( postFields || {} ).every( ( attribute ) => f[ attribute ] );
	}

	/** `fields` with the post's Cueflag fields: all of them, or, where it takes their video already, those it has no source for. */
	function withPostFields( fields, postFields ) {
		const f = fields || {};
		const kept = f.playbackId === postFields.playbackId ? Object.fromEntries( Object.entries( f ).filter( ( [ , source ] ) => source ) ) : {};
		return Object.assign( {}, f, postFields, kept );
	}

	// ---- The "Cueflag video" field (video-field.js, Integrations\AcfVideoField): "<ID>", "<ID> signed" or a link ----

	/** What the field keeps for a video: its Mux playback ID, or the link of one that isn't on Mux; '' for neither. */
	function videoId( value, zone ) {
		return idFrom( value ) || ( videoSource( value, zone ) ? phpTrim( String( value ) ) : '' );
	}

	/** Whether what videoId() gave is a link: a Mux playback ID has no colon. */
	const isLink = ( id ) => id.includes( ':' );

	/** The stored value as { id, signed }; id is '' when it names no video. A link is never signed. */
	function parseVideo( value, zone ) {
		const v = phpTrim( String( value == null ? '' : value ) );
		const signed = / signed$/.test( v );
		const id = videoId( signed ? v.slice( 0, -7 ) : v, zone );
		return { id, signed: id !== '' && signed && ! isLink( id ) };
	}

	function formatVideo( { id, signed } ) {
		return id ? id + ( signed ? ' signed' : '' ) : '';
	}

	/**
	 * The field's video after the picker, the uploader or a lookup sets these block attributes
	 * (chooseAttributes(), uploadAttributes(), lookupResult()). Another video starts unsigned: only
	 * what came with it signs it. The same video stays as it is unless they say.
	 */
	function nextVideo( current, attributes, zone ) {
		const id = 'playbackId' in attributes ? videoId( attributes.playbackId, zone ) : current.id;
		return { id, signed: id !== '' && ! isLink( id ) && ( 'signed' in attributes ? 'on' === attributes.signed : id === current.id && current.signed ) };
	}

	/* ---- Turning another player's block, a shortcode or a pasted link into a Cueflag block (editor.js: transforms) ----
	 * Offered in the block's own Transform menu, for one block at a time: nothing is converted by itself.
	 * Each answers the Cueflag block's attributes, or null when the video wouldn't play the same here (a
	 * clip of a longer video, a link to a moment or a playlist) or something the author set would be lost without a word. */

	const isWebUrl = ( v ) => 'string' === typeof v && /^https?:\/\/[^\s"'<>]+$/i.test( v.trim() );

	/** The player's video for an address: a Mux playback ID, or a file, stream, Bunny, YouTube or Vimeo link. '' for anything else. */
	function convertibleVideo( value, zone ) {
		const v = phpTrim( String( value == null ? '' : value ) );
		// A clip would play from its start, and a token would run out.
		if ( /[?&](?:(?:asset|program)_(?:start|end)_time|token)=/i.test( v ) ) {
			return '';
		}
		const source = idFrom( v ) ? null : videoSource( v, zone );
		// A link to a moment, or to a video in a playlist, says more than the player would keep.
		if ( embedLink( source ) && /[?&#](?:t|start|end|time_continue|list)=/i.test( v ) ) {
			return '';
		}
		return idFrom( v ) || ( source ? v : '' );
	}

	/** Presto saves some characters as "u0026", an escape that lost its backslash. */
	const repairEscapes = ( s ) => s.replace( /u(002[267]|003[ce]|201[0-9cd])/gi, ( all, hex ) => String.fromCharCode( parseInt( hex, 16 ) ) );

	/** Chapters as the Chapters box's lines, written as Chapters::editable_lines() does. */
	function chapterLines( rows ) {
		return ( Array.isArray( rows ) ? rows : [] ).filter( ( r ) => r && 'object' === typeof r ).map( ( r ) => {
			const time = String( r.time == null ? '' : r.time ).trim();
			// Entities stay as written: the box is decoded once, as a shortcode's title is. A bare "<" would not survive a save.
			const title = String( r.title == null ? '' : r.title ).replace( /\s+/g, ' ' ).trim().replace( /</g, '&lt;' );
			return time || title ? time + ( /^[-–—]/.test( title ) ? ' - ' : ' ' ) + title : '';
		} ).filter( Boolean ).join( '\n' );
	}

	/** What a block keeps of its place on the page. */
	function keptLayout( a ) {
		const out = {};
		if ( 'wide' === a.align || 'full' === a.align ) {
			out.align = a.align;
		}
		if ( 'string' === typeof a.className && a.className.trim() ) {
			out.className = a.className;
		}
		if ( 'string' === typeof a.anchor && a.anchor.trim() ) {
			out.playerId = a.anchor.trim(); // links to it keep working
		}
		return out;
	}

	/** An address in full: "/wp-content/…" is this site's. '' for anything that isn't one. */
	function fullAddress( v ) {
		const url = 'string' === typeof v ? v.trim() : '';
		if ( /^\/(?!\/)[^\s"'<>]+$/.test( url ) ) {
			return window.location ? window.location.origin + url : '';
		}
		return isWebUrl( url ) ? url : '';
	}
	/** The server takes this site's own captions as .vtt only (Sources::normalize()). */
	const isOwnSrt = ( url ) => !! window.location && /\.srt(?:[?#]|$)/i.test( url ) && url.replace( /^https?:/i, '' ).toLowerCase().startsWith( window.location.origin.replace( /^https?:/i, '' ).toLowerCase() + '/' );

	/** The one captions file among a video's tracks: '' for none, null when there is more than the player could keep. */
	function onlyTrack( tracks ) {
		const files = ( Array.isArray( tracks ) ? tracks : [] ).filter( ( t ) => t && 'object' === typeof t && t.src );
		if ( ! files.length ) {
			return '';
		}
		const [ { src, kind } ] = files;
		const url = fullAddress( src );
		return 1 === files.length && url && ! isOwnSrt( url ) && ( ! kind || 'captions' === kind || 'subtitles' === kind ) ? url : null;
	}

	/** A Presto Player self-hosted, Bunny, YouTube or Vimeo block. One with text overlays, several caption languages or private to members stays as it is. */
	function fromPresto( a, zone ) {
		const playbackId = convertibleVideo( a && a.src, zone );
		const track = onlyTrack( a && a.tracks );
		if ( ! playbackId || null === track || ( Array.isArray( a.overlays ) && a.overlays.length ) || 'private' === a.visibility ) {
			return null;
		}
		// Neither a preview that plays by itself nor captions of the author's own go into YouTube's or Vimeo's player.
		if ( embedLink( videoSource( playbackId, zone ) ) && ( track || ( a.mutedPreview && a.mutedPreview.enabled ) ) ) {
			return null;
		}
		const out = { ...keptLayout( a ), playbackId };
		if ( fullAddress( a.poster ) ) {
			out.poster = fullAddress( a.poster );
		}
		if ( a.mutedPreview && a.mutedPreview.enabled ) {
			out.autoplay = 'on'; // likewise muted until the viewer takes over
		}
		const chapters = chapterLines( ( Array.isArray( a.chapters ) ? a.chapters : [] ).map( ( c ) => c && { time: c.time, title: repairEscapes( String( c.title == null ? '' : c.title ) ) } ) );
		if ( chapters ) {
			out.chapters = chapters;
		}
		if ( track ) {
			out.captionsFile = track;
		}
		return out;
	}

	const PRESTO_VIDEOS = [ 'presto-player/self-hosted', 'presto-player/bunny', 'presto-player/youtube', 'presto-player/vimeo' ];

	/** The one video inside a Presto "media hub" item's blocks (a list as the editor parses them). null for none, or several. */
	function fromPrestoItem( blocks, zone ) {
		const found = [];
		const walk = ( list ) => ( Array.isArray( list ) ? list : [] ).forEach( ( b ) => {
			if ( b && /^presto-player\/(?!reusable-)/.test( b.name || '' ) ) {
				found.push( b );
			}
			walk( b && b.innerBlocks );
		} );
		walk( blocks );
		return 1 === found.length && PRESTO_VIDEOS.includes( found[ 0 ].name ) ? fromPresto( found[ 0 ].attributes || {}, zone ) : null;
	}

	/** The items of a Presto playlist block, in order, from the blocks in it: [ { id, title } ]. */
	function prestoPlaylistItems( inner ) {
		const items = [];
		( Array.isArray( inner ) ? inner : [] ).filter( ( b ) => b && 'presto-player/playlist-list' === b.name ).forEach( ( list ) => {
			( list.innerBlocks || [] ).forEach( ( { name, attributes: a } ) => {
				if ( 'presto-player/playlist-list-item' === name && a && Number( a.id ) > 0 ) {
					items.push( { id: Number( a.id ), title: repairEscapes( String( a.title == null ? '' : a.title ) ).replace( /<[^>]*>/g, '' ).replace( /\s+/g, ' ' ).trim() } );
				}
			} );
		} );
		return items;
	}

	/**
	 * A Presto playlist as { attributes, players }: Cueflag's playlist, and its players' attributes. null
	 * when one of its videos can't be a Cueflag player, or isn't loaded: none may go missing.
	 *
	 * @param {Object}   a     the block's attributes
	 * @param {Array}    inner the blocks in it
	 * @param {Function} read  ( { id } ) => a media hub item's player attributes, or null
	 */
	function fromPrestoPlaylist( a, inner, read ) {
		const items = prestoPlaylistItems( inner );
		const players = items.map( ( item ) => {
			const video = read( { id: item.id } );
			if ( ! video ) {
				return null;
			}
			const { align, className, playerId, ...own } = video; // of the item's own page, not of this one
			return item.title ? { ...own, title: item.title } : own;
		} );
		if ( ! players.length || players.includes( null ) ) {
			return null;
		}
		const { playerId, ...attributes } = keptLayout( a || {} );
		const [ heading, plural ] = [ a && a.heading, a && a.listTextPlural ].map( ( v ) => 'string' === typeof v ? v.trim() : '' );
		const title = heading && 'Playlist' !== heading ? heading : ( plural && 'Videos' !== plural ? plural : '' ); // not Presto's own words
		return { attributes: title ? { ...attributes, title } : attributes, players };
	}

	/** WordPress's own YouTube or Vimeo embed: { attributes, caption }, as fromCoreVideo(). */
	function fromCoreEmbed( a ) {
		const playbackId = convertibleVideo( a && a.url, '' );
		if ( ! embedLink( videoSource( playbackId, '' ) ) || ( a.anchor && ! /^[a-z0-9]+(?:-+[a-z0-9]+)*$/.test( a.anchor ) ) ) {
			return null;
		}
		// The shape classes are WordPress's, for its own frame.
		const className = String( a.className || '' ).replace( /(?:^|\s)wp-(?:embed-aspect-[\w-]+|has-aspect-ratio)(?=\s|$)/g, '' ).trim();
		return { attributes: { ...keptLayout( { ...a, className } ), playbackId }, caption: a.caption == null ? '' : String( a.caption ) };
	}

	/** WordPress's own Video block: { attributes, caption }; the caption (HTML) becomes a paragraph under the player. */
	function fromCoreVideo( a, zone ) {
		const playbackId = convertibleVideo( a && a.src, zone );
		const track = onlyTrack( a && a.tracks );
		// An anchor the player would spell another way (Render::clean_id()) has links that would stop working.
		if ( ! playbackId || null === track || ( a.anchor && ! /^[a-z0-9]+(?:-+[a-z0-9]+)*$/.test( a.anchor ) ) ) {
			return null;
		}
		const attributes = { ...keptLayout( a ), playbackId };
		if ( fullAddress( a.poster ) ) {
			attributes.poster = fullAddress( a.poster );
		}
		if ( track ) {
			attributes.captionsFile = track;
		}
		if ( a.autoplay && a.muted ) {
			attributes.autoplay = 'on';
		}
		if ( a.loop ) {
			attributes.loop = 'on';
		}
		return { attributes, caption: a.caption == null ? '' : String( a.caption ) };
	}

	/** shortcode_parse_atts(): { name: value, … } with the unnamed ones in `bare`. null when something isn't an attribute. */
	function shortcodeAttributes( text ) {
		if ( /=\s*(?:[\u201c\u201d\u2033\u2018\u2019]|&#82(?:20|21|43|16|17);)/.test( text ) ) {
			return null; // curly quotes, which WordPress reads its own way
		}
		const named = {};
		const bare = [];
		const rest = String( text ).replace( /([\w-]+)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"']+))(?=\s|$)|"([^"]*)"(?=\s|$)|([^\s"'=]+)(?=\s|$)/g, ( all, name, a, b, c, d, e ) => {
			if ( name ) {
				named[ name.toLowerCase() ] = a !== undefined ? a : b !== undefined ? b : c;
			} else {
				bare.push( d !== undefined ? d : e );
			}
			return '';
		} );
		return rest.trim() ? null : { named, bare };
	}

	/** The text as one shortcode named `tag` with nothing around it but space, and only `child` ones in it. null for anything else. */
	function onlyShortcode( text, tag, child ) {
		const m = new RegExp( '^\\s*\\[' + tag + '((?:\\s[^\\[\\]]*?)?)(?:\\s*/\\]|\\]([^]*?)(?:\\[/' + tag + '\\]\\s*)?)\\s*$' ).exec( String( text == null ? '' : text ) );
		const attributes = m && shortcodeAttributes( m[ 1 ] );
		if ( ! attributes ) {
			return null;
		}
		const chapters = [];
		let ok = true;
		const rest = ( m[ 2 ] || '' ).replace( new RegExp( '\\[' + child + '(\\s[^\\[\\]]*?)/?\\](?:\\s*\\[/' + child + '\\])?', 'g' ), ( all, inside ) => {
			const c = shortcodeAttributes( inside );
			ok = ok && !! c && ! c.bare.length;
			chapters.push( c ? c.named : {} );
			return '';
		} );
		return ok && ! rest.trim() ? { ...attributes, chapters } : null;
	}

	const SHORTCODE_ATTRIBUTES = {
		playback_id: 'playbackId', src: 'playbackId', poster: 'poster', title: 'title', title_display: 'titleDisplay', id: 'playerId',
		captions_default: 'captions', back_to_start: 'backToStart', pause_others: 'pauseOthers', mux_data: 'muxData', mux_data_cookies: 'muxDataCookies',
		mux_data_consent: 'muxDataConsent', transcript: 'transcript', search: 'search', transcript_below: 'transcriptBelow', transcript_load: 'transcriptLoad',
		resume: 'resume', sticky: 'sticky', signed: 'signed', mode: 'mode', autoplay: 'autoplay', loop: 'loop',
	};
	const SHORTCODE_FIELDS = { playback_id: 'playbackId', title: 'title', poster: 'poster', transcript: 'transcript', chapters: 'chapters', captions: 'captionsFile', signed: 'signed' };
	const isBoolWord = ( v ) => /^(?:1|0|true|false|on|off|yes|no)?$/i.test( v.trim() );
	/** The block's switches know "on" and "off"; a shortcode may say yes, 1 or true. */
	const SWITCHES = [ 'captions', 'backToStart', 'pauseOthers', 'muxData', 'muxDataCookies', 'muxDataConsent', 'search', 'transcriptBelow', 'resume', 'sticky', 'signed', 'autoplay', 'loop' ];
	const switchWord = ( v ) => '' === v.trim() ? '' : /^(?:1|true|on|yes)$/i.test( v.trim() ) ? 'on' : 'off';

	/** A Shortcode block holding one [cueflag …], or null when a block couldn't say the same. */
	function fromCueflagShortcode( text ) {
		const code = onlyShortcode( text, 'cueflag', 'cueflag_chapter' );
		if ( ! code || code.bare.some( ( b ) => 'signed' !== b.toLowerCase() ) ) {
			return null;
		}
		const out = {};
		const fields = {};
		for ( const [ name, value ] of Object.entries( code.named ) ) {
			const field = /^(\w+)_field$/.exec( name );
			if ( 'captions' === name ) {
				if ( isBoolWord( value ) ) {
					if ( value.trim() && ! ( 'captions_default' in code.named ) ) {
						out.captions = switchWord( value );
					}
				} else {
					out.captionsFile = value;
				}
			} else if ( field && Object.hasOwn( SHORTCODE_FIELDS, field[ 1 ] ) ) {
				if ( value.trim() ) {
					fields[ SHORTCODE_FIELDS[ field[ 1 ] ] ] = value;
				}
			} else if ( Object.hasOwn( SHORTCODE_ATTRIBUTES, name ) ) {
				const to = SHORTCODE_ATTRIBUTES[ name ];
				if ( SWITCHES.includes( to ) && ! isBoolWord( value ) ) {
					return null; // the shortcode's own way with a word it doesn't know isn't the block's
				}
				if ( value.trim() && ! ( 'src' === name && ( code.named.playback_id || '' ).trim() ) ) {
					out[ to ] = SWITCHES.includes( to ) ? switchWord( value ) : value;
				}
			} else {
				return null; // an attribute no block has
			}
		}
		if ( code.bare.length ) {
			out.signed = 'on';
		}
		if ( 'on' !== out.signed ) {
			delete out.signed; // only "on" means anything
		}
		if ( ! out.playbackId && ! fields.playbackId ) {
			return null;
		}
		const chapters = chapterLines( code.chapters );
		if ( chapters ) {
			out.chapters = chapters;
		}
		if ( Object.keys( fields ).length ) {
			out.fields = fields;
		}
		return out;
	}

	/** A Shortcode block holding one [presto_player src="…"]. One that names a saved video by its id has no address to go by. */
	function fromPrestoShortcode( text, zone ) {
		const code = onlyShortcode( text, 'presto_player', 'presto_player_chapter' );
		// Presto ignores a name it doesn't know, which authors use to put one aside ("Xposter"). Any other it knows, a player here would lose.
		const known = /^(?:src|poster|title|preset|subtitle_path|subtitle_label|start_at_subtitle|x+(?:src|poster|poster_path|title|preset|subtitle_path))$/;
		if ( ! code || code.bare.length || Object.keys( code.named ).some( ( name ) => ! known.test( name ) ) ) {
			return null;
		}
		const out = fromPresto( {
			src: code.named.src,
			poster: code.named.poster,
			chapters: code.chapters,
			tracks: [ { src: code.named.subtitle_path } ],
		}, zone );
		if ( out && ( code.named.title || '' ).trim() ) {
			out.title = code.named.title;
		}
		return out;
	}

	/** A pasted line that is only a stream's address. A plain file is left to WordPress, whose Video block it also suits. */
	function pastedVideo( text, zone ) {
		const v = String( text == null ? '' : text ).trim();
		const source = isWebUrl( v ) && ! idFrom( v ) ? videoSource( v, zone ) : null;
		return isWebUrl( v ) && ( idFrom( v ) || ( source && source.hls ) ) ? convertibleVideo( v, zone ) : '';
	}

	window.cueflagBlockHelpers = {
		readsPostFields,
		withPostFields,
		parseVideo,
		formatVideo,
		nextVideo,
		ownFile,
		mayMoveFocus,
		titleFromFileName,
		codePoints,
		sizeText,
		sizeProblem,
		fieldProblem,
		uploadStartBody,
		uploadCaptionsLanguage,
		uploadLanguageOptions,
		uploadUrl,
		uploadPath,
		UPLOADS_PATH,
		BUNNY_UPLOADS_PATH,
		bunnyVideosPath,
		bunnyVideoPath,
		bunnyFacts,
		bunnyProblem,
		chooseBunny,
		bunnyFailureText,
		bunnyLookupAgain,
		bunnyPrivacyText,
		bunnyStartBody,
		bunnyFieldProblem,
		bunnyOutcome,
		uploadCode,
		bunnyUploadMessage,
		milestone,
		uploadPoll,
		uploadOutcome,
		uploadAttributes,
		uploadMessage,
		uploadFailureKey,
		uploadReadKey,
		uploadSlowText,
		uploadReadFailure,
		uploadCancelKey,
		uploadMovedOn,
		heldVideo,
		uploadStartSlowText,
		previewImage,
		titleFieldVisible,
		shownControls,
		siteDefaultLabel,
		idFrom,
		videoSource,
		isBunnyEmbed,
		toSeconds,
		chapterSummary,
		chapterCount: ( text ) => chapterSummary( text ).kept,
		formatDuration,
		rowName,
		rowContent,
		thumbnailUrl,
		assetsPath,
		playbackPath,
		shouldFillChapters,
		chaptersPath,
		filledChapters,
		shouldApplyChapters,
		lookupId,
		retryAfterSeconds,
		failure,
		chooseAttributes,
		lookupResult,
		lookupNotice,
		filterItems,
		shouldLookUp,
		mergeItems,
		failureText,
		titleOf,
		isChoosable,
		isSignedItem,
		statusText,
		needsToken,
		tracksPath,
		trackPath,
		captionsId,
		isCurrentAnswer,
		listAnswer,
		originLabel,
		trackStatusLabel,
		trackProblemText,
		hasPreparing,
		sameLanguage,
		conflictsFor,
		languageHint,
		validLanguage,
		normalizeLanguage,
		initialLanguage,
		languageName,
		languageOptions,
		trackLabel,
		keepBothName,
		freeName,
		suggestName,
		rowsFromMedia,
		updateRow,
		languageChange,
		typedLanguageChange,
		canReplace,
		rowProblem,
		rowsToSend,
		canSend,
		buildRequest,
		fileMessage,
		trackNames,
		applyResults,
		requestMessage,
		trackFailure,
		nextPoll,
		finishedTracks,
		captionsAccess,
		endonym,
		rowConflicts,
		addedIds,
		stillAwaiting,
		isPending,
		withField,
		fieldOptions,
		fieldNameRefused,
		convertibleVideo,
		fromPresto,
		fromPrestoItem,
		prestoPlaylistItems,
		fromPrestoPlaylist,
		fromCoreEmbed,
		PRESTO_VIDEOS,
		embedLink,
		embedDetails,
		embedKind,
		embedNote,
		fromCoreVideo,
		fromCueflagShortcode,
		fromPrestoShortcode,
		pastedVideo,
		POST_DATA,
		OTHER_LANGUAGE,
	};
} )( window );
