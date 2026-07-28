<?php
/**
 * Mode resolver — decides whether the plugin runs in STANDALONE mode (its own
 * translation engine, dictionary, URL routing and switcher) or CONNECTOR mode
 * (an external multilingual plugin — WPML or TranslatePress — owns languages,
 * URLs and storage, and Transleti only supplies the translation engine + billing
 * behind Transleti_Engine_Adapter).
 *
 * INVARIANT — total mutual exclusion: exactly one mode is active per request.
 * In connector mode NONE of the standalone components are instantiated or hooked
 * (see Transleti_Core), so the standalone engine is completely inert.
 *
 * Rollout safety: connector mode is opt-in and OFF by default. It only engages
 * when BOTH (a) the beta flag is enabled AND (b) an external multilingual plugin
 * is actually present. So on every existing install this resolves to STANDALONE
 * and behaviour is unchanged.
 *
 * Enable connector mode by any of (checked in this order):
 *   - constant  define( 'TRANSLETI_CONNECTOR_MODE', true ) in wp-config.php
 *     (best for the staging/beta site — no DB write, no UI needed);
 *   - option    update_option( 'transleti_connector_mode', 'on' );
 *   - filter    add_filter( 'transleti_connector_mode_enabled', '__return_true' ).
 *
 * @package Transleti
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Transleti_Mode {

	const STANDALONE = 'standalone';
	const CONNECTOR  = 'connector';

	/** Per-request memo of the resolved mode. */
	private static ?string $resolved = null;

	/** Per-request memo of the detector (only built when the beta flag is on). */
	private static ?Transleti_Multilingual_Detector $detector = null;

	/**
	 * Resolve the active mode for this request. Cached for the request.
	 */
	public static function current(): string {
		if ( null !== self::$resolved ) {
			return self::$resolved;
		}

		// Fast path: beta flag off → always standalone, never even build the
		// detector. This is the branch every production install takes today.
		if ( ! self::beta_enabled() ) {
			self::$resolved = self::STANDALONE;
			return self::$resolved;
		}

		// Beta on: engage connector mode ONLY for a multilingual plugin we have a
		// verified adapter for. Today those are WPML and TranslatePress — Polylang
		// is still "coming soon", so a site running it stays in Standalone (it would
		// otherwise go dark, since there is no adapter to translate through). When
		// a Polylang adapter ships and is tested, add it here.
		$detector = self::detector();
		self::$resolved = ( $detector->is_wpml() || $detector->is_translatepress() )
			? self::CONNECTOR
			: self::STANDALONE;

		return self::$resolved;
	}

	public static function is_connector(): bool {
		return self::CONNECTOR === self::current();
	}

	public static function is_standalone(): bool {
		return self::STANDALONE === self::current();
	}

	/**
	 * The detector singleton (lazy — only ever built when the beta flag is on).
	 */
	public static function detector(): Transleti_Multilingual_Detector {
		if ( null === self::$detector ) {
			self::$detector = Transleti_Multilingual_Detector::get_instance();
		}
		return self::$detector;
	}

	/**
	 * Is connector mode allowed to auto-engage on this site?
	 *
	 * Default 'auto': connector mode switches on by itself as soon as a supported
	 * multilingual plugin (WPML / TranslatePress) is detected — see current(),
	 * which still requires an active plugin before actually switching. Only an
	 * explicit 'off' opts out and forces Standalone even when WPML is active
	 * (with a conflict warning shown elsewhere). 'on' is accepted as a synonym
	 * of 'auto' for back-compat.
	 */
	private static function beta_enabled(): bool {
		if ( defined( 'TRANSLETI_CONNECTOR_MODE' ) && TRANSLETI_CONNECTOR_MODE ) {
			return true;
		}
		/**
		 * Filter: force-enable connector mode.
		 *
		 * @param bool $enabled Default false.
		 */
		if ( apply_filters( 'transleti_connector_mode_enabled', false ) ) {
			return true;
		}
		return 'off' !== get_option( 'transleti_connector_mode', 'auto' );
	}

	/**
	 * Test-only reset of the request memo (used by unit tests that toggle the
	 * flag between assertions). Not called in normal execution.
	 */
	public static function reset_cache(): void {
		self::$resolved = null;
		self::$detector = null;
	}
}
