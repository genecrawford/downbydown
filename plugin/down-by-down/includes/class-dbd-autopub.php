<?php
/**
 * Auto publish (2.38.0, SCOPE §81): one button on each Share pack item (and each keys side) posts it to every network that can post by itself
 * and is ticked in the settings: Instagram (DBD_Instagram::auto(), in the background) and Bluesky (DBD_Bluesky::post(), during the press).
 * A network that already has the item is left out, so nothing posts twice; an Instagram day still to come is taken over and dropped.
 * Reddit, X and Facebook can't post on their own, so their buttons stay as they are.
 * 2.39.0 (SCOPE §82): a Bluesky day still to come is taken over the same way (the day's run finds the record sent).
 * 2.40.0 (SCOPE §83): X joins (DBD_X::post(), during the press), its days taken over the same way.
 * 2.41.0 (SCOPE §84): Threads joins (DBD_Threads::post(), during the press), the same way.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class DBD_AutoPub {

	const OPT  = 'dbd_ap_set';   /* which networks the button posts to: array( 'ig' => bool, 'bs' => bool, 'x' => bool ) */
	const NETS = array( 'ig' => 'Instagram', 'bs' => 'Bluesky', 'x' => 'X', 'th' => 'Threads' );

	public static function init() { add_action( 'admin_post_dbd_auto_publish', array( __CLASS__, 'action' ) ); }

	/** Ticked or not; a network missing from the saved setting (X, added in 2.40.0, on a site saved before) counts as ticked. */
	public static function settings() { $o = get_option( self::OPT, null ); $s = array(); foreach ( array_keys( self::NETS ) as $k ) { $s[ $k ] = is_array( $o ) && array_key_exists( $k, $o ) ? ! empty( $o[ $k ] ) : true; } return $s; }
	public static function sanitize( $v ) { $s = array(); foreach ( array_keys( self::NETS ) as $k ) { $s[ $k ] = is_array( $v ) && ! empty( $v[ $k ] ); } return $s; }
	/** The networks in a sentence: "Instagram", "Instagram and Bluesky", "Instagram, Bluesky and X". */
	public static function names( $nets ) { $n = array_map( function ( $x ) { return self::NETS[ $x ]; }, array_values( $nets ) ); $last = array_pop( $n ); return $n ? implode( ', ', $n ) . ' and ' . $last : (string) $last; }

	/** The networks the button posts to: ticked and connected. */
	public static function nets() {
		$s = self::settings(); $o = array();
		if ( $s['ig'] && DBD_Instagram::can_post() ) { $o[] = 'ig'; }
		if ( $s['bs'] && DBD_Bluesky::connected() ) { $o[] = 'bs'; }
		if ( $s['x'] && DBD_X::connected() ) { $o[] = 'x'; }
		if ( $s['th'] && DBD_Threads::connected() ) { $o[] = 'th'; }
		return $o;
	}

	/** An item's slot: its pack key ('swing' … 'rush'), or a keys side's 'keys-{game}-{team}' from its square. */
	public static function slot( $n, $it ) {
		if ( ! empty( $it['k'] ) ) { return (string) $it['k']; }
		$sq = (string) ( $it['sq'] ?? '' ); $pre = 'ig-week-' . (int) $n . '-keys-';
		return strpos( $sq, $pre ) === 0 ? substr( $sq, strlen( $pre ) - 5 ) : '';
	}
	public static function key( $n, $slot ) { return DBD_Instagram::key( (int) DBD_Data::season(), (int) $n, $slot ); }
	/** What the ask calls the item: its heading, or a keys side's offense. */
	public static function name( $it ) { return ! empty( $it['h'] ) ? (string) $it['h'] : ( DBD_Data::team( (string) ( $it['t'] ?? '' ) )['nick'] ?? (string) ( $it['t'] ?? '' ) ) . ' keys'; }

	/**
	 * Each network's state for an item: net => array( state, line, View link, dot ). State 'done' (it's out), 'busy' (posting or retrying
	 * for the button), 'ready' (the button posts it). A network shows when it's ticked and connected, or already has a record for the item.
	 */
	public static function states( $n, $slot, $it = null ) {
		$key = self::key( $n, $slot ); $nets = self::nets(); $out = array(); $when = function ( $ts ) { return wp_date( 'l, M j, g:i A', (int) $ts ); };
		$it = $it ?? DBD_Pack::find( $n, $slot );
		$ij = DBD_Instagram::job( $key ); $is = (string) ( $ij['state'] ?? '' );
		if ( ( in_array( 'ig', $nets, true ) && ! empty( $it['sq'] ) ) || $is === 'sent' ) {
			if ( $is === 'sent' ) { $out['ig'] = array( 'done', 'Instagram: posted ' . $when( $ij['sent_at'] ?? $ij['at'] ) . '.', (string) ( $ij['link'] ?? '' ), 'ok' ); }
			elseif ( ! empty( $ij['auto'] ) && $is === 'booked' ) { $out['ig'] = array( 'busy', 'Instagram: posting…', '', 'warn' ); }
			elseif ( ! empty( $ij['auto'] ) && strpos( $is, 'retrying' ) === 0 ) { $out['ig'] = array( 'busy', 'Instagram: retrying, ' . substr( $is, 10 ), '', 'warn' ); }
			elseif ( strpos( $is, 'failed' ) === 0 ) { $out['ig'] = array( 'ready', 'Instagram didn’t post: ' . substr( $is, 8 ), '', 'bad' ); }
			elseif ( $is === 'booked' || strpos( $is, 'retrying' ) === 0 ) { $out['ig'] = array( 'ready', 'Instagram: booked for ' . $when( $ij['slot_at'] ?? $ij['at'] ) . '. Auto publish posts it now instead.', '', '' ); }
			elseif ( $is !== '' ) { $out['ig'] = array( 'ready', 'Instagram: ' . $is . '.', '', '' ); }
			else { $out['ig'] = array( 'ready', '', '', '' ); }
		}
		$bj = DBD_Bluesky::job( $key ); $bs = (string) ( $bj['state'] ?? '' );
		if ( in_array( 'bs', $nets, true ) || $bs === 'sent' ) {
			if ( $bs === 'sent' ) { $out['bs'] = array( 'done', 'Bluesky: posted ' . $when( $bj['sent_at'] ) . '.', (string) ( $bj['link'] ?? '' ), 'ok' ); }
			elseif ( strpos( $bs, 'failed' ) === 0 ) { $out['bs'] = array( 'ready', 'Bluesky didn’t post: ' . DBD_Bluesky::why( $bj ), '', 'bad' ); }
			/* its day on the weekly schedule (SCOPE §82): the button posts it now, and the day finds it sent */
			elseif ( $bs === 'booked' ) { $out['bs'] = array( 'ready', 'Bluesky: booked for ' . $when( $bj['slot_at'] ?? $bj['at'] ) . '. Auto publish posts it now instead.', '', '' ); }
			elseif ( strpos( $bs, 'retrying' ) === 0 ) { $out['bs'] = array( 'ready', 'Bluesky: retrying, ' . substr( $bs, 10 ) . '. Auto publish tries it now.', '', 'warn' ); }
			elseif ( strpos( $bs, 'not posted' ) === 0 || strpos( $bs, 'skipped' ) === 0 ) { $out['bs'] = array( 'ready', 'Bluesky: ' . $bs . '.', '', '' ); }
			else { $out['bs'] = array( 'ready', '', '', '' ); }
		}
		$xj = DBD_X::job( $key ); $xs = (string) ( $xj['state'] ?? '' );
		if ( in_array( 'x', $nets, true ) || $xs === 'sent' ) {
			if ( $xs === 'sent' ) { $out['x'] = array( 'done', 'X: posted ' . $when( $xj['sent_at'] ) . '.', (string) ( $xj['link'] ?? '' ), 'ok' ); }
			elseif ( strpos( $xs, 'failed' ) === 0 ) { $out['x'] = array( 'ready', 'X didn’t post: ' . DBD_X::why( $xj ), '', 'bad' ); }
			elseif ( $xs === 'booked' ) { $out['x'] = array( 'ready', 'X: booked for ' . $when( $xj['slot_at'] ?? $xj['at'] ) . '. Auto publish posts it now instead.', '', '' ); }
			elseif ( strpos( $xs, 'retrying' ) === 0 ) { $out['x'] = array( 'ready', 'X: retrying, ' . substr( $xs, 10 ) . '. Auto publish tries it now.', '', 'warn' ); }
			elseif ( strpos( $xs, 'not posted' ) === 0 || strpos( $xs, 'skipped' ) === 0 ) { $out['x'] = array( 'ready', 'X: ' . $xs . '.', '', '' ); }
			else { $out['x'] = array( 'ready', '', '', '' ); }
		}
		$tj = DBD_Threads::job( $key ); $ts = (string) ( $tj['state'] ?? '' );
		if ( in_array( 'th', $nets, true ) || $ts === 'sent' ) {
			if ( $ts === 'sent' ) { $out['th'] = array( 'done', 'Threads: posted ' . $when( $tj['sent_at'] ) . '.', (string) ( $tj['link'] ?? '' ), 'ok' ); }
			elseif ( strpos( $ts, 'failed' ) === 0 ) { $out['th'] = array( 'ready', 'Threads didn’t post: ' . DBD_Threads::why( $tj ), '', 'bad' ); }
			elseif ( $ts === 'booked' ) { $out['th'] = array( 'ready', 'Threads: booked for ' . $when( $tj['slot_at'] ?? $tj['at'] ) . '. Auto publish posts it now instead.', '', '' ); }
			elseif ( strpos( $ts, 'retrying' ) === 0 ) { $out['th'] = array( 'ready', 'Threads: retrying, ' . substr( $ts, 10 ) . '. Auto publish tries it now.', '', 'warn' ); }
			elseif ( strpos( $ts, 'not posted' ) === 0 || strpos( $ts, 'skipped' ) === 0 ) { $out['th'] = array( 'ready', 'Threads: ' . $ts . '.', '', '' ); }
			else { $out['th'] = array( 'ready', '', '', '' ); }
		}
		return $out;
	}

	/** The networks the button would post to now. */
	public static function ready( $n, $slot, $it = null ) {
		if ( DBD_Pack::slot_started( $slot ) ) { return array(); }  /* a keys post is a preview: none once its game has kicked off (SCOPE §85) */
		if ( DBD_PoPosts::is_slot( $slot ) && ! DBD_Playoffs::on() ) { return array(); }  /* a playoff post links to pages visitors can't see while the switch is off (SCOPE §89) */
		$st = self::states( $n, $slot, $it );
		return array_values( array_filter( self::nets(), function ( $x ) use ( $st ) { return ( $st[ $x ][0] ?? '' ) === 'ready'; } ) );
	}

	/** Post week $n's item in $slot to every ready network: net => what went wrong (empty when all went). */
	public static function publish( $n, $slot ) {
		$it = DBD_Pack::find( $n, $slot ); if ( ! $it ) { return array( 'item' => 'That item isn’t in the Week ' . (int) $n . ' pack.' ); }
		$key = self::key( $n, $slot ); $errs = array();
		foreach ( self::ready( $n, $slot, $it ) as $net ) {
			$e = $net === 'bs' ? DBD_Bluesky::post( $key, $it ) : ( $net === 'x' ? DBD_X::post( $key, $it ) : ( $net === 'th' ? DBD_Threads::post( $key, $it ) : DBD_Instagram::auto( $key ) ) );
			if ( $e !== '' ) { $errs[ $net ] = $e; }
		}
		return $errs;
	}

	public static function action() {
		$n = (int) ( $_POST['week'] ?? 0 ); $slot = sanitize_text_field( wp_unslash( (string) ( $_POST['slot'] ?? '' ) ) );
		check_admin_referer( 'dbd_ap_' . $n . '_' . $slot ); if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'No.' ); }
		$errs = self::publish( $n, $slot );
		$args = array( 'page' => 'down-by-down-share', 'week' => $n ); if ( strpos( $slot, 'keys-' ) === 0 ) { $args['view'] = 'keys'; }  /* back to the view it was pressed on (SCOPE §87) */
		$po = DBD_PoPosts::is_slot( $slot ) || ( $slot === DBD_Recap::SLOT && (int) $n > DBD_Pack::LAST_WEEK ); if ( $po ) { $args = array( 'page' => 'down-by-down-share', 'pop' => 1 ); }  /* back to the playoff posts, opened (SCOPE §89), a playoff week's video too (SCOPE §109) */
		if ( isset( $errs['item'] ) ) { $args['pack'] = 'igerror'; $args['pack_err'] = rawurlencode( $errs['item'] ); }
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . ( isset( $errs['item'] ) ? '' : '#sp-' . ( $po ? 'po' . $n . '-' : '' ) . $slot ) ); exit;
	}
}
