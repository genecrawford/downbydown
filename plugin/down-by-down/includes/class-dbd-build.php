<?php
/**
 * The site starts the data build (SCOPE §104). GitHub starts the hourly Build data run only now and then (39 of 336 over Nov 17–30, 2026),
 * so every hour at :07, September through February, the site asks GitHub when the last run started. If one started in the last
 * 45 minutes it leaves it alone; otherwise it starts one with "force" off, so the workflow's own check still decides whether anything is
 * new (nothing new: it stops in seconds, commits nothing and doesn't call the site). GitHub's own schedule stays as a second way in.
 *   - The key: a fine-grained personal access token for the repository only, with Actions: Read and write, pasted on the Data tab.
 *     It is kept in its own option (not autoloaded) and never printed again, only its last four characters.
 *   - The repository and branch come from the data source address (raw.githubusercontent.com/{owner}/{repo}/{branch}/data/).
 *   - Start a build now runs a full build (force on), the same as Run workflow on GitHub.
 *   - Clearing the key stops it.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class DBD_Build {
	const OPT_KEY   = 'dbd_gh_key';        /* array( key, last4, expires, set_at ) */
	const OPT_STATE = 'dbd_build_state';   /* the last check: at, did (started|left|refused|failed|nokey), msg, fails, run */
	const HOOK      = 'dbd_build_check';
	const WORKFLOW  = 'build-data.yml';
	const API       = 'https://api.github.com/';
	const QUIET     = 2700;                /* a run that started in the last 45 minutes is left alone */
	const MONTHS    = array( 9, 10, 11, 12, 1, 2 );  /* the workflow's own cron months */
	const UA        = 'DownByDown/2 data build';

	/** The harness sets these: a stand-in for wp_remote_request( $method, $url, $args ), and the clock. */
	public static $http = null;
	public static $now = null;

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'hourly' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) { self::schedule(); }
		add_action( 'admin_post_dbd_build_now', array( __CLASS__, 'now_action' ) );
		add_action( 'admin_post_dbd_gh_key', array( __CLASS__, 'key_action' ) );
		add_action( 'admin_post_dbd_gh_key_remove', array( __CLASS__, 'remove_action' ) );
	}
	/** Every hour at :07, off GitHub's :37 and the top of the hour. */
	public static function schedule() {
		$t = self::time(); $next = (int) ( floor( $t / 3600 ) * 3600 ) + 7 * 60; if ( $next <= $t ) { $next += 3600; }
		wp_schedule_event( $next, 'hourly', self::HOOK );
	}
	public static function unschedule() { wp_clear_scheduled_hook( self::HOOK ); }
	private static function time() { return (int) ( self::$now ?? time() ); }

	/* ------------------------------------------------------------------ the repository and the key */

	/** array( owner/repo, branch ) from the data source address, or the plugin's own repository. */
	public static function repo() {
		$src = class_exists( 'DBD_Sync' ) ? DBD_Sync::source() : DBD_DEFAULT_SOURCE;
		if ( preg_match( '#^https://raw\.githubusercontent\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)/([A-Za-z0-9_./-]+?)/data/?$#', (string) $src, $m ) ) { return array( $m[1] . '/' . $m[2], $m[3] ); }
		return array( 'genecrawford/downbydown', 'main' );
	}
	public static function key() { $k = get_option( self::OPT_KEY, null ); return is_array( $k ) && ! empty( $k['key'] ) ? $k : null; }
	public static function state() { $s = get_option( self::OPT_STATE, null ); return is_array( $s ) ? $s : array(); }
	private static function set_state( $f ) { update_option( self::OPT_STATE, array_merge( self::state(), $f ), false ); }

	/** A GitHub API call: array( status, decoded body, response headers, error ''). $key: the key to use (the saved one by default). */
	public static function call( $method, $path, $body = null, $key = null ) {
		$k = $key ?? ( self::key()['key'] ?? '' );
		$args = array( 'method' => $method, 'timeout' => 15, 'headers' => array( 'Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => self::UA ) );
		if ( $k !== '' ) { $args['headers']['Authorization'] = 'Bearer ' . $k; }
		if ( $body !== null ) { $args['headers']['Content-Type'] = 'application/json'; $args['body'] = wp_json_encode( $body ); }
		$url = self::API . ltrim( $path, '/' );
		$r = self::$http ? call_user_func( self::$http, $method, $url, $args ) : wp_remote_request( $url, $args );
		if ( is_wp_error( $r ) || ! is_array( $r ) ) { return array( 0, array(), array(), 'GitHub could not be reached' . ( is_object( $r ) && method_exists( $r, 'get_error_message' ) ? ': ' . $r->get_error_message() : '' ) ); }
		$code = (int) wp_remote_retrieve_response_code( $r ); $j = json_decode( (string) wp_remote_retrieve_body( $r ), true ); $j = is_array( $j ) ? $j : array();
		$h = array(); $hd = wp_remote_retrieve_headers( $r ); foreach ( ( is_array( $hd ) || $hd instanceof Traversable ) ? $hd : array() as $hk => $hv )  /* a case-insensitive dictionary object, iterated, never cast */ { $h[ strtolower( (string) $hk ) ] = is_array( $hv ) ? (string) reset( $hv ) : (string) $hv; }
		$why = (string) ( $j['message'] ?? '' );
		return array( $code, $j, $h, ( $code >= 200 && $code < 300 ) ? '' : 'GitHub answered ' . $code . ( $why !== '' ? ': ' . $why : '' ) );
	}

	/** When a key runs out: GitHub sends it on every answer; 0 when it never expires or didn't say. */
	private static function expiry( $h ) { $e = (string) ( $h['github-authentication-token-expiration'] ?? '' ); $t = $e !== '' ? strtotime( $e ) : false; return $t ? (int) $t : 0; }

	/**
	 * Check a key and keep it: '' or what went wrong. It must read the Build data workflow (a key without access to the repository gets 404).
	 * Starting runs needs Actions: write, which GitHub only shows by refusing a start; the first hourly check says so if it's missing.
	 */
	public static function save_key( $key ) {
		$key = trim( (string) $key ); if ( $key === '' ) { return 'Paste a key first.'; }
		if ( ! preg_match( '/^[A-Za-z0-9_]{20,255}$/', $key ) ) { return 'That doesn’t look like a GitHub key.'; }
		list( $repo ) = self::repo();
		list( $code, , $h, $err ) = self::call( 'GET', 'repos/' . $repo . '/actions/workflows/' . self::WORKFLOW, null, $key );
		if ( $err !== '' ) { return $code === 404 ? 'GitHub says this key can’t see ' . $repo . '. Make it for that repository.' : ( $code === 401 ? 'GitHub doesn’t accept this key.' : $err ); }
		update_option( self::OPT_KEY, array( 'key' => $key, 'last4' => substr( $key, -4 ), 'expires' => self::expiry( $h ), 'set_at' => self::time() ), false );
		self::set_state( array( 'fails' => 0, 'at' => 0, 'did' => '', 'msg' => '' ) );  /* a new key starts clean: an old refusal isn't its (Greptile, PR #180) */
		return '';
	}
	public static function remove_key() { delete_option( self::OPT_KEY ); }

	/* ------------------------------------------------------------------ the hourly check */

	/** The workflow's latest run: array( id, created (timestamp), event, status, conclusion, url ), or null. */
	public static function last_run() {
		list( $repo, $branch ) = self::repo();  /* only runs on the data's branch publish data: a dry run on another branch is no reason to wait (Greptile, PR #180) */
		list( , $j, , $err ) = self::call( 'GET', 'repos/' . $repo . '/actions/workflows/' . self::WORKFLOW . '/runs?per_page=1&branch=' . rawurlencode( $branch ) );
		$r = $j['workflow_runs'][0] ?? null; if ( $err !== '' || ! $r ) { return null; }
		return array( 'id' => (int) $r['id'], 'created' => (int) strtotime( (string) $r['created_at'] ), 'event' => (string) ( $r['event'] ?? '' ), 'status' => (string) ( $r['status'] ?? '' ), 'conclusion' => (string) ( $r['conclusion'] ?? '' ), 'url' => (string) ( $r['html_url'] ?? '' ) );
	}

	public static function in_season( $t = null ) { return in_array( (int) gmdate( 'n', (int) ( $t ?? self::time() ) ), self::MONTHS, true ); }

	/** WP-Cron, every hour: in season and with a key, start a run unless one started in the last 45 minutes. */
	public static function hourly() {
		if ( ! self::key() || ! self::in_season() ) { return; }
		self::check( false );
	}

	/**
	 * Start a run, or leave GitHub's alone: what was done, as array( did, message ), kept as the last check.
	 * $full: Start a build now (force on, and never left alone for a recent run).
	 */
	public static function check( $full = false ) {
		$now = self::time(); $k = self::key();
		if ( ! $k ) { $out = array( 'nokey', 'The site can’t start builds without a GitHub key. Add one under Advanced.' ); self::set_state( array( 'at' => $now, 'did' => $out[0], 'msg' => $out[1] ) ); return $out; }
		list( $repo, $branch ) = self::repo(); $fails = (int) ( self::state()['fails'] ?? 0 );
		$last = self::last_run();
		if ( ! $full && $last && $now - $last['created'] < self::QUIET ) {
			$out = array( 'left', 'A run started ' . max( 1, (int) round( ( $now - $last['created'] ) / 60 ) ) . ' minutes earlier, so the site left it alone.' );
			self::set_state( array( 'at' => $now, 'did' => 'left', 'msg' => $out[1], 'fails' => 0 ) ); return $out;
		}
		list( $code, , $h, $err ) = self::call( 'POST', 'repos/' . $repo . '/actions/workflows/' . self::WORKFLOW . '/dispatches', array( 'ref' => $branch, 'inputs' => array( 'force' => $full ? 'true' : 'false' ) ) );
		if ( $err === '' ) {
			$e = self::expiry( $h ); if ( $e && $e !== (int) ( $k['expires'] ?? 0 ) ) { $k['expires'] = $e; update_option( self::OPT_KEY, $k, false ); }
			$msg = $full ? 'Started a full build.' : ( $last ? 'No run since ' . self::when( $last['created'] ) . ', so the site started one.' : 'The site started a run.' );
			self::set_state( array( 'at' => $now, 'did' => 'started', 'msg' => $msg, 'fails' => 0, 'started_at' => $now ) ); return array( 'started', $msg );
		}
		$refused = in_array( $code, array( 401, 403, 404 ), true );
		$msg = $refused ? ( $code === 401 ? 'GitHub refused the key (it may have expired or been deleted). Make a new one and paste it under Advanced.' : 'GitHub refused to start the build: the key needs Actions: Read and write on ' . $repo . '.' ) : 'Couldn’t start the build: ' . $err . '.';
		self::set_state( array( 'at' => $now, 'did' => $refused ? 'refused' : 'failed', 'msg' => $msg, 'fails' => $fails + 1 ) );
		return array( $refused ? 'refused' : 'failed', $msg );
	}

	/** A time in the site's zone, "Dec 1, 6:38 PM", or "today at 6:38 PM". */
	public static function when( $t ) {
		$t = (int) $t; if ( ! $t ) { return ''; }
		$fmt = function ( $f ) use ( $t ) { return function_exists( 'wp_date' ) ? wp_date( $f, $t ) : gmdate( $f, $t ); };
		return $fmt( 'Y-m-d' ) === ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d', self::time() ) : gmdate( 'Y-m-d', self::time() ) ) ? 'today at ' . $fmt( 'g:i A' ) : $fmt( 'M j, g:i A' );
	}

	/** GitHub's last run in words, for the Data tab: kept for two minutes so the tab doesn't ask GitHub on every view. */
	public static function last_run_text() {
		$c = get_transient( 'dbd_build_last' ); if ( is_array( $c ) ) { return $c; }
		$r = self::last_run(); if ( ! $r ) { return array( '', '' ); }
		$st = self::state(); $ours = ! empty( $st['started_at'] ) && abs( $r['created'] - (int) $st['started_at'] ) < 180 && $r['event'] === 'workflow_dispatch';
		$how = $r['event'] === 'schedule' ? 'on GitHub’s schedule' : ( $ours ? 'started by this site' : 'started by hand' );
		if ( $r['status'] !== 'completed' ) { $res = 'running now'; }
		elseif ( $r['conclusion'] !== 'success' ) { $res = 'it ' . ( $r['conclusion'] !== '' ? $r['conclusion'] : 'failed' ); }
		else {
			list( $repo ) = self::repo(); list( , $j ) = self::call( 'GET', 'repos/' . $repo . '/actions/runs/' . $r['id'] . '/jobs' ); $built = null;
			$synced = false;
			foreach ( (array) ( $j['jobs'] ?? array() ) as $job ) {
				if ( ( $job['name'] ?? '' ) !== 'build' ) { continue; } $built = ( $job['conclusion'] ?? '' ) === 'success';
				foreach ( (array) ( $job['steps'] ?? array() ) as $sp ) { if ( ( $sp['name'] ?? '' ) === 'Tell the site to sync' && ( $sp['conclusion'] ?? '' ) === 'success' ) { $synced = true; } }
			}
			/* a build that succeeds may still have had nothing new to publish (or stopped on a missing nflverse file): only the sync step says it published (Greptile, PR #180) */
			$res = $built === false ? 'stopped after the check (nothing new)' : ( $synced ? 'built new data, then the site synced' : 'ran, with nothing new to publish' );
		}
		$out = array( ucfirst( self::when( $r['created'] ) ) . ', ' . $how . ': ' . $res . '.', $r['url'] );
		set_transient( 'dbd_build_last', $out, 120 ); return $out;
	}

	/** What Needs a look on the Overview shows: array( array( dot, text ) ). */
	public static function warnings() {
		$a = array(); $k = self::key(); $st = self::state();
		if ( ! $k ) { if ( self::in_season() ) { $a[] = array( 'warn', 'The site can’t start the data build without a GitHub key, so new games wait for GitHub’s own schedule.' ); } return $a; }
		if ( ( $st['did'] ?? '' ) === 'refused' ) { $a[] = array( 'bad', (string) $st['msg'] ); }
		elseif ( (int) ( $st['fails'] ?? 0 ) >= 3 ) { $a[] = array( 'bad', 'The site’s last ' . (int) $st['fails'] . ' tries to start the data build failed: ' . (string) ( $st['msg'] ?? '' ) ); }
		$e = (int) ( $k['expires'] ?? 0 );
		if ( $e && $e - self::time() < 14 * DAY_IN_SECONDS ) { $a[] = array( $e < self::time() ? 'bad' : 'warn', 'The GitHub key for the data build ' . ( $e < self::time() ? 'expired' : 'expires' ) . ' ' . self::when( $e ) . '. Make a new one and paste it under Data → Advanced.' ); }
		return $a;
	}

	/* ------------------------------------------------------------------ the Data tab's buttons */

	private static function back( $args ) { wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=down-by-down-data' ) ) . '#dbd-build' ); exit; }
	public static function now_action() {
		check_admin_referer( 'dbd_build_now' ); if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'No.' ); }
		list( $did ) = self::check( true ); delete_transient( 'dbd_build_last' );
		self::back( array( 'build' => $did ) );
	}
	public static function key_action() {
		check_admin_referer( 'dbd_gh_key' ); if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'No.' ); }
		$err = self::save_key( wp_unslash( (string) ( $_POST['dbd_gh_key'] ?? '' ) ) );
		if ( $err !== '' ) { set_transient( 'dbd_gh_key_err', $err, 300 ); }
		wp_safe_redirect( add_query_arg( array( 'ghkey' => $err === '' ? 'saved' : 'bad' ), admin_url( 'admin.php?page=down-by-down-data' ) ) . '#dbd-advanced' ); exit;
	}
	public static function remove_action() {
		check_admin_referer( 'dbd_gh_key_remove' ); if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'No.' ); }
		self::remove_key();
		wp_safe_redirect( add_query_arg( array( 'ghkey' => 'removed' ), admin_url( 'admin.php?page=down-by-down-data' ) ) . '#dbd-advanced' ); exit;
	}
}
