<?php
// DFY Agent REST routes (Hub 1.16.0): add a site and read its status, end to end with a real client.
// Usage: php agent-rest.php <src_dir>
$SRC = $argv[1];
require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/vendor-stubs.php';
$GLOBALS['can'] = true;
function current_user_can( $c ) { return $GLOBALS['can'] && $c === 'manage_options'; }
function wp_unslash( $s ) { return $s; }
$filters = [];
require $SRC . '/dfy-license-hub/dfy-license-hub.php';
require $SRC . '/dfy-license-manager/dfy-license-manager.php';
require_once $SRC . '/dfy-license-hub/includes/class-lh-admin.php';
$pass = 0; $fail = 0;
function ok( $c, $l ) { global $pass, $fail; $c ? $pass++ : $fail++; echo ( $c ? '  ok   ' : '  FAIL ' ) . "$l\n"; }
function post( array $body ) { return DFY_LH_Agent_Rest::add( new WP_REST_Request( json_encode( $body ), [] ) ); }
function get( string $url ) { return DFY_LH_Agent_Rest::status( new WP_REST_Request( '', [ 'param_url' => $url ] ) ); }
function data( $r ) { return $r instanceof WP_REST_Response ? $r->get_data() : null; }

DFY_LH_Store::save_settings( [ 'test_mode' => 1 ] );
foreach ( [ 'wp-fusion' => 'WPF-KEY-4444', 'learndash' => 'LD-KEY-3333' ] as $s => $k ) DFY_LH_Store::save_license( $s, $k, $s === 'learndash' ? 'dfy@example.com' : '' );

echo "Permission\n";
$GLOBALS['can'] = false; ok( DFY_LH_Agent_Rest::can() === false, 'non-admin refused' );
$GLOBALS['can'] = true;  ok( DFY_LH_Agent_Rest::can() === true, 'administrator allowed' );

echo "Bad input\n";
$r = post( [ 'site_url' => '' ] );           ok( is_wp_error( $r ) && $r->get_error_code() === 'dfy_lh_url', 'missing site_url -> 400' );
$r = post( [ 'site_url' => 'not a url' ] );  ok( is_wp_error( $r ), 'site_url without a host -> error' );
$r = get( '' );                              ok( is_wp_error( $r ) && $r->get_error_code() === 'dfy_lh_url', 'status without ?url= -> 400' );
$r = get( 'https://unknown.example.com' );   ok( is_wp_error( $r ) && $r->get_error_code() === 'dfy_lh_not_found', 'unknown site -> 404' );

echo "Add a site (DFY License Manager already on it): connects at once\n";
reset_client( 'https://agent-demo.example.com' );
$d = data( post( [ 'site_url' => 'https://agent-demo.example.com/', 'label' => 'Agent Demo', 'client' => 'Pat Client', 'email' => 'pat@example.com', 'asana' => 'https://app.asana.com/1/1/project/9' ] ) );
ok( $d && $d['existing'] === false && $d['connected'] === true && $d['status'] === 'active', 'added and connected' );
ok( $d && in_array( 'wp-fusion', $d['licenses_active'], true ) && in_array( 'learndash', $d['licenses_active'], true ), 'licenses active: ' . implode( ', ', $d['licenses_active'] ?? [] ) );
ok( $d && $d['connection_code'] === '' && strpos( $d['hub_link'], 'page=dfy-license-hub&site=' . $d['id'] ) !== false, 'no code once connected; hub link points at the site' );
$s = DFY_LH_Store::get( $d['id'] );
ok( $s['label'] === 'Agent Demo' && $s['flags']['client'] === 'Pat Client' && $s['flags']['email'] === 'pat@example.com' && $s['flags']['asana_url'] === 'https://app.asana.com/1/1/project/9', 'label, customer and Asana link saved' );
ok( strpos( json_encode( $s['log'] ), 'added by the DFY Agent' ) !== false, 'log says the agent added it' );

echo "Calling twice is safe\n";
foreach ( [ 'https://agent-demo.example.com', 'https://www.agent-demo.example.com/' ] as $u ) {
    $d2 = data( post( [ 'site_url' => $u, 'label' => 'Other name' ] ) );
    ok( $d2 && $d2['existing'] === true && $d2['id'] === $d['id'] && count( DFY_LH_Store::all() ) === 1 && DFY_LH_Store::get( $d['id'] )['label'] === 'Agent Demo', "same entry returned, nothing changed: $u" );
}

echo "Status\n";
$st = data( get( 'https://www.agent-demo.example.com' ) );
ok( $st && $st['id'] === $d['id'] && $st['connected'] === true && $st['existing'] === true, 'status by URL (www ignored)' );

echo "Site without the plugin yet: pending, connection code returned\n";
$GLOBALS['home'] = 'https://nothing-here.example.com'; $GLOBALS['client_plugin_missing'] = true;
$p = data( post( [ 'site_url' => 'https://later.example.com' ] ) );
ok( $p && $p['status'] === 'pending' && $p['connected'] === false && strpos( $p['connection_code'], 'DFY1.' ) === 0, 'pending with a DFY1. connection code' );
ok( $p && $p['label'] === 'later.example.com', 'label defaults to the host' );
$GLOBALS['client_plugin_missing'] = false;

echo "Closed site added again: same entry reopened\n";
DFY_LH_Store::update( $d['id'], [ 'status' => 'removed' ] );
reset_client( 'https://agent-demo.example.com' );
$d3 = data( post( [ 'site_url' => 'https://agent-demo.example.com' ] ) );
$s3 = DFY_LH_Store::get( $d['id'] );
ok( $d3 && $d3['id'] === $d['id'] && $d3['existing'] === false && $s3['status'] === 'active' && $s3['label'] === 'Agent Demo', 'reopened (label kept) and reconnected' );
ok( count( array_filter( DFY_LH_Store::all(), function ( $x ) { return DFY_LH_Rest::host( $x['site_url'] ) === 'agent-demo.example.com'; } ) ) === 1, 'no duplicate entry' );

echo "Authorization header restore (hosts that drop it)\n";
$_SERVER = [ 'REQUEST_URI' => '/wp-json/dfy-lh/v1/agent/sites', 'HTTP_X_DFY_AGENT_AUTH' => 'Basic ' . base64_encode( 'agent:abcd efgh ijkl' ) ];
DFY_LH_Agent_Rest::restore_auth();
ok( ( $_SERVER['PHP_AUTH_USER'] ?? '' ) === 'agent' && ( $_SERVER['PHP_AUTH_PW'] ?? '' ) === 'abcd efgh ijkl', 'X-DFY-Agent-Auth restored as PHP_AUTH_USER / PHP_AUTH_PW' );
$_SERVER = [ 'REQUEST_URI' => '/wp-json/dfy-lh/v1/heartbeat', 'HTTP_X_DFY_AGENT_AUTH' => 'Basic ' . base64_encode( 'agent:x' ) ];
DFY_LH_Agent_Rest::restore_auth();
ok( empty( $_SERVER['PHP_AUTH_USER'] ), 'other routes untouched' );
$_SERVER = [ 'REQUEST_URI' => '/?rest_route=/dfy-lh/v1/agent/sites&url=x', 'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode( 'agent:pw:with:colons' ) ];
DFY_LH_Agent_Rest::restore_auth();
ok( ( $_SERVER['PHP_AUTH_PW'] ?? '' ) === 'pw:with:colons', 'plain-permalink URL works; password with colons kept whole' );

echo "\n$pass passed, $fail failed\n";
