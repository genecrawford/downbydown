<?php
/** The Power Rankings (SCOPE §106): a published week's ranking and how the formula works. DBD_Power draws it. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$r = DBD_Router::$route; $wk = (int) ( $r['week'] ?? 0 );
echo DBD_Router::topbar( $wk && $wk !== DBD_Power::latest() ? array( 'Power Rankings' => DBD_Power::url(), 'Week ' . $wk => null ) : array( 'Power Rankings' => null ) );
echo '<main class="dbd-content dbd-power">' . DBD_Power::page( $wk ) . '</main>';
