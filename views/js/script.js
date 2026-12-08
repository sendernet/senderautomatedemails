/**
 * 2010-2021 Sender.net
 *
 * Sender.net Automated Emails
 *
 * @author Sender.net <info@sender.net>
 * @copyright 2010-2021 Sender.net
 * @license https://opensource.org/licenses/osl-3.0.php Open Software License v. 3.0 (OSL-3.0)
 * Sender.net
 */

(function($) {
    'use strict';
    jQuery(document).ready(function() {

        var card = $('.sender-prestashop-card');
        var settingsError = $('#sender-settings-error');

        function saveSettings(data, onSuccess) {
            data.senderToken = card.attr('data-settings-token');
            settingsError.hide();
            var request = $.post(card.attr('data-settings-url'), data, null, 'json').then(function(response) {
                if (response && response.success === true) {
                    return response;
                }
                return $.Deferred().reject().promise();
            });
            request.done(onSuccess).fail(function(xhr) {
                if (data.senderAction === 'syncList') return;
                var message = xhr && (xhr.status === 401 || xhr.status === 403)
                    ? 'Settings access was denied. Sign in again or check your permissions.'
                    : 'The save was not confirmed. Retry or reload the settings.';
                settingsError.text(message).show();
            });
            return request;
        }

        function releaseVersion(tag) {
            var match = /^v?(\d+)\.(\d+)\.(\d+)$/.exec(String(tag).trim());
            return match ? match.slice(1).map(Number) : null;
        }

        function newerRelease(latest, installed) {
            for (var i = 0; i < latest.length; i++) {
                if (latest[i] !== installed[i]) {
                    return latest[i] > installed[i];
                }
            }
            return false;
        }

        $.getJSON('https://api.github.com/repos/sendernet/senderautomatedemails/releases/latest', function(release) {
            var latest = releaseVersion(release.tag_name);
            var installed = releaseVersion($('#current-version').text());
            if (!release.draft && !release.prerelease && latest && installed && newerRelease(latest, installed)) {
                $('#update-link').attr({
                    title: 'New version (' + release.tag_name + ') available.',
                    href: 'https://github.com/sendernet/senderautomatedemails/releases/tag/' + encodeURIComponent(release.tag_name)
                }).show();
            }
        });

        function bindToggle(id, action, dependentSelects) {
            var button = $('#' + id);
            button.on('click', function() {
                var label = button.text().trim();
                var desired = button.attr('aria-pressed') !== 'true';
                button.prop('disabled', true).text('Saving...');
                saveSettings({ senderAction: action, enabled: desired ? '1' : '0' }, function(response) {
                    var enabled = response.result;
                    button.attr('aria-pressed', String(enabled)).text(enabled ? 'Disable' : 'Enable')
                        .toggleClass('btn-danger__sender', enabled).toggleClass('btn-sender', !enabled);
                    $('#' + id + 'Title').text(enabled ? 'enabled' : 'disabled').css('color', enabled ? '#ff8d00' : 'red');
                    $(dependentSelects).prop('disabled', !enabled);
                }).fail(function() {
                    button.text(label);
                }).always(function() {
                    button.prop('disabled', false);
                });
            });
        }

        bindToggle('swToggleCartTrack', 'saveAllowCartTracking', '#swCustomerListSelect, #swGuestListSelect');
        bindToggle('swToggleWidget', 'saveAllowForms', '#swFormsSelect');

        function bindSelect(selector, action, field, feedback, toggle) {
            $(selector).each(function() {
                var select = $(this);
                var confirmed = select.val();
                select.on('change', function() {
                    var value = select.val();
                    var data = { senderAction: action || select.attr('name') + 'Field' };
                    data[field] = value;
                    if (field === 'list_id') {
                        data.list_name = select.find('option:selected').attr('id') || '';
                    }
                    select.prop('disabled', true);
                    saveSettings(data, function() {
                        confirmed = value;
                        if (feedback !== false) {
                            actionSaved($(feedback || '#' + select.attr('name') + '_tab').find('span'));
                        }
                    }).fail(function() {
                        select.val(confirmed);
                    }).always(function() {
                        select.prop('disabled', !!toggle && $(toggle).attr('aria-pressed') !== 'true');
                    });
                });
            });
        }

        bindSelect('#swFormsSelect', 'saveFormId', 'form_id', '#forms_tab', '#swToggleWidget');
        bindSelect('#swGuestListSelect', 'saveGuestListId', 'list_id', '#guest_list_tab', '#swToggleCartTrack');
        bindSelect('#swCustomerListSelect', 'saveCustomerListId', 'list_id', '#customer_list_tab', '#swToggleCartTrack');
        bindSelect('#swPartnerOffers', 'savePartnerOffers', 'field_id', '#partner_offers_tab');
        bindSelect('.sender-custom-field', null, 'field_id');
        bindSelect('#swExportClientToList', 'exportList', 'list_id', false);

        $('.spm-customer-data-input').on('change', function() {
            var checkbox = $(this);
            var desired = checkbox.prop('checked');
            checkbox.prop('disabled', true);
            saveSettings({ senderAction: desired ? 'addData' : 'removeData', option_name: checkbox.val() }, $.noop)
                .fail(function() { checkbox.prop('checked', !desired); })
                .always(function() { checkbox.prop('disabled', false); });
        });

        /**
         * Tab menu change handler
         */
        jQuery('ul.spm-tabs li').click(function() {
            var tab_id = jQuery(this).data().tab;
            jQuery('ul.spm-tabs li').removeClass('spm-current').removeClass('spm-active');
            jQuery('.spm-tab-content').removeClass('spm-current');
            jQuery("#" + tab_id).addClass('spm-current');
            jQuery(this).addClass('spm-current').addClass('spm-active');
        })

        if (window.location.hash) {
            var hash = window.location.hash.substring(2);
            jQuery('[data-tab="' + hash + '"]').trigger('click');

        } else {}

        $('#syncList').click(function() {
            var button = $(this);
            var originalLabel = button.text().trim();
            var unknownResult = 'The shop did not confirm the export result. It may still be running. A manual retry starts the entire export from the beginning and can resubmit previously sent data.';
            button.prop('disabled', true).text('Exporting customers, products and orders…');
            $('#responseMessage, #syncError').hide();
            saveSettings({senderAction: 'syncList'}, function(response) {
                var result = response.result;
                if (!result || result.success !== true) {
                    var message = result && result.message || unknownResult;
                    if (result && result.stage && result.totals) {
                        message += ' Confirmed in this export: customers ' + result.totals.customers
                            + ', products ' + result.totals.products + ', orders ' + result.totals.orders + '.';
                    }
                    $('#syncError').text(message).show();
                    return;
                }
                if (result.time) $('#syncDate').text(result.time);
                $('#responseMessage').text(result.message || 'Export complete.').show();
            }).fail(function(xhr) {
                var denied = xhr && (xhr.status === 401 || xhr.status === 403);
                $('#syncError').text(denied ? 'Export access was denied. Sign in again or check your permissions.' : unknownResult).show();
            }).always(function() {
                button.text(originalLabel).prop('disabled', false);
            });
        });

        function actionSaved(element){
            var duration = 130;
            element.css({opacity: 0, visibility: "visible"}).animate({opacity: 1}, duration);
            setTimeout(function(){
                element.animate({opacity: 0}, duration);
            }, 2000);
        }

    });

})(jQuery);