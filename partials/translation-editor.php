<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php esc_html_e( 'Transleti Translator Editor', 'transleti-translator' ); ?></title>
    <?php wp_head(); ?>
</head>
<body class="transleti-editor-body">

<div id="transleti-editor" class="transleti-editor">
    <!-- Sidebar -->
    <div class="transleti-editor-sidebar" id="transleti-sidebar">
        <!-- Header -->
        <div class="transleti-sidebar-header">
            <div class="transleti-sidebar-logo">
                <strong>Transleti</strong> <span>Translator</span>
            </div>
            <a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="transleti-close-editor" title="<?php esc_attr_e( 'Close Editor', 'transleti-translator' ); ?>">&times;</a>
        </div>

        <!-- Language selector -->
        <div class="transleti-sidebar-language">
            <label for="transleti-language-select"><?php esc_html_e( 'Translating to:', 'transleti-translator' ); ?></label>
            <select id="transleti-language-select"></select>
        </div>

        <!-- Navigation URL bar -->
        <div class="transleti-sidebar-urlbar">
            <input type="text" id="transleti-url-input" placeholder="/" />
            <button id="transleti-url-go" class="transleti-btn transleti-btn-sm"><?php esc_html_e( 'Go', 'transleti-translator' ); ?></button>
        </div>

        <!-- String selector dropdown -->
        <div class="transleti-sidebar-strings">
            <div class="transleti-string-selector">
                <select id="transleti-string-select">
                    <option value=""><?php esc_html_e( '— Select a string —', 'transleti-translator' ); ?></option>
                </select>
                <div class="transleti-string-nav">
                    <button id="transleti-prev-string" class="transleti-btn transleti-btn-sm" title="<?php esc_attr_e( 'Previous', 'transleti-translator' ); ?>">&#9664;</button>
                    <span id="transleti-string-counter">0/0</span>
                    <button id="transleti-next-string" class="transleti-btn transleti-btn-sm" title="<?php esc_attr_e( 'Next', 'transleti-translator' ); ?>">&#9654;</button>
                </div>
            </div>
        </div>

        <!-- Translation panel -->
        <div class="transleti-sidebar-edit" id="transleti-edit-panel" style="display:none;">
            <!-- Original text -->
            <div class="transleti-edit-section">
                <label class="transleti-edit-label">
                    <?php esc_html_e( 'Original', 'transleti-translator' ); ?>
                    <span class="transleti-edit-badge transleti-badge-original" id="transleti-original-lang"></span>
                </label>
                <div class="transleti-original-text" id="transleti-original-text"></div>
            </div>

            <!-- Translation textarea -->
            <div class="transleti-edit-section">
                <label class="transleti-edit-label">
                    <?php esc_html_e( 'Translation', 'transleti-translator' ); ?>
                    <span class="transleti-edit-badge transleti-badge-translation" id="transleti-translation-lang"></span>
                    <span class="transleti-edit-status" id="transleti-translation-status"></span>
                </label>
                <textarea id="transleti-translation-input" rows="4" placeholder="<?php esc_attr_e( 'Enter translation...', 'transleti-translator' ); ?>"></textarea>
            </div>

            <!-- Action buttons -->
            <div class="transleti-edit-actions">
                <button id="transleti-save-translation" class="transleti-btn transleti-btn-primary">
                    <?php esc_html_e( 'Save', 'transleti-translator' ); ?>
                </button>
                <button id="transleti-discard-translation" class="transleti-btn transleti-btn-secondary">
                    <?php esc_html_e( 'Discard', 'transleti-translator' ); ?>
                </button>
                <button id="transleti-auto-translate" class="transleti-btn transleti-btn-secondary" title="<?php esc_attr_e( 'Auto-translate with LibreTranslate', 'transleti-translator' ); ?>">
                    &#9881; <?php esc_html_e( 'Auto', 'transleti-translator' ); ?>
                </button>
            </div>
        </div>

        <!-- Empty state -->
        <div class="transleti-sidebar-empty" id="transleti-empty-state">
            <p><?php esc_html_e( 'Click on any text in the preview to translate it.', 'transleti-translator' ); ?></p>
            <p class="transleti-hint"><?php esc_html_e( 'Keyboard shortcuts: Ctrl+S to save, Ctrl+Alt+Arrow to navigate strings.', 'transleti-translator' ); ?></p>
        </div>

        <!-- Footer -->
        <div class="transleti-sidebar-footer">
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=transleti-translator' ) ); ?>" target="_blank">
                <?php esc_html_e( 'Settings', 'transleti-translator' ); ?>
            </a>
            <span class="transleti-version">v<?php echo esc_html( TRANSLETI_VERSION ); ?></span>
        </div>
    </div>

    <!-- Preview iframe -->
    <div class="transleti-editor-preview">
        <iframe id="transleti-preview-iframe" src="" frameborder="0"></iframe>
    </div>
</div>

<?php wp_footer(); ?>
</body>
</html>
