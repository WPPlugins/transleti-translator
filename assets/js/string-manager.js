/**
 * Transleti Translator — String Manager & Auto-Translate UI
 */
(function ($) {
    'use strict';

    var config = window.transletiStringManager || {};
    var ajaxUrl = config.ajaxUrl || '';
    var nonce = config.nonce || '';
    var strings = config.strings || {};
    var statusTimer = null;

    $(document).ready(function () {
        initInlineEditing();
        initBulkActions();
        initAutoTranslate();
        initExport();
    });

    // ========================================================================
    // Inline editing
    // ========================================================================

    function initInlineEditing() {
        $(document).on('click', '.transleti-inline-save', function () {
            var $row = $(this).closest('tr');
            var id = $row.data('id');
            var lang = $row.data('lang');
            var translated = $row.find('.transleti-inline-textarea').val();
            var $status = $row.find('.transleti-inline-status');
            var $btn = $(this);

            $btn.prop('disabled', true).text(strings.saving || 'Saving...');
            $status.text('').removeClass('transleti-saved transleti-error');

            $.post(ajaxUrl, {
                action: 'transleti_inline_save',
                nonce: nonce,
                id: id,
                translated: translated,
                lang: lang
            }, function (response) {
                $btn.prop('disabled', false).text('Save');
                if (response.success) {
                    $status.text(strings.saved || 'Saved').addClass('transleti-saved');
                    // Update status badge
                    var badge = response.data.status === 2
                        ? '<span class="transleti-status-badge transleti-status-human">Human</span>'
                        : (response.data.status === 1
                            ? '<span class="transleti-status-badge transleti-status-machine">Machine</span>'
                            : '<span class="transleti-status-badge transleti-status-new">New</span>');
                    $row.find('.column-status').html(badge);
                    setTimeout(function () { $status.text(''); }, 2000);
                } else {
                    $status.text(strings.error || 'Error').addClass('transleti-error');
                }
            }).fail(function () {
                $btn.prop('disabled', false).text('Save');
                $status.text(strings.error || 'Error').addClass('transleti-error');
            });
        });

        // Ctrl+Enter to save
        $(document).on('keydown', '.transleti-inline-textarea', function (e) {
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                e.preventDefault();
                $(this).closest('.transleti-inline-edit').find('.transleti-inline-save').click();
            }
        });
    }

    // ========================================================================
    // Bulk actions
    // ========================================================================

    function initBulkActions() {
        // Select all
        $('#transleti-select-all').on('change', function () {
            $('.transleti-row-check').prop('checked', this.checked);
        });

        // Bulk auto-translate
        $('#transleti-bulk-auto-translate').on('click', function () {
            var ids = [];
            $('.transleti-row-check:checked').each(function () {
                ids.push($(this).val());
            });

            if (ids.length === 0) {
                alert('Select strings to auto-translate.');
                return;
            }

            // Get language from first row
            var lang = $('.transleti-strings-table tbody tr').first().data('lang');
            var $btn = $(this);
            $btn.prop('disabled', true).text('Translating...');

            $.post(ajaxUrl, {
                action: 'transleti_bulk_translate',
                nonce: nonce,
                ids: ids,
                lang: lang
            }, function (response) {
                $btn.prop('disabled', false).text('Auto-translate selected');
                if (response.success) {
                    alert(response.data.translated + ' strings translated. Reloading...');
                    location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Translation failed'));
                }
            }).fail(function () {
                $btn.prop('disabled', false).text('Auto-translate selected');
                alert('Request failed');
            });
        });
    }

    // ========================================================================
    // Auto-translate controls
    // ========================================================================

    function initAutoTranslate() {
        var $start = $('#transleti-batch-start');
        var $stop = $('#transleti-batch-stop');
        var $reset = $('#transleti-batch-reset');
        var $progress = $('#transleti-batch-progress');

        if (!$start.length) return;

        // Initial status check
        fetchStatus();

        $start.on('click', function () {
            $.post(ajaxUrl, { action: 'transleti_batch_start', nonce: nonce }, function (response) {
                if (response.success) {
                    $start.hide();
                    $stop.show();
                    $progress.show();
                    startPolling();
                }
            });
        });

        $stop.on('click', function () {
            $.post(ajaxUrl, { action: 'transleti_batch_stop', nonce: nonce }, function (response) {
                if (response.success) {
                    $stop.hide();
                    $start.show();
                    stopPolling();
                    updateProgress(response.data);
                }
            });
        });

        $reset.on('click', function () {
            if (!confirm(strings.confirm || 'Are you sure?')) return;
            $.post(ajaxUrl, { action: 'transleti_batch_reset', nonce: nonce }, function (response) {
                if (response.success) {
                    $stop.hide();
                    $start.show();
                    stopPolling();
                    updateProgress(response.data);
                    $progress.hide();
                }
            });
        });
    }

    function fetchStatus() {
        $.post(ajaxUrl, { action: 'transleti_batch_status', nonce: nonce }, function (response) {
            if (!response.success) return;
            var data = response.data;

            if (data.status === 'running') {
                $('#transleti-batch-start').hide();
                $('#transleti-batch-stop').show();
                $('#transleti-batch-progress').show();
                startPolling();
            } else if (data.status === 'complete' || data.posts_translated > 0) {
                $('#transleti-batch-progress').show();
            }

            updateProgress(data);
        });
    }

    function updateProgress(data) {
        var total = (data.total_posts || 1) * (data.total_langs || 1);
        var done = data.posts_translated || 0;
        var pct = Math.min(100, Math.round(done / total * 100));

        $('#transleti-progress-fill').css('width', pct + '%');
        $('#transleti-progress-posts').text(data.posts_translated || 0);
        $('#transleti-progress-strings').text(data.strings_translated || 0);

        var statusText = data.status === 'running'
            ? 'Running'
            : (data.status === 'complete' ? 'Complete' : 'Idle');
        $('#transleti-progress-status').text(statusText);

        if (data.current_language_name) {
            $('#transleti-progress-lang').text('(' + data.current_language_name + ')');
        }
    }

    function startPolling() {
        stopPolling();
        statusTimer = setInterval(function () {
            $.post(ajaxUrl, { action: 'transleti_batch_status', nonce: nonce }, function (response) {
                if (response.success) {
                    updateProgress(response.data);
                    if (response.data.status === 'complete' || response.data.status === 'idle') {
                        stopPolling();
                        $('#transleti-batch-stop').hide();
                        $('#transleti-batch-start').show();
                    }
                }
            });
        }, 5000);
    }

    function stopPolling() {
        if (statusTimer) {
            clearInterval(statusTimer);
            statusTimer = null;
        }
    }

    // ========================================================================
    // Export
    // ========================================================================

    function initExport() {
        // Handle export link — check for action=export in URL
        var params = new URLSearchParams(window.location.search);
        if (params.get('action') === 'export' && params.get('lang')) {
            // Redirect to AJAX export endpoint
            var exportUrl = ajaxUrl + '?action=transleti_export_translations&lang=' + params.get('lang');
            window.location.href = exportUrl;
        }
    }

})(jQuery);
