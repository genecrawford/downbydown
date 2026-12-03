<?php
/**
 * The week in 90 seconds (2.67.0, SCOPE §109): a narrated, animated recap of each finished week, made by a GitHub Action and posted at noon
 * Eastern on Tuesday to Instagram (a Reel), Threads, Bluesky and X, as the Share pack's `video` slot.
 *
 *   - script() writes the narration and the scene data from the week file, with the weekly post's own picks (its lede game, the biggest
 *     swing, the best offense and defense, the players of the week, the Power Rankings and next week's game of the week). Every number is
 *     the data's. Scenes without their data are left out (no lede story, no Power Rankings in the playoffs, no game next week).
 *   - The newest week's render starts when the weekly post goes out (Tuesday 8:00 AM Eastern): the site starts week-video.yml the way it
 *     starts the data build (DBD_Build's key). The Action reads the script from /dbd/v1/recap, records each scene with Speechify, films
 *     the scenes in headless Chrome, joins them with ffmpeg and sends the MP4, a thumbnail and captions back to /dbd/v1/recap/video. Both
 *     calls carry the sync token (X-DBD-Token).
 *   - A video that arrives by the end of Tuesday joins the week's plan, and the four networks book it for noon (or right away when noon has
 *     passed). One that hasn't arrived by then isn't posted: an email says so. Make it again on the Share pack tab starts a new render.
 *   - The site keeps the last KEEP weeks' files; older ones are deleted when a new week arrives. The networks keep their own copies.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class DBD_Recap {

	const OPT        = 'dbd_recap_';      /* + '2026-w12': array( state, at, started_at, tries, err, arrived_at, file, thumb, srt, dur, bytes ) */
	const HOOK_START = 'dbd_recap_start'; /* args: week */
	const HOOK_LATE  = 'dbd_recap_late';  /* args: week */
	const WORKFLOW   = 'week-video.yml';
	const DIR        = 'dbd-recap';       /* under uploads */
	const KEEP       = 4;
	const TRIES      = 6;                 /* starting the Action: every 10 minutes */
	const MAX_BYTES  = 60000000;
	const SLOT       = 'video';
	const NAME       = 'The week in 90 seconds';

	public static function init() {
		add_action( 'dbd_synced', array( __CLASS__, 'note' ) );
		add_action( self::HOOK_START, array( __CLASS__, 'start' ) );
		add_action( self::HOOK_LATE, array( __CLASS__, 'late' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
		add_action( 'admin_post_dbd_recap_make', array( __CLASS__, 'make_action' ) );
	}
	public static function unschedule() { wp_clear_scheduled_hook( self::HOOK_START ); wp_clear_scheduled_hook( self::HOOK_LATE ); }

	/* ------------------------------------------------------------------ the record and the files */

	public static function key( $n, $season = null ) { return (int) ( $season ?? DBD_Data::season() ) . '-w' . (int) $n; }
	public static function state( $n ) { $s = get_option( self::OPT . self::key( $n ), null ); return is_array( $s ) ? $s : array(); }
	private static function set( $n, $f ) { update_option( self::OPT . self::key( $n ), array_merge( self::state( $n ), $f ), false ); }

	/** The uploads folder for the videos: array( path, url ). */
	public static function dir() {
		$u = wp_upload_dir( null, false ); $p = trailingslashit( $u['basedir'] ) . self::DIR; $url = trailingslashit( $u['baseurl'] ) . self::DIR;
		return array( $p, set_url_scheme( $url, 'https' ) );
	}
	public static function path( $name ) { return $name !== '' ? self::dir()[0] . '/' . basename( (string) $name ) : ''; }
	public static function url( $name ) { return $name !== '' ? self::dir()[1] . '/' . rawurlencode( basename( (string) $name ) ) : ''; }

	/** Has week $n's video arrived, and is its file still here? */
	/** A Make it again render under way for a week whose video is already here (half an hour at most). */
	public static function remaking( $n ) { $r = (int) ( self::state( $n )['remaking'] ?? 0 ); return $r && time() - $r < 1800; }
	public static function ready( $n ) { $s = self::state( $n ); return ( $s['state'] ?? '' ) === 'ready' && ! empty( $s['file'] ) && is_readable( self::path( $s['file'] ) ); }

	/** When week $n's render starts (when its weekly post goes out) and the end of its Tuesday, Eastern. */
	public static function start_time( $n ) { return (int) DBD_Post::tuesday( $n ); }
	public static function cutoff( $n ) {
		$d = new DateTime( '@' . self::start_time( $n ) ); $d->setTimezone( new DateTimeZone( DBD_Instagram::TZ ) ); $d->setTime( 23, 59, 59 );
		return $d->getTimestamp();
	}

	/* ------------------------------------------------------------------ the Share pack item */

	/** "90 seconds" when the video is close to it, otherwise its own length to the nearest 5 seconds. */
	public static function length_words( $secs ) { $s = (float) $secs; return ( $s <= 0 || ( $s >= 75 && $s <= 105 ) ) ? '90 seconds' : (int) ( round( $s / 5 ) * 5 ) . ' seconds'; }

	/** Week $n's video as a pack item (for Auto publish and the four networks), or null until it has arrived. */
	public static function item( $n ) {
		if ( ! self::ready( $n ) ) { return null; }
		$s = self::state( $n ); $lab = DBD_Router::week_label( $n ); $p = DBD_Post::post_for( $n );
		$title = $p ? (string) $p->post_title : ''; $head = preg_match( '/ in review: (.+)$/u', $title, $m ) ? rtrim( $m[1], '.' ) . '.' : (string) ( $s['head'] ?? '' );
		$link = DBD_Post::url_for( $n ); if ( $link === '' ) { $link = DBD_Router::url( array( 'view' => 'week', 'week' => (int) $n ) ); }
		$tl = $lab . ' in ' . self::length_words( $s['dur'] ?? 0 ) . ( $head !== '' ? ': ' . $head : '.' );
		$teams = array_values( array_filter( (array) ( $s['teams'] ?? array() ) ) );
		$tags = array( '#NFL' ); foreach ( $teams as $t ) { $tags[] = DBD_Pack::tag( $t ); }
		$host = (string) preg_replace( '#^https?://(www\.)?#', '', untrailingslashit( home_url( '/' ) ) );
		return array( 'k' => self::SLOT, 'h' => self::NAME, 'why' => 'The week told in 90 seconds, read over its charts.', 'card' => '', 'file' => (string) $s['file'], 'fits' => array(),
			'title' => $tl, 'comment' => 'The whole week: ' . $link, 'post' => DBD_Pack::post( $tl, $tl, $link ), 'tl' => $tl, 'ts' => $tl, 'link' => $link, 'teams' => $teams,
			'sq' => self::SLOT, 'video' => self::url( (string) $s['file'] ), 'vfile' => self::path( (string) $s['file'] ), 'thumb' => self::url( (string) ( $s['thumb'] ?? '' ) ),
			'dur' => (float) ( $s['dur'] ?? 0 ), 'igcap' => $tl . "\n\nThe whole week, every play: link in bio (" . $host . ")\n\n" . implode( ' ', array_unique( $tags ) ) );
	}
	/** The item when it's on the schedule: it arrived by the end of its Tuesday. A later one posts only with Post now. */
	public static function planned( $n ) {
		$it = self::item( $n ); if ( ! $it ) { return null; }
		return (int) ( self::state( $n )['arrived_at'] ?? PHP_INT_MAX ) <= self::cutoff( $n ) ? $it : null;
	}

	/* ------------------------------------------------------------------ starting the render */

	/** The week whose video is made now: the newest complete week the site has posts for (the regular season's pack, or a playoff week). */
	public static function week_now() {
		$o = 0; foreach ( DBD_Week::weeks() as $w ) { $f = DBD_Week::file( $w ); if ( $f && ! empty( $f['complete'] ) && ! empty( $f['games'] ) ) { $o = max( $o, (int) $w ); } }
		if ( $o > DBD_Pack::LAST_WEEK && ! DBD_Playoffs::on() ) { return DBD_Pack::newest(); }
		return $o;
	}

	/** After each sync: book the newest week's render for when its post goes out, and the end-of-Tuesday check. Each week books once. */
	public static function note( $unused = null, $now = null ) {
		if ( DBD_Data::archived() || ! DBD_Build::key() ) { return; }
		$n = self::week_now(); if ( ! $n ) { return; } $now = (int) ( $now ?? time() );
		$cut = self::cutoff( $n ); if ( $now > $cut ) { return; }
		$at = max( $now + 60, self::start_time( $n ) + 120 );
		if ( add_option( self::OPT . self::key( $n ), array( 'state' => 'booked', 'at' => $at, 'tries' => 0 ), '', false ) ) {
			wp_schedule_single_event( $at, self::HOOK_START, array( (int) $n ) );
		} elseif ( ( self::state( $n )['state'] ?? '' ) === 'booked' && ! wp_next_scheduled( self::HOOK_START, array( (int) $n ) ) ) {
			wp_schedule_single_event( max( $now + 60, (int) ( self::state( $n )['at'] ?? 0 ) ), self::HOOK_START, array( (int) $n ) );  /* its event went missing */
		}
		if ( ! wp_next_scheduled( self::HOOK_LATE, array( (int) $n ) ) ) { wp_schedule_single_event( $cut, self::HOOK_LATE, array( (int) $n ) ); }
	}

	/** Start week $n's render: '' or what went wrong. A refused start tries again in 10 minutes, TRIES times. $again: Make it again. */
	public static function start( $n, $again = false ) {
		$n = (int) $n; $s = self::state( $n ); $st = (string) ( $s['state'] ?? '' );
		if ( ! $again && $st !== 'booked' && $st !== 'retrying' ) { return ''; }
		list( $repo, $branch ) = DBD_Build::repo() ?: array( '', '' );
		if ( $repo === '' ) { $err = 'the data source isn’t a GitHub address'; }
		elseif ( ! DBD_Build::key() ) { $err = 'there’s no GitHub key (Data tab)'; }
		else {
			list( $code, , , $err ) = DBD_Build::call( 'POST', 'repos/' . $repo . '/actions/workflows/' . self::WORKFLOW . '/dispatches', array( 'ref' => $branch, 'inputs' => array( 'week' => (string) $n, 'season' => (string) DBD_Data::season() ) ) );
			if ( $err === '' && $code !== 204 ) { $err = 'GitHub answered ' . $code; }
		}
		if ( $err === '' ) {  /* Make it again keeps the saved video live until the new one arrives */
			self::set( $n, $again && self::ready( $n ) ? array( 'remaking' => time(), 'err' => '' ) : array( 'state' => 'started', 'started_at' => time(), 'err' => '', 'tries' => 0 ) ); return '';
		}
		$t = $again ? 0 : (int) ( $s['tries'] ?? 0 ) + 1;
		if ( ! $again && $t < self::TRIES ) { self::set( $n, array( 'state' => 'retrying', 'tries' => $t, 'err' => $err ) ); wp_schedule_single_event( time() + 600, self::HOOK_START, array( $n ) ); return $err; }
		self::set( $n, array( 'state' => $again && in_array( $st, array( 'ready', 'started' ), true ) ? $st : 'failed', 'err' => $err ) );
		if ( ! $again ) { self::mail( $n, 'The video for ' . DBD_Router::week_label( $n ) . " didn't start", "GitHub wouldn't start the render " . self::TRIES . " times.\n\nThe last error: $err" ); }
		return $err;
	}

	/** The end of the video's Tuesday: no video by now means none on the schedule this week. */
	public static function late( $n ) {
		$n = (int) $n; if ( self::ready( $n ) ) { return; }
		$s = self::state( $n ); $why = (string) ( $s['err'] ?? '' );
		self::set( $n, array( 'state' => ( $s['state'] ?? '' ) === 'failed' ? 'failed' : 'missed' ) );
		self::mail( $n, 'The video for ' . DBD_Router::week_label( $n ) . ' didn’t post', "The video didn't arrive by the end of Tuesday, so it wasn't posted." . ( $why !== '' ? "\n\nThe last error: $why" : '' )
			. "\n\nMake it again on the Share pack tab; it can then be posted with Post now." );
	}

	private static function mail( $n, $subject, $body ) {
		wp_mail( DBD_Email::test_to(), 'Down by Down: ' . $subject, $body . "\n\nThe Share pack tab: " . admin_url( 'admin.php?page=down-by-down-share&week=' . (int) $n . '#sp-video' ) . "\n" );
	}

	/** Make it again (the Share pack tab): a new render for the week shown. */
	public static function make_action() {
		$n = (int) ( $_POST['week'] ?? 0 ); check_admin_referer( 'dbd_recap_make_' . $n ); if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'No.' ); }
		if ( ! $n || ! DBD_Week::file( $n ) ) { $err = 'That week isn’t here.'; }
		else { if ( ! self::state( $n ) ) { add_option( self::OPT . self::key( $n ), array( 'state' => 'booked', 'at' => time(), 'tries' => 0 ), '', false ); } $err = self::start( $n, true ); }
		$args = array( 'page' => 'down-by-down-share', 'week' => $n ) + ( $err === '' ? array( 'pack' => 'recapgo' ) : array( 'pack' => 'igerror', 'pack_err' => rawurlencode( 'The render didn’t start: ' . $err ) ) );
		$po = $n > DBD_Pack::LAST_WEEK; if ( $po ) { $args['pop'] = 1; unset( $args['week'] ); }  /* a playoff week's video sits with the playoff posts */
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . '#sp-' . ( $po ? 'po' . $n . '-' : '' ) . self::SLOT ); exit;
	}

	/* ------------------------------------------------------------------ the Action's two calls */

	public static function allowed( $req ) {
		$given = (string) $req->get_header( 'x-dbd-token' ); $token = (string) get_option( DBD_Sync::OPT_TOKEN );
		return $token !== '' && hash_equals( $token, $given );
	}

	public static function rest() {
		/* POST, not GET: WP Engine overrides no-store and the CDN would cache a GET for everyone, token or not */
		register_rest_route( 'dbd/v1', '/recap', array( 'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'allowed' ), 'callback' => function ( $req ) {
			$n = (int) $req->get_param( 'week' ); $sc = $n ? self::script( $n ) : null;
			if ( ! $sc ) { return new WP_Error( 'dbd_recap', 'No script for that week.', array( 'status' => 404 ) ); }
			$r = rest_ensure_response( $sc ); $r->header( 'Cache-Control', 'no-store' ); return $r;
		} ) );
		register_rest_route( 'dbd/v1', '/recap/video', array( 'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'allowed' ), 'callback' => function ( $req ) {
			$r = self::receive( (int) $req->get_param( 'week' ), (int) $req->get_param( 'season' ), (float) $req->get_param( 'dur' ), $req->get_file_params() );
			return $r === '' ? rest_ensure_response( array( 'ok' => true, 'state' => self::state( (int) $req->get_param( 'week' ) ) ) ) : new WP_Error( 'dbd_recap', $r, array( 'status' => 400 ) );
		} ) );
		register_rest_route( 'dbd/v1', '/recap/failed', array( 'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'allowed' ), 'callback' => function ( $req ) {
			$n = (int) $req->get_param( 'week' ); if ( ! $n || ! self::state( $n ) ) { return new WP_Error( 'dbd_recap', 'No render for that week.', array( 'status' => 404 ) ); }
			$why = substr( sanitize_text_field( (string) $req->get_param( 'why' ) ), 0, 300 ); $s = self::state( $n );
			if ( ( $s['state'] ?? '' ) !== 'ready' ) { self::set( $n, array( 'state' => 'failed', 'err' => 'the render failed' . ( $why !== '' ? ': ' . $why : '' ) ) ); }
			else { self::set( $n, array( 'remaking' => 0, 'err' => 'the new render failed' . ( $why !== '' ? ': ' . $why : '' ) . '; the earlier video stays' ) ); }
			return rest_ensure_response( array( 'ok' => true ) );
		} ) );
	}

	/** The Action's upload: the MP4, thumbnail and captions for week $n. '' or what's wrong. */
	public static function receive( $n, $season, $dur, $files ) {
		if ( $n < 1 || $season !== (int) DBD_Data::season() ) { return 'wrong week or season'; }
		$v = $files['video'] ?? null; if ( ! is_array( $v ) || ( $v['error'] ?? 1 ) !== 0 || ! is_uploaded_file( (string) $v['tmp_name'] ) ) { return 'no video'; }
		if ( (int) $v['size'] > self::MAX_BYTES || (string) file_get_contents( $v['tmp_name'], false, null, 4, 4 ) !== 'ftyp' ) { return 'that isn’t an MP4 under 60 MB'; }
		list( $dir ) = self::dir(); if ( ! wp_mkdir_p( $dir ) ) { return 'the uploads folder can’t be written'; }
		$base = self::key( $n, $season ) . '-' . gmdate( 'Ymd-His' ); $out = array();
		foreach ( array( 'video' => array( '.mp4', 'ftyp' ), 'thumb' => array( '.jpg', "\xFF\xD8" ), 'srt' => array( '.srt', '' ) ) as $k => $x ) {
			$f = $files[ $k ] ?? null; if ( ! is_array( $f ) || ( $f['error'] ?? 1 ) !== 0 || ! is_uploaded_file( (string) $f['tmp_name'] ) ) { $out[ $k ] = ''; continue; }
			if ( $k === 'thumb' && (string) file_get_contents( $f['tmp_name'], false, null, 0, 2 ) !== $x[1] ) { $out[ $k ] = ''; continue; }
			if ( $k === 'srt' && ( (int) $f['size'] > 200000 || preg_match( '/[<>]/', str_replace( '-->', '', (string) file_get_contents( $f['tmp_name'] ) ) )  /* plain text: no markup, but every cue has its --> */ ) ) { $out[ $k ] = ''; continue; }
			$name = $base . $x[0]; if ( ! @move_uploaded_file( $f['tmp_name'], $dir . '/' . $name ) ) { return 'the ' . $k . ' couldn’t be saved'; }
			@chmod( $dir . '/' . $name, 0644 ); $out[ $k ] = $name;
		}
		$old = self::state( $n ); $sc = self::script( $n );
		self::set( $n, array( 'state' => 'ready', 'remaking' => 0, 'teams' => (array) ( $sc['teams'] ?? array() ), 'arrived_at' => time(), 'file' => $out['video'], 'thumb' => $out['thumb'], 'srt' => $out['srt'], 'dur' => round( max( 0, $dur ), 1 ),
			'bytes' => (int) filesize( $dir . '/' . $out['video'] ), 'err' => '' ) );
		foreach ( array( 'file', 'thumb', 'srt' ) as $k ) { if ( ! empty( $old[ $k ] ) && $old[ $k ] !== ( self::state( $n )[ $k ] ?? '' ) ) { @unlink( self::path( $old[ $k ] ) ); } }  /* a video made again replaces the earlier one */
		self::prune();
		/* the four networks book it now: noon, or right away when noon has passed (a video after the end of Tuesday stays off the schedule) */
		if ( self::planned( $n ) ) { foreach ( array( 'DBD_Instagram', 'DBD_Bluesky', 'DBD_X', 'DBD_Threads' ) as $c ) { try { $c::note(); } catch ( Throwable $e ) { unset( $e ); } } }
		return '';
	}

	/** Keep the newest KEEP weeks' files; delete the rest and say so on their records. */
	public static function prune() {
		list( $dir ) = self::dir(); $weeks = array();
		foreach ( (array) glob( $dir . '/*-w*-*.*' ) as $f ) { if ( preg_match( '/^(\d{4})-w(\d{1,2})-/', basename( (string) $f ), $m ) ) { $weeks[ sprintf( '%04d-%02d', $m[1], $m[2] ) ][] = $f; } }
		krsort( $weeks ); $i = 0;
		foreach ( $weeks as $k => $fs ) {
			if ( ++$i <= self::KEEP ) { continue; }
			foreach ( $fs as $f ) { @unlink( $f ); }
			list( $s, $w ) = array_map( 'intval', explode( '-', $k ) ); $o = get_option( self::OPT . self::key( $w, $s ), null );
			if ( is_array( $o ) && ( $o['state'] ?? '' ) === 'ready' ) { update_option( self::OPT . self::key( $w, $s ), array_merge( $o, array( 'state' => 'removed' ) ), false ); }
			$y = get_option( DBD_RecapYT::OPT . self::key( $w, $s ), null );  /* the YouTube video's files share the folder (SCOPE §110) */
			if ( is_array( $y ) && ( $y['state'] ?? '' ) === 'ready' ) { update_option( DBD_RecapYT::OPT . self::key( $w, $s ), array_merge( $y, array( 'state' => 'removed' ) ), false ); }
		}
		DBD_RecapYT::prune_parts();
	}

	/** The line for the Share pack panel: array( dot, text ). */
	public static function line( $n ) {
		$s = self::state( $n ); $st = (string) ( $s['state'] ?? '' ); $when = function ( $ts ) { return wp_date( 'D g:i A', (int) $ts, new DateTimeZone( DBD_Instagram::TZ ) ); };
		$err = (string) ( $s['err'] ?? '' );
		if ( $st === 'ready' ) {
			$late = (int) ( $s['arrived_at'] ?? 0 ) > self::cutoff( $n );
			return array( $err !== '' ? 'warn' : 'ok', 'Made ' . $when( $s['arrived_at'] ) . ', ' . (int) round( (float) ( $s['dur'] ?? 0 ) ) . ' seconds, ' . number_format( (int) ( $s['bytes'] ?? 0 ) / 1048576, 1 ) . ' MB.'
				. ( $late ? ' It came after Tuesday, so it’s off the schedule: post it with Post now.' : '' ) . ( $err !== '' ? ' ' . ucfirst( $err ) . '.' : '' )
				. ( self::remaking( $n ) ? ' A new one has been rendering since ' . $when( $s['remaking'] ) . '; this one stays until it arrives.' : '' ) );
		}
		if ( $st === 'started' ) { return array( 'warn', 'Rendering since ' . $when( $s['started_at'] ) . '. It takes about 10 minutes.' ); }
		if ( $st === 'booked' ) { return array( '', 'The render starts ' . $when( $s['at'] ) . ', when the weekly post goes out.' ); }
		if ( $st === 'retrying' ) { return array( 'warn', 'GitHub didn’t start the render; trying again. ' . ucfirst( $err ) . '.' ); }
		if ( $st === 'failed' ) { return array( 'bad', ucfirst( $err !== '' ? $err : 'the render failed' ) . '.' ); }
		if ( $st === 'missed' ) { return array( 'bad', 'No video arrived by the end of Tuesday, so none posted.' . ( $err !== '' ? ' ' . ucfirst( $err ) . '.' : '' ) ); }
		if ( $st === 'removed' ) { return array( '', 'The video was removed to save space (the site keeps the last ' . self::KEEP . ' weeks).' ); }
		return array( '', 'No video for ' . DBD_Router::week_label( $n ) . ' yet.' );
	}

	/* ------------------------------------------------------------------ the script */

	public static function nick( $t ) { return (string) ( DBD_Data::team( (string) $t )['nick'] ?? $t ); }
	public static function poss( $t ) { return self::nick( $t ) . '’'; }  /* every NFL nickname is plural */
	public static function tags( $g ) { $o = array(); foreach ( (array) ( $g['tags'] ?? array() ) as $t ) { $o[ $t[0] ] = $t[1]; } return $o; }
	public static function winner( $g ) { $a = (int) ( $g['a'] ?? 0 ); $h = (int) ( $g['h'] ?? 0 ); return $a > $h ? $g['away'] : ( $h > $a ? $g['home'] : '' ); }
	public static function wl( $g ) {
		$w = self::winner( $g ); $a = (int) ( $g['a'] ?? 0 ); $h = (int) ( $g['h'] ?? 0 );
		if ( $w === '' ) { return array( $g['away'], $g['home'], $a, $h ); }
		return $w === $g['away'] ? array( $g['away'], $g['home'], $a, $h ) : array( $g['home'], $g['away'], $h, $a );
	}
	public static function word( $n ) { $w = array( 'no', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten' ); return $w[ (int) $n ] ?? (string) (int) $n; }
	public static function and_list( $a ) { $a = array_values( $a ); $c = count( $a ); return $c < 2 ? implode( '', $a ) : ( $c === 2 ? $a[0] . ' and ' . $a[1] : implode( ', ', array_slice( $a, 0, -1 ) ) . ', and ' . $a[ $c - 1 ] ); }
	private static function logo( $t ) { if ( ! DBD_Data::logos() ) { return ''; } $u = (string) ( DBD_Data::team( (string) $t )['logo'] ?? '' ); return preg_match( '#^https://[^"\'<>\s]+$#', $u ) ? $u : ''; }

	/** EPA as it's read aloud and as it's shown: array( 'plus point two nine', '+0.29' ). */
	public static function epa_say( $v ) {
		$v = round( (float) $v, 2 ); $s = number_format( abs( $v ), 2, '.', '' ); list( $i, $d ) = explode( '.', $s ); $dig = array( 'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine' );
		$say = ( $v < 0 ? 'minus ' : 'plus ' ) . ( (int) $i ? self::word( (int) $i ) . ' ' : '' ) . 'point ' . $dig[ (int) $d[0] ] . ' ' . $dig[ (int) $d[1] ];
		return array( $say, ( $v < 0 ? '−' : '+' ) . $s );
	}
	/** A game clock ('Q4 0:16') read aloud and shown: array( 'with 16 seconds left in the fourth quarter', 'fourth quarter, 0:16 left' ). */
	public static function clock_say( $c ) {
		if ( ! preg_match( '/^(Q(\d)|OT)\s*(\d{1,2}):(\d{2})/', (string) $c, $m ) ) { return array( '', '' ); }
		$q = $m[1] === 'OT' || (int) ( $m[2] ?? 0 ) >= 5 ? 'overtime' : array( 1 => 'the first quarter', 2 => 'the second quarter', 3 => 'the third quarter', 4 => 'the fourth quarter' )[ (int) $m[2] ];
		$mi = (int) $m[3]; $se = (int) $m[4];
		$left = $mi ? $mi . ( $mi === 1 ? ' minute' : ' minutes' ) . ( $se ? ' and ' . $se . ( $se === 1 ? ' second' : ' seconds' ) : '' ) : $se . ( $se === 1 ? ' second' : ' seconds' );
		return array( 'with ' . $left . ' left in ' . $q, preg_replace( '/^the /', '', $q ) . ', ' . $mi . ':' . $m[4] . ' left' );
	}
	public static function pct_say( $v ) { $p = DBD_Data::pct( $v ); return $p < 1 ? array( 'below one percent', 'under 1%' ) : array( $p . ' percent', $p . '%' ); }

	/** A win-probability line for team $t, from the game's spark (the winner's chance): ending at 100 or 0 for a decided game. */
	public static function line_for( $g, $t ) {
		$sp = array_map( 'intval', (array) ( $g['spark'] ?? array() ) ); $w = self::winner( $g ); if ( count( $sp ) < 2 ) { return array(); }
		if ( $w !== '' && end( $sp ) < 1000 ) { $sp[] = 1000; }
		return $w !== '' && $w !== $t ? array_map( function ( $v ) { return 1000 - $v; }, $sp ) : $sp;
	}

	/** The post's story game: the biggest upset, else the biggest comeback, else the wildest game (two or more lead changes), else null. */
	public static function lede( $games ) {
		$won = array_values( array_filter( (array) $games, function ( $g ) { return self::winner( $g ) !== ''; } ) );
		$ups = array_values( array_filter( $won, function ( $g ) { return isset( self::tags( $g )['upset'], $g['pre_w'] ); } ) ); usort( $ups, function ( $x, $y ) { return $x['pre_w'] <=> $y['pre_w']; } );
		$cbs = array_values( array_filter( $won, function ( $g ) { return isset( self::tags( $g )['comeback'], $g['low'] ); } ) ); usort( $cbs, function ( $x, $y ) { return $x['low'] <=> $y['low']; } );
		$wild = $won; usort( $wild, function ( $x, $y ) { return array( $y['lc'] ?? 0, $y['drama'] ?? 0 ) <=> array( $x['lc'] ?? 0, $x['drama'] ?? 0 ); } );
		$up = $ups[0] ?? null; $cb = $cbs[0] ?? null; $wd = $wild[0] ?? null;
		return $up ?: ( $cb ?: ( $wd && ( $wd['lc'] ?? 0 ) >= 2 ? $wd : null ) );
	}
	/** A decided game's kind of result and how it's said: array( kind, 'the Bears came back to beat the Lions, 39 to 35', 'the Bears' ). */
	public static function result( $g ) {
		list( $w, $l, $ws, $ls ) = self::wl( $g ); $tg = self::tags( $g ); $W2 = 'the ' . self::nick( $w ); $L2 = 'the ' . self::nick( $l ); $sc2 = ', ' . $ws . ' to ' . $ls;
		if ( isset( $tg['comeback'] ) ) { $c = array( 'comeback', $W2 . ' came back to beat ' . $L2 . $sc2 ); }
		elseif ( isset( $tg['upset'] ) ) { $c = array( 'upset', $W2 . ' upset ' . $L2 . $sc2 ); }
		elseif ( ! empty( $g['ot'] ) ) { $c = array( 'ot', $W2 . ' beat ' . $L2 . ' in overtime' . $sc2 ); }
		elseif ( $ws + $ls >= 70 ) { $c = array( 'high', $W2 . ' outlasted ' . $L2 . $sc2 ); }
		elseif ( $ls <= 7 ) { $c = array( 'held', $W2 . ' held ' . $L2 . ' to ' . self::word( $ls ) . ( $ls === 1 ? ' point' : ' points' ) ); }
		elseif ( $ws - $ls <= 3 ) { $c = array( 'close', $W2 . ' edged ' . $L2 . $sc2 ); }
		elseif ( $ws - $ls >= 24 ) { $c = array( 'rout', $W2 . ' routed ' . $L2 . $sc2 ); }
		else { $c = array( 'plain', $W2 . ' beat ' . $L2 . $sc2 ); }
		return array( $c[0], $c[1], $W2 );
	}

	/**
	 * Week $n's narration and scene data, or null when the week isn't complete. Each scene: k, lines (array( said, shown ) per sentence) and its
	 * data, with cue phrases (text in what's said) that time what appears. $W and $next are for the harness.
	 */
	public static function script( $n, $W = null, $next = null ) {
		$n = (int) $n; $W = $W ?: DBD_Week::file( $n ); if ( ! $W || empty( $W['complete'] ) || empty( $W['games'] ) ) { return null; }
		$lab = DBD_Router::week_label( $n ); $games = (array) $W['games']; $sc = array(); $teams = array();
		$won = array_values( array_filter( $games, function ( $g ) { return self::winner( $g ) !== ''; } ) );
		$ups = array_values( array_filter( $won, function ( $g ) { return isset( self::tags( $g )['upset'], $g['pre_w'] ); } ) ); usort( $ups, function ( $x, $y ) { return $x['pre_w'] <=> $y['pre_w']; } );
		$cbs = array_values( array_filter( $won, function ( $g ) { return isset( self::tags( $g )['comeback'], $g['low'] ); } ) ); usort( $cbs, function ( $x, $y ) { return $x['low'] <=> $y['low']; } );
		$ots = array_values( array_filter( $games, function ( $g ) { return ! empty( $g['ot'] ); } ) );
		$wild = $won; usort( $wild, function ( $x, $y ) { return array( $y['lc'] ?? 0, $y['drama'] ?? 0 ) <=> array( $x['lc'] ?? 0, $x['drama'] ?? 0 ); } );
		$up = $ups[0] ?? null; $cb = $cbs[0] ?? null; $wd = $wild[0] ?? null;

		/* 1. the open: the counts, as the post opens */
		$nu = count( $ups ); $nc = count( $cbs ); $no = count( $ots );
		$parts = array( array( $nu ? self::word( $nu ) : 'no', $nu === 1 ? ' upset' : ' upsets' ), array( $nc ? self::word( $nc ) : 'no', $nc === 1 ? ' comeback' : ' comebacks' ),
			array( $no ? self::word( $no ) : 'no', $no === 1 ? ' game that went to overtime' : ( $no ? ' games that went to overtime' : ' overtime games' ) ) );
		$parts[0][0] = ucfirst( $parts[0][0] ); $said = self::and_list( array_map( 'implode', $parts ) ) . '.';
		$sc[] = array( 'k' => 'open', 'label' => $lab, 'lines' => array( array( $lab . ' in review.', $lab . ' in review.' ), array( $said, $said ) ),
			'rows' => array( array( 'n' => $nu, 'w' => $nu === 1 ? 'Upset' : 'Upsets', 'cue' => $parts[0][0] . $parts[0][1] ), array( 'n' => $nc, 'w' => $nc === 1 ? 'Comeback' : 'Comebacks', 'cue' => $parts[1][0] . $parts[1][1] ),
				array( 'n' => $no, 'w' => 'Overtime', 'cue' => $parts[2][0] . $parts[2][1] ) ) );

		/* 2. the lede: the post's story game (the biggest upset, else the biggest comeback, else the wildest game) */
		$lede = self::lede( $games );
		if ( $lede ) {
			list( $w, $l, $ws, $ls ) = self::wl( $lede ); $ot = ! empty( $lede['ot'] ); $sp = self::line_for( $lede, $w );
			$lines = array(); $notes = array(); $go = '';
			$low_i = $sp ? array_search( min( $sp ), $sp, true ) : 0; list( $lsay, $lshow ) = self::pct_say( $lede['low'] ?? 0 );
			$end = $ot ? ' in overtime' : '';
			if ( $lede === $up ) {
				list( $psay, $pshow ) = self::pct_say( $lede['pre_w'] ); $c = isset( self::tags( $lede )['comeback'] );
				$lines[] = array( 'The ' . self::nick( $w ) . ' were ' . $psay . ' to win at kickoff against the ' . self::nick( $l ) . '.', 'The ' . self::nick( $w ) . ' were ' . $pshow . ' to win at kickoff against the ' . self::nick( $l ) . '.' );
				$notes[] = array( 'i' => 0, 'txt' => ucfirst( $pshow ) . ' at kickoff', 'side' => 'above', 'cue' => 'at kickoff' );
				if ( $c ) { $lines[] = array( 'During the game, their chance fell ' . ( strpos( $lsay, 'below' ) === 0 ? '' : 'to ' ) . $lsay . '.', 'During the game, their chance fell ' . ( strpos( $lshow, 'under' ) === 0 ? '' : 'to ' ) . $lshow . '.' ); $go = 'During the game'; $notes[] = array( 'i' => $low_i, 'txt' => ucfirst( $lshow ), 'side' => 'below', 'cue' => 'fell' ); }
				$x = ( $c ? 'They still won' : 'They won' ) . $end . ', ' . $ws . ' to ' . $ls . '.'; $lines[] = array( $x, $x ); $notes[] = array( 'i' => -1, 'txt' => $ot ? 'Won in overtime' : 'Won', 'side' => 'above', 'cue' => $c ? 'They still won' : 'They won' );
			} elseif ( $lede === $cb ) {
				$lines[] = array( 'The ' . self::nick( $w ) . '’ chance fell ' . ( strpos( $lsay, 'below' ) === 0 ? '' : 'to ' ) . $lsay . ' against the ' . self::nick( $l ) . '.', 'The ' . self::nick( $w ) . '’ chance fell ' . ( strpos( $lshow, 'under' ) === 0 ? '' : 'to ' ) . $lshow . ' against the ' . self::nick( $l ) . '.' );
				$notes[] = array( 'i' => $low_i, 'txt' => ucfirst( $lshow ), 'side' => 'below', 'cue' => 'fell' );
				$x = 'They came back to win' . $end . ', ' . $ws . ' to ' . $ls . '.'; $lines[] = array( $x, $x ); $notes[] = array( 'i' => -1, 'txt' => $ot ? 'Won in overtime' : 'Won', 'side' => 'above', 'cue' => 'They came back' );
			} else {
				$x = 'The ' . self::nick( $w ) . ' and the ' . self::nick( $l ) . ' traded the lead ' . (int) $lede['lc'] . ' times.'; $lines[] = array( $x, $x );
				$x = 'The ' . self::nick( $w ) . ' won' . $end . ', ' . $ws . ' to ' . $ls . '.'; $lines[] = array( $x, $x ); $notes[] = array( 'i' => -1, 'txt' => $ot ? 'Won in overtime' : 'Won', 'side' => 'above', 'cue' => self::nick( $w ) . ' won' );
			}
			if ( count( $sp ) >= 2 ) {
				$sc[] = array( 'k' => 'lede', 'lines' => $lines, 'title' => self::nick( $w ) . ' ' . $ws . ', ' . self::nick( $l ) . ' ' . $ls, 'sub' => 'The ' . self::poss( $w ) . ' chance to win, play by play',
					'away' => $lede['away'], 'home' => $lede['home'], 'as' => (int) $lede['a'], 'hs' => (int) $lede['h'], 'win' => $w, 'ot' => $ot, 'spark' => $sp, 'notes' => $notes, 'go' => $go );
				$teams[] = $w; $teams[] = $l;
			}
		}

		/* 3. around the league: every score, the three most notable others named */
		$sw = $W['swings'][0] ?? null; $skip = array_filter( array( $lede['id'] ?? '', $sw['g'] ?? '' ) );
		$byd = $games; usort( $byd, function ( $x, $y ) { return ( $y['drama'] ?? 0 ) <=> ( $x['drama'] ?? 0 ); } );
		/* each game's kind of result; the three named are the most dramatic of three different kinds, so the sentence doesn't repeat itself */
		$cand = array();
		foreach ( $byd as $g ) {
			if ( in_array( $g['id'], $skip, true ) || self::winner( $g ) === '' ) { continue; }
			$cand[ $g['id'] ] = self::result( $g );
		}
		$named = array(); $used = array();
		foreach ( $cand as $id => $c ) { if ( count( $named ) < 3 && $c[0] !== 'plain' && ! isset( $used[ $c[0] ] ) ) { $named[ $id ] = array( $c[1], $c[2] ); $used[ $c[0] ] = 1; } }
		foreach ( $cand as $id => $c ) { if ( count( $named ) < 3 && ! isset( $named[ $id ] ) && $c[0] !== 'plain' ) { $named[ $id ] = array( $c[1], $c[2] ); } }
		foreach ( $cand as $id => $c ) { if ( count( $named ) < 3 && ! isset( $named[ $id ] ) ) { $named[ $id ] = array( $c[1], $c[2] ); } }
		$named = array_intersect_key( $named, array_flip( array_map( function ( $g ) { return $g['id']; }, $byd ) ) );  /* said in the table's order */
		uksort( $named, function ( $x, $y ) use ( $byd ) { $o = array_flip( array_map( function ( $g ) { return $g['id']; }, $byd ) ); return $o[ $x ] <=> $o[ $y ]; } );
		if ( count( $games ) >= 2 && $named ) {
			$rows = array();
			foreach ( $byd as $g ) {
				list( $w, $l, $ws, $ls ) = self::wl( $g ); $tg = self::tags( $g ); $tie = self::winner( $g ) === '';
				$note = $tie ? 'Tie' : implode( ' · ', array_filter( array( $tg['upset'] ?? '', $tg['comeback'] ?? '', isset( $tg['ot'] ) || ! empty( $g['ot'] ) ? 'Overtime' : '' ) ) );
				if ( $note === '' && isset( $tg['wire'] ) ) { $note = 'Led all the way'; }
				$rows[] = array( 'w' => self::nick( $w ), 'l' => self::nick( $l ), 'ws' => $ws, 'ls' => $ls, 'note' => $note, 'hi' => isset( $named[ $g['id'] ] ) ? $named[ $g['id'] ][1] : '' );
			}
			$x = 'Around the league, ' . self::and_list( array_map( function ( $d ) { return $d[0]; }, $named ) ) . '.';
			$sc[] = array( 'k' => 'scores', 'lines' => array( array( $x, $x ) ), 'title' => 'The scores', 'rows' => $rows );
		}

		/* 4. the biggest swing */
		$gid = array(); foreach ( $games as $g ) { $gid[ $g['id'] ] = $g; }
		if ( $sw && isset( $gid[ $sw['g'] ] ) ) {
			$g = $gid[ $sw['g'] ]; $t = (string) $sw['t']; $o = $t === $g['away'] ? $g['home'] : $g['away']; $gw = self::winner( $g ); $ot = ! empty( $g['ot'] );
			$tsc = $t === $g['away'] ? (int) $g['a'] : (int) $g['h']; $osc = $t === $g['away'] ? (int) $g['h'] : (int) $g['a'];
			list( $csay, $cshow ) = self::clock_say( $sw['c'] ?? '' ); $v = (int) round( abs( (float) $sw['v'] ) ); $sp = self::line_for( $g, $t );
			$x1 = 'The biggest swing came in the ' . self::poss( $t ) . ' game against the ' . self::nick( $o ) . ( $csay !== '' ? ', ' . $csay : '' ) . '.';
			$res = $gw === '' ? ', and the game ended in a tie.' : ( $gw === $t ? ', and they won' . ( $ot ? ' in overtime' : '' ) . ', ' . $tsc . ' to ' . $osc . '.' : ', but they lost' . ( $ot ? ' in overtime' : '' ) . ', ' . $tsc . ' to ' . $osc . '.' );
			$x2 = 'Their chance of winning ' . ( (float) $sw['v'] >= 0 ? 'jumped ' : 'dropped ' ) . $v . ' points' . $res;
			$j = 0; $b = -INF; $dir = (float) $sw['v'] >= 0 ? 1 : -1; $last = count( $sp ) - ( $gw !== '' ? 2 : 1 );
			for ( $i = 0; $i < $last; $i++ ) { $d = ( $sp[ $i + 1 ] - $sp[ $i ] ) * $dir; if ( $d > $b ) { $b = $d; $j = $i; } }
			if ( count( $sp ) >= 2 ) {
				$sc[] = array( 'k' => 'swing', 'lines' => array( array( $x1, $x1 ), array( $x2, $x2 ) ), 'title' => 'The swing',
					'sub' => self::nick( $t ) . ' vs ' . self::nick( $o ) . ( $cshow !== '' ? ' · ' . $cshow : '' ) . ' · the ' . self::poss( $t ) . ' chance to win',
					't' => $t, 'o' => $o, 'ts' => $tsc, 'os' => $osc, 'ot' => $ot, 'won' => $gw === $t, 'spark' => $sp, 'j' => $j,
					'notes' => array( array( 'i' => $j + 1, 'txt' => 'Biggest swing · ' . ( $dir > 0 ? '+' : '−' ) . $v, 'side' => $dir > 0 ? 'above' : 'below', 'cue' => $dir > 0 ? 'jumped' : 'dropped' ),
						array( 'i' => -1, 'txt' => $gw === '' ? 'Tie' : ( $gw === $t ? ( $ot ? 'Won in overtime' : 'Won' ) : 'Lost' ), 'side' => $gw === $t ? 'below' : 'above', 'cue' => $gw === '' ? 'tie' : ( $gw === $t ? 'they won' : 'they lost' ) ) ),
					'go' => $dir > 0 ? 'jumped' : 'dropped' );
				$teams[] = $t;
			}
		}

		/* 5. the best offense and the best defense, against their usual */
		$tm = array_values( array_filter( (array) ( $W['teams'] ?? array() ), function ( $x ) { return isset( $x['epa'], $x['depa'], $x['t'] ); } ) );
		if ( $tm ) {
			$bo = $tm[0]; $bd = $tm[0]; foreach ( $tm as $x ) { if ( $x['epa'] > $bo['epa'] ) { $bo = $x; } if ( $x['depa'] < $bd['depa'] ) { $bd = $x; } }
			$game = function ( $x ) { $pf = (int) $x['pf']; $pa = (int) $x['pa']; return $pf >= $pa ? self::nick( $x['t'] ) . ' ' . $pf . ', ' . self::nick( $x['o'] ) . ' ' . $pa : self::nick( $x['o'] ) . ' ' . $pa . ', ' . self::nick( $x['t'] ) . ' ' . $pf; };
			list( $os, $oh ) = self::epa_say( $bo['epa'] ); list( $ds, $dh ) = self::epa_say( $bd['depa'] );
			$sc[] = array( 'k' => 'units', 'lines' => array(
					array( 'The ' . self::nick( $bo['t'] ) . ' had the best offense of the week, ' . $os . ' expected points a play against the ' . self::nick( $bo['o'] ) . '.', 'The ' . self::nick( $bo['t'] ) . ' had the best offense of the week, ' . $oh . ' expected points a play against the ' . self::nick( $bo['o'] ) . '.' ),
					array( 'The ' . self::nick( $bd['t'] ) . ' had the best defense, holding the ' . self::nick( $bd['o'] ) . ' to ' . $ds . '.', 'The ' . self::nick( $bd['t'] ) . ' had the best defense, holding the ' . self::nick( $bd['o'] ) . ' to ' . $dh . '.' ) ),
				'items' => array( array( 't' => $bo['t'], 'label' => 'Best offense', 'game' => $game( $bo ), 'v' => round( (float) $bo['epa'], 2 ), 'u' => isset( $bo['usual'] ) ? round( (float) $bo['usual'], 2 ) : null, 'unit' => 'EPA a play', 'cue' => 'best offense' ),
					array( 't' => $bd['t'], 'label' => 'Best defense', 'game' => $game( $bd ), 'v' => round( (float) $bd['depa'], 2 ), 'u' => isset( $bd['dusual'] ) ? round( (float) $bd['dusual'], 2 ) : null, 'unit' => 'EPA a play allowed, lower is better', 'cue' => 'best defense' ) ) );
			$teams[] = $bo['t']; $teams[] = $bd['t'];
		}

		/* 6. the players of the week: the top quarterback, back, receiver and tight end by EPA */
		$pos = array( 'QB' => 'quarterback', 'RB' => 'running back', 'WR' => 'receiver', 'TE' => 'tight end' ); $pl = array();
		foreach ( $pos as $k => $nm ) { $p = $W['players'][ $k ][0] ?? null; if ( $p && ! empty( $p['n'] ) ) { $pl[ $k ] = $p; } }
		if ( $pl ) {
			$lines = array( array( 'Players of the week, by expected points added.', 'Players of the week, by expected points added.' ) ); $items = array(); $i = 0;
			foreach ( $pl as $k => $p ) {
				$e = round( (float) $p['e'], 1 ); $sgn = $e < 0 ? '−' : '+'; $lead = ( ++$i === count( $pl ) && $i > 1 ? 'And at ' : 'At ' ) . $pos[ $k ] . ', ';
				$lines[] = array( $lead . $p['n'] . ', ' . ( $e < 0 ? 'minus ' : 'plus ' ) . number_format( abs( $e ), 1 ) . '.', $lead . $p['n'] . ', ' . $sgn . number_format( abs( $e ), 1 ) . '.' );
				$ph = DBD_Data::headshots() && preg_match( '#^https://[^"\'<>\s]+$#', (string) ( $p['ph'] ?? '' ) ) ? str_replace( 'f_auto,q_auto/', 'f_auto,q_auto,w_400,h_400,c_fill,g_face/', (string) $p['ph'] ) : '';
				$items[] = array( 'n' => (string) $p['n'], 'ph' => $ph, 'pos' => $k, 'tm' => self::nick( $p['t'] ), 'op' => self::nick( $p['o'] ?? '' ), 'e' => $e, 'x' => (string) ( $p['x'] ?? '' ), 'cue' => (string) $p['n'] );
			}
			$sc[] = array( 'k' => 'players', 'lines' => $lines, 'title' => 'Players of the week', 'sub' => 'Expected points added', 'items' => $items );
		}

		/* 7. the Power Rankings: the top 10, rank by week */
		$B = class_exists( 'DBD_Power' ) && $n <= DBD_Pack::LAST_WEEK ? DBD_Power::board( $n ) : array();
		if ( count( $B ) >= 32 ) {
			$weeks = array(); $at = array(); for ( $w = 1; $w <= $n; $w++ ) { $bw = DBD_Power::board( $w ); if ( $bw ) { $weeks[] = $w; foreach ( $bw as $x ) { $at[ $x['t'] ][ $w ] = (int) $x['rank']; } } }
			if ( count( $weeks ) >= 2 ) {
				$one = $B[0]; $m = $one['move']; $rec = (int) $one['w'] . ' and ' . (int) $one['l'] . ( (int) $one['ties'] ? ' and ' . (int) $one['ties'] . ( (int) $one['ties'] === 1 ? ' tie' : ' ties' ) : '' );
				$verb = $m === 0 ? 'stay first' : ( $m > 0 ? 'move up to first' : 'are first' );
				$x = 'In the Down by Down Power Rankings, the ' . self::nick( $one['t'] ) . ' ' . $verb . ' at ' . $rec . ', ahead of the ' . self::nick( $B[1]['t'] ) . ' and the ' . self::nick( $B[2]['t'] ) . '.';
				$y = 'In the Down by Down Power Rankings, the ' . self::nick( $one['t'] ) . ' ' . $verb . ' at ' . DBD_Power::rec( $one ) . ', ahead of the ' . self::nick( $B[1]['t'] ) . ' and the ' . self::nick( $B[2]['t'] ) . '.';
				$top = array(); foreach ( array_slice( $B, 0, 10 ) as $x2 ) { $r = array(); foreach ( $weeks as $w ) { $r[] = $at[ $x2['t'] ][ $w ] ?? null; } $top[] = array( 't' => $x2['t'], 'r' => $r ); }
				$sc[] = array( 'k' => 'power', 'lines' => array( array( $x, $y ) ), 'title' => 'Power Rankings', 'sub' => $lab . '’s top 10, rank by week', 'weeks' => $weeks, 'teams' => $top );
				$teams[] = $one['t'];
			}
		}

		/* 8. next up: next week's game of the week (the post's pick), then the end card */
		$gotw = $next;
		if ( $gotw === null ) {
			$best = null;
			foreach ( DBD_Data::week_games( $n + 1 ) as $g ) { if ( DBD_Router::is_final( $g ) ) { continue; } $b = DBD_Takeaways::best_edge( $g['away'], $g['home'] ); if ( ! $best || $b['s'] > $best['s'] ) { $gotw = $g; $best = $b; } }
		}
		$end = 'Every play from ' . $lab . ' is at down by down dot com.'; $endw = 'Every play from ' . $lab . ' is at downbydown.com.';
		$nx = array( 'k' => 'next', 'lines' => array(), 'cue' => 'Every play' );
		if ( $gotw ) {
			$k = DBD_Data::kickoff( $gotw ); $hr = (int) substr( (string) ( $gotw['time'] ?? '13:00' ), 0, 2 ); $day = (string) ( $gotw['day'] ?? '' );
			$on = $day !== '' ? ' on ' . $day . ( $hr >= 19 ? ' night' : '' ) : '';
			$x = 'Next up, the ' . self::nick( $gotw['away'] ) . ' at the ' . self::nick( $gotw['home'] ) . $on . '.';
			$nx['lines'][] = array( $x, $x );
			$nx += array( 'away' => $gotw['away'], 'home' => $gotw['home'], 'an' => self::nick( $gotw['away'] ), 'hn' => self::nick( $gotw['home'] ), 'when' => trim( $day . ( ! empty( $k['et'] ) ? ' · ' . $k['et'] : '' ), ' ·' ) );
		}
		$nx['lines'][] = array( $end, $endw ); $sc[] = $nx;

		/* the logos the scenes draw, read from the data rather than the page */
		$lg = array(); foreach ( $games as $g ) { foreach ( array( $g['away'], $g['home'] ) as $t ) { $lg[ $t ] = self::logo( $t ); } }
		foreach ( array( $gotw['away'] ?? '', $gotw['home'] ?? '' ) as $t ) { if ( $t !== '' ) { $lg[ $t ] = self::logo( $t ); } }
		foreach ( $sc as $s ) { if ( $s['k'] === 'power' ) { foreach ( $s['teams'] as $x ) { $lg[ $x['t'] ] = self::logo( $x['t'] ); } } }
		$p = DBD_Post::post_for( $n ); $title = $p ? (string) $p->post_title : $lab . ' in review';
		return array( 'season' => (int) DBD_Data::season(), 'week' => $n, 'label' => $lab, 'title' => $title, 'header' => $lab . ' in review', 'logos' => $lg,
			'teams' => array_values( array_unique( array_filter( $teams ) ) ), 'voice' => 'dominic_32', 'scenes' => $sc );
	}
}
