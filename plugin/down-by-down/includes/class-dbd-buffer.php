<?php
/**
 * Buffer (2.70.0, SCOPE §112): Instagram posts can go out through Buffer's API instead of our own Meta app. Meta pulled the DownxDown
 * app on 2026-12-11 ("Application has been deleted"); Buffer is an Instagram partner and posts through its own app.
 *   - The connection is a personal API key pasted once on the Share pack tab, checked against Buffer (which account, which Instagram
 *     channel), and never shown again. Buffer's keys run out after a year; the date is kept (editable) and warned about 30 days before.
 *   - GraphQL at api.buffer.com; images and videos go to Buffer first by their public address (uploads.buffer.com/uploads/url), then a
 *     post is made to publish now (mode shareNow) and read back for its Instagram link.
 *   - This class only talks to Buffer. DBD_Instagram decides what to post and keeps the records, so the schedule, Auto publish,
 *     Try again and the share buttons are the same whichever route is chosen.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class DBD_Buffer {

	const OPT   = 'dbd_buf_conn';  /* key, org, channel, name, type, expires, checked, err (not autoloaded) */
	const API   = 'https://api.buffer.com';
	const UP    = 'https://uploads.buffer.com/uploads/url';
	const YEAR  = 365 * 86400;     /* a personal key's life */
	const SOON  = 30 * 86400;      /* warned about this long before it runs out */
	const MAX   = 2196;            /* Instagram's caption limit at Buffer, which counts UTF-16 units and a line break as 2 */

	/** The kept connection, or null. */
	public static function conn() { $c = get_option( self::OPT, null ); return is_array( $c ) && ! empty( $c['key'] ) ? $c : null; }
	public static function connected() { $c = self::conn(); return $c && ! empty( $c['channel'] ) && ! empty( $c['org'] ); }
	public static function disconnect() { delete_option( self::OPT ); }

	const SURE = array( 'UNAUTHORIZED', 'FORBIDDEN', 'NOT_FOUND', 'RATE_LIMIT_EXCEEDED', 'BAD_USER_INPUT', 'GRAPHQL_VALIDATION_FAILED', 'GRAPHQL_PARSE_FAILED' );  /* answers that mean nothing was done */

	/** A key Buffer refused, noted on the kept connection when it's the kept key. */
	private static function refused( $k, $err ) {
		$c = self::conn(); if ( $c && $k === (string) $c['key'] ) { $c['err'] = $err; $c['checked'] = time(); update_option( self::OPT, $c, false ); }
	}

	/**
	 * One GraphQL call: array( data or null, error text ('' when fine), sure ). A refused key is noted on the kept connection, so the tab
	 * and the Overview say so. sure is false when the call may have gone through without its answer arriving (no answer, a server error,
	 * Buffer's UNEXPECTED): a post made that way must not be made again blindly (Greptile, PR #194).
	 */
	public static function gql( $query, $vars = array(), $key = null ) {
		$c = self::conn(); $k = (string) ( $key ?? ( $c['key'] ?? '' ) );
		$r = wp_remote_request( self::API, array( 'method' => 'POST', 'timeout' => 30,
			'headers' => array( 'Authorization' => 'Bearer ' . $k, 'Content-Type' => 'application/json' ),
			'body' => wp_json_encode( array( 'query' => $query, 'variables' => (object) $vars ) ) ) );
		if ( is_wp_error( $r ) ) { return array( null, 'Buffer could not be reached' . ( is_object( $r ) && method_exists( $r, 'get_error_message' ) ? ': ' . $r->get_error_message() : '' ), false ); }
		$code = (int) wp_remote_retrieve_response_code( $r ); $j = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( ! empty( $j['errors'][0] ) ) {
			$e = $j['errors'][0]; $ec = (string) ( $e['extensions']['code'] ?? '' );
			$err = 'Buffer answered: ' . (string) ( $e['message'] ?? $ec );
			if ( in_array( $ec, array( 'UNAUTHORIZED', 'FORBIDDEN' ), true ) ) { self::refused( $k, $err ); }
			return array( $j['data'] ?? null, $err, in_array( $ec, self::SURE, true ) );
		}
		if ( $code === 429 ) { return array( null, 'Buffer is busy (too many calls); trying again later', true ); }
		if ( $code === 401 || $code === 403 ) { self::refused( $k, 'Buffer answered ' . $code ); }
		if ( $code < 200 || $code >= 300 || ! is_array( $j ) ) { return array( null, 'Buffer answered ' . $code, $code >= 400 && $code < 500 ); }
		if ( $c && $k === (string) $c['key'] && ! empty( $c['err'] ) ) { $c['err'] = ''; $c['checked'] = time(); update_option( self::OPT, $c, false ); }  /* it works again */
		return array( $j['data'] ?? array(), '', true );
	}

	/**
	 * A pasted key: which Buffer account, and its Instagram channel (the one named like our account, else the first). A personal
	 * Instagram profile is refused: Buffer only sends reminders for those. Returns '' or what went wrong.
	 */
	public static function connect( $key ) {
		$key = trim( (string) $key ); if ( $key === '' ) { return ''; }
		list( $d, $err ) = self::gql( 'query { account { organizations { id name } } }', array(), $key );
		if ( $err !== '' ) { return 'That Buffer key didn’t work. ' . $err; }
		$orgs = (array) ( $d['account']['organizations'] ?? array() ); if ( ! $orgs ) { return 'Buffer didn’t say which account that key is for.'; }
		$want = strtolower( ltrim( class_exists( 'DBD_Pack' ) ? DBD_Pack::our_ig() : '', '@' ) ); $pick = null;
		foreach ( $orgs as $o ) {
			list( $cd, $cerr ) = self::gql( 'query ($o: OrganizationId!) { channels(input: { organizationId: $o }) { id service type name isDisconnected } }', array( 'o' => (string) $o['id'] ), $key );
			if ( $cerr !== '' ) { return 'That Buffer key didn’t work. ' . $cerr; }
			foreach ( (array) ( $cd['channels'] ?? array() ) as $ch ) {
				if ( ( $ch['service'] ?? '' ) !== 'instagram' || ! empty( $ch['isDisconnected'] ) ) { continue; }
				$hit = $want !== '' && strtolower( ltrim( (string) ( $ch['name'] ?? '' ), '@' ) ) === $want;
				if ( ! $pick || ( $hit && ! $pick[2] ) ) { $pick = array( $o, $ch, $hit ); }
			}
		}
		if ( ! $pick ) { return 'Buffer has no Instagram channel on that account. Connect @' . ( $want !== '' ? $want : 'your account' ) . ' in Buffer first, as a Business account.'; }
		list( $o, $ch ) = $pick;
		if ( ( $ch['type'] ?? '' ) === 'profile' ) { return 'Buffer has @' . $ch['name'] . ' as a personal Instagram account, which only gets reminders. Switch it to a Business account in Instagram and connect it in Buffer again.'; }
		$old = self::conn();
		update_option( self::OPT, array( 'key' => $key, 'org' => (string) $o['id'], 'channel' => (string) $ch['id'], 'name' => (string) ( $ch['name'] ?? '' ), 'type' => (string) ( $ch['type'] ?? '' ),
			'expires' => ( $old && (string) $old['key'] === $key ) ? (int) $old['expires'] : time() + self::YEAR, 'checked' => time(), 'err' => '' ), false );
		return '';
	}

	/** The settings box's Buffer part: a new key checked, the date it runs out, or disconnecting. Returns '' or what went wrong. */
	public static function save( $p ) {
		if ( ! empty( $p['dbd_buf_disconnect'] ) ) { self::disconnect(); return ''; }
		$d = is_scalar( $p['dbd_buf_expires'] ?? null ) ? (string) $p['dbd_buf_expires'] : '';
		if ( is_scalar( $p['dbd_buf_key_new'] ?? null ) && trim( (string) $p['dbd_buf_key_new'] ) !== '' ) {
			$was = self::expires_day(); $err = self::connect( (string) $p['dbd_buf_key_new'] );
			if ( $err !== '' || $d === $was ) { return $err; }  /* the box still showing the old key's date: the new key's year stands */
		}  /* a date changed in the same save as a new key is the new key's (Greptile, PR #194) */
		$c = self::conn();
		if ( $c && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) {
			$ts = strtotime( $d . ' 12:00:00 America/New_York' );
			if ( $ts && $ts !== (int) $c['expires'] ) { $c['expires'] = $ts; update_option( self::OPT, $c, false ); }
		}
		return '';
	}

	/** The key's date for the box: 'Y-m-d' (Eastern), or ''. */
	public static function expires_day() { $c = self::conn(); return $c ? wp_date( 'Y-m-d', (int) $c['expires'], new DateTimeZone( 'America/New_York' ) ) : ''; }

	/** A line for the Overview, the tab and the Tuesday email, or '': a refused key, or one that runs out within 30 days. */
	public static function reminder() {
		$c = self::conn(); if ( ! $c ) { return ''; }
		if ( ! empty( $c['err'] ) ) { return 'Buffer stopped taking the key (' . rtrim( $c['err'], '.' ) . '). Make a new one in Buffer (Settings → API → New Key) and paste it on the Share pack tab.'; }
		$left = (int) $c['expires'] - time(); $day = wp_date( 'M j, Y', (int) $c['expires'], new DateTimeZone( 'America/New_York' ) );
		if ( $left <= 0 ) { return 'The Buffer key ran out on ' . $day . '. Make a new one in Buffer (Settings → API → New Key) and paste it on the Share pack tab.'; }
		if ( $left <= self::SOON ) { return 'The Buffer key runs out on ' . $day . '. Make a new one in Buffer (Settings → API → New Key) and paste it on the Share pack tab.'; }
		return '';
	}

	/* ------------------------------------------------------------------ posting */

	/**
	 * Hand Buffer an image or video by its public address: array( asset id, status, error ). Buffer fetches it; 'ready' means it can be
	 * posted now, 'processing' means ask again with assets().
	 */
	public static function upload( $url, $name ) {
		$c = self::conn(); if ( ! $c ) { return array( '', '', 'Buffer isn’t connected' ); }
		$r = wp_remote_request( self::UP, array( 'method' => 'POST', 'timeout' => 45,
			'headers' => array( 'Authorization' => 'Bearer ' . $c['key'], 'Content-Type' => 'application/json', 'Prefer' => 'wait=30' ),
			'body' => wp_json_encode( array( 'url' => (string) $url, 'metadata' => array( 'name' => (string) $name, 'organizationId' => (string) $c['org'] ) ) ) ) );
		if ( is_wp_error( $r ) ) { return array( '', '', 'Buffer could not be reached' ); }
		$code = (int) wp_remote_retrieve_response_code( $r ); $j = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( ( $code === 200 || $code === 201 || $code === 202 ) && ! empty( $j['id'] ) ) { return array( (string) $j['id'], (string) ( $j['status'] ?? ( $code === 202 ? 'processing' : 'ready' ) ), '' ); }
		$m = is_array( $j ) ? (string) ( $j['message'] ?? $j['error']['message'] ?? ( is_string( $j['error'] ?? null ) ? $j['error'] : '' ) ) : '';
		if ( $code === 401 || $code === 403 ) { $e = 'Buffer answered ' . $code . ( $m !== '' ? ': ' . $m : '' ); self::refused( (string) $c['key'], $e ); return array( '', '', $e ); }  /* noted, as gql() does (Greptile, PR #194) */
		return array( '', '', 'Buffer couldn’t fetch ' . $name . ' (' . $code . ( $m !== '' ? ': ' . $m : '' ) . ')' );
	}

	/** Where uploads stand: array( id => ready|processing|failed, error ). An id Buffer doesn't list counts as failed. */
	public static function assets( $ids ) {
		$c = self::conn(); $ids = array_values( array_map( 'strval', (array) $ids ) );
		list( $d, $err ) = self::gql( 'query ($o: OrganizationId!, $ids: [AssetId!]!) { assets(first: 20, input: { organizationId: $o, ids: $ids }) { edges { node { id status } } } }', array( 'o' => (string) ( $c['org'] ?? '' ), 'ids' => $ids ) );
		if ( $err !== '' ) { return array( array(), $err ); }
		$st = array_fill_keys( $ids, 'failed' );
		foreach ( (array) ( $d['assets']['edges'] ?? array() ) as $e ) { $id = (string) ( $e['node']['id'] ?? '' ); if ( isset( $st[ $id ] ) ) { $st[ $id ] = (string) ( $e['node']['status'] ?? 'failed' ); } }
		return array( $st, '' );
	}

	const POST = 'id status externalLink error { message }';

	/**
	 * A post on the Instagram channel, published now: $assets in order, each array( 'image' or 'video', asset id ); $type is post,
	 * carousel or reel. array( post (id, status, externalLink, error), error, sure ): sure is false when Buffer may have made the post
	 * without its answer arriving.
	 */
	public static function create( $text, $assets, $type ) {
		$c = self::conn(); if ( ! $c ) { return array( null, 'Buffer isn’t connected' ); }
		$in = array( 'text' => self::fit( (string) $text ), 'channelId' => (string) $c['channel'], 'schedulingType' => 'automatic', 'mode' => 'shareNow',
			'assets' => array_map( function ( $a ) { return array( $a[0] => array( 'id' => (string) $a[1] ) ); }, array_values( (array) $assets ) ),
			'metadata' => array( 'instagram' => array( 'type' => (string) $type, 'shouldShareToFeed' => true ) ) );
		list( $d, $err, $sure ) = self::gql( 'mutation ($input: CreatePostInput!) { createPost(input: $input) { __typename ... on PostActionSuccess { post { ' . self::POST . ' } } ... on MutationError { message } } }', array( 'input' => $in ) ) + array( null, '', true );
		if ( $err !== '' ) { return array( null, $err, $sure ); }
		$p = $d['createPost'] ?? null;
		if ( ! empty( $p['post']['id'] ) ) { return array( $p['post'], '', true ); }
		if ( isset( $p['message'] ) ) { return array( null, 'Buffer answered: ' . (string) $p['message'], true ); }  /* a MutationError: refused, nothing made */
		return array( null, 'Buffer gave no answer about the post', false );
	}

	/** One post as Buffer has it now: array( post or null, error ). */
	public static function read( $id ) {
		list( $d, $err ) = self::gql( 'query ($id: PostId!) { post(input: { id: $id }) { ' . self::POST . ' } }', array( 'id' => (string) $id ) );
		if ( $err !== '' ) { return array( null, $err ); }
		return ! empty( $d['post']['id'] ) ? array( $d['post'], '' ) : array( null, 'Buffer didn’t find the post' );
	}

	/** Text cut to Buffer's Instagram limit, on a word, with an ellipsis. */
	public static function fit( $t ) {
		$n = function ( $s ) { $u = function_exists( 'mb_convert_encoding' ) ? strlen( mb_convert_encoding( $s, 'UTF-16LE', 'UTF-8' ) ) / 2 : mb_strlen( $s ); return (int) $u + substr_count( $s, "\n" ); };
		if ( $n( $t ) <= self::MAX ) { return $t; }
		while ( $t !== '' && $n( $t ) > self::MAX - 2 ) { $t = mb_substr( $t, 0, mb_strlen( $t ) - 10 ); }
		return rtrim( preg_replace( '/\s+\S*$/u', '', $t ) ) . '…';
	}
}
