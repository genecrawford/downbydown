<?php
/**
 * Instagram posts itself (2.34.0, SCOPE §76), through the Instagram API with Instagram Login (instagram_business_content_publish).
 * Each finished week: Tuesday 9:00 AM Eastern a carousel of the pack's item squares with one caption, then one item a day,
 * Wednesday to Sunday at 9:00 AM (swing, usage riser, best and worst offense, target-share mover, week leaders), each its square
 * and its caption. The squares go as JPEG (DBD_Card serves them with &fmt=jpg), fetched by Instagram from their public address.
 *   - A sync that brings in a finished week books its six posts once. A slot more than a day past is skipped, not posted late.
 *   - Publishing the way Meta asks: containers (a carousel's children first), then media_publish. A container is kept on its job, so a
 *     retry first asks whether it already went out (no double posts) or is ready, before making a new one.
 *   - A failed post retries every 10 minutes, 7 tries; then a note to the test address and Try again on the Share pack tab.
 *   - The token (pasted once on the Share pack tab) lasts 60 days; it's renewed every week, and a failed renewal shows on the tab
 *     and the Overview.
 *   - 2.34.1 (SCOPE §77): new Meta apps only get "API setup with Unified login", whose system-user token starts EAA, goes to
 *     graph.facebook.com, posts as an Instagram account ID set beside it, and never runs out. That kind is checked every week
 *     instead of renewed, and warned about only when Instagram stops taking it. An IG… token still works as before.
 *   - 2.38.0 (SCOPE §81): Auto publish posts one item now (auto()): any pack item, pass rushers and each keys side too. An item whose day
 *     is still to come posts now and its day is dropped, since the day's run finds the record already sent.
 *   - 2.70.0 (SCOPE §112): "Send posts through" Meta app or Buffer. Through Buffer (DBD_Buffer), the same posts, captions and records go
 *     out as a Buffer post published now; the record keeps Buffer's post id (bpost) and uploads (bassets), so a retry asks Buffer first.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class DBD_Instagram {

	const OPT_JOB   = 'dbd_ig_job_';   /* one record per post, 'dbd_ig_job_2026-w10-carousel', so posts never overwrite each other's (Greptile, PR #144) */
	const OPT_SET   = 'dbd_ig_set';    /* the switch: array( 'on' => bool, 'account' => Meta's account ID, 'via' => 'meta' or 'buffer' ) */
	const OPT_TOKEN = 'dbd_ig_token';  /* the connection: token, user_id, username, expires, checked, err (not autoloaded) */
	const HOOK      = 'dbd_ig_send';
	const HOOK_REFRESH = 'dbd_ig_refresh';
	const API       = 'https://graph.instagram.com/';
	const API_FB    = 'https://graph.facebook.com/';  /* Unified login's EAA… tokens (2.34.1) */
	const VER       = 'v24.0';
	const LATE      = 86400;          /* more than a day past its slot, a post is skipped */
	const TRIES     = 7;
	const RETRY     = 600;
	const LIFE      = 60 * 86400;     /* a long-lived token's life */
	const TZ        = 'America/New_York';
	/* each slot and its day after the week's Tuesday */
	const SLOTS = array( 'carousel' => 0, 'video' => 0, 'power' => 0, 'swing' => 1, 'rtd' => 1, 'snaps' => 2, 'recs' => 2, 'offense' => 3, 'sacks' => 3, 'targets' => 4, 'leaders' => 5, 'board' => 6 );  /* in time order; Monday's League Leaders (SCOPE §85); the weekly boards go at 5:00 PM on their days (SCOPE §86); the week in 90 seconds at noon Tuesday (SCOPE §109) */
	const LABEL = array( 'carousel' => 'the carousel', 'video' => 'the week in 90 seconds', 'power' => 'the Power Rankings', 'swing' => 'the biggest swing', 'snaps' => 'the usage riser', 'offense' => 'best and worst offense', 'targets' => 'the target-share mover', 'leaders' => 'week leaders', 'board' => 'League Leaders', 'rtd' => 'the rushing TDs board', 'recs' => 'the receptions board', 'sacks' => 'the defense sacks board', 'pset' => 'the playoff field', 'pprev' => 'the round preview', 'pres' => 'the round results', 'proad' => 'the road to the Super Bowl', 'plead' => 'playoff leaders' );  /* the playoff posts (SCOPE §89) */

	/** How to wait between status checks; the harness swaps it for one that doesn't. */
	public static $wait = 'sleep';

	public static function init() {
		add_action( 'dbd_synced', array( __CLASS__, 'note' ) );
		add_action( self::HOOK, array( __CLASS__, 'send' ) );
		add_action( self::HOOK_REFRESH, array( __CLASS__, 'refresh' ) );
		add_action( 'admin_post_dbd_ig_now', array( __CLASS__, 'now_action' ) );
		add_action( 'admin_post_dbd_ig_again', array( __CLASS__, 'again_action' ) );
		add_action( 'init', array( __CLASS__, 'keep_refreshing' ) );
	}
	public static function unschedule() { wp_clear_scheduled_hook( self::HOOK ); wp_clear_scheduled_hook( self::HOOK_REFRESH ); }

	/** The weekly renewal runs while a token is kept. */
	public static function keep_refreshing() {
		if ( self::token() && ! wp_next_scheduled( self::HOOK_REFRESH ) ) { wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::HOOK_REFRESH ); }
	}

	/* ------------------------------------------------------------------ settings and the connection */

	public static function settings() { $o = get_option( self::OPT_SET, null ); return array( 'on' => is_array( $o ) ? ! empty( $o['on'] ) : true, 'account' => is_array( $o ) ? self::clean_account( $o['account'] ?? '' ) : '', 'via' => is_array( $o ) && ( $o['via'] ?? '' ) === 'buffer' ? 'buffer' : 'meta' ); }
	public static function sanitize( $v ) { return array( 'on' => is_array( $v ) && ! empty( $v['on'] ), 'account' => self::clean_account( is_array( $v ) ? ( $v['account'] ?? '' ) : '' ), 'via' => is_array( $v ) && ( $v['via'] ?? '' ) === 'buffer' ? 'buffer' : 'meta' ); }
	/** Posting through Buffer (SCOPE §112): chosen in the settings and connected. */
	public static function buffer() { return self::settings()['via'] === 'buffer' && class_exists( 'DBD_Buffer' ) && DBD_Buffer::connected(); }
	/** A post Buffer may still make (one it holds, or one whose answer was lost) is finished through Buffer, whatever the route now (Greptile, PR #194). */
	private static function buffer_open( $job ) { return ! empty( $job['bpost'] ) || ! empty( $job['bunsure'] ); }
	const UNSURE = 'Buffer may have taken the last try without answering. Look in Buffer’s Sent posts for Instagram; if it isn’t there, press Try again';
	const UNSURE_SHARE = 'Buffer may have taken this without answering. Look in Buffer’s Sent posts for Instagram; if it isn’t there, press Post again.';
	/** The Instagram account ID a Unified-login token posts as: digits only. */
	public static function clean_account( $v ) { return is_scalar( $v ) ? (string) preg_replace( '/\D/', '', (string) $v ) : ''; }
	/** Which kind a token is: 'fb' for Unified login's EAA… (graph.facebook.com, never runs out), 'ig' for Instagram login's. */
	public static function kind( $token ) { return strpos( (string) $token, 'EAA' ) === 0 ? 'fb' : 'ig'; }
	/** The kept connection, or null: array( token, user_id, username, expires, checked, err ). */
	public static function token() { $t = get_option( self::OPT_TOKEN, null ); return is_array( $t ) && ! empty( $t['token'] ) ? $t : null; }
	/** Never runs out: a Unified-login token, kept with expires 0. */
	public static function lasting( $t = null ) { $t = $t ?? self::token(); return $t && (int) ( $t['expires'] ?? 0 ) === 0; }
	/** Our own Meta app's connection is there and current. */
	public static function meta_connected() { $t = self::token(); return $t && ! empty( $t['user_id'] ) && ( self::lasting( $t ) || (int) ( $t['expires'] ?? 0 ) > time() ); }
	/** The chosen route can post: Buffer connected, or the Meta token. */
	public static function connected() { return self::settings()['via'] === 'buffer' ? self::buffer() : self::meta_connected(); }
	public static function on() { return self::settings()['on'] && self::connected() && DBD_Card::jpg_ok(); }
	/** Can post at all (Auto publish, SCOPE §81): connected and able to make JPEGs, whatever the weekly switch says. */
	public static function can_post() { return self::connected() && DBD_Card::jpg_ok(); }

	/** One call to the API: array( HTTP code, JSON, error text ('' when fine) ). GETs carry their fields in the address, POSTs in the body. */
	public static function api( $method, $path, $args = array(), $token = null, $versioned = true ) {
		$args['access_token'] = (string) ( $token ?? ( self::token()['token'] ?? '' ) );
		$url = ( self::kind( $args['access_token'] ) === 'fb' ? self::API_FB : self::API ) . ( $versioned ? self::VER . '/' : '' ) . ltrim( $path, '/' );
		$req = array( 'method' => $method, 'timeout' => 30 );
		if ( $method === 'GET' ) { $url = add_query_arg( array_map( 'rawurlencode', $args ), $url ); } else { $req['body'] = $args; }
		$r = wp_remote_request( $url, $req );
		if ( is_wp_error( $r ) ) { return array( 0, null, 'Instagram could not be reached: ' . $r->get_error_message() ); }
		$code = (int) wp_remote_retrieve_response_code( $r ); $j = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		$err = ( $code >= 200 && $code < 300 && empty( $j['error'] ) ) ? '' : 'Instagram answered ' . $code . ( ! empty( $j['error']['message'] ) ? ': ' . $j['error']['message'] : '' );
		return array( $code, $j, $err );
	}

	/**
	 * A pasted token: checked against the API (who it is), then kept. Returns '' or what went wrong. A Unified-login (EAA…) token is checked
	 * with the Instagram account ID from the settings (or $account) and kept as never running out.
	 */
	public static function connect( $token, $account = null ) {
		$token = trim( (string) $token ); if ( $token === '' ) { return ''; }
		if ( self::kind( $token ) === 'fb' ) {
			$acc = self::clean_account( $account ?? self::settings()['account'] );
			if ( $acc === '' ) { return 'That token needs the Instagram account ID beside it (the number under the account in your Meta app).'; }
			list( , $j, $err ) = self::api( 'GET', $acc, array( 'fields' => 'id,username' ), $token );
			if ( $err !== '' ) { return 'That token didn’t work with account ' . $acc . '. ' . $err; }
			if ( (string) ( $j['id'] ?? '' ) === '' ) { return 'Instagram didn’t recognize account ' . $acc . '.'; }
			update_option( self::OPT_TOKEN, array( 'token' => $token, 'user_id' => $acc, 'username' => (string) ( $j['username'] ?? '' ), 'expires' => 0, 'checked' => time(), 'err' => '' ), false );
			self::keep_refreshing();
			return '';
		}
		list( , $j, $err ) = self::api( 'GET', 'me', array( 'fields' => 'user_id,username' ), $token );
		if ( $err !== '' ) { return 'That token didn’t work. ' . $err; }
		$uid = (string) ( $j['user_id'] ?? $j['id'] ?? '' ); if ( $uid === '' ) { return 'Instagram didn’t say which account that token is for.'; }
		update_option( self::OPT_TOKEN, array( 'token' => $token, 'user_id' => $uid, 'username' => (string) ( $j['username'] ?? '' ), 'expires' => time() + self::LIFE, 'checked' => time(), 'err' => '' ), false );
		self::keep_refreshing();
		return '';
	}
	/**
	 * The settings box's Instagram part: the switch and the account ID, then a new token checked, or disconnecting. A new account ID
	 * with a kept Unified-login token is checked with that token again. When a check fails, the account ID goes back to what it was,
	 * so the setting never names an account the kept connection doesn't post to (Greptile, PR #145). Returns '' or what went wrong.
	 */
	public static function save( $p ) {
		$acc0 = self::settings()['account']; $it0 = self::token();
		$new = self::sanitize( is_array( $p[ self::OPT_SET ] ?? null ) ? $p[ self::OPT_SET ] : array() ); update_option( self::OPT_SET, $new );
		/* Buffer first (SCOPE §112), so a key pasted with Buffer chosen counts in the same save */
		$berr = class_exists( 'DBD_Buffer' ) ? DBD_Buffer::save( $p ) : '';
		if ( $new['via'] === 'buffer' && ! self::buffer() ) { $new['via'] = 'meta'; update_option( self::OPT_SET, $new ); $berr = ( $berr !== '' ? rtrim( $berr, '.' ) . '. ' : '' ) . 'Instagram stays on the Meta app until Buffer is connected.'; }
		$merr = self::save_meta( $p, $new, $acc0, $it0 );
		return $berr === '' ? $merr : ( $merr === '' ? $berr : rtrim( $berr, '.' ) . '. ' . $merr );
	}
	private static function save_meta( $p, $new, $acc0, $it0 ) {
		$ierr = '';
		if ( ! empty( $p['dbd_ig_disconnect'] ) ) { self::disconnect(); return ''; }
		if ( is_scalar( $p['dbd_ig_token_new'] ?? null ) && trim( (string) $p['dbd_ig_token_new'] ) !== '' ) { $ierr = self::connect( (string) $p['dbd_ig_token_new'] ); }
		elseif ( $it0 && self::kind( $it0['token'] ) === 'fb' && $new['account'] !== $acc0 ) { $ierr = self::connect( $it0['token'] ); }
		if ( $ierr !== '' && $new['account'] !== $acc0 ) { update_option( self::OPT_SET, array_merge( $new, array( 'account' => $acc0 ) ) ); $ierr .= ' The account ID was put back to ' . ( $acc0 !== '' ? $acc0 : 'blank' ) . '.'; }
		return $ierr;
	}
	public static function disconnect() { delete_option( self::OPT_TOKEN ); wp_clear_scheduled_hook( self::HOOK_REFRESH ); }

	/**
	 * The weekly renewal: a fresh 60 days. A failure is kept on the connection, and the tab and the Overview say so.
	 * A token that never runs out is checked instead (does Instagram still take it?), the answer kept the same way.
	 */
	public static function refresh() {
		$t = self::token(); if ( ! $t ) { return false; }
		if ( self::lasting( $t ) ) {
			list( , $j, $err ) = self::api( 'GET', (string) $t['user_id'], array( 'fields' => 'id,username' ), $t['token'] );
			$t['err'] = $err === '' && ! empty( $j['id'] ) ? '' : ( $err !== '' ? $err : 'Instagram didn’t answer for the account.' ); $t['checked'] = time();
			if ( $t['err'] === '' && ! empty( $j['username'] ) ) { $t['username'] = (string) $j['username']; }
			update_option( self::OPT_TOKEN, $t, false ); return $t['err'] === '';
		}
		list( , $j, $err ) = self::api( 'GET', 'refresh_access_token', array( 'grant_type' => 'ig_refresh_token' ), $t['token'], false );
		if ( $err === '' && ! empty( $j['access_token'] ) ) {
			$t = array_merge( $t, array( 'token' => (string) $j['access_token'], 'expires' => time() + (int) ( $j['expires_in'] ?? self::LIFE ), 'checked' => time(), 'err' => '' ) );
			update_option( self::OPT_TOKEN, $t, false ); return true;
		}
		$t['err'] = $err !== '' ? $err : 'Instagram didn’t send a new token.'; $t['checked'] = time(); update_option( self::OPT_TOKEN, $t, false ); return false;
	}

	/** A line for the Overview's "Needs a look", or '': a failed renewal, or a token within a week of running out. */
	public static function warning() {
		if ( self::settings()['via'] === 'buffer' && class_exists( 'DBD_Buffer' ) ) {  /* SCOPE §112: the Meta token isn't used, so only Buffer's key is warned about */
			if ( ! DBD_Buffer::conn() ) { return 'Instagram is set to post through Buffer, but Buffer isn’t connected. Paste a key on the Share pack tab.'; }
			if ( ! DBD_Card::jpg_ok() ) { return 'This server’s PHP can’t make JPEG images, which Instagram needs, so nothing posts. Ask the host to turn on JPEG in GD.'; }
			return DBD_Buffer::reminder();
		}
		$t = self::token(); if ( ! $t ) { return ''; }
		if ( ! DBD_Card::jpg_ok() ) { return 'This server’s PHP can’t make JPEG images, which Instagram needs, so nothing posts. Ask the host to turn on JPEG in GD.'; }  /* Greptile, PR #144 */
		if ( self::lasting( $t ) ) { return ! empty( $t['err'] ) ? 'Instagram stopped taking the token (' . $t['err'] . '). Paste a new one on the Share pack tab.' : ''; }
		$left = (int) ( $t['expires'] ?? 0 ) - time();
		if ( $left <= 0 ) { return 'The Instagram token ran out. Paste a new one on the Share pack tab.'; }
		if ( ! empty( $t['err'] ) ) { return 'The Instagram token didn’t renew (' . $t['err'] . '). It runs out ' . wp_date( 'M j', (int) $t['expires'] ) . '.'; }
		if ( $left < 7 * DAY_IN_SECONDS ) { return 'The Instagram token runs out ' . wp_date( 'M j', (int) $t['expires'] ) . '. Paste a new one on the Share pack tab.'; }
		return '';
	}

	/* ------------------------------------------------------------------ the week's posts */

	public static function key( $season, $n, $slot ) { return (int) $season . '-w' . (int) $n . '-' . $slot; }
	/** A post key's season, week and slot: the weekly slots, or an item only Auto publish posts (pass rushers, a keys side; SCOPE §81). */
	public static function parse( $key ) { return preg_match( '/^(\d{4})-w(\d{1,2})-(carousel|video|power|swing|snaps|offense|targets|leaders|board|rtd|recs|sacks|rush|pset|pprev|pres|proad|plead|keys-\d{4}_\d{2}_[A-Z]{2,3}_[A-Z]{2,3}-[A-Z]{2,3})$/', (string) $key, $m ) ? array( (int) $m[1], (int) $m[2], $m[3] ) : null; }
	/** A slot's name in a sentence: 'the biggest swing', 'pass rushers', 'the Bills keys'. */
	public static function label( $slot ) {
		if ( isset( self::LABEL[ $slot ] ) ) { return self::LABEL[ $slot ]; }
		if ( $slot === 'rush' ) { return 'pass rushers'; }
		return preg_match( '/^keys-.+-([A-Z]{2,3})$/', (string) $slot, $m ) ? 'the ' . ( DBD_Data::team( $m[1] )['nick'] ?? $m[1] ) . ' keys' : (string) $slot;
	}

	/** When a slot of week $n posts: 9:00 AM Eastern (the weekly boards 5:00 PM), its days after the week's Tuesday (the date counted in Eastern time, so DST can't move it). */
	public static function slot_time( $n, $slot ) {
		if ( DBD_PoPosts::is_slot( $slot ) ) { return DBD_PoPosts::time( $n, $slot ); }  /* noon, on the playoff calendar (SCOPE §89) */
		$tue = DBD_Post::tuesday( $n ); if ( ! $tue || ! isset( self::SLOTS[ $slot ] ) ) { return 0; }
		$d = new DateTime( '@' . (int) $tue ); $d->setTimezone( new DateTimeZone( self::TZ ) ); $d->setTime( 9, 0 );
		if ( self::SLOTS[ $slot ] ) { $d->modify( '+' . self::SLOTS[ $slot ] . ' days' ); $d->setTime( isset( DBD_Tall::WEEKLY[ $slot ] ) ? 17 : 9, 0 ); }
		if ( $slot === 'power' ) { $d->setTime( 17, 0 ); }  /* the Power Rankings: Tuesday at 5:00 PM (SCOPE §106) */
		if ( $slot === DBD_Recap::SLOT ) { $d->setTime( 12, 0 ); }  /* the week in 90 seconds: Tuesday at noon (SCOPE §109) */
		return $d->getTimestamp();
	}

	/** Week $n's posts: slot => the items it shows (the carousel, all of them with a square; a daily slot, its own item). Missing items leave their day out. */
	public static function plan( $n ) {
		if ( (int) $n > DBD_Pack::LAST_WEEK ) {  /* a playoff week: its own posts, while the Playoffs switch is on (SCOPE §89), and its video (SCOPE §109) */
			$p = DBD_PoPosts::plan( $n ); if ( $p && ( $v = DBD_Recap::planned( $n ) ) ) { $p[ DBD_Recap::SLOT ] = array( $v ); } return $p;
		}
		$items = array_values( array_filter( DBD_Pack::items( $n ), function ( $it ) { return ! empty( $it['sq'] ); } ) ); $by = array();
		foreach ( $items as $it ) { $by[ $it['k'] ] = $it; }
		$out = array(); if ( count( $items ) >= 2 ) { $out['carousel'] = $items; }
		foreach ( DBD_Pack::board_items( $n ) as $sl => $b ) { $by[ $sl ] = $b; }  /* the season boards have their own times, never in the carousel */
		if ( ( $v = DBD_Recap::planned( $n ) ) ) { $by[ DBD_Recap::SLOT ] = $v; }  /* the week in 90 seconds, once its video is here (SCOPE §109) */
		foreach ( array_keys( self::SLOTS ) as $sl ) { if ( isset( $by[ $sl ] ) ) { $out[ $sl ] = array( $by[ $sl ] ); } }
		return $out;
	}
	/** The items a slot shows: the plan's, or for an item outside it (Auto publish), the item itself when it has a square. */
	public static function items_of( $n, $slot ) {
		$plan = self::plan( $n ); if ( ! empty( $plan[ $slot ] ) ) { return $plan[ $slot ]; }
		if ( $slot === 'carousel' ) { return array(); }
		$it = DBD_Pack::find( $n, $slot ); return $it && ! empty( $it['sq'] ) ? array( $it ) : array();
	}

	/** The carousel's caption: "Week 10 in five charts:", a line a slide, the bio line, then #NFL, #FantasyFootball and the teams (15 tags at most). */
	public static function carousel_caption( $n, $items ) {
		$words = array( 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven' ); $c = count( $items );
		$lines = array(); $tags = array( '#NFL', '#FantasyFootball' );
		foreach ( $items as $i => $it ) { $lines[] = ( $i + 1 ) . '. ' . (string) ( $it['ts'] ?? $it['title'] ); foreach ( (array) ( $it['teams'] ?? array() ) as $t ) { $tags[] = DBD_Pack::tag( $t ); } }
		$host = (string) preg_replace( '#^https?://(www\.)?#', '', untrailingslashit( home_url( '/' ) ) );
		return 'Week ' . (int) $n . ' in ' . ( $words[ $c ] ?? (string) $c ) . " charts:\n\n" . implode( "\n", $lines ) . "\n\nFull charts: link in bio (" . $host . ")\n\n" . implode( ' ', array_slice( array_values( array_unique( $tags ) ), 0, 15 ) );
	}
	public static function caption( $n, $slot, $items ) { return $slot === 'carousel' ? self::carousel_caption( $n, $items ) : ( ! empty( $items[0]['igcap'] ) ? (string) $items[0]['igcap'] : DBD_Pack::ig_caption( $items[0], true ) ); }

	public static function job( $key ) { $j = get_option( self::OPT_JOB . $key, null ); return is_array( $j ) ? $j : null; }
	private static function job_set( $key, $fields ) { update_option( self::OPT_JOB . $key, array_merge( self::job( $key ) ?: array(), $fields ), false ); }
	/** The record for week $n's slots, as decide() reads it. */
	public static function state_for( $season, $n, $slots ) { $s = array( 'jobs' => array() ); foreach ( $slots as $sl ) { $k = self::key( $season, $n, $sl ); if ( ( $j = self::job( $k ) ) ) { $s['jobs'][ $k ] = $j; } } return $s; }

	/**
	 * One step, with no side effects: the record after seeing week $n at $now, and the bookings to make (key => when). Each post books
	 * once; one more than a day past its slot is marked skipped. $times maps slot => its time (slot_time() unless a test gives them).
	 */
	public static function decide( $s, $season, $n, $slots, $times, $now ) {
		$book = array();
		foreach ( $slots as $sl ) {
			$key = self::key( $season, $n, $sl ); if ( isset( $s['jobs'][ $key ] ) ) { continue; }
			$t = (int) ( $times[ $sl ] ?? 0 ); if ( ! $t ) { continue; }
			if ( $now > $t + self::LATE ) { $s['jobs'][ $key ] = array( 'state' => 'skipped: more than a day late', 'at' => $t ); continue; }
			$at = max( (int) $now + 60, $t ); $s['jobs'][ $key ] = array( 'state' => 'booked', 'at' => $at, 'slot_at' => $t, 'tries' => 0 ); $book[ $key ] = $at;
		}
		return array( $s, $book );
	}

	/** The weeks whose posts book after a sync: the newest pack week, and any playoff week with posts (SCOPE §89). */
	public static function book_weeks() {
		$o = array(); $n = DBD_Pack::newest(); if ( $n ) { $o[] = $n; }
		foreach ( DBD_PoPosts::WEEKS as $w ) { if ( self::plan( $w ) ) { $o[] = $w; } }
		return $o;
	}

	/** After each sync: book the newest week's posts, and book again any whose event went missing. */
	public static function note( $unused = null, $now = null ) {
		if ( ! self::on() || DBD_Data::archived() ) { return array(); }
		$all = array();
		foreach ( DBD_Instagram::book_weeks() as $n ) {  /* the newest pack week, then any playoff week with posts (SCOPE §89) */
			$now = $now ?? time(); $season = (int) DBD_Data::season(); $slots = array_keys( self::plan( $n ) ); $times = array();
			foreach ( $slots as $sl ) { $times[ $sl ] = self::slot_time( $n, $sl ); }
			$s0 = self::state_for( $season, $n, $slots ); list( $s, $book ) = self::decide( $s0, $season, $n, $slots, $times, $now );
			/* each new record is added once (add_option fails when another request got there first), and only then booked */
			foreach ( $s['jobs'] as $key => $j ) { if ( ! isset( $s0['jobs'][ $key ] ) && ! add_option( self::OPT_JOB . $key, $j, '', false ) ) { unset( $book[ $key ] ); } }
			foreach ( $book as $key => $at ) { wp_schedule_single_event( $at, self::HOOK, array( $key ) ); }
			foreach ( $slots as $sl ) {
				$key = self::key( $season, $n, $sl ); $st = (string) ( $s['jobs'][ $key ]['state'] ?? '' );
				$late = empty( $s['jobs'][ $key ]['force'] ) && $now > (int) ( $s['jobs'][ $key ]['slot_at'] ?? $s['jobs'][ $key ]['at'] ?? 0 ) + self::LATE;  /* no bringing back a post past its cutoff (Greptile, PR #144) */
				if ( ! isset( $book[ $key ] ) && ! $late && ( $st === 'booked' || strpos( $st, 'retrying' ) === 0 ) && ! wp_next_scheduled( self::HOOK, array( $key ) ) ) {
					$at = max( (int) $now + 60, (int) ( $s['jobs'][ $key ]['at'] ?? 0 ) ); wp_schedule_single_event( $at, self::HOOK, array( $key ) ); $book[ $key ] = $at;
				}
			}
			$all += $book;
		}
		return $all;
	}

	/* ------------------------------------------------------------------ posting */

	/** A container's status_code (FINISHED, IN_PROGRESS, ERROR, EXPIRED, PUBLISHED), or '' when Instagram didn't say. */
	private static function status_of( $id ) { list( , $j, $err ) = self::api( 'GET', (string) $id, array( 'fields' => 'status_code' ) ); return $err === '' ? (string) ( $j['status_code'] ?? '' ) : ''; }

	/** Wait for a container to finish: up to six checks, five seconds apart. Returns its last status. */
	private static function ready( $id ) {
		$st = '';
		for ( $i = 0; $i < 6; $i++ ) { $st = self::status_of( $id ); if ( $st !== 'IN_PROGRESS' && $st !== '' ) { return $st; } call_user_func( self::$wait, 5 ); }
		return $st;
	}

	/** The picture for an item: its tall graphic in the week's look (SCOPE §85), or its square if the graphic can't be drawn. */
	private static function image( $n, $it ) { $u = DBD_Tall::url( $n, $it ); return $u !== '' ? $u : DBD_Card::jpg_url( $it['sq'] ); }

	/**
	 * Post one slot: array( media id or '', error '' ). Reuses the job's container when Instagram still has it: PUBLISHED means it already
	 * went out (a lost reply), FINISHED means publish it; anything else makes new ones.
	 */
	public static function publish( $key ) {
		$kp = self::parse( $key ); if ( ! $kp ) { return array( '', 'not a post key' ); }
		list( , $n, $slot ) = $kp; $t = self::token(); $uid = (string) ( $t['user_id'] ?? '' );
		$items = self::items_of( $n, $slot ); if ( ! $items ) { return array( '', 'there’s no ' . self::label( $slot ) . ' for Week ' . $n ); }
		if ( self::buffer() || self::buffer_open( self::job( $key ) ?: array() ) ) {  /* SCOPE §112: the same post, through Buffer */
			if ( $slot === 'carousel' && count( $items ) > 1 ) { $media = array_map( function ( $it ) use ( $n ) { return array( 'image', self::image( $n, $it ) ); }, $items ); $type = 'carousel'; }
			elseif ( ! empty( $items[0]['video'] ) ) { $media = array( array( 'video', (string) $items[0]['video'] ) ); $type = 'reel'; }
			else { $media = array( array( 'image', self::image( $n, $items[0] ) ) ); $type = 'post'; }
			list( $link, $err ) = self::via_buffer( $key, self::caption( $n, $slot, $items ), $media, $type );
			return array( '', $err, $link );
		}
		$job = self::job( $key ) ?: array(); $cid = (string) ( $job['container'] ?? '' );
		if ( $cid !== '' ) {
			$st = self::status_of( $cid );
			if ( $st === 'PUBLISHED' ) { return array( (string) ( $job['media'] ?? '' ), '' ); }
			if ( $st === '' ) { return array( '', 'Instagram didn’t say whether the last try went out; checking again later' ); }  /* never a second post while the first is unknown (Greptile, PR #144) */
			if ( $st === 'ERROR' || $st === 'EXPIRED' ) { $cid = ''; }  /* only a container Instagram says can't be used is replaced */
		}
		if ( $cid === '' ) {
			$cap = self::caption( $n, $slot, $items );
			if ( $slot === 'carousel' ) {
				$kids = array();
				foreach ( $items as $it ) {
					list( , $j, $err ) = self::api( 'POST', $uid . '/media', array( 'image_url' => self::image( $n, $it ), 'is_carousel_item' => 'true' ) );
					if ( $err !== '' || empty( $j['id'] ) ) { return array( '', $err !== '' ? $err : 'Instagram made no slide' ); }
					$kids[] = (string) $j['id'];
				}
				foreach ( $kids as $k ) { $st = self::ready( $k ); if ( $st !== 'FINISHED' ) { return array( '', 'a slide isn’t ready (' . ( $st !== '' ? $st : 'no answer' ) . ')' ); } }
				list( , $j, $err ) = self::api( 'POST', $uid . '/media', array( 'media_type' => 'CAROUSEL', 'children' => implode( ',', $kids ), 'caption' => $cap ) );
			} elseif ( ! empty( $items[0]['video'] ) ) {  /* the week in 90 seconds as a Reel, also in the feed (SCOPE §109) */
				list( , $j, $err ) = self::api( 'POST', $uid . '/media', array( 'media_type' => 'REELS', 'video_url' => (string) $items[0]['video'], 'caption' => $cap, 'share_to_feed' => 'true', 'thumb_offset' => '1500' ) );
			} else {
				list( , $j, $err ) = self::api( 'POST', $uid . '/media', array( 'image_url' => self::image( $n, $items[0] ), 'caption' => $cap ) );
			}
			if ( $err !== '' || empty( $j['id'] ) ) { return array( '', $err !== '' ? $err : 'Instagram made no post' ); }
			$cid = (string) $j['id']; self::job_set( $key, array( 'container' => $cid ) );
		}
		$st = self::ready( $cid );
		if ( $st === 'PUBLISHED' ) { return array( '', '' ); }
		if ( $st !== 'FINISHED' ) { return array( '', 'the post isn’t ready (' . ( $st !== '' ? $st : 'no answer' ) . ')' ); }
		list( , $j, $err ) = self::api( 'POST', $uid . '/media_publish', array( 'creation_id' => $cid ) );
		if ( $err === '' && ! empty( $j['id'] ) ) { return array( (string) $j['id'], '' ); }
		if ( self::status_of( $cid ) === 'PUBLISHED' ) { return array( '', '' ); }  /* the reply was lost but the post went out */
		return array( '', $err !== '' ? $err : 'Instagram didn’t publish it' );
	}

	/**
	 * A player's share (SCOPE §103): one image post of the graphic at $image_url with $caption. array( link, error ). One post per $key: a sent
	 * key returns its link; a container from an earlier try is asked about first, as publish() does, so a lost reply is never posted twice.
	 */
	public static function share( $key, $caption, $image_url ) {
		$job = self::job( $key ) ?: array(); if ( ( $job['state'] ?? '' ) === 'sent' ) { return array( (string) ( $job['link'] ?? '' ), '' ); }
		if ( ! self::can_post() ) { return array( '', 'Instagram isn’t connected.' ); }
		$lock = 'dbd_ig_lock_' . $key;
		if ( ! add_option( $lock, time(), '', false ) ) { if ( time() - (int) get_option( $lock, 0 ) < 600 ) { return array( '', 'it’s already posting' ); } update_option( $lock, time(), false ); }
		try {
			/* read the record again now the lock is ours, from the database itself: a press that finished meanwhile has posted it, and this
			   request's option cache wouldn't show that (Greptile, PR #179; the other three clients' fresh_job()) */
			$job = self::fresh_share_job( $key ) ?: array(); if ( ( $job['state'] ?? '' ) === 'sent' ) { return array( (string) ( $job['link'] ?? '' ), '' ); }
			if ( ! empty( $job['bunsure'] ) && ( $job['err'] ?? '' ) === self::UNSURE_SHARE ) { self::job_set( $key, array( 'bunsure' => 0 ) ); }  /* pressed again after being told to look in Buffer */
			if ( self::buffer() || self::buffer_open( self::job( $key ) ?: array() ) ) {  /* SCOPE §112 */
				list( $link, $err ) = self::via_buffer( $key, (string) $caption, array( array( 'image', (string) $image_url ) ), 'post' );
				if ( $err !== '' ) { return array( '', self::share_fail( $key, strpos( $err, 'IN_PROGRESS' ) !== false ? 'Buffer is still posting it. Press Post again in a minute for its link.' : ( $err === self::UNSURE ? self::UNSURE_SHARE : $err ) ) ); }
				self::job_set( $key, array( 'state' => 'sent', 'link' => $link, 'sent_at' => time(), 'auto' => true ) );
				return array( $link, '' );
			}
			$t = self::token(); $uid = (string) ( $t['user_id'] ?? '' ); $cid = (string) ( $job['container'] ?? '' ); $media = '';
			if ( $cid !== '' ) {
				$st = self::status_of( $cid );
				if ( $st === '' ) { return array( '', 'Instagram didn’t say whether the last try went out; try again in a minute' ); }
				if ( $st === 'ERROR' || $st === 'EXPIRED' ) { $cid = ''; }
			}
			if ( $cid === '' ) {
				list( , $j, $err ) = self::api( 'POST', $uid . '/media', array( 'image_url' => (string) $image_url, 'caption' => (string) $caption ) );
				if ( $err !== '' || empty( $j['id'] ) ) { return array( '', self::share_fail( $key, $err !== '' ? $err : 'Instagram made no post' ) ); }
				$cid = (string) $j['id']; self::job_set( $key, array( 'container' => $cid ) );
			}
			$st = self::ready( $cid );
			if ( $st !== 'PUBLISHED' ) {
				if ( $st !== 'FINISHED' ) { return array( '', self::share_fail( $key, 'the post isn’t ready (' . ( $st !== '' ? $st : 'no answer' ) . ')' ) ); }
				list( , $j, $err ) = self::api( 'POST', $uid . '/media_publish', array( 'creation_id' => $cid ) );
				if ( $err === '' && ! empty( $j['id'] ) ) { $media = (string) $j['id']; }
				elseif ( self::status_of( $cid ) !== 'PUBLISHED' ) { return array( '', self::share_fail( $key, $err !== '' ? $err : 'Instagram didn’t publish it' ) ); }
			}
			$link = ''; if ( $media !== '' ) { list( , $j ) = self::api( 'GET', $media, array( 'fields' => 'permalink' ) ); $link = (string) ( $j['permalink'] ?? '' ); }
			self::job_set( $key, array( 'state' => 'sent', 'media' => $media, 'link' => $link, 'sent_at' => time(), 'auto' => true ) );
			return array( $link, '' );
		} finally { delete_option( $lock ); }
	}
	/**
	 * One post through Buffer (SCOPE §112): array( Instagram link, error ). $media is a list of array( 'image' or 'video', public address ).
	 * The record keeps Buffer's post (bpost) and uploads (bassets), so a lost answer is never posted twice: a retry asks Buffer about the
	 * post first; sent takes its link, sending or scheduled waits, error makes a new one. An error with IN_PROGRESS is asked about again
	 * in two minutes (retry()).
	 */
	private static function via_buffer( $key, $caption, $media, $type ) {
		$job = self::job( $key ) ?: array(); $what = $type === 'reel' ? 'the video' : ( count( $media ) > 1 ? 'the images' : 'the image' );
		if ( ! DBD_Buffer::connected() ) { return array( '', 'Buffer still has this post open; connect Buffer again to finish it' ); }
		if ( ! empty( $job['bunsure'] ) && empty( $job['bpost'] ) ) { return array( '', self::UNSURE ); }  /* never made again until someone has looked (Try again clears it) */
		$bp = (string) ( $job['bpost'] ?? '' );
		if ( $bp !== '' ) {
			list( $p, $err ) = DBD_Buffer::read( $bp );
			if ( $err !== '' || ! $p ) { return array( '', 'Buffer didn’t say whether the last try went out; checking again later' ); }  /* never a second post while the first is unknown */
			$st = (string) ( $p['status'] ?? '' );
			if ( $st === 'sent' ) { return array( (string) ( $p['externalLink'] ?? '' ), '' ); }
			if ( $st === 'sending' || $st === 'scheduled' ) { return array( '', 'Buffer is still posting it (IN_PROGRESS)' ); }
			if ( $st !== 'error' ) { return array( '', 'Buffer is holding the post as ' . ( $st !== '' ? $st : 'unknown' ) . '; look at it in Buffer' ); }
			self::job_set( $key, array( 'bpost' => '', 'bassets' => array() ) ); $job['bassets'] = array();  /* Buffer says it failed: a fresh upload and post */
			if ( ! self::buffer() ) { return array( '', 'Buffer couldn’t post it; the next try goes through the Meta app' ); }  /* switched back meanwhile */
		}
		/* the uploads: kept on the record, so a video still processing is asked about later, not sent again */
		$ids = array_values( (array) ( $job['bassets'] ?? array() ) ); $st = array();
		if ( count( $ids ) !== count( $media ) ) {
			$ids = array();
			foreach ( array_values( $media ) as $i => $m ) {
				$nm = basename( (string) parse_url( (string) $m[1], PHP_URL_PATH ) ); if ( $nm === '' || strpos( $nm, '.' ) === false ) { $nm = 'dbd-' . $key . '-' . ( $i + 1 ) . ( $m[0] === 'video' ? '.mp4' : '.jpg' ); }
				list( $id, $s, $err ) = DBD_Buffer::upload( $m[1], $nm ); if ( $err !== '' ) { return array( '', $err ); }
				$ids[] = $id; $st[ $id ] = $s;
			}
			self::job_set( $key, array( 'bassets' => $ids ) );
		}
		$pause = 5;
		for ( $i = 0; count( array_filter( $ids, function ( $id ) use ( $st ) { return ( $st[ $id ] ?? '' ) === 'ready'; } ) ) < count( $ids ); $i++ ) {
			if ( in_array( 'failed', $st, true ) ) { self::job_set( $key, array( 'bassets' => array() ) ); return array( '', 'Buffer couldn’t take ' . $what . '; it’s sent again on the next try' ); }
			if ( $i > 0 ) { if ( $i > 3 ) { return array( '', 'Buffer is still processing ' . $what . ' (IN_PROGRESS)' ); } call_user_func( self::$wait, $pause ); $pause *= 2; }
			list( $st, $err ) = DBD_Buffer::assets( $ids ); if ( $err !== '' ) { return array( '', $err ); }
		}
		/* the post, published now; a carousel Buffer won't take goes out as its first slide alone */
		$assets = array_map( function ( $m, $id ) { return array( $m[0], $id ); }, array_values( $media ), $ids );
		/* marked first: if the answer is lost the record knows a post may exist, and nothing makes another blindly (Greptile, PR #194) */
		self::job_set( $key, array( 'bunsure' => time() ) );
		list( $p, $err, $sure ) = DBD_Buffer::create( $caption, $assets, $type ) + array( null, '', true );
		if ( $err !== '' && $sure && $type === 'carousel' ) {  /* only a carousel Buffer plainly refused */
			list( $p, $e2, $sure ) = DBD_Buffer::create( $caption, array( $assets[0] ), 'post' ) + array( null, '', true );
			if ( $e2 === '' ) { self::job_set( $key, array( 'single' => 'Buffer didn’t take the carousel, so the first slide went alone: ' . rtrim( $err, '.' ) ) ); }
			$err = $e2;
		}
		if ( $err !== '' ) {
			if ( ! $sure ) { return array( '', self::UNSURE ); }
			self::job_set( $key, array( 'bunsure' => 0 ) ); return array( '', $err );
		}
		self::job_set( $key, array( 'bpost' => (string) $p['id'], 'bunsure' => 0, 'via' => 'buffer' ) );
		for ( $i = 0; $i < 7; $i++ ) {
			$s = (string) ( $p['status'] ?? '' ); $link = (string) ( $p['externalLink'] ?? '' );
			if ( $s === 'sent' && ( $link !== '' || $i >= 2 ) ) { return array( $link, '' ); }  /* the link can lag the send a little */
			if ( $s === 'error' ) { self::job_set( $key, array( 'bpost' => '', 'bassets' => array() ) ); return array( '', 'Buffer couldn’t post it: ' . (string) ( $p['error']['message'] ?? 'no reason given' ) ); }
			call_user_func( self::$wait, 5 );
			list( $q, $e ) = DBD_Buffer::read( (string) $p['id'] ); if ( $e === '' && $q ) { $p = $q; }
		}
		return ( $p['status'] ?? '' ) === 'sent' ? array( (string) ( $p['externalLink'] ?? '' ), '' ) : array( '', 'Buffer is still posting it (IN_PROGRESS)' );
	}

	private static function fresh_share_job( $key ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) { return self::job( $key ); }
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPT_JOB . $key ) );
		$j = $v === null ? null : maybe_unserialize( $v ); return is_array( $j ) ? $j : null;
	}
	private static function share_fail( $key, $err ) { self::job_set( $key, array( 'state' => 'failed: ' . $err, 'err' => $err ) ); return $err; }

	/** The booked post: published once, retried on failure. $force posts now whatever the time (Post now, Try again). */
	public static function send( $key, $force = false ) {
		$kp = self::parse( $key ); $job = self::job( $key ); if ( ! $kp || ! $job ) { return; }
		$st = (string) $job['state']; if ( ! $force && $st !== 'booked' && strpos( $st, 'retrying' ) !== 0 ) { return; }
		if ( $st === 'sent' ) { return; }
		$force = $force || ! empty( $job['force'] );  /* Try again on the tab overrides the cutoff */
		if ( ! ( empty( $job['auto'] ) ? self::on() : self::can_post() ) ) { self::job_set( $key, array( 'state' => 'not posted: Instagram posting is off or not connected' ) ); return; }  /* Auto publish needs only the connection */
		list( $season, $n, $slot ) = $kp;
		if ( (int) DBD_Data::season() !== $season ) { self::job_set( $key, array( 'state' => 'not posted: a new season started' ) ); return; }
		if ( ! $force && time() > (int) ( $job['slot_at'] ?? $job['at'] ?? 0 ) + self::LATE ) { self::job_set( $key, array( 'state' => 'not posted: more than a day late' ) ); return; }  /* retries too (Greptile, PR #144) */
		$lock = 'dbd_ig_lock_' . $key;
		if ( ! add_option( $lock, time(), '', false ) ) { if ( time() - (int) get_option( $lock, 0 ) < 600 ) { return; } update_option( $lock, time(), false ); }
		try {
			list( $media, $err, $link ) = self::publish( $key ) + array( '', '', '' );
			if ( $err !== '' ) { return self::retry( $key, $err ); }
			if ( $link === '' && $media !== '' ) { list( , $j ) = self::api( 'GET', $media, array( 'fields' => 'permalink' ) ); $link = (string) ( $j['permalink'] ?? '' ); }
			self::job_set( $key, array( 'state' => 'sent', 'media' => $media, 'link' => $link, 'sent_at' => time(), 'force' => false ) );
		} finally { delete_option( $lock ); }
	}
	private static function retry( $key, $err ) {
		$job = self::job( $key ) ?: array(); $t = (int) ( $job['tries'] ?? 0 ) + 1;
		$wait = strpos( $err, 'IN_PROGRESS' ) !== false ? 120 : self::RETRY;  /* a video still being processed is asked about again in two minutes (SCOPE §109) */
		if ( $t < self::TRIES ) { self::job_set( $key, array( 'tries' => $t, 'state' => 'retrying: ' . $err ) ); wp_schedule_single_event( time() + $wait, self::HOOK, array( $key ) ); return; }
		self::job_set( $key, array( 'tries' => $t, 'state' => 'failed: ' . $err ) );
		$kp = self::parse( $key );
		wp_mail( DBD_Email::test_to(), 'Down by Down: Instagram didn’t take ' . self::label( $kp[2] ?? 'carousel' ) . ' for Week ' . (int) ( $kp[1] ?? 0 ),
			'It failed ' . self::TRIES . " times over an hour.\n\nThe last error: $err\n\nTry again on the Share pack tab: " . admin_url( 'admin.php?page=down-by-down-share' ) . "\n" );
	}

	/* ------------------------------------------------------------------ the tab */

	/** Week $n's posts for the settings box: slot => array( dot, text, link, try-again key ). */
	public static function week_rows( $n ) {
		$season = (int) DBD_Data::season(); $out = array(); $when = function ( $ts ) { return wp_date( 'l, M j, g:i A', (int) $ts ); };
		foreach ( array_keys( self::plan( $n ) ) as $sl ) {
			$key = self::key( $season, $n, $sl ); $j = self::job( $key ); $lab = ucfirst( self::LABEL[ $sl ] ); $st = (string) ( $j['state'] ?? '' );
			if ( ! $j ) { $out[ $sl ] = array( '', $lab . ': ' . $when( self::slot_time( $n, $sl ) ) . ', not booked yet', '', '' ); }
			elseif ( $st === 'sent' ) { $out[ $sl ] = array( 'ok', $lab . ': posted ' . ( ( $j['via'] ?? '' ) === 'buffer' ? 'through Buffer ' : '' ) . $when( $j['sent_at'] ?? $j['at'] ) . ( ! empty( $j['single'] ) ? ' (' . $j['single'] . ')' : '' ), (string) ( $j['link'] ?? '' ), '' ); }
			elseif ( $st === 'booked' ) { $out[ $sl ] = array( 'ok', $lab . ': booked for ' . $when( $j['at'] ), '', '' ); }
			elseif ( strpos( $st, 'retrying' ) === 0 ) { $out[ $sl ] = array( 'warn', $lab . ': retrying, ' . substr( $st, 10 ), '', '' ); }
			elseif ( strpos( $st, 'failed' ) === 0 ) { $out[ $sl ] = array( 'bad', $lab . ': didn’t post, ' . substr( $st, 8 ), '', $key ); }
			else { $out[ $sl ] = array( '', $lab . ': ' . $st, '', '' ); }
		}
		return $out;
	}

	/** The status line at the top of the tab: array( dot, text, link, try-again key ), or null when posting is off. */
	public static function line( $n ) {
		if ( ! self::settings()['on'] ) { return null; }
		if ( self::token() && ! DBD_Card::jpg_ok() ) { return array( 'bad', 'Instagram: ' . lcfirst( self::warning() ), '', '' ); }
		if ( self::settings()['via'] === 'buffer' && ! self::buffer() ) { return array( 'bad', 'Instagram is set to post through Buffer, but Buffer isn’t connected. Paste a key in the settings.', '', '' ); }
		if ( ! self::connected() ) { return self::token() ? array( 'bad', 'Instagram: the token ran out. Paste a new one in the settings.', '', '' ) : array( '', 'Instagram isn’t connected yet. Paste a token in the settings.', '', '' ); }
		$season = (int) DBD_Data::season(); $when = function ( $ts ) { return wp_date( 'l, M j, g:i A', (int) $ts ); }; $last = null; $next = null;
		foreach ( array_keys( self::plan( $n ) ) as $sl ) {
			$key = self::key( $season, $n, $sl ); $j = self::job( $key ); $st = (string) ( $j['state'] ?? '' );
			if ( strpos( $st, 'failed' ) === 0 ) { return array( 'bad', 'Instagram didn’t take ' . self::LABEL[ $sl ] . ': ' . substr( $st, 8 ), '', $key ); }
			if ( $st === 'sent' ) { $last = array( $sl, $j ); }
			if ( ! $next && ( $st === 'booked' || strpos( $st, 'retrying' ) === 0 ) ) { $next = array( $sl, $j ); }
		}
		$txt = 'Instagram: ' . ( $last ? 'posted ' . self::LABEL[ $last[0] ] . ' ' . $when( $last[1]['sent_at'] ?? $last[1]['at'] ) . '.' : 'nothing posted for Week ' . (int) $n . ' yet.' )
			. ( $next ? ' Next: ' . self::LABEL[ $next[0] ] . ', ' . $when( $next[1]['at'] ) . '.' : '' );
		$link = (string) ( $last[1]['link'] ?? '' ); $warn = self::warning();
		return $warn !== '' ? array( 'warn', $txt . ' ' . $warn, $link, '' ) : array( 'ok', $txt, $link, '' );
	}

	/**
	 * Auto publish (SCOPE §81): post this item now. Its record is set to go right away (a booked day's record is taken over, so that day
	 * finds it sent and posts nothing), then the post runs in the background, since Instagram can take minutes. Returns '' or why not.
	 */
	public static function auto( $key ) {
		if ( ! self::parse( $key ) ) { return 'not a post key'; }
		if ( ! self::can_post() ) { return 'Instagram isn’t connected.'; }
		$j = self::job( $key ); if ( ( $j['state'] ?? '' ) === 'sent' ) { return ''; }
		$f = array( 'state' => 'booked', 'at' => time(), 'tries' => 0, 'force' => true, 'auto' => true );
		if ( ! $j ) { add_option( self::OPT_JOB . $key, $f + array( 'slot_at' => time() ), '', false ); } else { self::job_set( $key, $f ); }
		/* any booking for this post (its day, or a retry due soon) goes, or WordPress would refuse the new one as a duplicate and the post would
		   wait for it; a booking that still fails posts during the press instead (Greptile, PR #149) */
		wp_clear_scheduled_hook( self::HOOK, array( $key ) );
		$ok = wp_schedule_single_event( time(), self::HOOK, array( $key ) );
		if ( $ok === false ) { self::send( $key, true ); return ''; }
		if ( function_exists( 'spawn_cron' ) ) { spawn_cron(); }
		return '';
	}

	private static function back( $args ) { wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'down-by-down-share' ), $args ), admin_url( 'admin.php' ) ) . '#dbd-pack-settings' ); exit; }

	/** "Post the next one now": the newest week's first post not yet out, right away. */
	public static function now_action() {
		check_admin_referer( 'dbd_ig_now' ); if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'No.' ); }
		if ( ! self::on() ) { self::back( array( 'pack' => 'igerror', 'pack_err' => rawurlencode( 'Switch Instagram posting on and connect it first.' ) ) ); }
		$key = self::next_key(); if ( ! $key ) { self::back( array( 'pack' => 'igerror', 'pack_err' => rawurlencode( 'Every post for this week is out.' ) ) ); }
		if ( ! self::job( $key ) ) { add_option( self::OPT_JOB . $key, array( 'state' => 'booked', 'at' => time(), 'slot_at' => time(), 'tries' => 0 ), '', false ); }
		self::send( $key, true ); $j = self::job( $key );
		self::back( ( $j['state'] ?? '' ) === 'sent' ? array( 'pack' => 'igposted' ) : array( 'pack' => 'igerror', 'pack_err' => rawurlencode( 'Instagram didn’t take it: ' . (string) ( $j['state'] ?? '' ) ) ) );
	}
	/** The newest week's first post that isn't out yet, or ''. */
	public static function next_key() {
		$n = DBD_Pack::newest(); if ( ! $n ) { return ''; } $season = (int) DBD_Data::season();
		foreach ( array_keys( self::plan( $n ) ) as $sl ) { $k = self::key( $season, $n, $sl ); if ( ( self::job( $k )['state'] ?? '' ) !== 'sent' ) { return $k; } }
		return '';
	}
	public static function again_url( $key ) { return wp_nonce_url( admin_url( 'admin-post.php?action=dbd_ig_again&key=' . rawurlencode( $key ) ), 'dbd_ig_again_' . $key ); }
	public static function again_action() {
		$key = sanitize_text_field( wp_unslash( (string) ( $_GET['key'] ?? '' ) ) ); check_admin_referer( 'dbd_ig_again_' . $key ); if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'No.' ); }
		if ( ! self::parse( $key ) || ! self::job( $key ) ) { self::back( array( 'pack' => 'igerror', 'pack_err' => rawurlencode( 'That post isn’t there.' ) ) ); }
		self::job_set( $key, array( 'state' => 'retrying: again', 'tries' => 0, 'force' => true, 'bunsure' => 0 ) ); wp_schedule_single_event( time(), self::HOOK, array( $key ) );  /* Try again after looking in Buffer */
		self::back( array( 'pack' => 'igagain' ) );
	}
}
