<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Transleti API gateway client.
 *
 * Talks to api.transleti.com for validation (/validate) and domain activation
 * (/activate) of the user's API key. Status is cached in a transient keyed by
 * the key itself so we don't hit the gateway on every page load.
 *
 * The actual translation HTTP requests are sent from Transleti_Machine_Translator;
 * this class only handles subscription/key state. The LT proxy rejects
 * unsigned translate calls on its own, but we gate client-side first so we
 * never spend bandwidth or cron time sending requests that will bounce.
 */
class Transleti_Api_Client {

    private const GATEWAY_URL       = 'https://api.transleti.com/v1';
    private const CACHE_TTL_VALID   = 3600;  // 1 hour
    private const CACHE_TTL_INVALID = 300;   // 5 minutes
    private const HTTP_TIMEOUT      = 15;

    private string $api_key;
    private string $domain;

    public function __construct( string $api_key = '' ) {
        $this->api_key = trim( $api_key );
        $this->domain  = $this->compute_domain();
    }

    /**
     * Check the current key/domain against the gateway. Cached per-key.
     *
     * @return array{ valid:bool, code:string, message:string, server:string, expires:string }
     */
    public function check_status( bool $force = false ): array {
        if ( $this->api_key === '' ) {
            return $this->status_envelope( false, 'MISSING_KEY', __( 'API key not configured.', 'transleti-translator' ) );
        }

        $cache_key = 'transleti_api_status_' . md5( $this->api_key . '|' . $this->domain );
        if ( ! $force ) {
            $cached = get_transient( $cache_key );
            if ( is_array( $cached ) ) {
                return $cached;
            }
        }

        $response = wp_remote_post( self::GATEWAY_URL . '/validate', [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( [
                'api_key' => $this->api_key,
                'domain'  => $this->domain,
            ] ),
        ] );

        if ( is_wp_error( $response ) ) {
            // Fail-closed but short TTL so a transient network blip recovers fast.
            $status = $this->status_envelope( false, 'GATEWAY_UNREACHABLE', $response->get_error_message() );
            set_transient( $cache_key, $status, 60 );
            return $status;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        $code = wp_remote_retrieve_response_code( $response );

        if ( $code === 200 && is_array( $body ) && ( $body['status'] ?? '' ) === 'active' ) {
            $status = $this->status_envelope(
                true,
                'ACTIVE',
                __( 'API key is valid for this domain.', 'transleti-translator' ),
                $body['server']  ?? '',
                $body['expires'] ?? '',
                ! empty( $body['purge_eligible'] ),
                ! empty( $body['paid_ever'] )
            );
            set_transient( $cache_key, $status, self::CACHE_TTL_VALID );
            return $status;
        }

        $status = $this->status_envelope(
            false,
            (string) ( $body['code'] ?? 'UNKNOWN' ),
            (string) ( $body['error'] ?? $body['message'] ?? __( 'Validation failed.', 'transleti-translator' ) ),
            '',
            '',
            ( is_array( $body ) && ! empty( $body['purge_eligible'] ) ),
            ( is_array( $body ) && ! empty( $body['paid_ever'] ) )
        );
        set_transient( $cache_key, $status, self::CACHE_TTL_INVALID );
        return $status;
    }

    /**
     * Register this domain against the key. Called when the user saves a new
     * key in settings. The gateway binds the key to the submitted domain and
     * from then on the LT proxy will accept translate requests signed with it.
     *
     * @return array{ error:bool, message:string }
     */
    public function activate(): array {
        if ( $this->api_key === '' ) {
            return [ 'error' => true, 'message' => __( 'No API key to activate.', 'transleti-translator' ) ];
        }

        $response = wp_remote_post( self::GATEWAY_URL . '/activate', [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [ 'Content-Type' => 'application/json' ],
            'body'    => wp_json_encode( [
                'api_key' => $this->api_key,
                'domain'  => $this->domain,
                'version' => defined( 'TRANSLETI_VERSION' ) ? TRANSLETI_VERSION : '1.0.0',
            ] ),
        ] );

        if ( is_wp_error( $response ) ) {
            return [ 'error' => true, 'message' => $response->get_error_message() ];
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! empty( $body['activated'] ) ) {
            delete_transient( 'transleti_api_status_' . md5( $this->api_key . '|' . $this->domain ) );
            return [ 'error' => false, 'message' => $body['message'] ?? __( 'Activated successfully.', 'transleti-translator' ) ];
        }

        return [
            'error'   => true,
            'message' => (string) ( $body['error'] ?? $body['message'] ?? __( 'Activation failed.', 'transleti-translator' ) ),
        ];
    }

    public function get_api_key(): string { return $this->api_key; }
    public function get_domain(): string  { return $this->domain; }

    private function compute_domain(): string {
        if ( function_exists( 'site_url' ) ) {
            $raw = site_url();
        } else {
            $raw = isset( $_SERVER['HTTP_HOST'] )
                ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) )
                : '';
        }
        $raw = strtolower( (string) $raw );
        $raw = preg_replace( '#^https?://#', '', $raw );
        $raw = preg_replace( '#^www\.#', '', $raw );
        $raw = explode( '/', $raw, 2 )[0];
        return rtrim( $raw, '/' );
    }

    private function status_envelope( bool $valid, string $code, string $message, string $server = '', string $expires = '', bool $purge_eligible = false, bool $paid_ever = false ): array {
        return [
            'valid'          => $valid,
            'code'           => $code,
            'message'        => $message,
            'server'         => $server,
            'expires'        => $expires,
            'purge_eligible' => $purge_eligible,
            'paid_ever'      => $paid_ever,
        ];
    }
}
