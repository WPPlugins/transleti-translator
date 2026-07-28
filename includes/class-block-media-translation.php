<?php
/**
 * Block media URL translation
 *
 * Prevents TranslatePress from translating media file URLs (images, videos, etc.)
 * which would cause broken media due to non-existent translated slugs.
 *
 * @package TranslatePress_LibreTranslate
 */

if (!defined('ABSPATH')) die;

class Transleti_Block_Media_Translation {

    const OPTION_KEY = 'transleti_settings';

    public function __construct() {
        // Apply filters to block media URL translation
        add_filter('trp_skip_url_for_language', array($this, 'maybe_skip_media_url_translation'), 10, 2);
        add_filter('trp_url_is_file', array($this, 'force_media_url_as_file'), 10, 3);
    }

    /**
     * Filter to skip URL translation for media files
     *
     * @param bool $skip Whether to skip URL translation
     * @param string $url The URL being processed
     * @return bool
     */
    public function maybe_skip_media_url_translation($skip, $url) {
        if ($skip) {
            return $skip;
        }

        if ($this->is_media_url_translation_blocked() && $this->is_media_url($url)) {
            return true;
        }

        return $skip;
    }

    /**
     * Filter to force media URLs to be treated as files (no language prefix added)
     *
     * @param bool $is_file Whether the URL is a file
     * @param string $url The URL being processed
     * @param string $abs_home The absolute home URL
     * @return bool
     */
    public function force_media_url_as_file($is_file, $url, $abs_home = '') {
        if ($is_file) {
            return $is_file;
        }

        if ($this->is_media_url_translation_blocked() && $this->is_media_url($url)) {
            return true;
        }

        return $is_file;
    }

    /**
     * Check if media URL translation blocking is enabled
     *
     * @return bool
     */
    private function is_media_url_translation_blocked() {
        $opts = get_option(self::OPTION_KEY, array());
        // Default to enabled (1) if option not set - this makes it active by default
        return !isset($opts['block_media_slug_translation']) || !empty($opts['block_media_slug_translation']);
    }

    /**
     * Check if a URL is a media/upload URL
     *
     * @param string $url The URL to check
     * @return bool
     */
    private function is_media_url($url) {
        if (empty($url)) {
            return false;
        }

        // Check for common media URL patterns
        $media_patterns = array(
            'wp-content/uploads',
            '/uploads/',
            '.jpg',
            '.jpeg',
            '.png',
            '.gif',
            '.webp',
            '.svg',
            '.bmp',
            '.ico',
            '.mp4',
            '.webm',
            '.ogg',
            '.mp3',
            '.wav',
            '.pdf',
        );

        $url_lower = strtolower($url);
        foreach ($media_patterns as $pattern) {
            if (strpos($url_lower, $pattern) !== false) {
                return true;
            }
        }

        return false;
    }
}

// Initialize - this class should be loaded on both admin and frontend
