<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Translator user role and capabilities.
 *
 * Custom capabilities:
 * - transleti_translate: Can access the visual editor and edit translations.
 * - transleti_manage: Can manage plugin settings (admin only by default).
 *
 * A dedicated "Translator" role is created on activation with transleti_translate + basic read caps.
 */
class Transleti_User_Roles {

    private array $settings;

    public const CAP_TRANSLATE = 'transleti_translate';
    public const CAP_MANAGE    = 'transleti_manage';

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Register hooks.
     */
    public function register_hooks(): void {
        // Map meta caps for our custom capabilities
        add_filter( 'map_meta_cap', [ $this, 'map_meta_caps' ], 10, 4 );
    }

    /**
     * Create the Translator role on plugin activation.
     */
    public static function activate(): void {
        // Add custom capabilities to administrator
        $admin = get_role( 'administrator' );
        if ( $admin ) {
            $admin->add_cap( self::CAP_TRANSLATE );
            $admin->add_cap( self::CAP_MANAGE );
        }

        // Add translate cap to editor role
        $editor = get_role( 'editor' );
        if ( $editor ) {
            $editor->add_cap( self::CAP_TRANSLATE );
        }

        // Create translator role (if not exists)
        if ( ! get_role( 'translator' ) ) {
            add_role( 'translator', __( 'Translator', 'transleti-translator' ), [
                'read'            => true,
                'upload_files'    => false,
                self::CAP_TRANSLATE => true,
                self::CAP_MANAGE    => false,
            ] );
        }
    }

    /**
     * Remove the Translator role on plugin deactivation.
     */
    public static function deactivate(): void {
        remove_role( 'translator' );

        // Remove custom caps from built-in roles
        foreach ( [ 'administrator', 'editor' ] as $role_name ) {
            $role = get_role( $role_name );
            if ( $role ) {
                $role->remove_cap( self::CAP_TRANSLATE );
                $role->remove_cap( self::CAP_MANAGE );
            }
        }
    }

    /**
     * Map meta capabilities.
     *
     * Both CAP_TRANSLATE and CAP_MANAGE are primitive caps assigned to roles in
     * activate(). Reading them off the user's role-derived caps directly avoids
     * calling user_can() here — which would re-enter map_meta_cap and recurse
     * infinitely (OOM trace: editor pages /<lang>/?transleti-edit=true).
     */
    public function map_meta_caps( array $caps, string $cap, int $user_id, array $args ): array {
        if ( $cap !== self::CAP_TRANSLATE && $cap !== self::CAP_MANAGE ) {
            return $caps;
        }

        $user = $user_id ? get_userdata( $user_id ) : null;
        $allcaps = ( $user && isset( $user->allcaps ) ) ? $user->allcaps : [];

        if ( ! empty( $allcaps[ $cap ] ) || ! empty( $allcaps['manage_options'] ) ) {
            return [ 'exist' ];
        }
        return [ 'do_not_allow' ];
    }

    /**
     * Check if current user can translate.
     */
    public static function current_user_can_translate(): bool {
        return current_user_can( self::CAP_TRANSLATE ) || current_user_can( 'manage_options' );
    }

    /**
     * Check if current user can manage settings.
     */
    public static function current_user_can_manage(): bool {
        return current_user_can( self::CAP_MANAGE ) || current_user_can( 'manage_options' );
    }
}
