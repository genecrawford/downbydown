<?php
/**
 * Down by Down Power Rankings (SCOPE §106). A pure formula, worked out by tools/build_rankings.py into rankings.json, one ranking per
 * finished week; this class shows it. A week's ranking goes up with that week's weekly post (the Tuesday after its last game, 8:00 AM
 * Eastern) and the build freezes it then, so the moves are against what people saw the week before.
 *   - The page, /power-rankings/ (the newest published week) and /power-rankings/week/N/: the season so far (the week's top 10, rank
 *     by week, and any other team added, §107/§108), 1–32 with the move, record, rating, the offense and defense EPA ranks through that week, and the last game, then
 *     "How the rankings work".
 *   - The weekly post's Power Rankings section, the team page's header line, the Share pack's Tuesday 5:00 PM post and Share rankings.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class DBD_Power {
	/** rankings.json's row: team, rating, efficiency, wins, losses, ties, offense rank, defense rank, last opponent, points for, against. */
	const COLS = array( 't', 'rating', 'eff', 'w', 'l', 'ties', 'off', 'def', 'opp', 'pf', 'pa' );
	const LAST_WEEK = 18;
	/** The harness sets the clock. */
	public static $now = null;

	public static function file() {
		$f = DBD_Data::get( 'rankings.json' );
		return is_array( $f ) && (int) ( $f['season'] ?? 0 ) === (int) DBD_Data::season() && ! empty( $f['weeks'] ) && is_array( $f['weeks'] ) ? $f : null;
	}
	/** When week $n's ranking goes up: the build's time, or the weekly post's. */
	public static function pub( $n ) { $f = self::file(); $p = (int) ( $f['weeks'][ (string) (int) $n ]['pub'] ?? 0 ); return $p ?: (int) DBD_Post::tuesday( (int) $n ); }
	/** The published weeks, oldest first: every week once a season is archived. */
	public static function weeks() {
		$f = self::file(); if ( ! $f ) { return array(); } $now = (int) ( self::$now ?? time() ); $o = array();
		foreach ( array_keys( $f['weeks'] ) as $k ) { $n = (int) $k; if ( $n >= 1 && $n <= self::LAST_WEEK && ( DBD_Data::archived() || self::pub( $n ) <= $now ) ) { $o[] = $n; } }
		sort( $o ); return $o;
	}
	public static function latest() { $w = self::weeks(); return $w ? (int) max( $w ) : 0; }
	public static function url( $n = 0 ) { return DBD_Router::url( $n && $n !== self::latest() ? array( 'view' => 'power', 'week' => (int) $n ) : array( 'view' => 'power' ) ); }

	/** Week $n's ranking: array( rank, t, rating, eff, w, l, ties, off, def, opp, pf, pa, move ), move against the week before or null. */
	public static function board( $n ) {
		$f = self::file(); $rows = (array) ( $f['weeks'][ (string) (int) $n ]['rows'] ?? array() ); if ( ! $rows ) { return array(); }
		$prev = array(); foreach ( (array) ( $f['weeks'][ (string) ( (int) $n - 1 ) ]['rows'] ?? array() ) as $i => $r ) { $prev[ (string) $r[0] ] = $i + 1; }
		$o = array();
		foreach ( $rows as $i => $r ) {
			if ( ! is_array( $r ) || count( $r ) < count( self::COLS ) ) { continue; }
			$x = array_combine( self::COLS, array_slice( $r, 0, count( self::COLS ) ) ); $x['rank'] = $i + 1;
			$x['move'] = isset( $prev[ $x['t'] ] ) ? $prev[ $x['t'] ] - ( $i + 1 ) : null; $o[] = $x;
		}
		return $o;
	}
	/** A team's place in the newest published ranking, or 0. */
	public static function place( $t ) { foreach ( self::board( self::latest() ) as $x ) { if ( $x['t'] === $t ) { return (int) $x['rank']; } } return 0; }

	public static function nick( $t ) { return (string) ( DBD_Data::team( $t )['nick'] ?? $t ); }
	public static function rec( $x ) { return (int) $x['w'] . '-' . (int) $x['l'] . ( (int) $x['ties'] ? '-' . (int) $x['ties'] : '' ); }
	public static function rating( $v ) { $v = (float) $v; return ( $v > 0 ? '+' : ( $v < 0 ? '−' : '' ) ) . number_format( abs( $v ), 1 ); }
	/** "Beat the Buccaneers 38–20", "Lost to the Bills 13–10", "Bye in Week 12". */
	public static function last( $x, $n ) {
		if ( (string) $x['opp'] === '' ) { return 'Bye in Week ' . (int) $n; }
		$pf = (int) $x['pf']; $pa = (int) $x['pa']; $o = self::nick( $x['opp'] );
		if ( $pf > $pa ) { return 'Beat the ' . $o . ' ' . $pf . '–' . $pa; }
		if ( $pf < $pa ) { return 'Lost to the ' . $o . ' ' . $pa . '–' . $pf; }
		return 'Tied the ' . $o . ' ' . $pf . '–' . $pa;
	}
	private static function when( $t, $f ) { return function_exists( 'wp_date' ) ? wp_date( $f, (int) $t, new DateTimeZone( 'America/New_York' ) ) : gmdate( $f, (int) $t ); }

	/** The page. */
	public static function page( $n ) {
		$kick = (int) DBD_Data::season() . ' season';
		if ( ! $n ) {
			return '<div class="dbd-ttitle"><div class="t-stagger"><p class="dbd-kicker t-stagger-line t-stagger-line--1">' . esc_html( $kick ) . '</p><h1 class="t-stagger-line t-stagger-line--2"><span>Power Rankings</span></h1></div></div>'
				. '<section class="dbd-panel"><div class="dbd-empty"><h2>The first rankings aren’t out yet</h2><p>They come out the Tuesday after Week 1’s games, with the weekly post, and every Tuesday after that.</p></div></section>' . self::how();
		}
		$B = self::board( $n ); $weeks = array_reverse( self::weeks() );
		$opts = ''; foreach ( $weeks as $w ) { $opts .= '<option value="' . esc_url( self::url( $w ) ) . '"' . ( $w === (int) $n ? ' selected' : '' ) . '>Week ' . (int) $w . '</option>'; }
		$next = (int) $n === self::latest() && (int) $n < self::LAST_WEEK && DBD_Data::week_games( (int) $n + 1 ) ? self::pub( (int) $n + 1 ) : 0;
		$h = '<div class="dbd-ttitle pr-title"><div class="t-stagger"><p class="dbd-kicker t-stagger-line t-stagger-line--1">Week ' . (int) $n . '</p><h1 class="t-stagger-line t-stagger-line--2">Down by Down Power Rankings</h1>'
			. '<p class="dbd-sub t-stagger-line t-stagger-line--3">All 32 teams by one formula: how well they play, snap by snap, against the teams they’ve played, with recent games counting more and a little for winning. No opinions. Updated every Tuesday morning.</p></div></div>'
			. '<div class="pr-bar"><label>Week <select onchange="if(this.value)location.href=this.value">' . $opts . '</select></label><span class="pr-when">Published ' . esc_html( self::when( self::pub( $n ), 'l, F j, g:i A' ) ) . ' ET'
			. ( $next ? ' · Next update ' . esc_html( self::when( $next, 'l, F j' ) ) : '' ) . '</span></div>';
		$rows = '';
		foreach ( $B as $x ) {
			$m = $x['move']; $mv = $m === null ? '<span class="pr-mv eq" title="New this week">–</span>' : ( $m > 0 ? '<span class="pr-mv up" title="Up ' . $m . ' since Week ' . ( $n - 1 ) . '">▲' . $m . '</span>' : ( $m < 0 ? '<span class="pr-mv dn" title="Down ' . ( -$m ) . ' since Week ' . ( $n - 1 ) . '">▼' . ( -$m ) . '</span>' : '<span class="pr-mv eq" title="Same as Week ' . ( $n - 1 ) . '">–</span>' ) );
			$T = DBD_Data::team( $x['t'] ); $last = self::last( $x, $n ); $or = DBD_Grades::ordinal( (int) $x['off'] ); $dr = DBD_Grades::ordinal( (int) $x['def'] );
			$rows .= '<tr' . ( $x['rank'] <= 5 ? ' class="top"' : '' ) . '><td class="pr-rk">' . (int) $x['rank'] . '</td><td class="pr-mvc">' . $mv . '</td>'
				. '<td><div class="pr-tm">' . DBD_Marks::tile( $x['t'], 28 ) . '<span><a href="' . esc_url( DBD_Router::url( array( 'team' => $x['t'] ) ) ) . '">' . esc_html( (string) ( $T['name'] ?? $x['t'] ) ) . '</a>'
				. '<small class="pr-sm">' . esc_html( $last . ' · Offense ' . $or . ' · Defense ' . $dr ) . '</small></span></div></td>'
				. '<td class="pr-n">' . esc_html( self::rec( $x ) ) . '</td><td class="pr-n pr-rt">' . esc_html( self::rating( $x['rating'] ) ) . '</td><td class="pr-n pr-wide">' . esc_html( $or ) . '</td><td class="pr-n pr-wide">' . esc_html( $dr ) . '</td><td class="pr-lg pr-wide">' . esc_html( $last ) . '</td></tr>';
		}
		$h .= self::season( $n );
		$h .= '<section class="dbd-panel pr-panel"><div class="dbd-tw"><table class="pr-t"><thead><tr><th class="pr-n">#</th><th><span class="screen-reader-text">Move</span></th><th>Team</th><th class="pr-n">Record</th><th class="pr-n">Rating</th><th class="pr-n pr-wide">Offense</th><th class="pr-n pr-wide">Defense</th><th class="pr-wide">Last game</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
		return $h . self::how( $n );
	}

	/* ------------------------------------------------------------------ The season so far (SCOPE §107, §108) */
	const SEASON_TOP = 10;
	/** The two drawings: wide (desktop) and narrow (phone), each its own viewBox so the type stays readable. gap: the least room between two end labels. */
	const SEASON_DRAW = array(
		'w' => array( 'W' => 760, 'ml' => 34, 'mr' => 86, 'mt' => 14, 'mb' => 30, 'step' => 22, 'low' => 7.5, 'logo' => 16, 'fs' => 12, 'dot' => 4.5, 'gap' => 18 ),
		'n' => array( 'W' => 360, 'ml' => 26, 'mr' => 62, 'mt' => 12, 'mb' => 26, 'step' => 19, 'low' => 6, 'logo' => 13, 'fs' => 11, 'dot' => 3.5, 'gap' => 15 ),
	);

	/**
	 * Week $n's top 10 and their rank in every published week up to $n, as a bump chart above the table (mock v83). All 32 are drawn;
	 * 11 to 32 stay hidden until someone picks one from "Add a team…" (assets/power.js), which shows its line dashed, gives it a button
	 * with an × and follows it. Ranks 1–10 get most of the height and 11–32 are squeezed below. Weeks 1–18 stay on the axis.
	 */
	public static function season( $n ) {
		$n = (int) $n; $all = self::board( $n ); if ( ! $all ) { return ''; } $K = self::SEASON_TOP;
		$weeks = array_values( array_filter( self::weeks(), function ( $w ) use ( $n ) { return $w <= $n; } ) ); if ( ! in_array( $n, $weeks, true ) ) { $weeks[] = $n; }
		$at = array(); foreach ( $weeks as $w ) { foreach ( self::board( $w ) as $x ) { $at[ $x['t'] ][ $w ] = $x; } }
		$logos = DBD_Data::logos(); $btns = ''; $opts = ''; $draw = '';
		foreach ( $all as $i => $x ) {
			$T = DBD_Data::team( $x['t'] ); $lg = $logos ? DBD_Data::logo( $x['t'] ) : ''; $nm = (string) ( $T['name'] ?? $x['t'] );
			if ( $i < $K ) {
				$btns .= '<button type="button" data-t="' . esc_attr( $x['t'] ) . '" aria-pressed="' . ( $i ? 'false' : 'true' ) . '" title="' . esc_attr( $nm ) . '">'
					. ( $lg ? '<img src="' . esc_url( $lg ) . '" alt="" width="22" height="22" loading="lazy" decoding="async">' : '' ) . '<span>' . esc_html( $x['t'] ) . '</span><b>' . ( $i + 1 ) . '</b></button>';
			} else {
				$opts .= '<option value="' . esc_attr( $x['t'] ) . '">' . esc_html( ( $i + 1 ) . ' ' . $nm ) . '</option>';
			}
		}
		foreach ( self::SEASON_DRAW as $cls => $g ) { $draw .= self::season_svg( $cls, $g, $n, $all, $at, $logos ); }
		$sel = $opts ? '<option value="">Add a team…</option>' . $opts : '';
		return '<section class="dbd-panel pr-ss" id="season"><div class="pr-ss-h"><h2>The season so far</h2><p>Week ' . $n . '’s top ' . min( $K, count( $all ) ) . ', and where they ranked every week.' . ( $sel ? ' Add any other team.' : '' ) . '</p></div>'
			. '<div class="pr-ss-t">' . $btns . ( $sel ? '<label class="pr-ss-add"><span class="screen-reader-text">Add a team to the chart</span><select>' . $sel . '</select></label>' : '' ) . '</div>'
			. ( $sel ? '<div class="pr-ss-addm"><select aria-label="Add a team to the chart">' . $sel . '</select></div>' : '' )
			. '<div class="pr-ss-c">' . $draw . '<div class="pr-ss-tip" hidden></div></div></section>';
	}

	private static function season_svg( $cls, $g, $n, $all, $at, $logos ) {
		$N = self::LAST_WEEK; $K = self::SEASON_TOP; $W = $g['W']; $ml = $g['ml']; $mr = $g['mr'];
		$y = function ( $r ) use ( $g, $K ) { $r = (int) $r; return round( $g['mt'] + ( $r <= $K ? ( $r - 1 ) * $g['step'] : ( $K - 1 ) * $g['step'] + ( $r - $K ) * $g['low'] ), 1 ); };
		$x = function ( $w ) use ( $W, $ml, $mr, $N ) { return round( $ml + ( $w - 1 ) * ( $W - $ml - $mr ) / ( $N - 1 ), 1 ); };
		$H = (int) round( $y( 32 ) + $g['mb'] );
		$s = '<svg class="pr-ss-' . $cls . '" viewBox="0 0 ' . $W . ' ' . $H . '" data-g="' . implode( ',', array( $W, $ml, $mr, $g['mt'], $g['step'], $g['low'], $K, $g['gap'], $g['logo'], $g['fs'], $H ) ) . '" role="img" aria-label="' . esc_attr( 'Week ' . $n . '’s top ' . min( $K, count( $all ) ) . ' teams and their rank in every week so far' ) . '">'
			. '<rect class="band" x="' . ( $ml - 6 ) . '" y="' . ( $y( 1 ) - $g['step'] / 2 ) . '" width="' . ( $W - $ml - $mr + 12 ) . '" height="' . ( $y( $K ) - $y( 1 ) + $g['step'] ) . '" rx="3"/>';
		foreach ( array( 1, 5, 10, 20, 32 ) as $r ) { $s .= '<line class="gl" x1="' . ( $ml - 6 ) . '" x2="' . ( $W - $mr + 6 ) . '" y1="' . $y( $r ) . '" y2="' . $y( $r ) . '"/><text class="ax" x="' . ( $ml - 10 ) . '" y="' . ( $y( $r ) + 4 ) . '" text-anchor="end">' . $r . '</text>'; }
		for ( $w = 1; $w <= $N; $w++ ) { if ( $cls === 'w' || ( $w % 2 === 1 && $w < $N - 1 ) || $w === $N ) { $s .= '<text class="ax" x="' . $x( $w ) . '" y="' . ( $H - 8 ) . '" text-anchor="middle">' . $w . '</text>'; } }
		$s .= '<text class="ax" x="' . ( $ml - 10 ) . '" y="' . ( $H - 8 ) . '" text-anchor="end">Wk</text>';
		if ( $N - $n >= ( $cls === 'w' ? 4 : 3 ) ) { $s .= '<text class="fut" x="' . round( ( $x( $n + 1 ) + $x( $N ) ) / 2, 1 ) . '" y="' . ( $y( 6 ) + 4 ) . '" text-anchor="middle">' . ( $cls === 'w' ? 'Weeks ' . ( $n + 1 ) . '–' . $N . ' to come' : 'To come' ) . '</text>'; }
		$s .= '<g class="tms">';
		$order = array_keys( $all ); array_shift( $order ); $order[] = 0;  /* No. 1 drawn last, on top */
		foreach ( $order as $i ) {
			$t = $all[ $i ]['t']; $T = DBD_Data::team( $t ); $pts = array(); $dots = '';
			foreach ( (array) ( $at[ $t ] ?? array() ) as $w => $z ) {
				$pts[] = $x( $w ) . ',' . $y( $z['rank'] );
				$dots .= '<circle class="dot" cx="' . $x( $w ) . '" cy="' . $y( $z['rank'] ) . '" r="' . $g['dot'] . '" data-w="' . (int) $w . '" data-r="' . esc_attr( DBD_Grades::ordinal( (int) $z['rank'] ) ) . '" data-v="' . esc_attr( self::rating( $z['rating'] ) ) . '" data-c="' . esc_attr( self::rec( $z ) ) . '"/>';
			}
			$pl = implode( ' ', $pts ); $ly = $y( $i + 1 ); $lg = $logos ? DBD_Data::logo( $t ) : '';
			$s .= '<g class="tm' . ( $i ? '' : ' on' ) . ( $i >= $K ? ' x' : '' ) . '" data-t="' . esc_attr( $t ) . '" data-k="' . ( $i + 1 ) . '" data-n="' . esc_attr( (string) ( $T['name'] ?? $t ) ) . '"' . ( $lg ? ' data-l="' . esc_url( $lg ) . '"' : '' ) . '>'
				. '<polyline class="ln" points="' . $pl . '"/><polyline class="hl" points="' . $pl . '"/>' . $dots
				. ( $lg ? '<image href="' . esc_url( $lg ) . '" x="' . ( $W - $mr + 8 ) . '" y="' . ( $ly - $g['logo'] / 2 ) . '" width="' . $g['logo'] . '" height="' . $g['logo'] . '"/>' : '' )
				. '<text class="end" x="' . ( $W - $mr + ( $lg ? 11 + $g['logo'] : 8 ) ) . '" y="' . round( $ly + $g['fs'] / 3, 1 ) . '">' . ( $i + 1 ) . ' ' . esc_html( $t ) . '</text></g>';
		}
		return $s . '</g></svg>';
	}

	/** The five steps, as the page's tiles say them. */
	const STEPS = array(
		array( 'Every play is scored', 'EPA, expected points added, measures how much each play changed a team’s chance to score. A 12-yard gain on 3rd and 10 is worth more than the same 12 yards on 1st and 10.' ),
		array( 'Every game gets one number', 'The offense’s EPA a play minus the EPA a play its defense allowed.' ),
		array( 'Who you played matters', 'Each game counts for more against a good team and less against a bad one, using the opponent’s own rating.' ),
		array( 'Recent games count more', 'Each week older counts 8% less, so a game two months ago counts about half as much as last week’s.' ),
		array( 'Winning still counts', 'A team’s record adds up to 10 points if it’s unbeaten and takes away up to 10 if it hasn’t won.' ),
	);
	const DECAY = 0.92; const RECORD = 20;

	/** The record's points in a rating: (win percentage − .500) × 20, to one decimal. */
	public static function record_points( $x ) { $g = (int) $x['w'] + (int) $x['l'] + (int) $x['ties']; return $g ? round( ( ( (int) $x['w'] + (int) $x['ties'] / 2 ) / $g - 0.5 ) * self::RECORD, 1 ) : 0.0; }

	/**
	 * How the rankings work (mock v81): the five steps as tiles, the math for week $n's No. 1 (its play-by-play part, its record's part,
	 * the rating; the parts add up to the rating as shown), how much each past week counts on the field's green, and the closing line.
	 */
	public static function how( $n = 0 ) {
		$tiles = '';
		foreach ( self::STEPS as $i => $s ) { $tiles .= '<div class="pr-st"><div class="pr-sn">' . sprintf( '%02d', $i + 1 ) . '</div><h3>' . esc_html( $s[0] ) . '</h3><p>' . esc_html( $s[1] ) . '</p></div>'; }
		$math = '';
		$B = $n ? self::board( $n ) : array();
		if ( $B ) {
			$x = $B[0]; $T = DBD_Data::team( $x['t'] ); $rp = self::record_points( $x ); $play = round( (float) $x['rating'] - $rp, 1 );
			$mark = DBD_Data::logos() && DBD_Data::logo( $x['t'] ) ? '<img src="' . esc_url( DBD_Data::logo( $x['t'] ) ) . '" alt="" width="44" height="44" loading="lazy" decoding="async">' : DBD_Marks::tile( $x['t'], 44 );
			$math = '<div class="pr-box"><div class="pr-lab">The math for Week ' . (int) $n . '’s No. 1</div>'
				. '<div class="pr-eqh">' . $mark . '<div><b>' . esc_html( (string) ( $T['name'] ?? $x['t'] ) ) . '</b><small>' . esc_html( self::rec( $x ) . ' · 1st in the Week ' . (int) $n . ' rankings' ) . '</small></div></div>'
				. '<div class="pr-eq"><div class="pr-term"><div class="v">' . esc_html( self::rating( $play ) ) . '</div><div class="w">Play by play, against who they played, recent weeks first</div></div><div class="pr-op" aria-hidden="true">+</div>'
				. '<div class="pr-term"><div class="v">' . esc_html( self::rating( $rp ) ) . '</div><div class="w">Their ' . esc_html( self::rec( $x ) ) . ' record</div></div><div class="pr-op" aria-hidden="true">=</div>'
				. '<div class="pr-term tot"><div class="v">' . esc_html( self::rating( $x['rating'] ) ) . '</div><div class="w">Their rating</div></div></div></div>';
		}
		$bars = '';
		for ( $k = 0; $k < 12; $k++ ) { $w = (int) round( pow( self::DECAY, $k ) * 100 ); $bars .= '<div class="pr-wk' . ( $k ? '' : ' now' ) . '"><span class="bv">' . $w . '%</span><span class="col"><i style="height:' . $w . '%"></i></span><span class="bl">' . ( $k ? $k : 'Last week' ) . '</span></div>'; }
		$chart = '<div class="pr-chart" role="img" aria-label="How much each week counts: last week in full, each week older 8% less, about half eight weeks ago"><div class="pr-lab">How much each week counts</div><div class="pr-bars">' . $bars . '</div><p class="cap">Weeks ago, across the bottom. Last week counts in full; eight weeks ago, about half.</p></div>';
		return '<section class="dbd-panel pr-how" id="how"><div class="pr-hh"><h2>How the rankings work</h2><span class="dbd-badge">One formula · every Tuesday</span></div><div class="pr-hin">'
			. '<div class="pr-steps">' . $tiles . '</div>'
			. '<div class="pr-two' . ( $math === '' ? ' one' : '' ) . '">' . $math . $chart . '</div>'
			. '<p class="pr-foot">The rating is how many points better than an average team a club plays every 100 snaps, plus its record’s points. A tie goes to the better record. Nobody moves a team by hand: the same formula runs every week, and once a week’s rankings are published they don’t change.</p>'
			. '</div></section>';
	}

	/* ------------------------------------------------------------------ elsewhere: the weekly post, the team page */

	/** The weekly post's section for week $n: the top five, the biggest climb and drop, the link. '' when week $n has no ranking. */
	public static function post_section( $n, $logo, $u ) {
		$B = self::board( $n ); if ( count( $B ) < 5 ) { return ''; }
		$rows = '';
		foreach ( array_slice( $B, 0, 5 ) as $x ) {
			$m = $x['move']; $mv = $m ? ( $m > 0 ? ' · up ' . $m : ' · down ' . ( -$m ) ) : '';
			$rows .= '<tr><td class="ph">' . $logo( $x['t'] ) . '</td><td><a href="' . $u( array( 'team' => $x['t'] ) ) . '"><b>' . (int) $x['rank'] . '. ' . esc_html( self::nick( $x['t'] ) ) . '</b></a><small>' . esc_html( self::rec( $x ) . $mv ) . '</small></td><td class="ln"><b>' . esc_html( self::rating( $x['rating'] ) ) . '</b></td></tr>';
		}
		$mv = array_values( array_filter( $B, function ( $x ) { return $x['move'] !== null && $x['move'] !== 0; } ) ); $line = '';
		if ( $mv ) {
			usort( $mv, function ( $a, $b ) { return array( -$a['move'], $a['rank'] ) <=> array( -$b['move'], $b['rank'] ); } ); $up = $mv[0];
			usort( $mv, function ( $a, $b ) { return array( $a['move'], $a['rank'] ) <=> array( $b['move'], $b['rank'] ); } ); $dn = $mv[0];
			$bits = array();
			if ( $up['move'] > 0 ) { $bits[] = 'Biggest climb: the <b>' . esc_html( self::nick( $up['t'] ) ) . '</b>, up ' . (int) $up['move'] . ' to ' . DBD_Grades::ordinal( (int) $up['rank'] ) . '.'; }
			if ( $dn['move'] < 0 ) { $bits[] = 'Biggest drop: the <b>' . esc_html( self::nick( $dn['t'] ) ) . '</b>, down ' . (int) ( -$dn['move'] ) . ' to ' . DBD_Grades::ordinal( (int) $dn['rank'] ) . '.'; }
			$line = $bits ? '<p>' . implode( ' ', $bits ) . '</p>' : '';
		}
		return '<h2>Power Rankings</h2><p>The top five after Week ' . (int) $n . ', by the Down by Down formula.</p><table class="pl">' . $rows . '</table>' . $line
			. '<p><a href="' . esc_url( DBD_Router::url( array( 'view' => 'power', 'week' => (int) $n ) ) ) . '">All 32, and how the rankings work</a></p>';
	}

	/** The team page's header line: "#13 in the Power Rankings", linked; '' before the first ranking. */
	public static function team_line( $t ) { $p = self::place( $t ); return $p ? '<a class="pr-place" href="' . esc_url( self::url() ) . '">#' . $p . ' in the Power Rankings</a>' : ''; }
}
