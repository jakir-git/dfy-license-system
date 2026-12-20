<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * REST access for the DFY Agent (Administrator Application Password).
 *
 *   POST /wp-json/dfy-lh/v1/agent/sites   { site_url, asana?, label?, client?, email? }
 *        Adds the site exactly like "+ Add site" (same duplicate check, reopen of a closed
 *        entry, Asana fill, new connection token, ping so DFY License Manager connects now).
 *        A site that is already listed and not closed is returned as is (existing: true),
 *        so the agent can safely call it twice.
 *   GET  /wp-json/dfy-lh/v1/agent/sites?url=https://client.com
 *        Status of one site: whether it connected and which licenses are active.
 *
 * Hosts that drop the Authorization header: send the same "Basic …" value as X-DFY-Agent-Auth.
 * Turn the routes off with define( 'DFY_LH_AGENT_REST_DISABLE', true ) in wp-config.php.
 */
class DFY_LH_Agent_Rest {

    const ROUTE = '/agent/sites';

    public static function init(): void {
        if ( defined( 'DFY_LH_AGENT_REST_DISABLE' ) && DFY_LH_AGENT_REST_DISABLE ) return;
        self::restore_auth();
        add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
    }

    /**
     * Same fix as the BB Rebrand API mu-plugin, limited to the agent routes: restore
     * PHP_AUTH_USER / PHP_AUTH_PW when the server dropped the Authorization header, and tell
     * WordPress this is an API request (BuddyBoss checks the user on init, which otherwise
     * makes WordPress skip Application Passwords). WordPress still validates the password.
     */
    public static function restore_auth(): void {
        $uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
        if ( strpos( $uri, '/wp-json/' . DFY_LH_Rest::NS . self::ROUTE ) === false
            && strpos( $uri, 'rest_route=' . rawurlencode( '/' . DFY_LH_Rest::NS . self::ROUTE ) ) === false
            && strpos( $uri, 'rest_route=/' . DFY_LH_Rest::NS . self::ROUTE ) === false ) return;
        add_filter( 'application_password_is_api_request', '__return_true' );
        if ( ! empty( $_SERVER['PHP_AUTH_USER'] ) ) return;
        foreach ( [ 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_DFY_AGENT_AUTH' ] as $key ) {
            $v = (string) ( $_SERVER[ $key ] ?? '' );
            if ( $v === '' || stripos( $v, 'basic ' ) !== 0 ) continue;
            $pair = base64_decode( substr( $v, 6 ), true );
            if ( $pair === false || strpos( $pair, ':' ) === false ) continue;
            [ $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ] = explode( ':', $pair, 2 );
            return;
        }
    }

    public static function routes(): void {
        register_rest_route( DFY_LH_Rest::NS, self::ROUTE, [
            [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'add' ],    'permission_callback' => [ __CLASS__, 'can' ] ],
            [ 'methods' => 'GET',  'callback' => [ __CLASS__, 'status' ], 'permission_callback' => [ __CLASS__, 'can' ] ],
        ] );
    }

    public static function can(): bool {
        return current_user_can( 'manage_options' );
    }

    public static function add( WP_REST_Request $req ) {
        $b     = (array) $req->get_json_params();
        $url   = esc_url_raw( trim( (string) ( $b['site_url'] ?? '' ) ) );
        $label = sanitize_text_field( (string) ( $b['label'] ?? '' ) );
        if ( $url === '' || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
            return new WP_Error( 'dfy_lh_url', 'Send the client site URL as site_url.', [ 'status' => 400 ] );
        }

        $same = DFY_LH_Store::find_by_host( $url );
        if ( $same && $same['status'] !== 'removed' ) {
            return self::out( (int) $same['id'], true );
        }
        if ( $same ) {
            $id = (int) $same['id'];
            DFY_LH_Store::reopen( $id, $label !== '' ? $label : $same['label'], $url );
            DFY_LH_Store::log( $id, 'Site added again by the DFY Agent (the previous license period was closed). New 1-year period starts when it connects.' );
        } else {
            $id = DFY_LH_Store::create( [ 'label' => $label !== '' ? $label : (string) wp_parse_url( $url, PHP_URL_HOST ), 'site_url' => $url, 'asana_project' => '' ] );
            DFY_LH_Store::log( $id, 'Site added by the DFY Agent.' );
        }

        $s     = DFY_LH_Store::get( $id );
        $flags = $s['flags'];
        $flags['asana_url'] = esc_url_raw( trim( (string) ( $b['asana'] ?? '' ) ) );
        if ( isset( $b['client'] ) ) $flags['client'] = sanitize_text_field( (string) $b['client'] );
        if ( isset( $b['email'] ) )  $flags['email']  = sanitize_email( (string) $b['email'] );
        DFY_LH_Store::update( $id, [ 'flags' => $flags ] );
        if ( ( empty( $flags['client'] ) || empty( $flags['email'] ) ) && DFY_LH_Store::asana_token() !== '' && DFY_LH_Asana::project_gid( $flags['asana_url'] ) !== '' ) {
            DFY_LH_Admin::fill_from_asana( $id );
        }

        DFY_LH_Rest::new_token( $id );
        DFY_LH_Rest::ping( $id );
        return self::out( $id, false );
    }

    public static function status( WP_REST_Request $req ) {
        $url = esc_url_raw( trim( (string) $req->get_param( 'url' ) ) );
        if ( $url === '' ) return new WP_Error( 'dfy_lh_url', 'Send the client site URL as ?url=.', [ 'status' => 400 ] );
        $s = DFY_LH_Store::find_by_host( $url );
        if ( ! $s ) return new WP_Error( 'dfy_lh_not_found', 'This site is not in DFY Licenses.', [ 'status' => 404 ] );
        return self::out( (int) $s['id'], true );
    }

    private static function out( int $id, bool $existing ): WP_REST_Response {
        $s      = DFY_LH_Store::get( $id );
        $active = array_keys( array_filter( (array) ( $s['plugins'] ?? [] ), function ( $p ) { return ( $p['state'] ?? '' ) === 'active'; } ) );
        return new WP_REST_Response( [
            'id'              => $id,
            'existing'        => $existing,
            'label'           => $s['label'],
            'site_url'        => $s['site_url'],
            'status'          => $s['status'],
            'connected'       => $s['status'] === 'active',
            'licenses_active' => $active,
            'connection_code' => $s['status'] === 'active' ? '' : DFY_LH_Rest::connection_code( $s ),
            'hub_link'        => admin_url( 'admin.php?page=dfy-license-hub&site=' . $id ),
        ], 200 );
    }
}
