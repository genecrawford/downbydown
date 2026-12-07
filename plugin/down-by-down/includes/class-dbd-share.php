<?php
/**
 * Share a player from the WordPress toolbar (SCOPE §103). On a player's page (offense or defender), a site admin gets a Share player item in
 * the toolbar. It opens a panel with a 1080 × 1350 graphic of his best stat, buttons for his best three, the post's text, Share…, Download
 * and Copy, Post now to Down by Down's own four accounts, and compose links for whatever accounts the admin's browser is logged into.
 *   - The tiles: the same ones his page shows, built here for both the page and the graphic, so the graphic never says something his page doesn't.
 *   - The best stat: the tile with the best "Nth of N" rank; a tie goes to the stat fans quote first (FIRST), then the page's order.
 *     Snap share, "Thrown at him" and catches allowed are never picked (SKIP).
 *   - Nothing of this is printed for a visitor: the toolbar is drawn only for logged-in users, and the item, panel and data only for admins.
 *     Cloudflare caches player pages for visitors, which is why none of it is in the page itself.
 *   - The graphic is a card key, share-{player id}-{stat}-{look}, cached and pruned like the tall graphics; the week's look is the Share pack's.
 *   - Post now goes one network per request (Instagram and Threads can take half a minute each), through each client's share(); a network
 *     keeps one post per player per week (share-{season}-w{N}-{id}), so a second press can't post him twice.
 *   - A finished game's page (SCOPE §111) gets Share game: the final, the play that decided it and the game's leaders, each posted once per
 *     network (share-{season}-game-{id}-{which}).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class DBD_Share {
	/** Never the pick: they rank how much he plays or is thrown at, not how well. */
	const SKIP = array( 'o' => array( 'snap' ), 'd' => array( 'snap', 'tgt', 'cmp' ) );
	/** A tie goes to the stat fans quote first, by tile key; the rest keep the page's order. */
	const FIRST = array(
		'rec'   => array( 'yds', 'td', 'rec', 'tsh', 'tgt', 'yac', 'epat', 'adot' ),
		'rb'    => array( 'ruy', 'rutd', 'expl', 'tpg', 'car', 'tgt', 'epatch' ),
		'qb'    => array( 'py', 'ptd', 'epadb', 'any', 'cmp', 'ruy', 'att', 'sack' ),
		'front' => array( 'sk', 'prs', 'qbh', 'ff', 'tfl', 'hur', 'tkl' ),
		'lb'    => array( 'tkl', 'sk', 'tfl', 'prs', 'pd', 'rate' ),
		'db'    => array( 'int', 'pd', 'rate', 'yds', 'tkl' ),
	);
	/** A defender's tiles by role, in the page's order. */
	const ROLE_TILES = array( 'front' => array( 'prs', 'sk', 'qbh', 'tfl', 'tkl', 'ff', 'hur', 'snap' ), 'lb' => array( 'tkl', 'tfl', 'sk', 'prs', 'tgt', 'rate', 'pd', 'snap' ), 'db' => array( 'tgt', 'cmp', 'yds', 'rate', 'int', 'pd', 'tkl', 'snap' ) );
	const ROLE_NAME = array( 'front' => 'pass rushers and linemen', 'lb' => 'linebackers', 'db' => 'defensive backs' );
	/** The words a stat takes in the post's text, where the tile's own would read badly after the number. */
	const SAY = array( 'adot' => 'air yards per target', 'sack' => 'sacks taken', 'tpg' => 'touches a game', 'any' => 'ANY/A', 'rate' => 'passer rating allowed' );
	/** One of a thing, for a count of 1. */
	const ONE = array( 'targets' => 'target', 'receptions' => 'reception', 'receiving touchdowns' => 'receiving touchdown', 'carries' => 'carry', 'rushing touchdowns' => 'rushing touchdown',
		'explosive plays' => 'explosive play', 'attempts' => 'attempt', 'touchdown passes' => 'touchdown pass', 'sacks taken' => 'sack taken', 'pressures' => 'pressure', 'sacks' => 'sack',
		'QB hits' => 'QB hit', 'tackles for loss' => 'tackle for loss', 'tackles' => 'tackle', 'forced fumbles' => 'forced fumble', 'hurries' => 'hurry', 'interceptions' => 'interception', 'passes defended' => 'pass defended' );
	const NETS = array( 'ig' => 'Instagram', 'bsky' => 'Bluesky', 'x' => 'X', 'th' => 'Threads' );
	const NONCE = 'dbd_share';

	/** The harness sets this: true draws the toolbar item and panel as for an admin, false as for a visitor. */
	public static $admin = null;

	public static function init() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'bar' ), 90 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 30 );
		add_action( 'wp_footer', array( __CLASS__, 'footer' ) );
		add_action( 'wp_ajax_dbd_share_post', array( __CLASS__, 'post_action' ) );
	}

	public static function admin() { return self::$admin ?? ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ); }

	/* ------------------------------------------------------------------ the tiles, for the page and the graphic */

	/**
	 * An offense player's eight tiles, as his page shows them: array( label, value, second line, key, what it ranks ), plus 'r' (rank),
	 * 'n' (the pool) and 'tie' when he's ranked. $p: his record, $a: his team.
	 */
	public static function offense_tiles( $p, $a ) {
		$W = $p['weeks'] ?? array();
		$played = array_unique( array_merge( array_map( function ( $w ) { return (int) $w['week']; }, $W ), array_filter( array_map( 'intval', array_keys( $p['snaps'] ?? array() ) ), function ( $wk ) use ( $p, $a ) { return DBD_Data::stats_posted( $p['snapteam'][ (string) $wk ] ?? $a, $wk ); } ) ) );
		$gp = max( 1, count( $played ) );
		$sum = function ( $k ) use ( $W ) { $s = 0; foreach ( $W as $w ) { $s += (float) ( $w[ $k ] ?? 0 ); } return $s; };
		$avg = function ( $k ) use ( $W, $gp ) { $s = 0; foreach ( $W as $w ) { $s += (float) ( $w[ $k ] ?? 0 ); } return $s / $gp; };
		$pct = function ( $v ) { return is_finite( $v ) && ! is_nan( $v ) ? round( $v * 100 ) . '%' : '-'; };
		$f1  = function ( $v ) { return is_finite( $v ) && ! is_nan( $v ) ? number_format( $v, 1 ) : '-'; };
		$sgn = function ( $v, $d = 2 ) { return ( $v > 0 ? '+' : '' ) . number_format( $v, $d ); };
		$div = function ( $n, $d ) { return $d ? $n / $d : NAN; };
		$grp = $p['pos'] === 'QB' ? 'qb' : ( in_array( $p['pos'], array( 'RB', 'FB' ), true ) ? 'rb' : 'rec' );
		$snapAvg = ! empty( $p['snaps'] ) ? array_sum( $p['snaps'] ) / count( $p['snaps'] ) : 0;
		$EP = ! empty( $p['ep']['sec'] ) ? $p['ep'] : null;
		$tg = $sum( 'targets' ); $rc = $sum( 'receptions' ); $ry = $sum( 'receiving_yards' ); $rtd = $sum( 'receiving_tds' ); $air = $sum( 'receiving_air_yards' ); $yac = $sum( 'receiving_yards_after_catch' ); $repa = $sum( 'receiving_epa' ); $rfd = $sum( 'receiving_first_downs' );
		$ca = $sum( 'carries' ); $ruy = $sum( 'rushing_yards' ); $rutd = $sum( 'rushing_tds' ); $ruepa = $sum( 'rushing_epa' );
		$att = $sum( 'attempts' ); $cmp = $sum( 'completions' ); $py = $sum( 'passing_yards' ); $ptd = $sum( 'passing_tds' ); $pint = $sum( 'passing_interceptions' ); $pepa = $sum( 'passing_epa' ); $sk = $sum( 'sacks_suffered' );
		$tshare = $avg( 'target_share' ); $ashare = $avg( 'air_yards_share' );
		$qbw = array_filter( $W, function ( $w ) { return ( $w['attempts'] ?? 0 ) > 0; } ); $cpoe = $qbw ? array_sum( array_map( function ( $w ) { return (float) ( $w['passing_cpoe'] ?? 0 ); }, $qbw ) ) / count( $qbw ) : 0;
		$hasPfd = (bool) array_filter( $W, function ( $w ) { return array_key_exists( 'passing_first_downs', $w ); } );  /* first downs reached the weekly lines in 1.5.0's build */
		if ( $grp === 'rec' ) {
			$tiles = array( array( 'Targets', (int) $tg, $f1( $tg / $gp ) . ' per game', 'tgt', 'targets' ), array( 'Receptions', (int) $rc, $pct( $div( $rc, $tg ) ) . ' catch rate', 'rec', 'receptions' ), array( 'Yards', (int) $ry, round( $ry / $gp ) . ' per game', 'yds', 'receiving yards' ), array( 'Touchdowns', (int) $rtd, (int) $rfd . ' first downs', 'td', 'receiving touchdowns' ),
				array( 'Target share', $pct( $tshare ), $pct( $ashare ) . ' of air yards', 'tsh', 'target share' ), array( 'aDOT', $f1( $div( $air, $tg ) ), 'air yards per target', 'adot', 'depth of target' ), array( 'EPA / target', $tg ? $sgn( $repa / $tg ) : '-', $sgn( $repa, 1 ) . ' total', 'epat', 'EPA per target' ), array( 'YAC / catch', $f1( $div( $yac, $rc ) ), (int) $yac . ' after the catch', 'yac', 'yards after the catch per catch' ) );
		} elseif ( $grp === 'rb' ) {
			$tiles = array( array( 'Carries', (int) $ca, $f1( $ca / $gp ) . ' per game', 'car', 'carries' ), array( 'Rush yards', (int) $ruy, $f1( $div( $ruy, $ca ) ) . ' per carry', 'ruy', 'rushing yards' ), array( 'Rush TD', (int) $rutd, (int) $sum( 'rushing_first_downs' ) . ' first downs', 'rutd', 'rushing touchdowns' ), array( 'Targets', (int) $tg, (int) $rc . ' catches · ' . (int) $ry . ' yds', 'tgt', 'targets' ),
				array( 'Touches / game', $f1( ( $ca + $tg ) / $gp ), (int) ( $ca + $tg ) . ' total', 'tpg', 'touches per game' ), array( 'EPA / touch', ( $ca + $tg ) ? $sgn( ( $ruepa + $repa ) / ( $ca + $tg ) ) : '-', $sgn( $ruepa + $repa, 1 ) . ' total', 'epatch', 'EPA per touch' ), array( 'Explosive', (int) ( $sum( 'rushing_10' ) + $sum( 'receiving_20' ) ), '10+ run · 20+ catch', 'expl', 'explosive plays' ), array( 'Snap share', round( $snapAvg ) . '%', 'offensive snaps', 'snap', 'snap share' ) );
		} else {
			$tiles = array( array( 'Attempts', (int) $att, $f1( $att / $gp ) . ' per game', 'att', 'attempts' ), array( 'Completion', $pct( $div( $cmp, $att ) ), $sgn( $cpoe, 1 ) . ' over expected', 'cmp', 'completion rate' ), array( 'Pass yards', (int) $py, $f1( $div( $py, $att ) ) . ' per attempt', 'py', 'passing yards' ), array( 'TD / INT', (int) $ptd . ' / ' . (int) $pint, $hasPfd ? (int) $sum( 'passing_first_downs' ) . ' first downs' : $pct( $div( $ptd, $att ) ) . ' TD rate', 'ptd', 'touchdown passes' ),
				array( 'EPA / dropback', ( $att + $sk ) ? $sgn( $pepa / ( $att + $sk ) ) : '-', $sgn( $pepa, 1 ) . ' total', 'epadb', 'EPA per dropback' ), array( 'Sacks', (int) $sk, $pct( $div( $sk, $att + $sk ) ) . ' of dropbacks', 'sack', 'sack rate, fewest first' ), array( 'Rush', (int) $ruy . ' yds', (int) $ca . ' carries · ' . (int) $rutd . ' TD', 'ruy', 'rushing yards' ),
				isset( $EP['any'] ) ? array( 'ANY/A', number_format( (float) $EP['any'], 2 ), 'net yds per dropback', 'any', 'ANY/A' ) : array( 'Snap share', round( $snapAvg ) . '%', 'offensive snaps', null, '' ) );  /* the hero badge already shows snap share */
		}
		/* the ranks his page shows: "5th of 38" against the pool Where he ranks uses, ties as T-; none outside the pool */
		$gpool = DBD_Grades::in_use( $p['grades']['pool'] ?? DBD_Grades::pool_of( $p['pos'] ) ?? $grp ); $TRK = (array) ( $p['trk'] ?? array() ); $poolN = (int) ( DBD_Grades::group_info( $gpool )['n'] ?? 0 );
		foreach ( $tiles as &$x ) {
			if ( $x[3] && ! empty( $TRK[ $x[3] ] ) && $poolN ) { $x['r'] = (int) $TRK[ $x[3] ][0]; $x['n'] = $poolN; $x['tie'] = ! empty( $TRK[ $x[3] ][1] ); }
		}
		unset( $x );
		return $tiles;
	}

	/**
	 * A defender's eight tiles for his role, as his page shows them: array( label, value, second line, rank, pool, key ), the rank and pool
	 * only for a regular role ($d['q']). Rank-less tiles (catches allowed) carry nulls.
	 */
	public static function defense_tiles( $d ) {
		$s = (array) ( $d['s'] ?? array() ); $role = in_array( $d['role'] ?? '', array( 'front', 'lb', 'db' ), true ) ? $d['role'] : 'front'; $q = ! empty( $d['q'] );
		$g = max( 1, (int) ( $s['g'] ?? 0 ) ); $R = (array) ( $d['r'] ?? array() ); $TR = (array) ( $d['tr'] ?? array() );
		$n0 = function ( $v ) { $v = (float) $v; return $v == (int) $v ? (string) (int) $v : rtrim( rtrim( number_format( $v, 1 ), '0' ), '.' ); };
		$tr = function ( $k ) use ( $TR ) { return isset( $TR[ $k ] ) ? array( (int) $TR[ $k ][0], (int) $TR[ $k ][1] ) : array( null, null ); };
		$mr = function ( $k ) use ( $R ) { return isset( $R[ $k ][0] ) && $R[ $k ][0] ? array( (int) $R[ $k ][0], (int) $R[ $k ][2] ) : array( null, null ); };
		$pg = function ( $k, $dp = 1 ) use ( $s, $g ) { return number_format( (float) ( $s[ $k ] ?? 0 ) / $g, $dp ) . ' a game'; };
		$tgt = (float) ( $s['tgt'] ?? 0 );
		$T = array(
			'prs' => array( 'Pressures', $n0( $s['prs'] ?? 0 ), $pg( 'prs' ), $tr( 'prs' ) ), 'sk' => array( 'Sacks', $n0( $s['sk'] ?? 0 ), $pg( 'sk', 2 ), $tr( 'sk' ) ),
			'qbh' => array( 'QB hits', $n0( $s['qbh'] ?? 0 ), $pg( 'qbh' ), $tr( 'qbh' ) ), 'tfl' => array( 'Tackles for loss', $n0( $s['tfl'] ?? 0 ), $pg( 'tfl' ), $tr( 'tfl' ) ),
			'tkl' => array( 'Tackles', $n0( $s['tkl'] ?? 0 ), $pg( 'tkl' ), $tr( 'tkl' ) ), 'ff' => array( 'Forced fumbles', $n0( $s['ff'] ?? 0 ), 'and ' . $n0( $s['pd'] ?? 0 ) . ' passes defended', $tr( 'ff' ) ),
			'hur' => array( 'Hurries', $n0( $s['hur'] ?? 0 ), 'rushed the passer off his spot', $tr( 'hur' ) ), 'snap' => array( 'Snap share', (int) round( (float) ( $s['snap'] ?? 0 ) ) . '%', "of the defense's snaps", $mr( 'snap' ) ),
			'tgt' => array( 'Thrown at him', $n0( $tgt ), $pg( 'tgt' ), $tr( 'tgt' ) ), 'cmp' => array( 'Catches allowed', $n0( $s['cmp'] ?? 0 ), $tgt ? round( $s['cmp'] / $tgt * 100 ) . '% of targets' : 'no targets', array( null, null ) ),
			'yds' => array( 'Yards allowed', $n0( $s['yds'] ?? 0 ), $tgt ? number_format( $s['yds'] / $tgt, 1 ) . ' a target' : 'in coverage', $mr( 'ypt' ) ),
			'rate' => array( 'Passer rating', isset( $s['rate'] ) && $s['rate'] !== null ? number_format( (float) $s['rate'], 1 ) : '–', 'when thrown at', $mr( 'rate' ) ),
			'int' => array( 'Interceptions', $n0( $s['int'] ?? 0 ), $n0( $s['tda'] ?? 0 ) . ' TD allowed', $tr( 'int' ) ), 'pd' => array( 'Passes defended', $n0( $s['pd'] ?? 0 ), $pg( 'pd' ), $tr( 'pd' ) ),
		);
		$o = array();
		foreach ( self::ROLE_TILES[ $role ] as $k ) { $x = $T[ $k ]; $o[] = array( $x[0], $x[1], $x[2], $q ? $x[3][0] : null, $x[3][1], $k ); }
		return $o;
	}

	/* ------------------------------------------------------------------ who, and his best stats */

	/** The player a page or a key is about: array( side o|d, id, rec, team, name, grp (rec|rb|qb or a role), pool words ), or null. */
	public static function subject( $id ) {
		$id = (string) $id; if ( ! preg_match( '/^\d{2}-\d{7}$/', $id ) ) { return null; }
		$row = DBD_Data::player( $id );
		if ( $row && ! DBD_Kicker::is( $row ) ) {
			$p = DBD_Data::player_record( $row['team'], $id ); if ( ! $p ) { return null; }
			$grp = $p['pos'] === 'QB' ? 'qb' : ( in_array( $p['pos'], array( 'RB', 'FB' ), true ) ? 'rb' : 'rec' );
			$gpool = DBD_Grades::in_use( $p['grades']['pool'] ?? DBD_Grades::pool_of( $p['pos'] ) ?? $grp );
			return array( 'kind' => 'p', 'side' => 'o', 'id' => $id, 'rec' => $p, 'team' => (string) $row['team'], 'name' => (string) $p['name'], 'pos' => (string) $p['pos'], 'num' => (string) ( $p['num'] ?? '' ), 'grp' => $grp, 'pool' => 'qualifying ' . DBD_Grades::pool_label( $gpool ) );
		}
		if ( $row ) { return null; }  /* a kicker's page has no ranked tiles */
		$dr = DBD_Data::defender( $id ); if ( ! $dr ) { return null; }
		$d = DBD_Data::defender_record( $dr['team'], $id ); if ( ! $d ) { return null; }
		$role = in_array( $d['role'] ?? '', array( 'front', 'lb', 'db' ), true ) ? $d['role'] : 'front';
		return array( 'kind' => 'p', 'side' => 'd', 'id' => $id, 'rec' => $d, 'team' => (string) $d['team'], 'name' => (string) $d['name'], 'pos' => (string) ( $d['pos'] ?? '' ), 'num' => (string) ( $d['num'] ?? '' ), 'grp' => $role, 'pool' => self::ROLE_NAME[ $role ] . ' with a regular role' );
	}

	/** What this page shares, this season: a player's or defender's page, a team page or the playoffs page (SCOPE §105); null elsewhere. */
	public static function here() {
		$r = DBD_Router::$route ?? null; if ( ! $r || DBD_Data::archived() ) { return null; }
		switch ( $r['view'] ?? '' ) {
			case 'player': case 'defender': return self::subject( $r['player']['id'] ?? '' );
			case 'team': return self::team_subject( (string) ( $r['team'] ?? '' ) );
			case 'playoffs': return self::po_subject();
			case 'power': return self::pw_subject( (int) ( $r['week'] ?? 0 ) );  /* SCOPE §106 */
			case 'game': return self::game_subject( (string) ( $r['game']['id'] ?? '' ) );  /* SCOPE §111 */
		}
		return null;
	}
	/** What a Post now names: a player id, team-MIN, or po. */
	public static function of( $id ) {
		$id = (string) $id;
		if ( strpos( $id, 'team-' ) === 0 ) { return self::team_subject( substr( $id, 5 ) ); }
		if ( $id === 'po' ) { return self::po_subject(); }
		if ( strpos( $id, 'game-' ) === 0 ) { return self::game_subject( substr( $id, 5 ) ); }
		if ( preg_match( '/^pw-(\d{1,2})$/', $id, $m ) ) { return self::pw_subject( (int) $m[1] ); }
		return self::subject( $id );
	}

	/**
	 * His ranked stats, best first: array( k, lab, v, sub, r, n, tie, rank (T-13th), what ). The best rank; a tie goes to FIRST's order,
	 * then the page's. SKIP is never in it.
	 */
	public static function stats( $s ) {
		if ( ! $s ) { return array(); }
		$o = array();
		if ( $s['side'] === 'o' ) {
			foreach ( self::offense_tiles( $s['rec'], $s['team'] ) as $i => $x ) {
				if ( ! $x[3] || ! isset( $x['r'] ) || in_array( $x[3], self::SKIP['o'], true ) ) { continue; }
				$e = array( 'k' => $x[3], 'lab' => $x[0], 'v' => (string) $x[1], 'sub' => (string) $x[2], 'r' => $x['r'], 'n' => $x['n'], 'tie' => $x['tie'], 'what' => self::SAY[ $x[3] ] ?? $x[4], 'i' => $i );
				if ( $x[3] === 'sack' ) { $e = array_merge( $e, array( 'lab' => 'Sack rate', 'v' => (string) strtok( (string) $x[2], ' ' ), 'sub' => (int) $x[1] . ' sacks taken', 'what' => 'sack rate' ) ); }  /* the tile shows sacks taken; its rank is sack rate, fewest first (Greptile, PR #179) */
				$o[] = $e;
			}
		} else {
			foreach ( self::defense_tiles( $s['rec'] ) as $i => $x ) {
				if ( ! $x[3] || in_array( $x[5], self::SKIP['d'], true ) ) { continue; }
				$e = array( 'k' => $x[5], 'lab' => $x[0], 'v' => (string) $x[1], 'sub' => (string) $x[2], 'r' => (int) $x[3], 'n' => (int) $x[4], 'tie' => false, 'what' => self::SAY[ $x[5] ] ?? ( $x[0] === 'QB hits' ? 'QB hits' : strtolower( $x[0] ) ), 'i' => $i );
				if ( $x[5] === 'yds' ) {  /* the tile shows yards allowed; its rank is yards a target, fewest first (Greptile, PR #179) */
					$sd = (array) ( $s['rec']['s'] ?? array() ); $tg = (float) ( $sd['tgt'] ?? 0 ); if ( ! $tg ) { continue; }
					$e = array_merge( $e, array( 'lab' => 'Yards a target', 'v' => number_format( (float) ( $sd['yds'] ?? 0 ) / $tg, 1 ), 'sub' => (string) $x[1] . ' yards allowed on ' . (int) $tg . ' targets', 'what' => 'yards a target allowed in coverage' ) );
				}
				$o[] = $e;
			}
		}
		$first = self::FIRST[ $s['grp'] ] ?? array();
		usort( $o, function ( $a, $b ) use ( $first ) {
			$pa = array_search( $a['k'], $first, true ); $pb = array_search( $b['k'], $first, true );
			return array( $a['r'], $pa === false ? 99 : $pa, $a['i'] ) <=> array( $b['r'], $pb === false ? 99 : $pb, $b['i'] );
		} );
		foreach ( $o as &$x ) { $x['rank'] = ( $x['tie'] ? 'T-' : '' ) . DBD_Grades::ordinal( $x['r'] ); unset( $x['i'] ); }
		unset( $x );
		return $o;
	}

	/** One of his ranked stats by key, or null. */
	public static function stat( $s, $k ) { foreach ( self::stats( $s ) as $x ) { if ( $x['k'] === $k ) { return $x; } } return null; }

	/** The graphic's heading and big number: the tile's, except where it reads badly that large (a QB's Rush tile, TD / INT). */
	public static function show( $st ) {
		if ( $st['k'] === 'ruy' && $st['lab'] === 'Rush' ) { return array( 'Rush yards', (string) (int) $st['v'] ); }
		if ( $st['k'] === 'ptd' ) { return array( 'TD passes', trim( explode( '/', $st['v'] )[0] ) ); }
		return array( $st['lab'], $st['v'] );
	}

	/** The post's text, without the link: "Dallas Turner: 31 pressures, 3rd of 191 pass rushers and linemen with a regular role, through Week 12." */
	public static function text( $s, $st ) {
		list( , $num ) = self::show( $st ); $what = $st['what'];
		if ( $num === '1' && isset( self::ONE[ $what ] ) ) { $what = self::ONE[ $what ]; }
		return $s['name'] . ': ' . $num . ' ' . $what . ', ' . $st['rank'] . ' of ' . (int) $st['n'] . ' ' . $s['pool'] . ', through Week ' . (int) DBD_Data::through_week() . '.';
	}

	/** His page, the link the posts carry. */
	public static function link( $s ) { return DBD_Router::url( array( 'player' => $s['id'] ) ); }
	/** The page's last path part, for the download's name. */
	public static function slug( $s ) { return preg_match( '#/player/([a-z0-9-]+)/?#', self::link( $s ), $m ) ? $m[1] : $s['id']; }

	/* ------------------------------------------------------------------ a team and the standings (SCOPE §105) */

	/** The measures a team is ranked on, 1 to 32: key => array( label, words in a sentence ). A tie goes to the earlier one, then offense. */
	const MEASURES = array(
		'epa' => array( 'EPA a play', 'EPA a play' ), 'pass_epa' => array( 'Pass EPA a dropback', 'pass EPA a dropback' ), 'run_epa' => array( 'Run EPA a carry', 'run EPA a carry' ),
		'sack' => array( 'Sack rate', 'sack rate' ), 'third' => array( 'Third-down rate', 'third-down rate' ), 'rz_td' => array( 'Red-zone TD rate', 'red-zone TD rate' ),
		'sr' => array( 'Success rate', 'success rate' ), 'ypp' => array( 'Yards a play', 'yards a play' ), 'ypc' => array( 'Yards a carry', 'yards a carry' ), 'expl' => array( 'Explosive-play rate', 'explosive-play rate' ),
	);
	const DIVS = array( 'AFC East', 'AFC North', 'AFC South', 'AFC West', 'NFC East', 'NFC North', 'NFC South', 'NFC West' );

	public static function team_subject( $t ) {
		$t = strtoupper( (string) $t ); $T = DBD_Data::team( $t ); if ( ! $T || ! preg_match( '/^[A-Z]{2,3}$/', $t ) ) { return null; }
		return array( 'kind' => 'team', 'id' => 'team-' . $t, 'team' => $t, 'name' => 'the ' . (string) ( $T['nick'] ?? $t ), 'nick' => (string) ( $T['nick'] ?? $t ) );
	}
	/** A published week of the Power Rankings (SCOPE §106): one graphic, the Tuesday post's. */
	public static function pw_subject( $n ) { return $n && class_exists( 'DBD_Power' ) && in_array( (int) $n, DBD_Power::weeks(), true ) && count( DBD_Power::board( $n ) ) >= 32 ? array( 'kind' => 'pw', 'id' => 'pw-' . (int) $n, 'week' => (int) $n, 'name' => 'the Power Rankings' ) : null; }
	public static function po_subject() { return DBD_Data::standings() ? array( 'kind' => 'po', 'id' => 'po', 'name' => 'the standings' ) : null; }

	/** A team's ranked measures, best first: array( k (side-measure), side, m, lab, v, lg, r ). */
	public static function team_stats( $t ) {
		$M = DBD_Data::metrics(); $src = array( 'off' => 'off', 'def' => 'defense' ); $keys = array_keys( self::MEASURES ); $o = array();
		foreach ( $src as $side => $from ) { foreach ( $keys as $i => $k ) {
			$r = DBD_Data::rank( $side, $t, $k ); $v = $M[ $from ][ $t ][ $k ] ?? null; if ( ! $r || $v === null ) { continue; }
			$o[] = array( 'k' => $side . '-' . $k, 'side' => $side, 'm' => $k, 'lab' => ( $side === 'off' ? 'Offense' : 'Defense' ) . ': ' . self::MEASURES[ $k ][0], 'v' => (string) DBD_Metrics::fmt( $k, $v ),
				'lg' => (string) DBD_Metrics::fmt( $k, $M['league'][ $k ] ?? null ), 'r' => (int) $r, 'rank' => DBD_Grades::ordinal( (int) $r ), 'o' => array( (int) $r, $i, $side === 'off' ? 0 : 1 ) );
		} }
		usort( $o, function ( $a, $b ) { return $a['o'] <=> $b['o']; } );
		return $o;
	}
	public static function team_text( $t, $x ) {
		$side = $x['side'] === 'off' ? 'offense' : 'defense';
		return 'The ' . ( DBD_Data::team( $t )['nick'] ?? $t ) . ' ' . $side . ': ' . $x['v'] . ' ' . self::MEASURES[ $x['m'] ][1] . ', ' . $x['rank'] . ' of 32 ' . $side . 's, through Week ' . (int) DBD_Data::through_week() . '.';
	}

	/** The standings in the NFL's order: array( array( team, why ) ). $which: AFC, NFC or a division. */
	private static function order( $which ) { $S = DBD_Data::standings(); $l = isset( $S['conf'][ $which ] ) ? $S['conf'][ $which ] : ( $S['div'][ $which ] ?? array() ); return array_values( array_filter( (array) $l, function ( $r ) { return is_array( $r ) && DBD_Data::team( (string) ( $r[0] ?? '' ) ); } ) ); }
	private static function nk( $a ) { return (string) ( DBD_Data::team( $a )['nick'] ?? $a ); }
	/** Division records and point differences, from the finished regular-season games. */
	private static function div_pd() {
		static $c = null; if ( $c !== null ) { return $c; } $dv = array(); $pd = array();
		foreach ( ( DBD_Data::schedule()['weeks'] ?? array() ) as $gl ) { foreach ( (array) $gl as $g ) {
			if ( ! isset( $g['home_score'], $g['away_score'] ) || $g['home_score'] === null || ( $g['game_type'] ?? 'REG' ) !== 'REG' ) { continue; }
			$h = $g['home']; $a = $g['away']; $pd[ $h ] = ( $pd[ $h ] ?? 0 ) + $g['home_score'] - $g['away_score']; $pd[ $a ] = ( $pd[ $a ] ?? 0 ) + $g['away_score'] - $g['home_score'];
			if ( ( DBD_Data::team( $h )['div'] ?? 1 ) !== ( DBD_Data::team( $a )['div'] ?? 2 ) ) { continue; }
			foreach ( array( $h => $g['home_score'] - $g['away_score'], $a => $g['away_score'] - $g['home_score'] ) as $x => $d ) { $dv[ $x ] = $dv[ $x ] ?? array( 0, 0, 0 ); $dv[ $x ][ $d > 0 ? 0 : ( $d < 0 ? 1 : 2 ) ]++; }
		} }
		return $c = array( $dv, $pd );
	}
	private static function wlt( $r ) { $r = (array) $r + array( 0, 0, 0 ); return (int) $r[0] . '-' . (int) $r[1] . ( $r[2] ? '-' . (int) $r[2] : '' ); }

	/** The playoffs page's graphics: the playoff picture, each conference, each division. */
	public static function po_items() {
		if ( ! DBD_Data::standings() ) { return array(); } $N = (int) DBD_Data::through_week(); $o = array();
		$a1 = self::order( 'AFC' ); $n1 = self::order( 'NFC' );
		if ( count( $a1 ) >= 7 && count( $n1 ) >= 7 ) {
			$o[] = array( 'k' => 'picture', 'lab' => 'Playoff picture', 'row' => 0, 'file' => 'dbd-playoff-picture.jpg', 'text' => 'The NFL playoff picture if the season ended today, through Week ' . $N . '. Byes: the ' . self::nk( $a1[0][0] ) . ' and the ' . self::nk( $n1[0][0] ) . '.' );
		}
		foreach ( array( 'AFC' => $a1, 'NFC' => $n1 ) as $cf => $l ) {
			if ( count( $l ) < 7 ) { continue; }
			$o[] = array( 'k' => strtolower( $cf ), 'lab' => $cf, 'row' => 0, 'file' => 'dbd-' . strtolower( $cf ) . '-standings.jpg', 'text' => $cf . ' standings through Week ' . $N . ': the ' . self::nk( $l[0][0] ) . ' (' . DBD_Data::record_text( $l[0][0] ) . ') hold the 1 seed; the ' . self::nk( $l[6][0] ) . ' (' . DBD_Data::record_text( $l[6][0] ) . ') are the last team in.' );
		}
		foreach ( self::DIVS as $dv ) {
			$l = self::order( $dv ); if ( count( $l ) < 2 ) { continue; } $k = 'div-' . strtolower( str_replace( ' ', '-', $dv ) );
			$o[] = array( 'k' => $k, 'lab' => $dv, 'row' => 1, 'file' => 'dbd-' . substr( $k, 4 ) . '.jpg', 'text' => $dv . ' through Week ' . $N . ': ' . implode( ', ', array_map( function ( $r ) { return self::nk( $r[0] ) . ' ' . DBD_Data::record_text( $r[0] ); }, $l ) ) . '.' );
		}
		return $o;
	}

	/** Everything a page can share, best first: array( k, lab, rank (the small label), text, file, row ). */
	public static function items( $s ) {
		if ( ! $s ) { return array(); }
		if ( $s['kind'] === 'po' ) { return self::po_items(); }
		if ( $s['kind'] === 'game' ) { return self::game_items( $s ); }
		if ( $s['kind'] === 'pw' ) { $it = DBD_Pack::power_item( $s['week'] ); return $it ? array( array( 'k' => 'all', 'lab' => 'Power Rankings', 'rank' => 'Week ' . (int) $s['week'], 'text' => $it['tl'], 'file' => 'dbd-power-rankings-week-' . (int) $s['week'] . '.jpg', 'row' => 0 ) ) : array(); }
		if ( $s['kind'] === 'team' ) {
			$nk = strtolower( preg_replace( '/[^A-Za-z0-9]+/', '-', $s['nick'] ) );
			return array_map( function ( $x ) use ( $s, $nk ) { return array( 'k' => $x['k'], 'lab' => $x['lab'], 'rank' => $x['rank'], 'text' => self::team_text( $s['team'], $x ), 'file' => 'dbd-' . $nk . '-' . $x['side'] . '-' . str_replace( '_', '-', $x['m'] ) . '.jpg', 'row' => 0 ); }, self::team_stats( $s['team'] ) );
		}
		$slug = self::slug( $s );
		return array_map( function ( $st ) use ( $s, $slug ) { return array( 'k' => $st['k'], 'lab' => $st['lab'], 'rank' => $st['rank'], 'text' => self::text( $s, $st ), 'file' => 'dbd-' . $slug . '-' . $st['k'] . '.jpg', 'row' => 0 ); }, self::stats( $s ) );
	}
	public static function item( $s, $k ) { foreach ( self::items( $s ) as $x ) { if ( $x['k'] === $k ) { return $x; } } return null; }
	/** The page the posts link to. */
	public static function page_link( $s ) {
		if ( $s['kind'] === 'team' ) { return DBD_Router::url( array( 'team' => $s['team'] ) ); }
		if ( $s['kind'] === 'po' ) { return DBD_Router::url( array( 'view' => 'playoffs' ) ); }
		if ( $s['kind'] === 'pw' ) { return DBD_Router::url( array( 'view' => 'power', 'week' => (int) $s['week'] ) ); }
		if ( $s['kind'] === 'game' ) { return DBD_Router::url( array( 'game' => $s['gid'] ) ); }
		return self::link( $s );
	}

	/* ------------------------------------------------------------------ the graphic */

	/** The week's look from the Share pack. */
	public static function look() { return DBD_Tall::look( (int) DBD_Data::through_week() ); }
	/** A graphic's card key: share-{player id | team-MIN | po | pw-12 | game-2026_12_PHI_DAL}-{item}-{look}. */
	public static function key( $id, $k, $look = null ) { return 'share-' . $id . '-' . $k . '-' . ( $look ?? self::look() ); }
	public static function parse( $key ) { return preg_match( '/^share-(\d{2}-\d{7}|team-[A-Z]{2,3}|po|pw-\d{1,2}|game-\d{4}_\d{2}_[A-Z]{2,3}_[A-Z]{2,3})-([a-z0-9_-]{2,24})-(black|paper)$/', (string) $key, $m ) ? array( $m[1], $m[2], $m[3] ) : null; }
	/** The graphic's address. It carries the data stamp, so a browser that kept last week's graphic (served with a day's cache) asks again (Greptile, PR #179). */
	public static function img_url( $id, $k ) { return add_query_arg( array( 'v' => substr( md5( DBD_Card::stamp() . ( DBD_Data::logos() ? '-l' : '' ) ), 0, 8 ) ), DBD_Card::jpg_url( self::key( $id, $k ) ) ); }

	/** Draw a share graphic, 1080 × 1350, or null for a key that names nothing this page can share. */
	public static function render( $key, $fetch ) {
		$kp = self::parse( $key ); if ( ! $kp ) { return null; } list( $id, $k, $look ) = $kp;
		$s = self::of( $id ); if ( ! $s ) { return null; }
		if ( $s['kind'] === 'team' ) { return self::draw_team( $s, $k, $look, $fetch ); }
		if ( $s['kind'] === 'po' ) { return self::item( $s, $k ) ? self::draw_po( $k, $look, $fetch ) : null; }
		if ( $s['kind'] === 'pw' ) { return $k === 'all' ? DBD_Tall::power_image( $s['week'], $look, $fetch ) : null; }
		if ( $s['kind'] === 'game' ) { return self::draw_game( $s, $k, $look, $fetch ); }
		$all = self::stats( $s ); $st = null; $rest = array();
		foreach ( $all as $x ) { if ( $x['k'] === $k && ! $st ) { $st = $x; } else { $rest[] = $x; } }
		if ( ! $st ) { return null; }
		return self::draw_player( $s, $st, $rest, $look, $fetch );
	}
	private static function up( $x ) { return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( (string) $x ) : strtoupper( (string) $x ); }
	private static function season_line() { return (int) DBD_Data::season() . ' SEASON · THROUGH WEEK ' . (int) DBD_Data::through_week(); }

	private static function draw_player( $s, $st, $rest, $look, $fetch ) {
		$id = $s['id'];
		$c = new DBD_Tall_Canvas( $look, $fetch ); if ( ! $c->ok ) { return null; }
		$W = DBD_Tall::W; $t = $s['team']; $c1 = DBD_Tall::c1( $t ); $ink = DBD_Tall::on( $c1 ); $bh = 560; $up = function ( $x ) { return self::up( $x ); };
		/* the team-color block: number, headshot (or the logo), the season line, logo, name, position and team */
		$c->rect( 0, 0, $W, $bh, $c1 );
		if ( $s['num'] !== '' ) { $c->text( $W - 20, 330, $s['num'], 'b', 400, DBD_Tall::mix( $c1, $ink, 0.13 ), true ); }
		if ( $c->head_ok( $id, $t ) ) { $c->head( $id, $t, 440, 30, 640, $bh - 30, 1.02 ); } else { $c->logo( $t, 620, 120, 340, true ); }
		$c->text( 56, 92, (int) DBD_Data::season() . ' SEASON · THROUGH WEEK ' . (int) DBD_Data::through_week(), 's', 30, $ink, false, 2.2 );
		$c->logo( $t, 56, 138, 110, true );
		$nm = preg_split( '/\s+/', trim( $s['name'] ) ); $first = $up( array_shift( $nm ) ); $last = $up( implode( ' ', $nm ) );
		$c->text( 56, 338, $first, 's', $c->fit( $first, 's', 50, 380 ), $ink ); $c->text( 56, 424, $last, 'b', $c->fit( $last, 'b', 104, 380 ), $ink );
		$c->text( 56, 480, $up( $s['pos'] . ' · ' . ( DBD_Data::team( $t )['nick'] ?? $t ) ), 's', 30, $ink, false, 2.2 );
		/* the stat: its name, the number in red, the rank large, who it's among, the tile's second line */
		list( $lab, $val ) = self::show( $st ); $lab = $up( $lab );
		$c->text( 56, 652, $lab, 'b', $c->fit( $lab, 'b', 72, $W - 112 ), $c->t['ink'] );
		$vpx = $c->fit( $val, 'b', 230, 470 ); $c->text( 50, 880, $val, 'b', $vpx, $c->t['red'] ); $rx = 50 + $c->w( $val, 'b', $vpx ) + 40;
		$rt = $up( $st['rank'] ); $c->text( $rx, 770, $rt, 'b', $c->fit( $rt, 'b', 96, $W - 56 - $rx ), $c->t['ink'] );
		foreach ( array_slice( $c->wrap( 'of ' . (int) $st['n'] . ' ' . $s['pool'], 'p', 30, $W - 56 - $rx ), 0, 3 ) as $j => $ln ) { $c->text( $rx, 818 + $j * 40, $ln, 'p', 30, $c->t['ink'] ); }
		$c->text( 56, 940, $st['sub'], 'p', 30, $c->t['mut'] );
		/* his next two */
		if ( $rest ) {
			$y = 1000; $c->rect( 56, $y, $W - 112, 2, $c->t['line'] ); $c->text( 56, $y + 52, 'ALSO', 's', 28, $c->t['mut'], false, 2.4 );
			foreach ( array_slice( $rest, 0, 2 ) as $j => $o ) {
				$yy = $y + 112 + $j * 84;
				$c->text( 56, $yy, $o['lab'], 'p', 32, $c->t['ink'] ); $c->text( 640, $yy, $o['v'], 'b', 44, $c->t['ink'], true );
				$c->text( $W - 56, $yy, $o['rank'] . ' of ' . (int) $o['n'], 's', 32, $c->t['mut'], true );
				$c->rect( 56, $yy + 28, $W - 112, 2, $c->t['line'] );
			}
		}
		$c->foot(); return $c->done();
	}

	/** A team's measure: the team-color block (logo, city and nickname, record and division place), the measure, its rank, the league average, the next two. */
	private static function draw_team( $s, $k, $look, $fetch ) {
		$all = self::team_stats( $s['team'] ); $x = null; $rest = array();
		foreach ( $all as $y ) { if ( $y['k'] === $k && ! $x ) { $x = $y; } else { $rest[] = $y; } }
		if ( ! $x ) { return null; }
		$c = new DBD_Tall_Canvas( $look, $fetch ); if ( ! $c->ok ) { return null; }
		$W = DBD_Tall::W; $t = $s['team']; $T = DBD_Data::team( $t ); $c1 = DBD_Tall::c1( $t ); $ink = DBD_Tall::on( $c1 ); $bh = 560;
		$c->rect( 0, 0, $W, $bh, $c1 ); $c->logo( $t, 560, 70, 460, true );
		$c->text( 56, 92, self::season_line(), 's', 30, $ink, false, 2.2 );
		$name = (string) ( $T['name'] ?? $t ); $nick = (string) ( $T['nick'] ?? $t ); $city = trim( substr( $name, 0, max( 0, strlen( $name ) - strlen( $nick ) ) ) ); $city = $city !== '' ? $city : $nick;
		$c->text( 56, 330, self::up( $city ), 's', $c->fit( self::up( $city ), 's', 56, 470 ), $ink ); $c->text( 56, 430, self::up( $nick ), 'b', $c->fit( self::up( $nick ), 'b', 120, 470 ), $ink );
		$pl = DBD_Hub::place( $t ); $line = DBD_Data::record_text( $t ) . ( $pl ? ' · ' . DBD_Grades::ordinal( $pl ) . ' in the ' . (string) ( $T['div'] ?? '' ) : '' );
		$c->text( 56, 490, self::up( $line ), 's', $c->fit( self::up( $line ), 's', 30, 480 ), $ink, false, 2.2 );
		$side = $x['side'] === 'off' ? 'OFFENSE' : 'DEFENSE'; $lab = self::up( self::MEASURES[ $x['m'] ][0] );
		$c->text( 56, 630, $side, 's', 34, $c->t['mut'], false, 2.4 ); $c->text( 56, 700, $lab, 'b', $c->fit( $lab, 'b', 72, $W - 112 ), $c->t['ink'] );
		$vpx = $c->fit( $x['v'], 'b', 220, 470 ); $c->text( 50, 910, $x['v'], 'b', $vpx, $c->t['red'] ); $rx = 50 + $c->w( $x['v'], 'b', $vpx ) + 40;
		$c->text( $rx, 800, self::up( $x['rank'] ), 'b', 96, $c->t['ink'] ); $c->text( $rx, 850, 'of 32 ' . strtolower( $side ) . 's', 'p', 30, $c->t['ink'] );
		$c->text( 56, 970, 'League average ' . $x['lg'], 'p', 30, $c->t['mut'] );
		if ( $rest ) {
			$y = 1020; $c->rect( 56, $y, $W - 112, 2, $c->t['line'] ); $c->text( 56, $y + 50, 'ALSO', 's', 28, $c->t['mut'], false, 2.4 );
			foreach ( array_slice( $rest, 0, 2 ) as $j => $o ) {
				$yy = $y + 106 + $j * 80; $ol = ( $o['side'] === 'off' ? 'Offense · ' : 'Defense · ' ) . self::MEASURES[ $o['m'] ][0];
				$c->text( 56, $yy, $ol, 'p', $c->fit( $ol, 'p', 32, 520 ), $c->t['ink'] ); $c->text( 700, $yy, $o['v'], 'b', 44, $c->t['ink'], true );
				$c->text( $W - 56, $yy, $o['rank'] . ' of 32', 's', 32, $c->t['mut'], true ); $c->rect( 56, $yy + 26, $W - 112, 2, $c->t['line'] );
			}
		}
		$c->foot(); return $c->done();
	}

	/** The playoffs page's graphics: the picture, a conference, a division. */
	private static function draw_po( $k, $look, $fetch ) {
		$c = new DBD_Tall_Canvas( $look, $fetch ); if ( ! $c->ok ) { return null; }
		$W = DBD_Tall::W; $N = (int) DBD_Data::through_week(); $mk = function ( $a ) { $m = DBD_Hub::mark( $a ); return $m === '' ? '' : ' ' . $m; };
		if ( $k === 'picture' ) {
			$y = $c->title( array( 'THE PLAYOFF PICTURE' ), 'IF THE SEASON ENDED TODAY · THROUGH WEEK ' . $N ) + 40; $cw = ( $W - 112 - 40 ) / 2;
			foreach ( array( 'AFC', 'NFC' ) as $i => $cf ) {
				$x = 56 + $i * ( $cw + 40 ); $c->text( $x, $y + 40, $cf, 'b', 52, $c->t['ink'] );
				foreach ( array_slice( self::order( $cf ), 0, 7 ) as $j => $r ) {
					$a = $r[0]; $yy = $y + 72 + $j * 118; $c->rect( $x, $yy, $cw, 104, $c->t['row'] );
					$c->text( $x + 22, $yy + 70, (string) ( $j + 1 ), 'b', 56, $j === 0 ? $c->t['red'] : $c->t['mut'] ); $c->tile( $a, $x + 70, $yy + 12, 80, 80 );
					$nm = self::up( self::nk( $a ) ) . $mk( $a ); $c->text( $x + 168, $yy + 50, $nm, 'b', $c->fit( $nm, 'b', 40, $cw - 190 ), $c->t['ink'] );
					$c->text( $x + 168, $yy + 86, DBD_Data::record_text( $a ) . '  ·  ' . ( $j === 0 ? 'BYE' : ( $j < 4 ? 'DIVISION' : 'WILD CARD' ) ), 's', 26, $c->t['mut'], false, 1.2 );
				}
			}
			$c->foot(); return $c->done();
		}
		if ( $k === 'afc' || $k === 'nfc' ) {
			$cf = strtoupper( $k ); $y = $c->title( array( $cf . ' STANDINGS' ), 'THROUGH WEEK ' . $N . ' · THE TOP 7 MAKE THE PLAYOFFS' ) + 22; $rh = 54;
			foreach ( self::order( $cf ) as $j => $r ) {
				$a = $r[0]; $yy = $y + $j * $rh + ( $j >= 7 ? 22 : 0 );
				if ( $j === 7 ) { $c->rect( 56, $yy - 14, $W - 112, 3, $c->t['red'] ); }
				if ( $j % 2 === 0 ) { $c->rect( 56, $yy, $W - 112, $rh - 4, $c->t['row'] ); }
				$c->text( 70, $yy + 37, (string) ( $j + 1 ), 'b', 30, $j < 7 ? $c->t['red'] : $c->t['mut'] ); $c->tile( $a, 120, $yy + 5, 40, 40 );
				$c->text( 178, $yy + 37, self::nk( $a ) . $mk( $a ), 'p', 30, $c->t['ink'] ); $c->text( $W - 72, $yy + 37, DBD_Data::record_text( $a ), 'b', 32, $c->t['ink'], true );
				/* the first reason only, in the room between the name and the record, or left out (Dolphins: three steps wouldn't fit) */
				$w = $r[1] ?? null; if ( is_array( $w ) && isset( $w['p'][0] ) ) { $w = array( 'p' => array( $w['p'][0] ) ); } $wt = DBD_Hub::why( $w );
				$room = ( $W - 170 ) - ( 178 + $c->w( self::nk( $a ) . $mk( $a ), 'p', 30 ) + 30 );
				if ( $wt !== '' ) { $px = $c->fit( $wt, 'p', 20, $room ); if ( $c->w( $wt, 'p', $px ) <= $room ) { $c->text( $W - 170, $yy + 34, $wt, 'p', $px, $c->t['mut'], true ); } }
			}
			$c->foot(); return $c->done();
		}
		$dv = null; foreach ( self::DIVS as $d ) { if ( 'div-' . strtolower( str_replace( ' ', '-', $d ) ) === $k ) { $dv = $d; } } if ( ! $dv ) { return null; }
		list( $DR, $PD ) = self::div_pd(); $y = $c->title( array( self::up( $dv ) ), 'THROUGH WEEK ' . $N ) + 34; $rh = 236;
		foreach ( self::order( $dv ) as $j => $r ) {
			$a = $r[0]; $yy = $y + $j * $rh; $c1 = DBD_Tall::c1( $a ); $lead = $j === 0;
			$c->rect( 56, $yy, $W - 112, $rh - 18, $lead ? $c1 : $c->t['row'] );
			$ink = $lead ? DBD_Tall::on( $c1 ) : $c->t['ink']; $mut = $lead ? DBD_Tall::mix( $c1, $ink, 0.7 ) : $c->t['mut'];
			$c->text( 84, $yy + 132, (string) ( $j + 1 ), 'b', 100, $lead ? $ink : $c->t['mut'] );
			if ( $lead || DBD_Card::logo_bin( $a, $fetch ?: function () { return null; }, $lead || $c->th === 'black' ) ) { $c->logo( $a, 160, $yy + 30, 156, $lead || $c->th === 'black' ); } else { $c->tile( $a, 160, $yy + 30, 156, 156 ); }  /* no logo: its letters on its color, not on the row */
			$nm = self::up( self::nk( $a ) ) . $mk( $a ); $c->text( 340, $yy + 92, $nm, 'b', $c->fit( $nm, 'b', 72, 400 ), $ink );
			$d = (int) ( $PD[ $a ] ?? 0 ); $c->text( 340, $yy + 140, 'Division ' . self::wlt( $DR[ $a ] ?? array() ) . ' · points ' . ( $d > 0 ? '+' : '' ) . $d, 'p', 28, $mut );
			$wt = DBD_Hub::why( $r[1] ?? null ); if ( $wt !== '' ) { $c->text( 340, $yy + 180, $wt, 'p', $c->fit( $wt, 'p', 25, 500 ), $mut ); }
			$c->text( $W - 84, $yy + 132, DBD_Data::record_text( $a ), 'b', 96, $ink, true );
		}
		$c->foot(); return $c->done();
	}

	/* ------------------------------------------------------------------ a finished game (SCOPE §111) */

	/**
	 * A finished game of this season: its schedule row, the week file's game, the video's scene and deciding play (DBD_RecapYT::share_game),
	 * and its leaders; null for an upcoming game, another season's, or an id that names nothing.
	 */
	public static function game_subject( $gid ) {
		static $memo = array(); $gid = (string) $gid; if ( array_key_exists( $gid, $memo ) ) { return $memo[ $gid ]; }
		if ( ! preg_match( '/^\d{4}_\d{2}_[A-Z]{2,3}_[A-Z]{2,3}$/', $gid ) || (int) substr( $gid, 0, 4 ) !== (int) DBD_Data::season() ) { return $memo[ $gid ] = null; }
		$g = DBD_Data::game( $gid ); if ( ! $g || ! DBD_Router::is_final( $g ) ) { return $memo[ $gid ] = null; }
		$n = (int) $g['week']; $wg = null; foreach ( (array) ( DBD_Week::file( $n )['games'] ?? array() ) as $x ) { if ( ( $x['id'] ?? '' ) === $gid ) { $wg = $x; } }
		if ( ! $wg || ( $wg['status'] ?? 'final' ) !== 'final' || ! isset( $wg['a'], $wg['h'] ) ) {  /* the week file hasn't caught up with this game yet: the score alone */
			$wg = array( 'id' => $gid, 'away' => $g['away'], 'home' => $g['home'], 'a' => (int) $g['away_score'], 'h' => (int) $g['home_score'] );
		}
		$sh = DBD_RecapYT::share_game( $wg, $n );
		return $memo[ $gid ] = array( 'kind' => 'game', 'id' => 'game-' . $gid, 'gid' => $gid, 'g' => $g, 'wg' => $wg, 'week' => $n, 'away' => $g['away'], 'home' => $g['home'],
			'win' => DBD_Recap::winner( $wg ), 'name' => (string) $sh['game']['title'], 'sh' => $sh, 'leaders' => self::game_leaders( $g ) );
	}

	/** The game's passing, rushing and receiving leaders, picked as the game's link preview picks them: array( label, team, name, stat line, the words in the text ). */
	public static function game_leaders( $g ) {
		$B = DBD_Data::box( $g ); if ( ! $B || empty( $B['keys'] ) ) { return array(); }
		$ix = array_flip( $B['keys'] ); $rows = array();
		foreach ( array( 'away', 'home' ) as $side ) { foreach ( (array) ( $B[ $side ]['off'] ?? array() ) as $r ) { $rows[] = array( (string) ( $B[ $side ]['team'] ?? '' ), $r ); } }
		$v = function ( $r, $k ) use ( $ix ) { return isset( $ix[ $k ] ) ? (int) round( (float) ( $r[ $ix[ $k ] ] ?? 0 ) ) : 0; };
		$name = function ( $r ) use ( $ix ) { $p = DBD_Data::player( $r[ $ix['id'] ?? 0 ] ?? '' ); return (string) ( $p['name'] ?? ( $r[ $ix['name'] ?? 1 ] ?? '' ) ); };
		$best = function ( $k ) use ( $rows, $v ) { $b = null; foreach ( $rows as $x ) { if ( $b === null || $v( $x[1], $k ) > $v( $b[1], $k ) ) { $b = $x; } } return $b && $v( $b[1], $k ) > 0 ? $b : null; };
		$n = function ( $c, $one, $many ) { return $c . ' ' . ( $c === 1 ? $one : $many ); };
		$td = function ( $c ) { return $c ? ' · ' . $c . ' TD' : ''; }; $tds = function ( $c ) use ( $n ) { return $c ? ' and ' . $n( $c, 'TD', 'TDs' ) : ''; };
		$o = array();
		if ( $p = $best( 'passing_yards' ) ) { $r = $p[1]; $in = $v( $r, 'passing_interceptions' ); $o[] = array( 'PASSING', $p[0], $name( $r ), $v( $r, 'completions' ) . ' of ' . $v( $r, 'attempts' ) . ' · ' . $n( $v( $r, 'passing_yards' ), 'yard', 'yards' ) . $td( $v( $r, 'passing_tds' ) ) . ( $in ? ' · ' . $in . ' INT' : '' ), $n( $v( $r, 'passing_yards' ), 'passing yard', 'passing yards' ) . $tds( $v( $r, 'passing_tds' ) ) ); }
		if ( $p = $best( 'rushing_yards' ) ) { $r = $p[1]; $o[] = array( 'RUSHING', $p[0], $name( $r ), $n( $v( $r, 'carries' ), 'carry', 'carries' ) . ' · ' . $n( $v( $r, 'rushing_yards' ), 'yard', 'yards' ) . $td( $v( $r, 'rushing_tds' ) ), $n( $v( $r, 'rushing_yards' ), 'rushing yard', 'rushing yards' ) . $tds( $v( $r, 'rushing_tds' ) ) ); }
		if ( $p = $best( 'receiving_yards' ) ) { $r = $p[1]; $o[] = array( 'RECEIVING', $p[0], $name( $r ), $n( $v( $r, 'receptions' ), 'catch', 'catches' ) . ' · ' . $n( $v( $r, 'receiving_yards' ), 'yard', 'yards' ) . $td( $v( $r, 'receiving_tds' ) ), $n( $v( $r, 'receiving_yards' ), 'receiving yard', 'receiving yards' ) . $tds( $v( $r, 'receiving_tds' ) ) ); }
		return $o;
	}

	/** The deciding play's clock: array( 'Q4 0:07', 'with 0:07 left in the fourth quarter' ). */
	private static function game_clock( $sh ) {
		$q = (int) $sh['q']; $rem = (int) $sh['rem']; $clk = intdiv( $rem, 60 ) . ':' . sprintf( '%02d', $rem % 60 );
		if ( $q === 5 ) { return array( 'OT ' . $clk, 'in overtime' ); }
		return array( 'Q' . $q . ' ' . $clk, $q === 4 ? 'with ' . $clk . ' left in the fourth quarter' : 'in the ' . array( 1 => 'first', 2 => 'second', 3 => 'third' )[ max( 1, $q ) ] . ' quarter' );
	}
	/** A play the video could only place by its clock: its heading is the clock itself. */
	private static function clock_head( $p ) { return (bool) preg_match( '/^((First|Second|Third|Fourth) quarter|Overtime), |^The play$/', (string) $p['head'] ); }

	/** A game's graphics: the final, the play that decided it (none for a tie, or a game with no play by play), the leaders. */
	public static function game_items( $s ) {
		$sh = $s['sh']; $t = $s['name']; $slug = preg_match( '#/game/([a-z0-9-]+)/?#', self::page_link( $s ), $m ) ? $m[1] : strtolower( str_replace( '_', '-', $s['gid'] ) );
		$story = $sh['story'];
		if ( $story === '' && ! $sh['tie'] ) { $rs = DBD_Recap::result( $s['wg'] ); if ( $rs[0] !== 'plain' ) { $story = ucfirst( $rs[1] ) . '.'; } }  /* no swing to tell: how it was won, unless it was won plainly */
		if ( $sh['tie'] ) { $story = 'It ended in a tie.'; }
		$o = array( array( 'k' => 'final', 'lab' => 'The final', 'rank' => '', 'text' => $t . '.' . ( $story !== '' ? ' ' . $story : '' ), 'file' => 'dbd-' . $slug . '-final.jpg', 'row' => 0 ) );
		if ( $p = $sh['play'] ) {
			list( , $when ) = self::game_clock( $sh ); $chance = $p['who'] . ' chance to win went from ' . $p['ah'] . ' to ' . $p['bh'] . '.';
			$tx = self::clock_head( $p ) ? 'The play that decided ' . $t . ' came ' . $when . '. ' . $chance : 'The play that decided ' . $t . ': ' . lcfirst( (string) $p['head'] ) . ', ' . $when . '. ' . $chance;
			$o[] = array( 'k' => 'play', 'lab' => 'The deciding play', 'rank' => '', 'text' => $tx, 'file' => 'dbd-' . $slug . '-play.jpg', 'row' => 0 );
		}
		if ( $s['leaders'] ) {
			$o[] = array( 'k' => 'leaders', 'lab' => 'Game leaders', 'rank' => '', 'text' => $t . '. The leaders: ' . implode( '; ', array_map( function ( $x ) { return $x[2] . ', ' . $x[4]; }, $s['leaders'] ) ) . '.', 'file' => 'dbd-' . $slug . '-leaders.jpg', 'row' => 0 );
		}
		return $o;
	}

	private static function draw_game( $s, $k, $look, $fetch ) {
		if ( ! self::item( $s, $k ) ) { return null; }
		$c = new DBD_Tall_Canvas( $look, $fetch ); if ( ! $c->ok ) { return null; }
		$wk = self::up( DBD_Router::week_label( $s['week'] ) );
		if ( $k === 'final' ) { self::draw_game_final( $c, $s, $wk ); } elseif ( $k === 'play' ) { self::draw_game_play( $c, $s, $wk ); } else { self::draw_game_leaders( $c, $s, $wk ); }
		$c->foot(); return $c->done();
	}

	/** The final: the week, both teams on their colors with the scores (the winner's in red), the notes, the winner's chance to win with the deciding play marked. */
	private static function draw_game_final( $c, $s, $wk ) {
		$W = DBD_Tall::W; $sh = $s['sh']; $G = $sh['game']; $tie = $sh['tie'];
		$c->text( 56, 92, (int) DBD_Data::season() . ' SEASON · ' . $wk . ' · FINAL' . ( ! empty( $G['ot'] ) ? ' · OVERTIME' : '' ), 's', 30, $c->t['mut'], false, 2.2 );
		$big = 150; $y = 130;
		foreach ( array( array( $s['away'], (int) $G['as'] ), array( $s['home'], (int) $G['hs'] ) ) as $i => $x ) {
			$yy = $y + $i * ( $big + 40 ); $win = $x[0] === $s['win']; $nk = self::up( self::nk( $x[0] ) );
			$c->tile( $x[0], 56, $yy, $big, $big );
			$c->text( 56 + $big + 34, $yy + $big * 0.70, $nk, 'b', $c->fit( $nk, 'b', $big * 0.62, 560 ), $win || $tie ? $c->t['ink'] : $c->t['mut'] );
			$c->text( $W - 56, $yy + $big * 0.86, (string) $x[1], 'b', $big * 1.08, $win ? $c->t['red'] : ( $tie ? $c->t['ink'] : $c->t['mut'] ), true );
		}
		$y += 2 * $big + 40;
		$nt = implode( '   ·   ', array_map( function ( $x ) { return self::up( $x ); }, (array) ( $G['notes'] ?? array() ) ) );
		if ( $nt !== '' ) { $c->text( 56, $y + 50, $nt, 's', $c->fit( $nt, 's', 32, $W - 112 - mb_strlen( $nt ) * 1.6 ), $c->t['red'], false, 1.6 ); }
		$y += 92; $c->rect( 56, $y, $W - 112, 2, $c->t['line'] );
		if ( count( (array) ( $G['line'] ?? array() ) ) < 2 ) {  /* no chance-to-win record (playoff games have none): the game's sentence in the chart's place (Greptile, PR #193) */
			$it = self::item( $s, 'final' ); $tx = trim( substr( (string) ( $it['text'] ?? '' ), strlen( $s['name'] . '.' ) ) );
			$yy = $y + 90; foreach ( array_slice( $c->wrap( $tx, 'p', 44, $W - 112 ), 0, 8 ) as $l ) { $c->text( 56, $yy, $l, 'p', 44, $c->t['ink'] ); $yy += 62; }
			return;
		}
		$c->text( 56, $y + 62, self::up( str_replace( '’', "'", (string) $G['sub'] ) ), 's', 30, $c->t['mut'], false, 1.8 );
		$x0 = 56; $y0 = $y + 96; $w = $W - 112; $h = 380; $len = max( 3600, (int) ( $G['len'] ?? 3600 ) );
		foreach ( array( 0, 0.5, 1 ) as $v ) { $c->rect( $x0, $y0 + $h * ( 1 - $v ), $w, $v === 0.5 ? 3 : 1, $v === 0.5 ? $c->t['mut'] : $c->t['line'] ); }
		$c->text( $x0 + 4, $y0 + $h / 2 - 10, '50%', 'm', 22, $c->t['mut'] );
		for ( $q = 1; $q <= ( $len > 3600 ? 4 : 3 ); $q++ ) { $c->rect( $x0 + $w * $q * 900 / $len, $y0, 1, $h, $c->t['line'] ); }
		for ( $q = 0; $q < 4; $q++ ) { $l = 'Q' . ( $q + 1 ); $c->text( $x0 + $w * ( $q + 0.5 ) * 900 / $len - $c->w( $l, 's', 28 ) / 2, $y0 + $h + 40, $l, 's', 28, $c->t['mut'], false, 1.4 ); }
		if ( $len > 3600 || ! empty( $G['ot'] ) ) { $c->text( $x0 + $w, $y0 + $h + 40, 'OT', 's', 28, $c->t['mut'], true, 1.4 ); }  /* the record can stop at the end of regulation; the line's last step is then the overtime */
		$P = array(); foreach ( (array) ( $G['line'] ?? array() ) as $pt ) { $P[] = array( $x0 + $w * (float) $pt[0], $y0 + $h * ( 1 - (int) $pt[1] / 1000 ) ); }
		if ( count( $P ) >= 2 ) { $c->path( $P, $c->t['red'], 6 ); }
		$p = $sh['play']; $j = $sh['j'];
		if ( $p && $j !== null && isset( $P[ $j ] ) ) {
			list( $px, $py ) = $P[ $j ]; $c->ring( $px, $py, 15, $c->t['bg'], $c->t['ink'], 6 );
			list( $clk ) = self::game_clock( $sh ); $lab = $clk . ' · ' . $p['ah'] . ' to ' . $p['bh']; $sub = (string) $p['head'];
			$lw = min( $w, max( $c->w( $lab, 'b', 36 ), $c->w( $sub, 'p', 26 ) ) + 36 ); $bx = $px > $x0 + $w * 0.55 ? $px - $lw - 28 : $px + 28; $by = $py < $y0 + $h * 0.45 ? $py + 26 : $py - 112;
			$bx = max( $x0, min( $bx, $x0 + $w - $lw ) ); $c->rect( $bx, $by, $lw, 92, $c->t['row'] );
			$c->text( $bx + 18, $by + 42, $lab, 'b', 36, $c->t['ink'] ); $c->text( $bx + 18, $by + 76, $sub, 'p', $c->fit( $sub, 'p', 26, $lw - 36 ), $c->t['mut'] );
		}
	}

	/** The play on the field, as the video draws it (scenes-yt.html's field()): end zones, yard lines, the line of scrimmage and to gain, the path. */
	private static function game_field( $c, $F, $x0, $y0, $w, $h ) {
		$s = $w / 120; $X = function ( $yd ) use ( $x0, $s ) { return $x0 + ( (float) $yd + 10 ) * $s; }; $cy = $y0 + $h / 2; $wh = '#ffffff'; $gr = '#2c4a35'; $gold = '#f2c94c'; $red = '#ff4d55';
		$c->rect( $x0, $y0, $w, $h, $gr ); $c->rect( $x0, $y0, 10 * $s, $h, $F['lc'] ); $c->rect( $X( 100 ), $y0, 10 * $s, $h, $F['rc'] );
		foreach ( array( array( $F['ln'], $F['lc'], $x0 + 5 * $s, 90 ), array( $F['rn'], $F['rc'], $X( 105 ), -90 ) ) as $e ) {
			$c->turned( $e[2], $cy, self::up( $e[0] ), 's', 34, DBD_Tall::mix( $e[1], DBD_Tall::on( $e[1] ), 0.86 ), $e[3] );
		}
		for ( $yd = 0; $yd <= 100; $yd += 5 ) {
			$ten = $yd % 10 === 0; $c->rect( $X( $yd ) - ( $ten ? 1.5 : 1 ), $y0, $ten ? 3 : 2, $h, DBD_Tall::mix( $gr, $wh, $ten ? 0.5 : 0.22 ) );
			if ( $ten && $yd > 0 && $yd < 100 ) { $t = (string) ( $yd <= 50 ? $yd : 100 - $yd ); $c->text( $X( $yd ) - $c->w( $t, 's', 30 ) / 2, $y0 + $h - 22, $t, 's', 30, DBD_Tall::mix( $gr, $wh, 0.75 ) ); }
		}
		$c->rect( $X( $F['los'] ) - 2.5, $y0, 5, $h, $wh );
		if ( isset( $F['ltg'] ) && $F['ltg'] !== null && $F['ltg'] >= 0 && $F['ltg'] <= 100 ) { for ( $k = 0; $k < $h; $k += 24 ) { $c->rect( $X( $F['ltg'] ) - 2.5, $y0 + $k, 5, min( 14, $h - $k ), $gold ); } }
		$a = $X( $F['los'] ); $tip = null; $mark = null; $dir = (int) ( $F['dir'] ?? 1 ); $end = $F['end'] ?? null; $air = $F['air'] ?? null;
		if ( $F['k'] === 'fg' ) {
			$b = $dir > 0 ? $X( 110 ) - 6 : $X( -10 ) + 6; $kx = $X( $F['kick'] );
			if ( ! empty( $F['blocked'] ) ) { $e = $kx + ( $a - $kx ) * 1.4; $pts = DBD_Tall_Canvas::quad( array( $kx, $cy ), array( ( $kx + $e ) / 2, $cy - 50 ), array( $e, $cy - 20 ) ); $tip = array( $e, $cy - 20 ); $mark = 'BLOCKED'; }
			else { $pts = DBD_Tall_Canvas::quad( array( $kx, $cy ), array( ( $kx + $b ) / 2, $cy - 230 * $h / 420 ), array( $b, $cy ) ); $tip = array( $b, $cy ); $mark = ! empty( $F['good'] ) ? 'GOOD' : 'NO GOOD'; }
			$c->rect( $b - 4, $cy - 46, 9, 92, $gold ); $c->path( $pts, $red, 8 );
		} elseif ( $F['k'] === 'sack' && $end !== null ) {
			$e = $X( $end ); $c->path( DBD_Tall_Canvas::quad( array( $a, $cy ), array( ( $a + $e ) / 2, $cy - 120 ), array( $e, $cy ) ), $red, 8 ); $tip = array( $e, $cy ); $mark = 'SACK';
		} elseif ( $air !== null ) {
			$cc = $X( $air ); $side = array( 'left' => -1, 'right' => 1 )[ (string) ( $F['loc'] ?? '' ) ] ?? 0; $ya = $cy + $side * $dir * 95 * $h / 420;
			$c->path( DBD_Tall_Canvas::quad( array( $a, $cy ), array( ( $a + $cc ) / 2, min( $cy, $ya ) - min( 170, 30 + abs( $cc - $a ) * 0.45 ) ), array( $cc, $ya ) ), $red, 8 ); $tip = array( $cc, $ya );
			if ( $F['k'] === 'comp' && $end !== null && abs( $X( $end ) - $cc ) > 4 ) { $c->path( array( array( $cc, $ya ), array( $X( $end ), $ya ) ), $red, 8 ); $tip = array( $X( $end ), $ya ); }
			$mark = $F['k'] === 'int' ? 'INTERCEPTED' : ( ! empty( $F['td'] ) ? 'TOUCHDOWN' : null );
		} elseif ( $end !== null ) {
			$e = $X( $end ); $c->path( array( array( $a, $cy ), array( $e, $cy ) ), $red, 8 ); $tip = array( $e, $cy ); $mark = ! empty( $F['td'] ) ? 'TOUCHDOWN' : null;
		}
		if ( $tip ) { $c->ring( $tip[0], $tip[1], 15, $wh, $red, 6 ); }
		if ( $mark && $tip ) { $mx = max( $X( 0 ) + 120, min( $tip[0], $X( 100 ) - 120 ) ); $c->text( $mx - $c->w( $mark, 'b', 40 ) / 2, $y0 + 58, $mark, 'b', 40, $wh ); }
	}

	/** The play that decided it: its down and distance, the field, the play-by-play line, the winner's chance before and after. */
	private static function draw_game_play( $c, $s, $wk ) {
		$W = DBD_Tall::W; $H = DBD_Tall::H; $p = $s['sh']['play'];
		$y = $c->title( array( 'THE PLAY THAT DECIDED IT' ), self::up( $s['name'] ) . ' · ' . $wk, 56, $W - 112, 128, 96 );
		$head = self::up( $p['head'] ); $c->text( 56, $y + 92, $head, 'b', $c->fit( $head, 'b', 64, $W - 112 ), $c->t['ink'] );
		$c->text( 56, $y + 142, (string) $p['sub'], 'p', $c->fit( (string) $p['sub'], 'p', 30, $W - 112 ), $c->t['mut'] );
		$fy = $y + 180; $yy = $fy + 440 + 50;
		if ( ! empty( $p['field'] ) ) {
			self::game_field( $c, $p['field'], 56, $fy, $W - 112, 440 );
			foreach ( array_slice( $c->wrap( (string) $p['desc'], 'p', 30, $W - 112 ), 0, 3 ) as $l ) { $c->text( 56, $yy, $l, 'p', 30, $c->t['ink'] ); $yy += 42; }
		} else {  /* a play the video couldn't place on the field: its line, large */
			$yy = $fy + 60; foreach ( array_slice( $c->wrap( (string) $p['desc'], 'p', 40, $W - 112 ), 0, 9 ) as $l ) { $c->text( 56, $yy, $l, 'p', 40, $c->t['ink'] ); $yy += 56; }
		}
		$my = $H - 300; $c->text( 56, $my, self::up( str_replace( '’', "'", $p['who'] . ' chance to win' ) ), 's', 30, $c->t['mut'], false, 1.8 );
		$c->text( 56, $my + 112, (string) $p['ah'], 'b', 120, $c->t['mut'] ); $ax = 56 + $c->w( (string) $p['ah'], 'b', 120 ) + 34;
		$c->text( $ax, $my + 100, '→', 'p', 72, $c->t['mut'] ); $c->text( $ax + 100, $my + 112, (string) $p['bh'], 'b', 120, $c->t['red'] );
		$c->rect( 56, $my + 140, $W - 112, 18, $c->t['line'] ); $c->rect( 56, $my + 140, ( $W - 112 ) * (int) $p['wb'] / 100, 18, $c->t['red'] ); $c->rect( 56, $my + 140, ( $W - 112 ) * (int) $p['wa'] / 100, 18, $c->t['mut'] );
	}

	/** The game's leaders: passing, rushing and receiving, each on a row with the team's logo tile, the full name and the stat line. */
	private static function draw_game_leaders( $c, $s, $wk ) {
		$W = DBD_Tall::W; $y = $c->title( array( 'GAME LEADERS' ), self::up( $s['name'] ) . ' · ' . $wk . ' · FINAL', 56, $W - 112, 128, 96 ) + 40; $bh = 270;
		foreach ( $s['leaders'] as $j => $x ) {
			$yy = $y + $j * ( $bh + 26 ); $c->rect( 56, $yy, $W - 112, $bh, $c->t['row'] );
			$c->text( 92, $yy + 64, $x[0], 's', 30, $c->t['red'], false, 2.4 ); $c->tile( $x[1], 92, $yy + 96, 140, 140 );
			$nm = self::up( $x[2] ); $c->text( 268, $yy + 160, $nm, 'b', $c->fit( $nm, 'b', 76, $W - 112 - 250 ), $c->t['ink'] );
			$c->text( 268, $yy + 214, $x[3], 'p', $c->fit( $x[3], 'p', 34, $W - 112 - 250 ), $c->t['mut'] );
		}
	}

	/* ------------------------------------------------------------------ the toolbar item and the panel */

	const BAR = array( 'p' => 'Share player', 'team' => 'Share team', 'po' => 'Share standings', 'pw' => 'Share rankings', 'game' => 'Share game' );

	/** The toolbar item, for an admin on a page with something to share. */
	public static function bar( $bar ) {
		if ( ! self::admin() || ! is_object( $bar ) || ! method_exists( $bar, 'add_node' ) ) { return; }
		$s = self::here(); if ( ! $s || ! self::items( $s ) ) { return; }
		$bar->add_node( array( 'id' => 'dbd-share', 'title' => '<span class="ab-icon" aria-hidden="true"></span><span class="ab-label">' . esc_html( self::BAR[ $s['kind'] ] ) . '</span>', 'href' => '#dbd-share', 'meta' => array( 'class' => 'dbd-share-node', 'title' => 'Share ' . $s['name'] ) ) );
	}

	public static function assets() {
		if ( ! self::admin() || ! self::here() ) { return; }
		wp_enqueue_style( 'dbd-share-player', DBD_URL . 'assets/share-player.css', array(), DBD_VERSION );
		wp_enqueue_script( 'dbd-share-player', DBD_URL . 'assets/share-player.js', array(), DBD_VERSION, true );
	}

	/** The record each network keeps for one post a week: a player or a team (any of its graphics), or one standings graphic; a game's graphic, once (SCOPE §111). */
	public static function job_key( $id, $k = '' ) { if ( strpos( (string) $id, 'game-' ) === 0 ) { return 'share-' . (int) DBD_Data::season() . '-' . $id . '-' . $k; } return 'share-' . (int) DBD_Data::season() . '-w' . (int) DBD_Data::through_week() . '-' . $id . ( $id === 'po' ? '-' . $k : '' ); }

	/**
	 * What the panel needs: the buttons in rows (a player's or team's best three; the playoffs page's picture, conferences and divisions),
	 * each with its text, graphic and the networks it has gone to this week, and the address to post through.
	 */
	public static function data( $s ) {
		$all = self::items( $s ); if ( $s['kind'] !== 'po' ) { $all = array_slice( $all, 0, 3 ); }
		$rows = array( array(), array() );
		foreach ( $all as $x ) {
			$jk = self::job_key( $s['id'], $x['k'] ); $done = array();
			foreach ( array_keys( self::NETS ) as $n ) { list( , $l ) = self::net_state( $n, $jk ); if ( $l !== '' ) { $done[ $n ] = $l; } }
			$rows[ (int) $x['row'] ][] = array( 'k' => $x['k'], 'lab' => $x['lab'], 'rank' => $x['rank'] ?? '', 'text' => $x['text'], 'img' => self::img_url( $s['id'], $x['k'] ), 'file' => $x['file'], 'posted' => (object) $done );
		}
		$nets = array(); foreach ( self::NETS as $n => $name ) { list( $on ) = self::net_state( $n, '' ); $nets[] = array( 'n' => $n, 'name' => $name, 'on' => $on ); }
		return array( 'id' => $s['id'], 'name' => $s['name'], 'kind' => $s['kind'], 'url' => self::page_link( $s ), 'lab' => in_array( $s['kind'], array( 'po', 'pw', 'game' ), true ) ? 'Graphic' : 'Stat', 'rows' => array_values( array_filter( $rows ) ), 'nets' => $nets,
			'ajax' => function_exists( 'admin_url' ) ? admin_url( 'admin-ajax.php' ) : '', 'nonce' => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( self::NONCE ) : '' );
	}

	/** The panel, in the footer: for an admin on a page with something to share, and nothing for anyone else. */
	public static function footer() { echo self::panel(); }
	public static function panel() {
		if ( ! self::admin() ) { return ''; }
		$s = self::here(); if ( ! $s || ! self::items( $s ) ) { return ''; }
		$d = self::data( $s );
		$box = function ( $x ) { return '<label class="dbs-net" data-net="' . esc_attr( $x['n'] ) . '"><input type="checkbox" value="' . esc_attr( $x['n'] ) . '"' . ( $x['on'] ? ' checked' : ' disabled' ) . '>' . esc_html( $x['name'] ) . '</label>'; };
		return '<dialog class="dbs" id="dbd-share" aria-labelledby="dbs-h"><div class="dbs-in">'
			. '<div class="dbs-top"><h2 id="dbs-h">Share ' . esc_html( $s['name'] ) . '</h2><button type="button" class="dbs-x" aria-label="Close">×</button></div>'
			. '<figure class="dbs-fig"><img alt="" width="360" height="450" decoding="async"></figure>'
			. '<div class="dbs-side">'
			. '<p class="dbs-lab dbs-first" id="dbs-sl">' . esc_html( $d['lab'] ) . '</p><div class="dbs-stats" role="group" aria-labelledby="dbs-sl"></div>'
			. '<p class="dbs-lab"><label for="dbs-t">Text</label></p><textarea id="dbs-t" rows="4" readonly></textarea>'
			. '<div class="dbs-btns"><button type="button" class="dbs-b pri dbs-share" hidden>Share…</button><a class="dbs-b dbs-dl" download>Download graphic</a><button type="button" class="dbs-b dbs-copy">Copy text</button></div>'
			. '<p class="dbs-msg" role="status" aria-live="polite"></p>'
			. '<div class="dbs-post">'
			. '<p class="dbs-lab" id="dbs-pl">Post as Down by Down</p><div class="dbs-nets" role="group" aria-labelledby="dbs-pl">' . implode( '', array_map( $box, $d['nets'] ) ) . '</div>'
			. '<div class="dbs-btns"><button type="button" class="dbs-b pri dbs-now">Post now</button></div><ul class="dbs-st" aria-live="polite"></ul>'
			. '<p class="dbs-lab">Post from your own account</p>'
			. '<div class="dbs-btns dbs-own"><button type="button" class="dbs-b" data-net="x">Post on X</button><button type="button" class="dbs-b" data-net="bsky">Post on Bluesky</button><button type="button" class="dbs-b" data-net="th">Post on Threads</button><button type="button" class="dbs-b" data-net="fb">Share on Facebook</button></div>'
			. '<p class="dbs-hint">Each opens a new post in whatever account you’re logged into on that site, with the text filled in, and copies the graphic so you can paste it in. Facebook copies the text instead.</p>'
			. '</div><p class="dbs-note">Only site admins see this.</p></div></div>'
			. '<script type="application/json" id="dbs-data">' . wp_json_encode( $d, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . '</script></dialog>';
	}

	/* ------------------------------------------------------------------ Post now */

	/** A network's state: array( connected, the link of this record's post or '' ). $jk '' asks only whether it's connected. */
	public static function net_state( $n, $jk ) {
		switch ( $n ) {
			case 'ig':   $on = DBD_Instagram::can_post(); $j = $jk !== '' ? DBD_Instagram::job( $jk ) : null; break;
			case 'bsky': $on = DBD_Bluesky::connected(); $j = $jk !== '' ? DBD_Bluesky::job( $jk ) : null; break;
			case 'x':    $on = DBD_X::connected(); $j = $jk !== '' ? DBD_X::job( $jk ) : null; break;
			case 'th':   $on = DBD_Threads::connected(); $j = $jk !== '' ? DBD_Threads::job( $jk ) : null; break;
			default:     return array( false, '' );
		}
		if ( ( $j['state'] ?? '' ) !== 'sent' ) { return array( (bool) $on, '' ); }
		$l = (string) ( $j['link'] ?? '' ); return array( (bool) $on, $l !== '' ? $l : '#' );  /* posted, even where the network gave no link back */
	}

	/** The Instagram caption: the text, the bio line, then #NFL and the team (a game's two teams). */
	public static function caption( $s, $text ) {
		$tm = ( $s['kind'] ?? '' ) === 'game' ? array( $s['away'], $s['home'] ) : array_filter( array( (string) ( $s['team'] ?? '' ) ) );
		return $text . "\n\nLink in bio (downbydown.com)\n\n#NFL" . implode( '', array_map( function ( $t ) { return ' ' . DBD_Pack::tag( $t ); }, $tm ) );
	}

	/** Post one graphic to one of Down by Down's networks: array( link, error ). $id: a player id, team-MIN or po. */
	public static function post( $id, $k, $net ) {
		$s = self::of( $id ); $it = $s ? self::item( $s, $k ) : null; if ( ! $it ) { return array( '', 'that isn’t something this page can share' ); }
		if ( ! isset( self::NETS[ $net ] ) ) { return array( '', 'not a network' ); }
		$key = self::key( $s['id'], $k ); list( $file ) = DBD_Card::ensure( $key, true ); if ( $file === '' ) { return array( '', 'the graphic couldn’t be drawn' ); }
		$text = $it['text']; $link = self::page_link( $s ); $jk = self::job_key( $s['id'], $k ); $img = self::img_url( $s['id'], $k );
		switch ( $net ) {
			case 'x':    return DBD_X::share( $jk, $text . ' ' . $link, $file );
			case 'bsky': return DBD_Bluesky::share( $jk, $text, $link, $file, $text );
			case 'ig':   return DBD_Instagram::share( $jk, self::caption( $s, $text ), $img );
			case 'th':   return DBD_Threads::share( $jk, $text . ' ' . $link, $img );
		}
		return array( '', 'not a network' );
	}

	/** The panel's Post now, one network a request. */
	public static function post_action() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) || ! current_user_can( 'manage_options' ) ) { wp_send_json_error( array( 'err' => 'Not allowed: reload the page and try again.' ), 403 ); }
		$id = sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) ); $k = sanitize_key( wp_unslash( $_POST['k'] ?? '' ) ); $net = sanitize_key( wp_unslash( $_POST['net'] ?? '' ) );
		list( $link, $err ) = self::post( $id, $k, $net );
		if ( $err !== '' ) { wp_send_json_error( array( 'err' => $err ) ); }
		wp_send_json_success( array( 'link' => $link ) );
	}
}
