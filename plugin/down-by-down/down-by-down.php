<?php
/**
 * Plugin Name: Down by Down
 * Plugin URI:  https://downbydown.com
 * Description: How every NFL offense actually plays, drawn on the field from public play-by-play. Put [down_by_down] on a page and that page becomes the app.
 * Version:     2.70.0
 * Author:      Period Three
 * Author URI:  https://period-three.com
 * License:     GPL-2.0-or-later
 * Text Domain: down-by-down
 * Requires at least: 6.4
 * Requires PHP: 8.0
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'DBD_VERSION', '2.70.0' );
define( 'DBD_FILE', __FILE__ );
define( 'DBD_PATH', plugin_dir_path( __FILE__ ) );
define( 'DBD_URL', plugin_dir_url( __FILE__ ) );
define( 'DBD_DEFAULT_SOURCE', 'https://raw.githubusercontent.com/genecrawford/downbydown/main/data/' );

require_once DBD_PATH . 'includes/class-dbd-data.php';
require_once DBD_PATH . 'includes/class-dbd-marks.php';
require_once DBD_PATH . 'includes/class-dbd-grades.php';
require_once DBD_PATH . 'includes/class-dbd-metrics.php';
require_once DBD_PATH . 'includes/class-dbd-takeaways.php';
require_once DBD_PATH . 'includes/class-dbd-lineup.php';
require_once DBD_PATH . 'includes/class-dbd-fantasy.php';
require_once DBD_PATH . 'includes/class-dbd-myteam.php';
require_once DBD_PATH . 'includes/class-dbd-leaders.php';
require_once DBD_PATH . 'includes/class-dbd-kicker.php';
require_once DBD_PATH . 'includes/class-dbd-defense.php';
require_once DBD_PATH . 'includes/class-dbd-scatter.php';  /* the Leaders charts (SCOPE §80) */
require_once DBD_PATH . 'includes/class-dbd-rush.php';  /* pass rushers (SCOPE §79) */
require_once DBD_PATH . 'includes/class-dbd-week.php';
require_once DBD_PATH . 'includes/class-dbd-fanweek.php';  /* the weekly fantasy page (SCOPE §78) */
require_once DBD_PATH . 'includes/class-dbd-hub.php';
require_once DBD_PATH . 'includes/class-dbd-hawk.php';
require_once DBD_PATH . 'includes/class-dbd-compare.php';
require_once DBD_PATH . 'includes/class-dbd-season.php';
require_once DBD_PATH . 'includes/class-dbd-playoffs.php';  /* the playoffs (SCOPE §88) */
require_once DBD_PATH . 'includes/class-dbd-throws.php';    /* every throw, one game at a time (SCOPE §90) */
require_once DBD_PATH . 'includes/class-dbd-boards.php';
require_once DBD_PATH . 'includes/class-dbd-sync.php';
require_once DBD_PATH . 'includes/class-dbd-card.php';
require_once DBD_PATH . 'includes/class-dbd-urls.php';
require_once DBD_PATH . 'includes/class-dbd-router.php';
require_once DBD_PATH . 'includes/class-dbd-seo.php';
require_once DBD_PATH . 'includes/class-dbd-blocks.php';
require_once DBD_PATH . 'includes/class-dbd-nav.php';        /* the site header (SCOPE §95) */
require_once DBD_PATH . 'includes/class-dbd-post.php';
require_once DBD_PATH . 'includes/class-dbd-news.php';
require_once DBD_PATH . 'includes/class-dbd-videos.php';
require_once DBD_PATH . 'includes/class-dbd-email.php';
require_once DBD_PATH . 'includes/class-dbd-signup.php';
require_once DBD_PATH . 'includes/class-dbd-pack.php';
require_once DBD_PATH . 'includes/class-dbd-pack-mail.php';
require_once DBD_PATH . 'includes/class-dbd-buffer.php';     /* Instagram through Buffer (SCOPE §112) */
require_once DBD_PATH . 'includes/class-dbd-instagram.php';  /* Instagram posts itself (SCOPE §76) */
require_once DBD_PATH . 'includes/class-dbd-bluesky.php';    /* Bluesky posting for Auto publish (SCOPE §81) */
require_once DBD_PATH . 'includes/class-dbd-x.php';          /* X posting (SCOPE §83) */
require_once DBD_PATH . 'includes/class-dbd-threads.php';    /* Threads posting (SCOPE §84) */
require_once DBD_PATH . 'includes/class-dbd-po-posts.php';   /* playoff posts (SCOPE §89) */
require_once DBD_PATH . 'includes/class-dbd-tall.php';       /* the tall social graphics (SCOPE §85) */
require_once DBD_PATH . 'includes/class-dbd-autopub.php';    /* Auto publish (SCOPE §81) */
require_once DBD_PATH . 'includes/class-dbd-share.php';      /* Share player in the toolbar (SCOPE §103) */
require_once DBD_PATH . 'includes/class-dbd-build.php';      /* the site starts the data build (SCOPE §104) */
require_once DBD_PATH . 'includes/class-dbd-power.php';      /* the Power Rankings (SCOPE §106) */
require_once DBD_PATH . 'includes/class-dbd-recap.php';      /* the week in 90 seconds (SCOPE §109) */
require_once DBD_PATH . 'includes/class-dbd-recap-yt.php';   /* the week in review for YouTube (SCOPE §110) */
require_once DBD_PATH . 'includes/class-dbd-board-mail.php';
require_once DBD_PATH . 'includes/class-dbd-growth.php';
if ( is_admin() ) {
	require_once DBD_PATH . 'includes/admin/settings.php';
}

register_activation_hook( __FILE__, function () {
	DBD_Sync::ensure_token();
	DBD_Sync::schedule();
	// First sync in the background right away so the page has something to show.
	wp_schedule_single_event( time() + 30, 'dbd_sync_event' );
} );
register_deactivation_hook( __FILE__, function () {
	DBD_Sync::unschedule();
	DBD_News::unschedule();
	wp_clear_scheduled_hook( DBD_Videos::HOOK_FIRST );
	DBD_Growth::unschedule();
	DBD_Board_Mail::unschedule();
	DBD_Pack_Mail::unschedule();
	DBD_Instagram::unschedule();
	DBD_Bluesky::unschedule();
	DBD_X::unschedule();
	DBD_Threads::unschedule();
	DBD_Build::unschedule();
	DBD_Recap::unschedule();
	DBD_RecapYT::unschedule();
} );

add_action( 'plugins_loaded', function () {
	DBD_Sync::init();
	DBD_Router::init();
	DBD_Seo::init();
	DBD_Blocks::init();
	DBD_Nav::init();
	DBD_Playoffs::init();
	DBD_Post::init();
	DBD_News::init();
	DBD_Videos::init();
	DBD_Email::init();
	DBD_Growth::init();
	DBD_Board_Mail::init();
	DBD_Pack_Mail::init();
	DBD_Instagram::init();
	DBD_Bluesky::init();
	DBD_X::init();
	DBD_Threads::init();
	DBD_Tall::init();
	DBD_AutoPub::init();
	DBD_Share::init();
	DBD_Build::init();
	DBD_Recap::init();
	DBD_RecapYT::init();
} );
