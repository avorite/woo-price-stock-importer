(function($) {
    'use strict';

    var isProcessing = false;
    var isPaused = false;

    function startImport() {
        if (isProcessing) return;

        isProcessing = true;
        isPaused = false;

        $('#wpi-start-import').prop('disabled', true);
        $('#wpi-pause-import').show();
        $('#wpi-resume-import').hide();
        $('#wpi-progress-wrap').show();
        $('#wpi-log-output').html('');

        // Reset stats
        updateProgress({ processed: 0, total: 0, updated: 0, not_found: 0, errors: 0 });

        // Start import (parse source file, prepare items)
        $.post(wpiAdmin.ajaxUrl, {
            action: 'wpi_start_import',
            _wpnonce: wpiAdmin.nonce
        }, function(response) {
            if (response.success) {
                $('#wpi-stat-total').text(response.data.total);
                addLog('Import started. Total items: ' + response.data.total);
                processBatch(0);
            } else {
                addLog('ERROR: ' + (response.data || 'Failed to start import'), 'error');
                resetUI();
            }
        }).fail(function() {
            addLog('ERROR: AJAX request failed', 'error');
            resetUI();
        });
    }

    function processBatch(offset) {
        if (isPaused) return;

        $.post(wpiAdmin.ajaxUrl, {
            action: 'wpi_process_batch',
            _wpnonce: wpiAdmin.nonce,
            offset: offset,
            batch_size: 30
        }, function(response) {
            if (response.success) {
                var d = response.data;
                updateProgress(d);

                // Add log entries
                if (d.log_entries) {
                    d.log_entries.forEach(function(entry) {
                        var type = entry.indexOf('Error') !== -1 ? 'error' : 'normal';
                        addLog(entry, type);
                    });
                }

                if (d.completed) {
                    addLog('Import completed!', 'success');
                    updateStatsTable(d.stats || null);
                    resetUI();
                } else if (!isPaused) {
                    // Process next batch with small delay
                    setTimeout(function() {
                        processBatch(d.offset);
                    }, 300);
                }
            } else {
                addLog('ERROR: ' + (response.data || 'Batch processing failed'), 'error');
                resetUI();
            }
        }).fail(function() {
            addLog('ERROR: AJAX request failed. Retrying in 3s...', 'error');
            // Auto-retry once after 3 seconds
            setTimeout(function() {
                processBatch(offset);
            }, 3000);
        });
    }

    function updateProgress(data) {
        var percent = data.total > 0 ? Math.round((data.processed / data.total) * 100) : 0;
        $('.wpi-progress-bar').css('width', percent + '%');
        $('.wpi-progress-text').text(percent + '%');
        $('#wpi-stat-processed').text(data.processed);
        $('#wpi-stat-total').text(data.total);
        $('#wpi-stat-updated').text(data.updated);
        $('#wpi-stat-notfound').text(data.not_found);
        $('#wpi-stat-errors').text(data.errors);
    }

    function updateStatsTable(stats) {
        if (!stats) return;

        var runDate = new Date();
        var y = runDate.getFullYear();
        var m = String(runDate.getMonth() + 1).padStart(2, '0');
        var d = String(runDate.getDate()).padStart(2, '0');
        var hh = String(runDate.getHours()).padStart(2, '0');
        var mm = String(runDate.getMinutes()).padStart(2, '0');
        var ss = String(runDate.getSeconds()).padStart(2, '0');

        $('#wpi-last-run').text(y + '-' + m + '-' + d + ' ' + hh + ':' + mm + ':' + ss);
        $('#wpi-last-total').text(stats.total_items !== undefined ? stats.total_items : '—');
        $('#wpi-last-updated').text(stats.updated !== undefined ? stats.updated : '—');
        $('#wpi-last-not-found').text(stats.not_found !== undefined ? stats.not_found : '—');
        $('#wpi-last-errors').text(stats.errors !== undefined ? stats.errors : '—');
        $('#wpi-last-duration').text(stats.duration !== undefined ? (stats.duration + 's') : '—');
        var dryRunLabel = (wpiAdmin.i18n && wpiAdmin.i18n.dryRun) ? wpiAdmin.i18n.dryRun : 'Dry run';
        var liveLabel = (wpiAdmin.i18n && wpiAdmin.i18n.live) ? wpiAdmin.i18n.live : 'Live';
        $('#wpi-last-mode').text(stats.dry_run ? dryRunLabel : liveLabel);
    }

    function pauseImport() {
        isPaused = true;
        $('#wpi-pause-import').hide();
        $('#wpi-resume-import').show();
        addLog('Import paused by user');

        $.post(wpiAdmin.ajaxUrl, {
            action: 'wpi_pause_import',
            _wpnonce: wpiAdmin.nonce
        });
    }

    function resumeImport() {
        isPaused = false;
        $('#wpi-pause-import').show();
        $('#wpi-resume-import').hide();
        addLog('Import resumed');

        $.post(wpiAdmin.ajaxUrl, {
            action: 'wpi_resume_import',
            _wpnonce: wpiAdmin.nonce
        }, function(response) {
            if (response.success && response.data.offset !== undefined) {
                processBatch(response.data.offset);
            }
        });
    }

    function addLog(message, type) {
        type = type || 'normal';
        var color = '#c3c4c7';
        if (type === 'error') color = '#e74c3c';
        if (type === 'success') color = '#2ecc71';

        var time = new Date().toLocaleTimeString();
        var $log = $('#wpi-log-output');
        $log.append('<div style="color:' + color + '">[' + time + '] ' + message + '</div>');
        $log.scrollTop($log[0].scrollHeight);
    }

    function resetUI() {
        isProcessing = false;
        isPaused = false;
        $('#wpi-start-import').prop('disabled', false);
        $('#wpi-pause-import').hide();
        $('#wpi-resume-import').hide();
    }

    $(document).ready(function() {
        $('#wpi-start-import').on('click', startImport);
        $('#wpi-pause-import').on('click', pauseImport);
        $('#wpi-resume-import').on('click', resumeImport);
    });

})(jQuery);
