<?php
/** Runs when the plugin is deleted from the Plugins screen: removes options, the cron event and the data folder. */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }

foreach ( array( 'dbd_source_url', 'dbd_sync_token', 'dbd_sync_log', 'dbd_stats' ) as $o ) { delete_option( $o ); }
wp_clear_scheduled_hook( 'dbd_sync_event' );
/* team news (SCOPE §49): one list per team, the status and the source switches */
foreach ( array( 'ARI', 'ATL', 'BAL', 'BUF', 'CAR', 'CHI', 'CIN', 'CLE', 'DAL', 'DEN', 'DET', 'GB', 'HOU', 'IND', 'JAX', 'KC', 'LV', 'LAC', 'LA', 'MIA', 'MIN', 'NE', 'NO', 'NYG', 'NYJ', 'PHI', 'PIT', 'SF', 'SEA', 'TB', 'TEN', 'WAS' ) as $t ) { delete_option( 'dbd_news_' . $t ); }
foreach ( array( 'dbd_news_status', 'dbd_news_sources' ) as $o ) { delete_option( $o ); }
wp_clear_scheduled_hook( 'dbd_news_event' ); wp_clear_scheduled_hook( 'dbd_news_first' );
/* team videos and highlights (SCOPE §51) */
foreach ( array( 'ARI', 'ATL', 'BAL', 'BUF', 'CAR', 'CHI', 'CIN', 'CLE', 'DAL', 'DEN', 'DET', 'GB', 'HOU', 'IND', 'JAX', 'KC', 'LV', 'LAC', 'LA', 'MIA', 'MIN', 'NE', 'NO', 'NYG', 'NYJ', 'PHI', 'PIT', 'SF', 'SEA', 'TB', 'TEN', 'WAS' ) as $t ) { delete_option( 'dbd_videos_' . $t ); }
foreach ( array( 'dbd_videos_status', 'dbd_videos_on', 'dbd_highlights', 'dbd_previews', 'dbd_player_hl', 'dbd_defense_hl' ) as $o ) { delete_option( $o ); }
wp_clear_scheduled_hook( 'dbd_videos_first' );

/* the Tuesday email (SCOPE §48): its settings, send log and signup counts; any queued sends */
foreach ( array( 'dbd_email', 'dbd_email_log', 'dbd_email_signups' ) as $o ) { delete_option( $o ); }
wp_unschedule_hook( 'dbd_email_send' );
/* the share pack email (SCOPE §69): who gets it and the send record; any booked sends */
foreach ( array( 'dbd_pack_mail', 'dbd_pack_mail_set', 'dbd_pack_sub', 'dbd_pack_x', 'dbd_pack_bsky', 'dbd_pack_fb', 'dbd_pack_ig', 'dbd_ig_set', 'dbd_ig_token', 'dbd_buf_conn', 'dbd_bsky_set', 'dbd_x_set', 'dbd_x_conn', 'dbd_pack_th', 'dbd_th_set', 'dbd_th_conn' ) as $o ) { delete_option( $o ); }
wp_unschedule_hook( 'dbd_pack_mail_send' ); wp_unschedule_hook( 'dbd_ig_send' ); wp_unschedule_hook( 'dbd_ig_refresh' ); wp_unschedule_hook( 'dbd_bsky_send' ); wp_unschedule_hook( 'dbd_x_send' ); wp_unschedule_hook( 'dbd_th_send' ); wp_unschedule_hook( 'dbd_th_refresh' );
global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'dbd\\_ig\\_job\\_%' OR option_name LIKE 'dbd\\_ig\\_lock\\_%'" );  /* Instagram's per-post records (SCOPE §76) */
/* Auto publish (SCOPE §81): the networks, the Bluesky connection and session, its per-post records */
foreach ( array( 'dbd_ap_set', 'dbd_bsky_conn', 'dbd_pack_look' ) as $o ) { delete_option( $o ); } delete_transient( 'dbd_bsky_session' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'dbd\\_bsky\\_job\\_%' OR option_name LIKE 'dbd\\_bsky\\_lock\\_%' OR option_name LIKE 'dbd\\_x\\_job\\_%' OR option_name LIKE 'dbd\\_x\\_lock\\_%' OR option_name LIKE 'dbd\\_x\\_count\\_%' OR option_name LIKE 'dbd\\_th\\_job\\_%' OR option_name LIKE 'dbd\\_th\\_lock\\_%'" );

/* the data build (SCOPE §104): the GitHub key, the last check, the hourly event and any booked sync retries */
foreach ( array( 'dbd_gh_key', 'dbd_build_state' ) as $o ) { delete_option( $o ); } delete_transient( 'dbd_build_last' ); delete_transient( 'dbd_gh_key_err' );
wp_clear_scheduled_hook( 'dbd_build_check' ); wp_unschedule_hook( 'dbd_sync_retry' );

/* the week in 90 seconds (SCOPE §109): its per-week records, its two events and its videos */
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'dbd\\_recap\\_%'" ); wp_unschedule_hook( 'dbd_recap_start' ); wp_unschedule_hook( 'dbd_recap_late' ); wp_unschedule_hook( 'dbd_recap_yt_start' );

$u   = wp_upload_dir();
$dir = trailingslashit( $u['basedir'] ) . 'down-by-down';
if ( is_dir( $dir ) ) {
	foreach ( glob( $dir . '/plays/*.json' ) ?: array() as $f ) { @unlink( $f ); }
	@rmdir( $dir . '/plays' );
	foreach ( glob( $dir . '/*.json' ) ?: array() as $f ) { @unlink( $f ); }
	@rmdir( $dir );
}
$rc = trailingslashit( $u['basedir'] ) . 'dbd-recap';
if ( is_dir( $rc ) ) {
	foreach ( glob( $rc . '/parts/*' ) ?: array() as $f ) { @unlink( $f ); } @rmdir( $rc . '/parts' );  /* the YouTube video's upload parts (SCOPE §110) */
	foreach ( glob( $rc . '/*.{mp4,jpg,srt}', GLOB_BRACE ) ?: array() as $f ) { @unlink( $f ); } @rmdir( $rc );
}
