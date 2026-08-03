<?php
/**
 * Multilingual Detector (Connector mode)
 *
 * Detects whether an external multilingual plugin (TranslatePress or WPML) is
 * active, and provides unified language helpers for the connector-mode adapters.
 *
 * Ported from the legacy transleti-connector plugin. In STANDALONE mode this
 * class is never instantiated (the standalone engine owns languages/URLs). It is
 * only used once Connector mode is resolved by Transleti_Mode.
 *
 * Collision-guarded: the legacy connector plugin defines a class of the same
 * name and exposes the same detection API, so if it happens to be active we reuse
 * whichever definition loaded first.
 *
 * @package Transleti
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// WPML integration: this file invokes WPML's own API hooks (wpml_default_language,
// wpml_active_languages, wpml_element_language_code, …) by their exact, unprefixed
// names — they are WPML's public API, not hooks this plugin defines, so the
// "prefix your hooks" rule does not apply.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

if ( ! class_exists( 'Transleti_Multilingual_Detector' ) ) :

	class Transleti_Multilingual_Detector {

		/** @var self|null */
		private static $instance = null;

		/** Plugin constants */
		const PLUGIN_TRP  = 'translatepress';
		const PLUGIN_WPML = 'wpml';
		const PLUGIN_PLL  = 'polylang';
		const PLUGIN_NONE = 'none';

		/** Option key for user preference (which plugin to bridge when both present). */
		const OPTION_KEY = 'transleti_multilingual_plugin';

		/** @var string Detected/chosen plugin */
		private $active_plugin;

		/**
		 * Singleton access.
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		private function __construct() {
			$this->active_plugin = $this->detect();
		}

		/**
		 * Detect which multilingual plugin is available, respecting user preference.
		 *
		 * @return string One of PLUGIN_TRP, PLUGIN_WPML, PLUGIN_NONE.
		 */
		private function detect() {
			$available = array();
			if ( class_exists( 'TRP_Translate_Press' ) ) {
				$available[] = self::PLUGIN_TRP;
			}
			if ( defined( 'ICL_SITEPRESS_VERSION' ) && class_exists( 'SitePress' ) ) {
				$available[] = self::PLUGIN_WPML;
			}
			if ( self::polylang_loaded() ) {
				$available[] = self::PLUGIN_PLL;
			}

			if ( empty( $available ) ) {
				return self::PLUGIN_NONE;
			}
			if ( 1 === count( $available ) ) {
				return $available[0];
			}

			// More than one installed: honour the stored preference, falling back to
			// WPML (the oldest adapter) and then to whatever is actually there.
			$pref = get_option( self::OPTION_KEY, self::PLUGIN_WPML );
			if ( in_array( $pref, $available, true ) ) {
				return $pref;
			}
			return in_array( self::PLUGIN_WPML, $available, true ) ? self::PLUGIN_WPML : $available[0];
		}

		/**
		 * Is Polylang really running?
		 *
		 * Checked through its own API rather than the constant alone: Polylang
		 * defines POLYLANG_VERSION early but its model (languages, translation
		 * groups) is only usable once the plugin has booted, and the adapter needs
		 * the model, not the constant.
		 *
		 * @return bool
		 */
		private static function polylang_loaded() {
			return function_exists( 'pll_languages_list' ) && function_exists( 'pll_default_language' );
		}

		// ------------------------------------------------------------------
		// Public API
		// ------------------------------------------------------------------

		/**
		 * @return string 'translatepress', 'wpml', or 'none'
		 */
		public function get_active_plugin() {
			return $this->active_plugin;
		}

		/** @return bool */
		public function is_translatepress() {
			return self::PLUGIN_TRP === $this->active_plugin;
		}

		/** @return bool */
		public function is_wpml() {
			return self::PLUGIN_WPML === $this->active_plugin;
		}

		/** @return bool */
		public function is_polylang() {
			return self::PLUGIN_PLL === $this->active_plugin;
		}

		/** @return bool */
		public function has_multilingual_plugin() {
			return self::PLUGIN_NONE !== $this->active_plugin;
		}

		/** Check if TranslatePress classes are loaded (even if WPML is chosen). */
		public function is_trp_available() {
			return class_exists( 'TRP_Translate_Press' );
		}

		/** Check if WPML classes are loaded (even if TRP is chosen). */
		public function is_wpml_available() {
			return defined( 'ICL_SITEPRESS_VERSION' ) && class_exists( 'SitePress' );
		}

		// ------------------------------------------------------------------
		// Unified language helpers
		// ------------------------------------------------------------------

		/**
		 * Get the default (source) language as a WP locale (e.g. 'en_US').
		 *
		 * @return string
		 */
		public function get_default_language() {
			if ( $this->is_polylang() ) {
				// Polylang works in slugs ('en'); the rest of the plugin works in
				// WP locales ('en_US'), so ask it for the locale directly.
				$locale = pll_default_language( 'locale' );
				return $locale ? $locale : get_locale();
			}

			if ( $this->is_translatepress() ) {
				$settings = get_option( 'trp_settings', array() );
				return isset( $settings['default-language'] ) ? $settings['default-language'] : get_locale();
			}

			if ( $this->is_wpml() ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
				$code = apply_filters( 'wpml_default_language', null );
				return $code ? $this->wpml_code_to_locale( $code ) : get_locale();
			}

			return get_locale();
		}

		/**
		 * Get the current front-end language as a WP locale.
		 *
		 * @return string
		 */
		public function get_current_language() {
			if ( $this->is_polylang() ) {
				$slug = function_exists( 'pll_current_language' ) ? pll_current_language( 'locale' ) : '';
				return $slug ? $slug : $this->get_default_language();
			}

			if ( $this->is_translatepress() ) {
				if ( function_exists( 'trp_get_current_language' ) ) {
					return trp_get_current_language();
				}
				return $this->detect_language_from_url();
			}

			if ( $this->is_wpml() ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
				$code = apply_filters( 'wpml_current_language', null );
				if ( $code && 'all' !== $code ) {
					return $this->wpml_code_to_locale( $code );
				}
				return $this->get_default_language();
			}

			return get_locale();
		}

		/**
		 * Get all active (target) languages as WP locales, excluding the default.
		 *
		 * @return array
		 */
		public function get_target_languages() {
			$all     = $this->get_active_languages();
			$default = $this->get_default_language();
			return array_values( array_filter( $all, function ( $lang ) use ( $default ) {
				return $lang !== $default;
			} ) );
		}

		/**
		 * Get all active languages (including default) as WP locales.
		 *
		 * @return array
		 */
		public function get_active_languages() {
			if ( $this->is_polylang() ) {
				$locales = pll_languages_list( array( 'fields' => 'locale' ) );
				return ! empty( $locales ) && is_array( $locales ) ? $locales : array( get_locale() );
			}

			if ( $this->is_translatepress() ) {
				$settings = get_option( 'trp_settings', array() );
				return isset( $settings['translation-languages'] ) ? $settings['translation-languages'] : array( get_locale() );
			}

			if ( $this->is_wpml() ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook
				$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
				if ( ! empty( $languages ) && is_array( $languages ) ) {
					$locales = array();
					foreach ( $languages as $lang ) {
						$locale = isset( $lang['default_locale'] ) ? $lang['default_locale'] : '';
						if ( empty( $locale ) && isset( $lang['code'] ) ) {
							$locale = $this->wpml_code_to_locale( $lang['code'] );
						}
						if ( ! empty( $locale ) ) {
							$locales[] = $locale;
						}
					}
					return $locales;
				}
			}

			return array( get_locale() );
		}

		// ------------------------------------------------------------------
		// WPML locale helpers
		// ------------------------------------------------------------------

		/**
		 * Map common WPML 2-letter codes to WP locales.
		 *
		 * @param string $code  e.g. 'en', 'es', 'pt-br'
		 * @return string       e.g. 'en_US', 'es_ES', 'pt_BR'
		 */
		public function wpml_code_to_locale( $code ) {
			if ( strpos( $code, '_' ) !== false || strlen( $code ) > 3 ) {
				return str_replace( '-', '_', $code );
			}

			if ( $this->is_wpml_available() ) {
				global $sitepress;
				if ( $sitepress && method_exists( $sitepress, 'get_locale_from_language_code' ) ) {
					$locale = $sitepress->get_locale_from_language_code( $code );
					if ( $locale ) {
						return $locale;
					}
				}
			}

			$map = array(
				'en'    => 'en_US', 'es' => 'es_ES', 'fr' => 'fr_FR',
				'de'    => 'de_DE', 'it' => 'it_IT', 'pt' => 'pt_PT',
				'pt-br' => 'pt_BR', 'pt-pt' => 'pt_PT', 'es-ar' => 'es_AR',
				'nl'    => 'nl_NL', 'ru' => 'ru_RU', 'ja' => 'ja',
				'zh-hans' => 'zh_CN', 'zh-hant' => 'zh_TW', 'zh' => 'zh_CN',
				'ar'    => 'ar', 'ko' => 'ko_KR', 'pl' => 'pl_PL',
				'tr'    => 'tr_TR', 'sv' => 'sv_SE', 'da' => 'da_DK',
				'fi'    => 'fi', 'nb' => 'nb_NO', 'ro' => 'ro_RO',
				'bg'    => 'bg_BG', 'cs' => 'cs_CZ', 'el' => 'el',
				'he'    => 'he_IL', 'hi' => 'hi_IN', 'hu' => 'hu_HU',
				'id'    => 'id_ID', 'ms' => 'ms_MY', 'sk' => 'sk_SK',
				'sl'    => 'sl_SI', 'th' => 'th', 'uk' => 'uk',
				'vi'    => 'vi', 'et' => 'et', 'lv' => 'lv',
				'lt'    => 'lt_LT', 'hr' => 'hr', 'sr' => 'sr_RS',
				'ca'    => 'ca', 'eu' => 'eu', 'gl' => 'gl_ES',
			);

			$code_lower = strtolower( $code );
			return isset( $map[ $code_lower ] ) ? $map[ $code_lower ] : $code;
		}

		/**
		 * Convert a WP locale to a WPML 2-letter code.
		 *
		 * @param string $locale  e.g. 'en_US', 'pt_BR'
		 * @return string         e.g. 'en', 'pt-br'
		 */
		public function locale_to_wpml_code( $locale ) {
			if ( $this->is_wpml_available() ) {
				global $sitepress;
				if ( $sitepress && method_exists( $sitepress, 'get_language_code_from_locale' ) ) {
					$code = $sitepress->get_language_code_from_locale( $locale );
					if ( $code ) {
						return $code;
					}
				}
			}

			return strtolower( substr( $locale, 0, 2 ) );
		}

		/**
		 * Convert a WP locale to a LibreTranslate 2-letter code.
		 *
		 * @param string $locale  e.g. 'en_US', 'nb_NO'
		 * @return string         e.g. 'en', 'nb'
		 */
		public function locale_to_libretranslate_code( $locale ) {
			$map = array(
				'en_US' => 'en', 'en_GB' => 'en',
				'es_ES' => 'es', 'es_AR' => 'es', 'fr_FR' => 'fr',
				'de_DE' => 'de', 'it_IT' => 'it',
				'pt_PT' => 'pt', 'pt_BR' => 'pt',
				'ru_RU' => 'ru', 'ja'    => 'ja',
				'zh_CN' => 'zh', 'ar'    => 'ar',
				'tr_TR' => 'tr', 'pl_PL' => 'pl',
				'nl_NL' => 'nl', 'bg_BG' => 'bg',
				'da_DK' => 'da', 'et'    => 'et',
				'fi'    => 'fi', 'nb_NO' => 'nb',
				'ro_RO' => 'ro', 'ko_KR' => 'ko',
				'sv_SE' => 'sv', 'el'    => 'el',
				'he_IL' => 'he', 'hi_IN' => 'hi',
				'hu_HU' => 'hu', 'cs_CZ' => 'cs',
				'sk_SK' => 'sk', 'uk'    => 'uk',
				'vi'    => 'vi', 'th'    => 'th',
				'id_ID' => 'id', 'ms_MY' => 'ms',
				'sl_SI' => 'sl', 'hr'    => 'hr',
				'sr_RS' => 'sr', 'lt_LT' => 'lt',
				'lv'    => 'lv', 'ca'    => 'ca',
				'eu'    => 'eu', 'gl_ES' => 'gl',
			);

			if ( isset( $map[ $locale ] ) ) {
				return $map[ $locale ];
			}
			return strtolower( substr( $locale, 0, 2 ) );
		}

		// ------------------------------------------------------------------
		// URL-based language detection (fallback when TRP function unavailable)
		// ------------------------------------------------------------------

		/**
		 * @return string WP locale
		 */
		private function detect_language_from_url() {
			if ( isset( $_SERVER['REQUEST_URI'] ) ) {
				$uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
				if ( preg_match( '#^/([a-z]{2}[-_][a-z]{2})/#i', $uri, $m ) ) {
					return str_replace( '-', '_', $m[1] );
				}
				if ( preg_match( '#^/([a-z]{2})/#i', $uri, $m ) ) {
					$code = strtolower( $m[1] );
					$map  = array(
						'es' => 'es_ES', 'pt' => 'pt_PT', 'en' => 'en_US',
						'fr' => 'fr_FR', 'de' => 'de_DE', 'it' => 'it_IT',
					);
					return isset( $map[ $code ] ) ? $map[ $code ] : $code . '_' . strtoupper( $code );
				}
			}

			$settings = get_option( 'trp_settings', array() );
			return isset( $settings['default-language'] ) ? $settings['default-language'] : get_locale();
		}

		// ------------------------------------------------------------------
		// Preference storage
		// ------------------------------------------------------------------

		/**
		 * @param string $plugin  'translatepress' or 'wpml'
		 * @return bool
		 */
		public static function save_preference( $plugin ) {
			if ( ! in_array( $plugin, array( self::PLUGIN_TRP, self::PLUGIN_WPML ), true ) ) {
				return false;
			}
			return update_option( self::OPTION_KEY, $plugin );
		}

		/**
		 * @return string|false
		 */
		public static function get_preference() {
			return get_option( self::OPTION_KEY, false );
		}
	}

endif;
