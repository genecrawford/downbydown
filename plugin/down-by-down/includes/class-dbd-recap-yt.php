<?php
/**
 * The week in review for YouTube (2.68.0, SCOPE §110): a widescreen (1920 x 1080), narrated recap of about five minutes, made by the same
 * GitHub Action as the week in 90 seconds (DBD_Recap) with kind=yt, and uploaded to YouTube by hand from the Share pack tab.
 *
 *   - script() starts from the short's script (the open, the players of the week, the Power Rankings and next up) and adds the long parts:
 *     the five games whose win chances moved the most (the post's lede game first), each with its win-chance line and up to three deciding
 *     plays drawn on the field, then every other game on one screen. Every number is the data's.
 *   - The deciding plays are the win-chance record's biggest plays (wp/w{N}.json 'top') that moved the winner's chance up: kneels and
 *     wiped-out plays left out, the three biggest, in game order. Each is matched to its row in the offense's plays file for the down, the
 *     distance, the spot and the gain; a field goal is read from its play line; anything else is shown without a field.
 *   - The render starts when the weekly post goes out (Tuesday 8:00 AM Eastern), five minutes after the short's. The Action sends the MP4 in
 *     4 MB parts (/recap/yt/part), then the thumbnail, the captions and the chapter times (/recap/yt/video), which joins the parts. Every call
 *     carries the sync token. Nothing posts by itself: the Share pack panel has the downloads and the title and description to copy.
 *   - Files live with the short's in uploads/dbd-recap and are pruned with them (the newest DBD_Recap::KEEP weeks).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class DBD_RecapYT {

	const OPT        = 'dbd_recap_yt_';     /* + '2026-w12': array( state, at, started_at, tries, err, arrived_at, file, thumb, srt, dur, bytes, chapters ) */
	const HOOK_START = 'dbd_recap_yt_start'; /* args: week */
	const KIND       = 'yt';
	const SLOT       = 'youtube';
	const NAME       = 'The week in review on YouTube';
	const PART       = 4194304;             /* the Action's upload part, bytes */
	const MAX_PARTS  = 64;                  /* 256 MB at most */
	const FEATURE    = 5;                   /* games in depth */
	const PLAYS      = 3;                   /* deciding plays a game, at most */

	public static function init() {
		add_action( 'dbd_synced', array( __CLASS__, 'note' ) );
		add_action( self::HOOK_START, array( __CLASS__, 'start' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
		add_action( 'admin_post_dbd_recap_yt_make', array( __CLASS__, 'make_action' ) );
	}
	public static function unschedule() { wp_clear_scheduled_hook( self::HOOK_START ); }

	/* ------------------------------------------------------------------ the record and the files */

	public static function state( $n ) { $s = get_option( self::OPT . DBD_Recap::key( $n ), null ); return is_array( $s ) ? $s : array(); }
	private static function set( $n, $f ) { update_option( self::OPT . DBD_Recap::key( $n ), array_merge( self::state( $n ), $f ), false ); }
	public static function ready( $n ) { $s = self::state( $n ); return ( $s['state'] ?? '' ) === 'ready' && ! empty( $s['file'] ) && is_readable( DBD_Recap::path( $s['file'] ) ); }
	public static function remaking( $n ) { $r = (int) ( self::state( $n )['remaking'] ?? 0 ); return $r && time() - $r < 2700; }
	/** Where the Action's parts wait to be joined. */
	public static function parts_dir() { return DBD_Recap::dir()[0] . '/parts'; }

	/** The YouTube title: the weekly post's title (YouTube allows 100 characters). */
	public static function title( $n ) {
		$p = DBD_Post::post_for( $n ); $t = $p ? (string) $p->post_title : DBD_Router::week_label( $n ) . ' in review';
		return mb_strlen( $t ) > 100 ? rtrim( mb_substr( $t, 0, 99 ) ) . '…' : $t;
	}
	public static function mmss( $s ) { $s = (int) floor( max( 0, (float) $s ) ); return intdiv( $s, 60 ) . ':' . sprintf( '%02d', $s % 60 ); }
	/** The YouTube description: the week's link, then the chapters (the first at 0:00, as YouTube wants). */
	public static function description( $n ) {
		$s = self::state( $n ); $link = DBD_Post::url_for( $n ); if ( $link === '' ) { $link = DBD_Router::url( array( 'view' => 'week', 'week' => (int) $n ) ); }
		$o = 'Every play from ' . DBD_Router::week_label( $n ) . ': ' . $link . "\n";
		$ch = (array) ( $s['chapters'] ?? array() );
		if ( count( $ch ) >= 3 ) { $o .= "\n"; foreach ( $ch as $i => $c ) { $o .= self::mmss( $i ? $c[1] : 0 ) . ' ' . $c[0] . "\n"; } }
		return $o . "\nWin chances, expected points and Power Rankings from Down by Down, made from nflverse play-by-play data.";
	}

	/** The panel's item, or null until the video is here. */
	public static function item( $n ) {
		if ( ! self::ready( $n ) ) { return null; }
		$s = self::state( $n );
		return array( 'k' => self::SLOT, 'h' => self::NAME, 'video' => DBD_Recap::url( (string) $s['file'] ), 'thumb' => DBD_Recap::url( (string) ( $s['thumb'] ?? '' ) ),
			'srt' => DBD_Recap::url( (string) ( $s['srt'] ?? '' ) ), 'title' => self::title( $n ), 'desc' => self::description( $n ), 'dur' => (float) ( $s['dur'] ?? 0 ) );
	}

	/** The panel's line: array( dot, text ). */
	public static function line( $n ) {
		$s = self::state( $n ); $st = (string) ( $s['state'] ?? '' ); $err = (string) ( $s['err'] ?? '' );
		$when = function ( $ts ) { return wp_date( 'D g:i A', (int) $ts, new DateTimeZone( DBD_Instagram::TZ ) ); };
		if ( $st === 'ready' ) {
			return array( $err !== '' ? 'warn' : 'ok', 'Made ' . $when( $s['arrived_at'] ) . ', ' . self::mmss( $s['dur'] ?? 0 ) . ' long, ' . number_format( (int) ( $s['bytes'] ?? 0 ) / 1048576, 1 ) . ' MB.'
				. ( $err !== '' ? ' ' . ucfirst( $err ) . '.' : '' ) . ( self::remaking( $n ) ? ' A new one has been rendering since ' . $when( $s['remaking'] ) . '; this one stays until it arrives.' : '' ) );
		}
		if ( $st === 'started' ) { return array( 'warn', 'Rendering since ' . $when( $s['started_at'] ) . '. It takes about 20 minutes.' ); }
		if ( $st === 'booked' ) { return array( '', 'The render starts ' . $when( $s['at'] ) . ', when the weekly post goes out.' ); }
		if ( $st === 'retrying' ) { return array( 'warn', 'GitHub didn’t start the render; trying again. ' . ucfirst( $err ) . '.' ); }
		if ( $st === 'failed' ) { return array( 'bad', ucfirst( $err !== '' ? $err : 'the render failed' ) . '.' ); }
		if ( $st === 'removed' ) { return array( '', 'The video was removed to save space (the site keeps the last ' . DBD_Recap::KEEP . ' weeks).' ); }
		return array( '', 'No YouTube video for ' . DBD_Router::week_label( $n ) . ' yet.' );
	}

	/* ------------------------------------------------------------------ starting the render */

	/** After each sync: book the newest week's render for five minutes after the short's. Each week books once. */
	public static function note( $unused = null, $now = null ) {
		if ( DBD_Data::archived() || ! DBD_Build::key() ) { return; }
		$n = DBD_Recap::week_now(); if ( ! $n ) { return; } $now = (int) ( $now ?? time() );
		if ( $now > DBD_Recap::cutoff( $n ) ) { return; }
		$at = max( $now + 60, DBD_Recap::start_time( $n ) + 420 );
		if ( add_option( self::OPT . DBD_Recap::key( $n ), array( 'state' => 'booked', 'at' => $at, 'tries' => 0 ), '', false ) ) {
			wp_schedule_single_event( $at, self::HOOK_START, array( (int) $n ) );
		} elseif ( ( self::state( $n )['state'] ?? '' ) === 'booked' && ! wp_next_scheduled( self::HOOK_START, array( (int) $n ) ) ) {
			wp_schedule_single_event( max( $now + 60, (int) ( self::state( $n )['at'] ?? 0 ) ), self::HOOK_START, array( (int) $n ) );  /* its event went missing */
		}
	}

	/** Start week $n's render: '' or what went wrong. A refused start tries again in 10 minutes, DBD_Recap::TRIES times. $again: Make it again. */
	public static function start( $n, $again = false ) {
		$n = (int) $n; $s = self::state( $n ); $st = (string) ( $s['state'] ?? '' );
		if ( ! $again && $st !== 'booked' && $st !== 'retrying' ) { return ''; }
		list( $repo, $branch ) = DBD_Build::repo() ?: array( '', '' );
		if ( $repo === '' ) { $err = 'the data source isn’t a GitHub address'; }
		elseif ( ! DBD_Build::key() ) { $err = 'there’s no GitHub key (Data tab)'; }
		else {
			list( $code, , , $err ) = DBD_Build::call( 'POST', 'repos/' . $repo . '/actions/workflows/' . DBD_Recap::WORKFLOW . '/dispatches',
				array( 'ref' => $branch, 'inputs' => array( 'week' => (string) $n, 'season' => (string) DBD_Data::season(), 'kind' => self::KIND ) ) );
			if ( $err === '' && $code !== 204 ) { $err = 'GitHub answered ' . $code; }
		}
		if ( $err === '' ) {  /* Make it again keeps the saved video until the new one arrives */
			self::set( $n, $again && self::ready( $n ) ? array( 'remaking' => time(), 'err' => '' ) : array( 'state' => 'started', 'started_at' => time(), 'err' => '', 'tries' => 0 ) ); return '';
		}
		$t = $again ? 0 : (int) ( $s['tries'] ?? 0 ) + 1;
		if ( ! $again && $t < DBD_Recap::TRIES ) { self::set( $n, array( 'state' => 'retrying', 'tries' => $t, 'err' => $err ) ); wp_schedule_single_event( time() + 600, self::HOOK_START, array( $n ) ); return $err; }
		self::set( $n, array( 'state' => $again && in_array( $st, array( 'ready', 'started' ), true ) ? $st : 'failed', 'err' => $err ) );
		if ( ! $again ) {
			wp_mail( DBD_Email::test_to(), 'Down by Down: The YouTube video for ' . DBD_Router::week_label( $n ) . " didn't start", "GitHub wouldn't start the render " . DBD_Recap::TRIES . " times.\n\nThe last error: $err\n\nThe Share pack tab: "
				. admin_url( 'admin.php?page=down-by-down-share&week=' . $n . '#sp-' . self::SLOT ) . "\n" );
		}
		return $err;
	}

	/** Make it again (the Share pack tab). */
	public static function make_action() {
		$n = (int) ( $_POST['week'] ?? 0 ); check_admin_referer( 'dbd_recap_yt_make_' . $n ); if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'No.' ); }
		if ( ! $n || ! DBD_Week::file( $n ) ) { $err = 'That week isn’t here.'; }
		else { if ( ! self::state( $n ) ) { add_option( self::OPT . DBD_Recap::key( $n ), array( 'state' => 'booked', 'at' => time(), 'tries' => 0 ), '', false ); } $err = self::start( $n, true ); }
		$args = array( 'page' => 'down-by-down-share', 'week' => $n ) + ( $err === '' ? array( 'pack' => 'recapgo' ) : array( 'pack' => 'igerror', 'pack_err' => rawurlencode( 'The render didn’t start: ' . $err ) ) );
		$po = $n > DBD_Pack::LAST_WEEK; if ( $po ) { $args['pop'] = 1; unset( $args['week'] ); }
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . '#sp-' . ( $po ? 'po' . $n . '-' : '' ) . self::SLOT ); exit;
	}

	/* ------------------------------------------------------------------ the Action's calls (all POST: see DBD_Recap::rest) */

	public static function rest() {
		$ok = array( 'DBD_Recap', 'allowed' );
		register_rest_route( 'dbd/v1', '/recap/yt', array( 'methods' => 'POST', 'permission_callback' => $ok, 'callback' => function ( $req ) {
			$n = (int) $req->get_param( 'week' ); $sc = $n ? self::script( $n ) : null;
			if ( ! $sc ) { return new WP_Error( 'dbd_recap', 'No script for that week.', array( 'status' => 404 ) ); }
			$r = rest_ensure_response( $sc ); $r->header( 'Cache-Control', 'no-store' ); return $r;
		} ) );
		register_rest_route( 'dbd/v1', '/recap/yt/part', array( 'methods' => 'POST', 'permission_callback' => $ok, 'callback' => function ( $req ) {
			$r = self::part( (string) $req->get_param( 'id' ), (int) $req->get_param( 'i' ), (int) $req->get_param( 'n' ), $req->get_file_params() );
			return $r === '' ? rest_ensure_response( array( 'ok' => true ) ) : new WP_Error( 'dbd_recap', $r, array( 'status' => 400 ) );
		} ) );
		register_rest_route( 'dbd/v1', '/recap/yt/video', array( 'methods' => 'POST', 'permission_callback' => $ok, 'callback' => function ( $req ) {
			$r = self::receive( (int) $req->get_param( 'week' ), (int) $req->get_param( 'season' ), (float) $req->get_param( 'dur' ), (string) $req->get_param( 'id' ),
				(int) $req->get_param( 'n' ), (string) $req->get_param( 'chapters' ), $req->get_file_params() );
			return $r === '' ? rest_ensure_response( array( 'ok' => true, 'state' => self::state( (int) $req->get_param( 'week' ) ) ) ) : new WP_Error( 'dbd_recap', $r, array( 'status' => 400 ) );
		} ) );
		register_rest_route( 'dbd/v1', '/recap/yt/failed', array( 'methods' => 'POST', 'permission_callback' => $ok, 'callback' => function ( $req ) {
			$n = (int) $req->get_param( 'week' ); if ( ! $n || ! self::state( $n ) ) { return new WP_Error( 'dbd_recap', 'No render for that week.', array( 'status' => 404 ) ); }
			$why = substr( sanitize_text_field( (string) $req->get_param( 'why' ) ), 0, 300 );
			if ( ( self::state( $n )['state'] ?? '' ) !== 'ready' ) { self::set( $n, array( 'state' => 'failed', 'err' => 'the render failed' . ( $why !== '' ? ': ' . $why : '' ) ) ); }
			else { self::set( $n, array( 'remaking' => 0, 'err' => 'the new render failed' . ( $why !== '' ? ': ' . $why : '' ) . '; the earlier video stays' ) ); }
			return rest_ensure_response( array( 'ok' => true ) );
		} ) );
	}

	/** One part of the MP4 ($i of $n, from upload $id). '' or what's wrong. */
	public static function part( $id, $i, $n, $files ) {
		if ( ! preg_match( '/^[a-f0-9]{16,40}$/', $id ) || $n < 1 || $n > self::MAX_PARTS || $i < 0 || $i >= $n ) { return 'bad part'; }
		$f = $files['part'] ?? null; if ( ! is_array( $f ) || ( $f['error'] ?? 1 ) !== 0 || ! is_uploaded_file( (string) $f['tmp_name'] ) ) { return 'no part'; }
		if ( (int) $f['size'] > self::PART ) { return 'that part is too big'; }
		$dir = self::parts_dir(); if ( ! wp_mkdir_p( $dir ) ) { return 'the uploads folder can’t be written'; }
		if ( ! @move_uploaded_file( $f['tmp_name'], $dir . '/' . $id . '-' . $i ) ) { return 'the part couldn’t be saved'; }
		return '';
	}

	/** The Action's last call: join upload $id's $parts parts into the MP4, and keep the thumbnail, captions and chapters. '' or what's wrong. */
	public static function receive( $n, $season, $dur, $id, $parts, $chapters, $files ) {
		if ( $n < 1 || $season !== (int) DBD_Data::season() ) { return 'wrong week or season'; }
		if ( ! preg_match( '/^[a-f0-9]{16,40}$/', $id ) || $parts < 1 || $parts > self::MAX_PARTS ) { return 'bad upload'; }
		list( $dir ) = DBD_Recap::dir(); $pd = self::parts_dir(); if ( ! wp_mkdir_p( $dir ) ) { return 'the uploads folder can’t be written'; }
		$base = DBD_Recap::key( $n, $season ) . '-yt-' . gmdate( 'Ymd-His' ); $mp4 = $dir . '/' . $base . '.mp4';
		$clean = function () use ( $pd, $id, $parts ) { for ( $i = 0; $i < $parts; $i++ ) { @unlink( $pd . '/' . $id . '-' . $i ); } };
		$out = @fopen( $mp4, 'wb' ); if ( ! $out ) { $clean(); return 'the video couldn’t be written'; } $total = 0;
		for ( $i = 0; $i < $parts; $i++ ) {
			$pf = $pd . '/' . $id . '-' . $i; $in = @fopen( $pf, 'rb' ); if ( ! $in ) { fclose( $out ); @unlink( $mp4 ); $clean(); return 'part ' . ( $i + 1 ) . ' of ' . $parts . ' is missing'; }
			$want = (int) filesize( $pf ); $put = stream_copy_to_stream( $in, $out ); fclose( $in );
			if ( $put === false || (int) $put !== $want ) { fclose( $out ); @unlink( $mp4 ); $clean(); return 'part ' . ( $i + 1 ) . ' of ' . $parts . ' couldn’t be written (is the disk full?)'; }  /* a short write never replaces the saved video (Greptile, PR #192) */
			$total += $want;
		}
		$shut = fclose( $out ); $clean(); clearstatcache( true, $mp4 );
		if ( ! $shut || (int) @filesize( $mp4 ) !== $total ) { @unlink( $mp4 ); return 'the video couldn’t be written in full (is the disk full?)'; }
		if ( (string) file_get_contents( $mp4, false, null, 4, 4 ) !== 'ftyp' ) { @unlink( $mp4 ); return 'that isn’t an MP4'; }
		@chmod( $mp4, 0644 ); $got = array( 'file' => $base . '.mp4', 'thumb' => '', 'srt' => '' );
		foreach ( array( 'thumb' => '.jpg', 'srt' => '.srt' ) as $k => $ext ) {
			$f = $files[ $k ] ?? null; if ( ! is_array( $f ) || ( $f['error'] ?? 1 ) !== 0 || ! is_uploaded_file( (string) $f['tmp_name'] ) ) { continue; }
			if ( $k === 'thumb' && ( (int) $f['size'] > 4000000 || (string) file_get_contents( $f['tmp_name'], false, null, 0, 2 ) !== "\xFF\xD8" ) ) { continue; }
			if ( $k === 'srt' && ( (int) $f['size'] > 400000 || preg_match( '/[<>]/', str_replace( '-->', '', (string) file_get_contents( $f['tmp_name'] ) ) ) ) ) { continue; }  /* plain text: no markup, but every cue has its --> */
			if ( @move_uploaded_file( $f['tmp_name'], $dir . '/' . $base . $ext ) ) { @chmod( $dir . '/' . $base . $ext, 0644 ); $got[ $k ] = $base . $ext; }
		}
		$ch = array(); foreach ( array_slice( (array) json_decode( $chapters, true ), 0, 40 ) as $c ) {
			if ( is_array( $c ) && isset( $c[0], $c[1] ) && is_numeric( $c[1] ) ) { $t = trim( sanitize_text_field( (string) $c[0] ) ); if ( $t !== '' ) { $ch[] = array( mb_substr( $t, 0, 80 ), round( max( 0, (float) $c[1] ), 1 ) ); } }
		}
		$old = self::state( $n );
		self::set( $n, array( 'state' => 'ready', 'remaking' => 0, 'arrived_at' => time(), 'file' => $got['file'], 'thumb' => $got['thumb'], 'srt' => $got['srt'], 'dur' => round( max( 0, $dur ), 1 ),
			'bytes' => (int) filesize( $mp4 ), 'chapters' => $ch, 'err' => '' ) );
		foreach ( array( 'file', 'thumb', 'srt' ) as $k ) { if ( ! empty( $old[ $k ] ) && $old[ $k ] !== $got[ $k ] ) { @unlink( DBD_Recap::path( $old[ $k ] ) ); } }  /* a video made again replaces the earlier one */
		DBD_Recap::prune();
		return '';
	}

	/** Parts left over from an upload that never finished (older than a day). */
	public static function prune_parts() {
		foreach ( (array) glob( self::parts_dir() . '/*' ) as $f ) { if ( is_file( $f ) && time() - (int) filemtime( $f ) > DAY_IN_SECONDS ) { @unlink( $f ); } }
	}

	/* ------------------------------------------------------------------ the script */

	/** The games in depth: the post's lede first, then the most back-and-forth. Every game in a week of FEATURE + 1 or fewer. */
	public static function featured( $games ) {
		$games = array_values( array_filter( (array) $games, function ( $g ) { return ! empty( $g['id'] ); } ) );
		$lede = DBD_Recap::lede( $games ); $rest = array_values( array_filter( $games, function ( $g ) use ( $lede ) { return ! $lede || $g['id'] !== $lede['id']; } ) );
		usort( $rest, function ( $x, $y ) { return ( $y['drama'] ?? 0 ) <=> ( $x['drama'] ?? 0 ); } );
		$all = $lede ? array_merge( array( $lede ), $rest ) : $rest;
		return count( $all ) <= self::FEATURE + 1 ? $all : array_slice( $all, 0, self::FEATURE );
	}

	/** A play line without its clock, formation and jersey numbers, as the win-chance record writes it. */
	public static function clean( $s ) {
		$s = preg_replace( '/^(\s*\([^)]*\))+\s*/', '', (string) $s );
		$s = preg_replace( '/\b\d{1,2}-(?=[A-Z])/', '', $s );
		$s = preg_replace( '/^([A-Z][a-z]*\.\s?[A-Z][\w\'.-]+ reported in as eligible\.\s*)+/', '', $s );
		$s = preg_replace( '/^(\s*\([^)]*\))+\s*/', '', $s );
		return trim( preg_replace( '/\s*\*\*.*$/s', '', $s ) );
	}
	/** 'D.Smith' read aloud: 'Smith'. */
	private static function last( $abbr ) { return trim( (string) preg_replace( '/^([A-Z][a-z]?\.)+\s?/', '', (string) $abbr ) ); }
	private static function pc( $v ) { $v = (int) $v; return $v < 5 ? array( 'below one percent', 'under 1%' ) : ( $v > 995 ? array( 'over 99 percent', 'over 99%' ) : array( max( 1, min( 99, DBD_Data::pct( $v ) ) ) . ' percent', max( 1, min( 99, DBD_Data::pct( $v ) ) ) . '%' ) ); }

	/** The row of the offense's plays file for a play in the win-chance record: by its play line, else by its clock. */
	private static function row( $gid, $team, $desc, $q, $rem ) {
		$f = DBD_Data::get( 'plays/' . $team . '.json' ); if ( ! $f || empty( $f['keys'] ) || empty( $f['plays'] ) ) { return null; }
		$K = array_flip( (array) $f['keys'] ); if ( ! isset( $K['g'], $K['desc'], $K['q'], $K['t'] ) ) { return null; }
		/* the text and the clock both, else the text, else the clock: two plays of a drive can start with the same words */
		$want = mb_substr( self::clean( $desc ), 0, 48 ); $clk = sprintf( '%02d:%02d', intdiv( $rem, 60 ), $rem % 60 ); $best = null; $rank = 0;
		foreach ( (array) $f['plays'] as $r ) {
			if ( ( $r[ $K['g'] ] ?? '' ) !== $gid ) { continue; }
			$txt = $want !== '' && mb_substr( self::clean( (string) ( $r[ $K['desc'] ] ?? '' ) ), 0, mb_strlen( $want ) ) === $want;
			$at = (int) ( $r[ $K['q'] ] ?? 0 ) === $q && (string) ( $r[ $K['t'] ] ?? '' ) === $clk;
			$k = $txt && $at ? 3 : ( $txt ? 2 : ( $at ? 1 : 0 ) );
			if ( $k > $rank ) { $best = $r; $rank = $k; if ( $k === 3 ) { break; } }
		}
		if ( ! $best ) { return null; } $by_clock = $best;
		$o = array(); foreach ( (array) $f['keys'] as $j => $k ) { $o[ $k ] = $by_clock[ $j ] ?? null; } return $o;
	}

	/** 'with 7 minutes and 2 seconds left in the fourth quarter' as a sentence of its own. */
	private static function there( $csay ) { $c = preg_replace( '/^with /', '', (string) $csay ); return ( preg_match( '/^1 (minute|second)\b/', $c ) ? 'There’s ' : 'There are ' ) . $c . '.'; }

	/** The deciding plays: the record's biggest plays for the winner, kneels and wiped-out plays left out, PLAYS at most, in game order. */
	public static function picks( $wp, $g, $w ) {
		$hw = $w === $g['home']; $out = array();
		foreach ( (array) ( $wp['top'] ?? array() ) as $x ) {
			$i = (int) ( $x[0] ?? 0 ); $d = (int) ( $x[1] ?? 0 ); $desc = (string) ( $x[3] ?? '' );
			if ( $i < 0 || ! isset( $wp['s'][ $i ] ) || ( $hw ? $d : -$d ) <= 0 ) { continue; }  /* the last point has no next one: play_scene works its after-chance from the change (Greptile, PR #192) */
			if ( preg_match( '/\bkneels\b|No Play|\bTimeout\b|\bspiked\b/i', $desc ) ) { continue; }
			$out[] = $x;
		}
		usort( $out, function ( $a, $b ) { return abs( (int) $b[1] ) <=> abs( (int) $a[1] ); } );
		$out = array_slice( $out, 0, self::PLAYS ); usort( $out, function ( $a, $b ) { return (int) $a[0] <=> (int) $b[0]; } );
		return $out;
	}

	/** One deciding play as a scene: the situation, the play on the field, its line, and the winner's chance before and after. */
	private static function play_scene( $g, $wp, $x, $w, $l, $num ) {
		$S = $wp['s']; $i = (int) $x[0]; $pre = $S[ $i ]; $post = $S[ $i + 1 ] ?? array( $pre[0], max( 0, min( 1000, (int) $pre[1] + (int) $x[1] ) ) );  /* a top row's index is the play's starting point in s; the next point is after it */ $hw = $w === $g['home'];
		$a = $hw ? (int) $pre[1] : 1000 - (int) $pre[1]; $b = $hw ? (int) $post[1] : 1000 - (int) $post[1];
		$sec = (int) $pre[0]; $q = $sec >= 3600 ? 5 : intdiv( $sec, 900 ) + 1; $rem = $q === 5 ? max( 0, 600 - ( $sec - 3600 ) ) : max( 0, 900 * $q - $sec );
		list( $csay, $cshow ) = DBD_Recap::clock_say( ( $q === 5 ? 'OT' : 'Q' . $q ) . ' ' . intdiv( $rem, 60 ) . ':' . sprintf( '%02d', $rem % 60 ) );
		$off = (string) ( $x[2] ?? '' ); if ( $off !== $g['away'] && $off !== $g['home'] ) { $off = ''; } $def = $off === $g['away'] ? $g['home'] : ( $off === $g['home'] ? $g['away'] : '' );
		$hs = (int) ( $pre[2] ?? 0 ); $as = (int) ( $pre[3] ?? 0 );
		$score = $hs === $as ? 'Tied at ' . $hs : ( $hs > $as ? DBD_Recap::nick( $g['home'] ) . ' ' . $hs . ', ' . DBD_Recap::nick( $g['away'] ) . ' ' . $as : DBD_Recap::nick( $g['away'] ) . ' ' . $as . ', ' . DBD_Recap::nick( $g['home'] ) . ' ' . $hs );
		$desc = (string) ( $x[3] ?? '' ); $row = $off !== '' ? self::row( $g['id'], $off, $desc, $q, $rem ) : null;
		$line = self::clean( $row ? (string) $row['desc'] : $desc ); if ( mb_strlen( $line ) > 170 ) { $line = rtrim( mb_substr( $line, 0, 169 ) ) . '…'; }
		$who = 'The ' . DBD_Recap::poss( $w ); list( $as1, $ah ) = self::pc( $a ); list( $bs, $bh ) = self::pc( $b );
		$actor = preg_match( '/^([A-Z][a-z]?\.\s?[A-Z][\w\'.-]+)/', $line, $m ) ? self::last( $m[1] ) : '';
		$left = $w !== '' ? $w : $g['away']; $right = $left === $g['away'] ? $g['home'] : $g['away']; $dir = $off === $left ? 1 : -1;
		$X = function ( $yl ) use ( $dir ) { return $dir > 0 ? 100 - (float) $yl : (float) $yl; };  /* yards to the opponent's goal → yards from the left goal line */
		$field = null; $lines = array(); $head = '';
		if ( $row && isset( $row['yl'] ) && $off !== '' ) {
			$yl = (int) $row['yl']; $dn = (int) $row['dn']; $tg = (int) $row['togo']; $yds = (int) $row['yds']; $k = (string) $row['k']; $td = ! empty( $row['td'] );
			$spot = $yl === 50 ? 'midfield' : ( $yl > 50 ? 'the ' . DBD_Recap::poss( $off ) . ' ' . ( 100 - $yl ) : 'the ' . DBD_Recap::poss( $def ) . ' ' . $yl );
			$dw = array( 1 => 'First', 2 => 'Second', 3 => 'Third', 4 => 'Fourth' );
			if ( isset( $dw[ $dn ] ) ) { $head = $dw[ $dn ] . ' and ' . ( $tg >= $yl ? 'goal' : $tg ) . ' at ' . $spot; } else { $head = 'At ' . $spot; }
			$sit = $head . ( $csay !== '' ? ', ' . $csay : '' ) . '.'; $lines[] = array( $sit, $sit );
			$air = isset( $row['air'] ) && $row['air'] !== null ? (int) $row['air'] : null;
			$rec = preg_match( '/\bto ([A-Z][a-z]?\.\s?[A-Z][\w\'.-]+)/', $line, $m2 ) ? self::last( $m2[1] ) : '';
			$gain = function ( $v ) { return $v > 0 ? 'for ' . $v . ( $v === 1 ? ' yard' : ' yards' ) : ( $v < 0 ? 'for a loss of ' . abs( $v ) : 'for no gain' ); };
			$act = '';
			if ( $actor !== '' ) {
				if ( $k === 'comp' ) { $act = $actor . ( $rec !== '' ? ' finds ' . $rec : ' completes a pass' ) . ' ' . $gain( $yds ) . ( $td ? ', and it’s a touchdown' : '' ) . '.'; }
				elseif ( $k === 'inc' ) { $act = $actor . '’s pass falls incomplete.'; }
				elseif ( $k === 'int' ) { $by = preg_match( '/INTERCEPTED by ([A-Z][a-z]?\.\s?[A-Z][\w\'.-]+)/', $line, $m3 ) ? ' by ' . self::last( $m3[1] ) : ''; $act = $actor . ' is intercepted' . $by . '.'; }
				elseif ( $k === 'sack' ) { $act = $actor . ' is sacked' . ( $yds < 0 ? ' for a loss of ' . abs( $yds ) : '' ) . '.'; }
				elseif ( $k === 'run' || $k === 'scramble' ) { $act = $yds > 0 ? $actor . ( $k === 'scramble' ? ' scrambles ' : ' runs ' ) . $gain( $yds ) . ( $td ? ', touchdown' : '' ) . '.' : $actor . ' is stopped ' . $gain( $yds ) . '.'; }
			}
			if ( $act !== '' ) { $lines[] = array( $act, $act ); }
			$field = array( 'k' => $k, 'los' => $X( $yl ), 'ltg' => isset( $dw[ $dn ] ) && $tg < $yl ? $X( $yl - $tg ) : null, 'end' => in_array( $k, array( 'comp', 'run', 'scramble', 'sack' ), true ) ? $X( $yl - $yds ) : null,
				'air' => in_array( $k, array( 'comp', 'inc', 'int' ), true ) && $air !== null ? $X( $yl - $air ) : null, 'loc' => (string) ( $row['loc'] ?? '' ), 'td' => $td, 'dir' => $dir );
		} elseif ( preg_match( '/(\d{2}) yard field goal is (GOOD|No Good|BLOCKED)/i', $line, $fg ) && $off !== '' ) {
			$d = (int) $fg[1]; $res = strtoupper( $fg[2] ); $yl = max( 1, $d - 17 ); $good = $res === 'GOOD';
			$head = 'A ' . $d . '-yard field goal' . ( $good ? '' : ' try' );
			$kk = $actor !== '' ? $actor : 'The ' . DBD_Recap::nick( $off );
			$x1 = ( $csay !== '' ? ucfirst( $csay ) . ', ' : '' ) . $kk . ' tries a ' . $d . '-yard field goal.'; $lines[] = array( $x1, $x1 );
			$x2 = $good ? 'It’s good.' : ( $res === 'BLOCKED' ? 'It’s blocked.' : 'It’s no good.' ); $lines[] = array( $x2, $x2 );
			$field = array( 'k' => 'fg', 'los' => $X( $yl ), 'kick' => $X( $yl + 7 ), 'good' => $good, 'blocked' => $res === 'BLOCKED', 'dir' => $dir );
		} elseif ( preg_match( '/\b(punts|kicks)\b.*?\b([A-Z][a-z]?\.\s?[A-Z][\w\'.-]+) for (\d+) yards, TOUCHDOWN/', $line, $rt ) ) {
			/* a kick returned for a touchdown, told from the play-by-play line */
			$what = $rt[1] === 'punts' ? 'punt' : 'kickoff'; $head = 'A ' . $rt[3] . '-yard ' . $what . ' return';
			if ( $csay !== '' ) { $x1 = self::there( $csay ); $lines[] = array( $x1, $x1 ); }
			$x2 = self::last( $rt[2] ) . ' returns ' . ( $what === 'punt' ? 'a punt ' : 'the kickoff ' ) . $rt[3] . ' yards for a touchdown.'; $lines[] = array( $x2, $x2 );
		} else {
			$head = ucfirst( $cshow !== '' ? $cshow : 'The play' );
			if ( $csay !== '' ) { $x1 = self::there( $csay ); $lines[] = array( $x1, $x1 ); }
		}
		$res = $who . ' chance goes from ' . $as1 . ' to ' . $bs . '.'; $resh = $who . ' chance goes from ' . $ah . ' to ' . $bh . '.'; $lines[] = array( $res, $resh );
		if ( $field ) { $field += array( 'l' => $left, 'r' => $right, 'lc' => (string) ( DBD_Data::team( $left )['c1'] ?? '#3b4255' ), 'rc' => (string) ( DBD_Data::team( $right )['c1'] ?? '#3b4255' ),
			'ln' => DBD_Recap::nick( $left ), 'rn' => DBD_Recap::nick( $right ) ); }
		return array( 'k' => 'play', 'n' => $num, 'head' => $head, 'sub' => trim( ucfirst( $cshow ) . ' · ' . $score, ' ·' ), 'desc' => $line, 'field' => $field,
			'who' => $who, 'wa' => DBD_Data::pct( $a ), 'wb' => DBD_Data::pct( $b ), 'ah' => $ah, 'bh' => $bh, 'lines' => $lines );
	}

	/** A game in depth: its scene (the score, its notes, the winner's chance play by play with the deciding plays numbered), then a scene a play. */
	private static function game_scenes( $g, $n ) {
		list( $w, $l, $ws, $ls ) = DBD_Recap::wl( $g ); $tie = DBD_Recap::winner( $g ) === ''; $ot = ! empty( $g['ot'] ); $tg = DBD_Recap::tags( $g );
		$wp = DBD_Data::win_prob( array( 'week' => $n, 'id' => $g['id'] ) ); $S = is_array( $wp ) ? (array) ( $wp['s'] ?? array() ) : array();
		$hw = $w === $g['home']; $line = array(); $marks = array(); $picks = array(); $low = null; $end = 3600;
		if ( count( $S ) >= 2 ) {
			$end = max( 3600, (int) end( $S )[0] );
			foreach ( $S as $j => $r ) { $v = $hw ? (int) $r[1] : 1000 - (int) $r[1]; $line[] = array( round( min( 1, (int) $r[0] / $end ), 4 ), $v ); if ( ! $low || $v < $low[1] ) { $low = array( $j, $v ); } }
			if ( ! $tie && end( $line )[1] < 1000 ) { $line[] = array( 1, 1000 ); }
			if ( ! $tie ) { $picks = self::picks( $wp, $g, $w ); foreach ( $picks as $k => $x ) { $marks[] = array( 'i' => min( (int) $x[0] + 1, count( $line ) - 1 ), 'n' => $k + 1 ); } }
		} else {
			$sp = DBD_Recap::line_for( $g, $w ); $c = count( $sp ); foreach ( $sp as $j => $v ) { $line[] = array( $c > 1 ? round( $j / ( $c - 1 ), 4 ) : 0, (int) $v ); }
		}
		$Wn = DBD_Recap::nick( $w ); $Ln = DBD_Recap::nick( $l );
		$lines = array( array( 'The ' . DBD_Recap::nick( $g['away'] ) . ' at the ' . DBD_Recap::nick( $g['home'] ) . '.', 'The ' . DBD_Recap::nick( $g['away'] ) . ' at the ' . DBD_Recap::nick( $g['home'] ) . '.' ) );
		$up = ! $tie && isset( $tg['upset'], $g['pre_w'] ); $cb = ! $tie && isset( $tg['comeback'], $g['low'] );
		$fell = '';
		if ( $cb ) {
			list( $ls1, $lh1 ) = DBD_Recap::pct_say( $g['low'] ); $when = ''; $down = '';
			if ( $low && isset( $S[ $low[0] ] ) ) {
				$r = $S[ $low[0] ]; $sec = (int) $r[0]; $qn = $sec >= 3600 ? 5 : intdiv( $sec, 900 ) + 1;
				$when = ' in ' . ( $qn === 5 ? 'overtime' : array( 1 => 'the first quarter', 2 => 'the second quarter', 3 => 'the third quarter', 4 => 'the fourth quarter' )[ $qn ] );
				$mine = $hw ? (int) $r[2] : (int) $r[3]; $theirs = $hw ? (int) $r[3] : (int) $r[2]; if ( $theirs > $mine ) { $down = ', down ' . $theirs . ' to ' . $mine; }
			}
			$fell = array( ( strpos( $ls1, 'below' ) === 0 ? 'fell ' : 'fell to ' ) . $ls1 . $when . $down, ( strpos( $lh1, 'under' ) === 0 ? 'fell ' : 'fell to ' ) . $lh1 . $when . $down );
		}
		if ( $up ) {
			list( $ps, $ph ) = DBD_Recap::pct_say( $g['pre_w'] );
			$lines[] = $fell ? array( 'The ' . $Wn . ' were ' . $ps . ' to win at kickoff, and their chance ' . $fell[0] . '.', 'The ' . $Wn . ' were ' . $ph . ' to win at kickoff, and their chance ' . $fell[1] . '.' )
				: array( 'The ' . $Wn . ' were ' . $ps . ' to win at kickoff.', 'The ' . $Wn . ' were ' . $ph . ' to win at kickoff.' );
		} elseif ( $fell ) { $lines[] = array( 'The ' . DBD_Recap::poss( $w ) . ' chance ' . $fell[0] . '.', 'The ' . DBD_Recap::poss( $w ) . ' chance ' . $fell[1] . '.' ); }
		elseif ( (int) ( $g['lc'] ?? 0 ) >= 2 ) { $x = 'They traded the lead ' . DBD_Recap::word( (int) $g['lc'] ) . ' times.'; $lines[] = array( $x, $x ); }
		$x = $tie ? 'It ended in a tie, ' . $ws . ' to ' . $ls . '.' : ( $up || $cb ? 'They ' . ( $cb ? 'still ' : '' ) . 'won' : 'The ' . $Wn . ' won' ) . ( $ot && ! $tie ? ' in overtime' : '' ) . ( $tie ? '' : ', ' . $ws . ' to ' . $ls . '.' );
		$lines[] = array( $x, $x );
		if ( $picks ) { $x = ucfirst( DBD_Recap::word( count( $picks ) ) ) . ( count( $picks ) === 1 ? ' play decided it.' : ' plays decided it.' ); $lines[] = array( $x, $x ); }
		$notes = array_values( array_filter( array( $tg['upset'] ?? '', $tg['comeback'] ?? '', $ot ? 'Overtime' : '', ! $up && ! $cb ? ( $tg['wire'] ?? '' ) : '' ) ) );
		$title = $tie ? DBD_Recap::nick( $g['away'] ) . ' ' . $ws . ', ' . DBD_Recap::nick( $g['home'] ) . ' ' . $ls : $Wn . ' ' . $ws . ', ' . $Ln . ' ' . $ls;
		$out = array( array( 'k' => 'game', 'ch' => $title . ( $ot ? ' (OT)' : '' ), 'title' => $title, 'sub' => 'The ' . DBD_Recap::poss( $w ) . ' chance to win, play by play',
			'away' => $g['away'], 'home' => $g['home'], 'as' => (int) $g['a'], 'hs' => (int) $g['h'], 'win' => $w, 'ot' => $ot, 'len' => $end, 'notes' => $notes, 'line' => $line,
			'marks' => array_map( function ( $m ) { return array( 'n' => $m['n'], 'j' => $m['i'] ); }, $marks ), 'lines' => $lines ) );
		foreach ( $picks as $k => $x ) { $out[] = self::play_scene( $g, $wp, $x, $w, $l, $k + 1 ); }
		return $out;
	}

	/**
	 * Week $n's YouTube script: the short's script (DBD_Recap::script) with the long parts put in. null when the week isn't complete.
	 * Each scene: k, lines (said, shown), its data, and 'ch' (a chapter title) on the first scene of each chapter. $W and $next are for the harness.
	 */
	public static function script( $n, $W = null, $next = null ) {
		$base = DBD_Recap::script( $n, $W, $next ); if ( ! $base ) { return null; }
		$W = $W ?: DBD_Week::file( (int) $n ); $games = (array) $W['games']; $by = array(); foreach ( $base['scenes'] as $s ) { $by[ $s['k'] ] = $s; }
		$feat = self::featured( $games ); $fid = array_flip( array_map( function ( $g ) { return $g['id']; }, $feat ) );
		$others = array_values( array_filter( $games, function ( $g ) use ( $fid ) { return ! isset( $fid[ $g['id'] ] ); } ) );
		usort( $others, function ( $x, $y ) { return ( $y['drama'] ?? 0 ) <=> ( $x['drama'] ?? 0 ); } );
		$sc = array();

		/* the open, with the chapter list (render.mjs fills in the times) */
		$o = $by['open']; $o['ch'] = 'The open';
		$x = $others ? 'Here are the ' . DBD_Recap::word( count( $feat ) ) . ' games that swung the most, then the rest of the league.' : 'Here are all ' . DBD_Recap::word( count( $feat ) ) . ' games.';
		$o['lines'][] = array( $x, $x ); $sc[] = $o;

		foreach ( $feat as $g ) { foreach ( self::game_scenes( $g, (int) $n ) as $s ) { $sc[] = $s; } }

		/* around the league: every other game, up to four named, each a different kind of result where it can be */
		if ( $others ) {
			$rows = array(); $cand = array();
			foreach ( $others as $g ) {
				list( $w, $l, $ws, $ls ) = DBD_Recap::wl( $g ); $tg = DBD_Recap::tags( $g ); $tie = DBD_Recap::winner( $g ) === '';
				$note = $tie ? 'Tie' : implode( ' · ', array_filter( array( $tg['upset'] ?? '', $tg['comeback'] ?? '', isset( $tg['ot'] ) || ! empty( $g['ot'] ) ? 'Overtime' : '' ) ) );
				if ( $note === '' && isset( $tg['wire'] ) ) { $note = 'Led all the way'; }
				if ( ! $tie ) { $cand[ $g['id'] ] = DBD_Recap::result( $g ); }
				$rows[] = array( 'id' => $g['id'], 'w' => DBD_Recap::nick( $w ), 'l' => DBD_Recap::nick( $l ), 'ws' => $ws, 'ls' => $ls, 'note' => $note, 'hi' => '' );
			}
			$named = array(); $used = array();
			foreach ( $cand as $id => $c ) { if ( count( $named ) < 4 && $c[0] !== 'plain' && ! isset( $used[ $c[0] ] ) ) { $named[ $id ] = $c; $used[ $c[0] ] = 1; } }
			foreach ( $cand as $id => $c ) { if ( count( $named ) < 4 && ! isset( $named[ $id ] ) ) { $named[ $id ] = $c; } }
			$order = array_flip( array_keys( $cand ) ); uksort( $named, function ( $a, $b ) use ( $order ) { return $order[ $a ] <=> $order[ $b ]; } );
			foreach ( $rows as &$r ) { if ( isset( $named[ $r['id'] ] ) ) { $r['hi'] = $named[ $r['id'] ][2]; } unset( $r['id'] ); } unset( $r );
			$ph = array_values( array_map( function ( $c ) { return $c[1]; }, $named ) ); $lines = array();
			if ( $ph ) {
				foreach ( $ph as $j => $p ) { $x = ( $j ? ucfirst( $p ) : 'Around the league, ' . $p ) . '.'; $lines[] = array( $x, $x ); }  /* a sentence a result: each one carries its own score */
			} else { $lines[] = array( 'Around the league.', 'Around the league.' ); }
			$sc[] = array( 'k' => 'around', 'ch' => 'Around the league', 'title' => 'The rest of ' . DBD_Router::week_label( (int) $n ), 'rows' => $rows, 'lines' => $lines );
		}

		foreach ( array( 'players' => 'Players of the week', 'power' => 'Power Rankings', 'next' => 'Next up' ) as $k => $t ) { if ( isset( $by[ $k ] ) ) { $s = $by[ $k ]; $s['ch'] = $t; if ( $k === 'power' ) { foreach ( $s['teams'] as &$x ) { $x['nk'] = DBD_Recap::nick( $x['t'] ); } unset( $x ); } $sc[] = $s; } }

		/* the thumbnail: the week, the lede game's logos and the post's headline */
		$lede = $feat[0] ?? null; $title = (string) $base['title'];
		$head = preg_match( '/ in review: (.+)$/u', $title, $m ) ? rtrim( $m[1], '.' ) : ( $lede ? self::game_scenes_title( $lede ) : $base['header'] );
		$teams = $base['teams']; foreach ( $feat as $g ) { $teams[] = $g['away']; $teams[] = $g['home']; }
		return array_merge( $base, array( 'kind' => self::KIND, 'scenes' => $sc, 'teams' => array_values( array_unique( array_filter( $teams ) ) ),
			'thumb' => array( 'label' => $base['label'], 'away' => $lede['away'] ?? '', 'home' => $lede['home'] ?? '', 'head' => $head ) ) );
	}
	/**
	 * One game for Share game (SCOPE §111), from the video's own scenes so the two can't disagree: the game scene (title, notes, the winner's
	 * line), the sentence the video tells the game with ('' for a game with none), and the play that raised the winner's chance the most,
	 * as the video draws it, with the point it marks on the line and its clock. $g: the week file's game.
	 */
	public static function share_game( $g, $n ) {
		$sc = self::game_scenes( $g, (int) $n ); $game = $sc[0]; $plays = array_slice( $sc, 1 ); $tie = DBD_Recap::winner( $g ) === '';
		$tg = DBD_Recap::tags( $g ); $story = ( ! $tie && ( isset( $tg['upset'], $g['pre_w'] ) || isset( $tg['comeback'], $g['low'] ) ) ) || (int) ( $g['lc'] ?? 0 ) >= 2;
		$o = array( 'game' => $game, 'tie' => $tie, 'story' => $story ? (string) ( $game['lines'][1][1] ?? '' ) : '', 'play' => null, 'j' => null, 'q' => 0, 'rem' => 0 );
		if ( $tie || ! $plays ) { return $o; }
		list( $w ) = DBD_Recap::wl( $g ); $wp = DBD_Data::win_prob( array( 'week' => (int) $n, 'id' => $g['id'] ) ); $picks = self::picks( $wp, $g, $w ); $bi = 0;
		foreach ( $picks as $i => $x ) { if ( abs( (int) $x[1] ) > abs( (int) $picks[ $bi ][1] ) ) { $bi = $i; } }  /* picks are the winner's gains, so the largest change is the largest gain */
		if ( ! isset( $picks[ $bi ], $plays[ $bi ] ) ) { return $o; }
		$sec = (int) $wp['s'][ (int) $picks[ $bi ][0] ][0]; $q = $sec >= 3600 ? 5 : intdiv( $sec, 900 ) + 1; $rem = $q === 5 ? max( 0, 600 - ( $sec - 3600 ) ) : max( 0, 900 * $q - $sec );
		return array_merge( $o, array( 'play' => $plays[ $bi ], 'j' => $game['marks'][ $bi ]['j'] ?? null, 'q' => $q, 'rem' => $rem ) );
	}

	private static function game_scenes_title( $g ) { list( $w, $l, $ws, $ls ) = DBD_Recap::wl( $g ); return DBD_Recap::nick( $w ) . ' ' . $ws . ', ' . DBD_Recap::nick( $l ) . ' ' . $ls; }
}
