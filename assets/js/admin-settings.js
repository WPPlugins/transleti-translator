/**
 * Transleti Translator — Admin Settings JS
 */
(function($) {
    'use strict';

    $(document).ready(function() {

        // Drag-and-drop reordering of active languages.
        // Hidden inputs in each row are submitted in DOM order, so reordering
        // the <tr>s persists the order on save.
        var $tbody = $('#transleti-active-languages tbody');
        if ($tbody.length && typeof $tbody.sortable === 'function') {
            $tbody.sortable({
                items: '> tr',
                handle: '.transleti-drag-handle',
                axis: 'y',
                cursor: 'grabbing',
                placeholder: 'transleti-sortable-placeholder',
                forcePlaceholderSize: true,
                helper: function(e, tr) {
                    // Lock cell widths so the dragged row doesn't collapse.
                    var $originals = tr.children();
                    var $helper = tr.clone();
                    $helper.children().each(function(i) {
                        $(this).width($originals.eq(i).width());
                    });
                    return $helper;
                }
            });
        }

        // Add language button
        $('#transleti-add-language-btn').on('click', function() {
            var select = $('#transleti-add-language-select');
            var lang = select.val();
            if (!lang) return;

            var option = select.find('option:selected');
            var name = option.text();
            var slug = option.data('slug') || lang.substring(0, 2).toLowerCase();
            var native = option.data('native') || '';

            // Add row to table
            var row = '<tr data-lang="' + lang + '">' +
                '<td class="transleti-drag-handle" title="Drag to reorder" aria-label="Drag to reorder"><span class="dashicons dashicons-menu"></span></td>' +
                '<td><strong>' + $('<span>').text(name.split(' (')[0]).html() + '</strong>' +
                    '<span class="transleti-native-name">(' + $('<span>').text(native).html() + ')</span>' +
                    '<input type="hidden" name="transleti_settings[translation_languages][]" value="' + lang + '" />' +
                '</td>' +
                '<td><input type="text" name="transleti_settings[url_slugs][' + lang + ']" value="' + slug + '" class="small-text" /></td>' +
                '<td><label class="transleti-toggle"><input type="checkbox" name="transleti_settings[publish_languages][]" value="' + lang + '" checked /><span class="transleti-toggle-track"></span></label></td>' +
                '<td><button type="button" class="button transleti-remove-lang" data-lang="' + lang + '">Remove</button></td>' +
                '</tr>';

            $('#transleti-active-languages tbody').append(row);

            // Remove from dropdown
            option.remove();
            select.val('');
        });

                // Remove language button (delegated)
        $(document).on('click', '.transleti-remove-lang', function() {
            var lang = $(this).data('lang');
            var row = $(this).closest('tr');
            var name = row.find('strong').text();
            var native = row.find('.transleti-native-name').text().replace(/[()]/g, '');
            var slug = row.find('input.small-text').val();

            if (!confirm('Remove ' + name + '?')) return;

            // Add back to dropdown
            var option = $('<option>')
                .val(lang)
                .text(name + ' (' + native + ')')
                .data('slug', slug)
                .data('native', native);
            $('#transleti-add-language-select').append(option);

            row.remove();
        });

        // Interface strings: report, then (only if the report says so) remove.
        var adminStringsCount = 0;

        $('#transleti-admin-strings-check').on('click', function(e) {
            e.preventDefault();
            var btn = $(this);
            var out = $('#transleti-admin-strings-result');
            btn.prop('disabled', true);
            out.html('<p>' + 'Checking…' + '</p>');

            $.post(transletiSettings.ajaxUrl, {
                action: 'transleti_admin_strings_report',
                nonce: transletiSettings.nonce
            }).done(function(response) {
                if (!response.success) {
                    out.html('<p>' + ((response.data && response.data.message) || 'Failed') + '</p>');
                    return;
                }
                var d = response.data;
                if (!d.ready) {
                    $('#transleti-admin-strings-remove').hide();
                    out.html('<p>' + d.reason + '</p>');
                    return;
                }
                adminStringsCount = d.unseen;
                var html = '<p><strong>' + d.unseen + '</strong> of ' + d.total +
                    ' stored strings have never appeared on a public page.</p>';
                if (d.samples && d.samples.length) {
                    html += '<ul style="margin-left:1.5em;list-style:disc;">';
                    for (var i = 0; i < d.samples.length; i++) {
                        html += '<li><code>' + $('<div>').text(d.samples[i].original).html() +
                                '</code> <em>(' + $('<div>').text(d.samples[i].domain).html() + ')</em></li>';
                    }
                    html += '</ul>';
                }
                out.html(html);
                $('#transleti-admin-strings-remove').toggle(d.unseen > 0);
            }).fail(function(xhr, status) {
                out.html('<p>Error: ' + status + '</p>');
            }).always(function() {
                btn.prop('disabled', false);
            });
        });

        $('#transleti-admin-strings-remove').on('click', function(e) {
            e.preventDefault();
            if (!confirm('Remove ' + adminStringsCount + ' strings that never appear on your site? Translations you edited by hand are kept.')) return;
            var btn = $(this);
            btn.prop('disabled', true);

            $.post(transletiSettings.ajaxUrl, {
                action: 'transleti_admin_strings_remove',
                nonce: transletiSettings.nonce
            }).done(function(response) {
                var msg = (response.data && response.data.message) || (response.success ? 'Done' : 'Failed');
                $('#transleti-admin-strings-result').html('<p>' + msg + '</p>');
                if (response.success) btn.hide();
            }).fail(function(xhr, status) {
                $('#transleti-admin-strings-result').html('<p>Error: ' + status + '</p>');
            }).always(function() {
                btn.prop('disabled', false);
            });
        });

        // Empty language button
        $('#transleti-active-languages').on('click', '.transleti-empty-lang', function(e) {
            e.preventDefault();
            var btn = $(this);
            var lang = btn.data('lang');
            var name = btn.closest('tr').find('strong').text();

            if (!confirm('Empty translations for ' + name + ' (' + lang + ')?')) return;

            btn.prop('disabled', true).text('Working...');

            $.ajax({
                url: transletiSettings.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'transleti_empty_language',
                    nonce: transletiSettings.nonce,
                    lang: lang
                },
                success: function(response) {
                    if (response.success) {
                        alert('Success: ' + (response.data.message || 'Done'));
                    } else {
                        alert('Error: ' + (response.data && response.data.message || 'Failed'));
                    }
                },
                error: function(xhr, status, error) {
                    alert('AJAX Error: ' + status + ' - ' + error);
                },
                complete: function() {
                    btn.prop('disabled', false).text('Empty');
                }
            });
        });

        // ========================================
        // External Cron Status
        // ========================================
        (function initCronStatus() {
            var $checkbox = $('#transleti-external-cron');
            var $status = $('#transleti-cron-status');

            function checkCronStatus() {
                if (!$checkbox.is(':checked')) {
                    $status.hide();
                    return;
                }

                $status.show().css('background-color', '#f0f0f0');
                $status.find('.dashicons').removeClass().addClass('dashicons dashicons-update transleti-spin');
                $status.find('.status-text').text('Checking...').css('color', '#666');
                $status.find('.status-details').text('');

                $.post(transletiSettings.ajaxUrl, {
                    action: 'transleti_check_cron_status',
                    nonce: transletiSettings.cronStatusNonce
                }, function(response) {
                    if (response.success && response.data.connected) {
                        $status.css('background-color', '#d4edda');
                        $status.find('.dashicons').removeClass().addClass('dashicons dashicons-yes-alt').css('color', '#155724');
                        $status.find('.status-text').css('color', '#155724').text('Connected');
                        var details = response.data.last_ping
                            ? 'Last ping: ' + response.data.last_ping
                            : 'Waiting for first ping...';
                        $status.find('.status-details').text(details);
                    } else {
                        $status.css('background-color', '#f8d7da');
                        $status.find('.dashicons').removeClass().addClass('dashicons dashicons-warning').css('color', '#721c24');
                        $status.find('.status-text').css('color', '#721c24').text('Not connected');
                        $status.find('.status-details').text(
                            (response.data && response.data.message) || 'Save settings to register.'
                        );
                    }
                }).fail(function() {
                    $status.css('background-color', '#f8d7da');
                    $status.find('.dashicons').removeClass().addClass('dashicons dashicons-warning').css('color', '#721c24');
                    $status.find('.status-text').css('color', '#721c24').text('Error');
                    $status.find('.status-details').text('Could not check cron status.');
                });
            }

            $checkbox.on('change', function() {
                if ($(this).is(':checked')) {
                    $status.show().css('background-color', '#fff3cd');
                    $status.find('.dashicons').removeClass().addClass('dashicons dashicons-info').css('color', '#856404');
                    $status.find('.status-text').css('color', '#856404').text('Save settings to activate');
                    $status.find('.status-details').text('');
                } else {
                    $status.hide();
                }
            });

            if ($checkbox.is(':checked')) {
                checkCronStatus();
            }
        })();

        // ========================================
        // Test connection button
        // ========================================
        $('#transleti-test-connection').on('click', function() {
            var btn = $(this);
            var result = $('#transleti-test-result');
            var url = $('input[name="transleti_settings[libretranslate_url]"]').val();

            if (!url) {
                result.text('Please enter a server URL first.').removeClass('success').addClass('error');
                return;
            }

            btn.prop('disabled', true);
            result.text('Testing...').removeClass('success error');

            $.ajax({
                url: transletiSettings.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'transleti_test_connection',
                    nonce: transletiSettings.testTranslateNonce,
                    url: url
                },
                success: function(response) {
                    if (response.success) {
                        result.text('Connected! ' + response.data.languages + ' languages available.')
                              .removeClass('error').addClass('success');
                    } else {
                        result.text('Failed: ' + (response.data || 'Unknown error'))
                              .removeClass('success').addClass('error');
                    }
                },
                error: function() {
                    result.text('Connection error.').removeClass('success').addClass('error');
                },
                complete: function() {
                    btn.prop('disabled', false);
                }
            });
        });

    });
})(jQuery);

