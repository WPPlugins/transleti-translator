<?php
/**
 * Premium home-translation client (plugin side).
 *
 * Talks to the central Transleti gateway (api.transleti.com) which runs the
 * actual premium-engine batch with a server-held key. The customer site never
 * sees the upstream provider — it only sends home strings + its own Transleti subscription
 * key/domain, exactly like the rest of the gated translation flow.
 *
 * @package Transleti
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Transleti_Premium_Client {

    /** Default gateway base. Override with the `transleti_premium_gateway` filter. */
    const DEFAULT_GATEWAY = 'https://api.transleti.com';

    private string $api_key;
    private string $domain;

    public function __construct( string $api_key = '', string $domain = '' ) {
        if ( $api_key === '' ) {
            $settings = get_option( 'transleti_settings', [] );
            $api_key  = is_array( $settings ) ? (string) ( $settings['api_key'] ?? '' ) : '';
        }
        $this->api_key = trim( $api_key );
        $this->domain  = $domain !== '' ? $domain : ( function_exists( 'site_url' ) ? site_url() : '' );
    }

    private function gateway(): string {
        return rtrim( (string) apply_filters( 'transleti_premium_gateway', self::DEFAULT_GATEWAY ), '/' );
    }

    /**
     * Premium is available when the site has a Transleti subscription key.
     * The gateway performs the authoritative subscription + upstream checks;
     * this is just a cheap local gate so we don't call out without a key.
     */
    public function is_available(): bool {
        return $this->api_key !== '';
    }

    /**
     * Submit a batch of home strings for premium translation.
     *
     * @param array $items List of ['custom_id','text','source','target'] where
     *                     source/target are human language names.
     * @return array ['ok'=>bool, 'batch_id'=>?string, 'count'=>int, 'error'=>?string]
     */
    public function submit( array $items ): array {
        if ( ! $this->is_available() ) {
            return [ 'ok' => false, 'error' => 'no_subscription' ];
        }
        if ( empty( $items ) ) {
            return [ 'ok' => false, 'error' => 'empty' ];
        }

        $response = wp_remote_post( $this->gateway() . '/v1/premium/submit.php', [
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( [
                'api_key' => $this->api_key,
                'domain'  => $this->domain,
                'items'   => array_values( $items ),
            ] ),
            'timeout'   => 30,
            'sslverify' => true,
        ] );

        if ( is_wp_error( $response ) ) {
            return [ 'ok' => false, 'error' => $response->get_error_message() ];
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code !== 200 || empty( $data['ok'] ) || empty( $data['batch_id'] ) ) {
            return [
                'ok'    => false,
                'error' => is_array( $data ) && isset( $data['error'] ) ? (string) $data['error'] : ( 'HTTP ' . $code ),
                'code'  => is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '',
                'http'  => $code,
            ];
        }

        return [
            'ok'       => true,
            'batch_id' => (string) $data['batch_id'],
            'count'    => isset( $data['count'] ) ? (int) $data['count'] : 0,
        ];
    }

    /**
     * Poll a submitted batch. When ended, includes a results map.
     *
     * @return array ['ok'=>bool, 'processing_status'=>?string,
     *                'results'=>array<custom_id,array{type,text?,error?}>, 'error'=>?string]
     */
    public function status( string $batch_id ): array {
        if ( ! $this->is_available() || $batch_id === '' ) {
            return [ 'ok' => false, 'error' => 'invalid' ];
        }

        $response = wp_remote_post( $this->gateway() . '/v1/premium/status.php', [
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( [
                'api_key'  => $this->api_key,
                'domain'   => $this->domain,
                'batch_id' => $batch_id,
            ] ),
            'timeout'   => 30,
            'sslverify' => true,
        ] );

        if ( is_wp_error( $response ) ) {
            return [ 'ok' => false, 'error' => $response->get_error_message() ];
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code !== 200 || empty( $data['ok'] ) ) {
            return [
                'ok'    => false,
                'error' => is_array( $data ) && isset( $data['error'] ) ? (string) $data['error'] : ( 'HTTP ' . $code ),
                'code'  => is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '',
                'http'  => $code,
            ];
        }

        return [
            'ok'                => true,
            'processing_status' => (string) ( $data['processing_status'] ?? '' ),
            'results'           => is_array( $data['results'] ?? null ) ? $data['results'] : [],
            'counts'            => is_array( $data['counts'] ?? null ) ? $data['counts'] : [],
        ];
    }
}