/**
 * Batch Translation Controls
 */
(function($) {
    'use strict';

    $(document).ready(function() {
        $('#transleti-batch-start').on('click', function() {
            var btn = $(this);
            btn.prop('disabled', true).text('Starting...');

            $.post(transletiSettings.ajaxUrl, {
                action: 'transleti_batch_start',
                nonce: transletiSettings.nonce
            }, function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Could not start translation'));
                    btn.prop('disabled', false).text('Start Translation');
                }
            }).fail(function() {
                alert('Could not start translation. Please try again.');
                btn.prop('disabled', false).text('Start Translation');
            });
        });

        $('#transleti-batch-stop').on('click', function() {
            var btn = $(this);
            btn.prop('disabled', true).text('Stopping...');

            $.post(transletiSettings.ajaxUrl, {
                action: 'transleti_batch_stop',
                nonce: transletiSettings.nonce
            }, function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Could not stop translation'));
                    btn.prop('disabled', false).text('Stop Translation');
                }
            }).fail(function() {
                alert('Could not stop translation. Please try again.');
                btn.prop('disabled', false).text('Stop Translation');
            });
        });

        $('#transleti-batch-reset').on('click', function() {
            if (!confirm('Reset all translation progress? This cannot be undone.')) return;

            var btn = $(this);
            btn.prop('disabled', true).text('Resetting...');

            $.post(transletiSettings.ajaxUrl, {
                action: 'transleti_batch_reset',
                nonce: transletiSettings.nonce
            }, function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Could not reset progress'));
                    btn.prop('disabled', false).text('Reset Progress');
                }
            }).fail(function() {
                alert('Could not reset progress. Please try again.');
                btn.prop('disabled', false).text('Reset Progress');
            });
        });
    });
})(jQuery);
