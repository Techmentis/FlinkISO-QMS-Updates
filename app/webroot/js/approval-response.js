(function (window, $) {
    'use strict';

    function byId(id) {
        return $(window.document.getElementById(id));
    }

    function isRecordField(field, model) {
        const name = field.name || '';
        return name.startsWith('data[' + model + ']') || name.startsWith('data[Chd') ||
            name.startsWith('data[Files]') || name.startsWith('data[belongsTos]');
    }

    function trackRecordChanges(form, model) {
        if (form.data('approvalRecordTracked')) return;
        form.data('approvalRecordTracked', true);
        form.on('input.approvalRecord change.approvalRecord', ':input[name]', function (event, choice) {
            if (isRecordField(this, model) && (event.originalEvent || choice && (choice.selected || choice.deselected))) {
                form.data('approvalRecordDirty', true);
            }
        });
    }

    function hasRecordChanges(form, model) {
        return form.data('approvalRecordDirty') || form.find('textarea:enabled').get().some(function (field) {
            if (!isRecordField(field, model)) return false;
            const editor = window.tinymce && window.tinymce.get(field.id);
            if (editor && editor.isDirty()) return true;
            const ckeditor = window.CKEDITOR && window.CKEDITOR.instances[field.id];
            return ckeditor ? ckeditor.checkDirty() : field.value !== field.defaultValue;
        });
    }

    window.bindApprovalResponses = function (config) {
        config.buttons.forEach(function (row) {
            const button = byId(row.id + row.buttonSuffix);
            const error = byId(row.id + '_response_error');
            const spinner = byId(row.id + '_fa');
            const options = $(window.document.getElementsByName('data[ApprovalComment][' + row.id + '][approval_status]'));
            const approvers = byId(row.id + 'NextApproverId');
            const replyRecipient = byId(row.id + 'UserTo');
            const picker = byId(row.id + 'NextApproverWrap');
            const recordForm = button.closest('form').filter(function () {
                return this.id === config.recordModel + 'EditForm';
            });
            const recordSubmit = recordForm.find('[type="submit"][id^="submit_id_"]');
            const steps = $('[data-approval-steps-for]').filter(function () {
                return $(this).attr('data-approval-steps-for') === config.recordId;
            }).find('[data-approval-step-id]');
            const previewLabels = '[data-next-approval-step-label], [data-previous-approval-step-label]';
            let lookup;
            let statusReady;
            let nextApproverRequired = false;

            function busy(value) {
                button.prop('disabled', value).attr('aria-busy', String(value));
                spinner.toggleClass('fa fa-refresh fa-spin', value);
            }

            function clearPreview() {
                const preview = steps.filter(function () {
                    return $(this).attr('data-step-preview-for') === row.id;
                });
                preview.removeAttr('data-step-preview-for').removeClass('list-group-item-warning')
                    .find(previewLabels).addClass('hide');
            }

            function stepWithId(id) {
                return steps.filter(function () {
                    return $(this).attr('data-approval-step-id') === id;
                });
            }

            function previewStep(id, returning) {
                steps.removeAttr('data-step-preview-for').removeClass('list-group-item-warning')
                    .find(previewLabels).addClass('hide');
                const label = returning ? '[data-previous-approval-step-label]' : '[data-next-approval-step-label]';
                stepWithId(id).attr('data-step-preview-for', row.id).addClass('list-group-item-warning')
                    .find(label).removeClass('hide');
            }

            function responseMessage(data) {
                return $('<div>').append($.parseHTML(data)).find('[data-approval-response]');
            }

            function showError(xhr, fallback) {
                const loginRedirect = xhr.status === 200 &&
                    /(?:\/users\/login|id=["']UserLoginForm["'])/i.test(xhr.responseText || '');
                const message = xhr.status === 401 || loginRedirect ? config.messages.session
                    : xhr.status === 403 ? config.messages.permission : fallback;
                error.text(message);
            }

            function checkStatus() {
                const previous = lookup;
                lookup = null;
                if (previous) previous.abort();

                statusReady = false;
                nextApproverRequired = false;
                error.empty();
                clearPreview();
                picker.hide();
                approvers.prop('disabled', true).trigger('chosen:updated');
                const decision = options.filter(':checked').val();
                const returning = decision === '3';
                if (decision !== '1') {
                    approvers.val([]).trigger('chosen:updated');
                    if (!returning) {
                        busy(false);
                        return;
                    }
                }

                busy(true);
                let url = config.baseUrl + 'next_step_status/approval_id:' + encodeURIComponent(row.approvalId);
                if (row.commentId) url += '/comment_id:' + encodeURIComponent(row.commentId);
                if (returning) url += '/direction:previous';
                const statusError = returning ? config.messages.previousStatusError : config.messages.statusError;
                const request = $.ajax({url: url, dataType: 'json', timeout: 15000, cache: false});
                lookup = request;
                request.done(function (data) {
                    if (lookup !== request) return;
                    if (!data || (returning ? !data.previous_step_id : typeof data.next_approver_required !== 'boolean')) {
                        error.text(statusError);
                        return;
                    }

                    statusReady = true;
                    if (returning) {
                        previewStep(data.previous_step_id, true);
                        return;
                    }

                    nextApproverRequired = data.next_approver_required;
                    if (nextApproverRequired && typeof data.next_step_title === 'string' && data.next_step_title.trim()) {
                        picker.find('[data-next-approver-label]').text(data.next_step_title);
                    }
                    picker.toggle(nextApproverRequired);
                    approvers.prop('disabled', !nextApproverRequired).trigger('chosen:updated');
                    if (nextApproverRequired && data.next_step_id) {
                        previewStep(data.next_step_id, false);
                    } else if (!nextApproverRequired) {
                        approvers.val([]).trigger('chosen:updated');
                    }
                }).fail(function (xhr, reason) {
                    if (lookup !== request || reason === 'abort') return;
                    const message = xhr.status === 409 && xhr.responseJSON ? xhr.responseJSON.message : null;
                    showError(xhr, message || statusError);
                }).always(function () {
                    if (lookup !== request) return;
                    lookup = null;
                    busy(false);
                });
            }

            options.on('change', checkStatus);
            if (options.length) {
                if (recordSubmit.length) {
                    trackRecordChanges(recordForm, config.recordModel);
                    recordSubmit.filter('input').val(config.messages.saveChanges);
                    recordSubmit.filter('button').text(config.messages.saveChanges);
                }
                checkStatus();
            }

            button.on('click', function () {
                if (button.prop('disabled')) return;
                const decision = options.filter(':checked').val();
                if (options.length && decision === undefined) return;
                if (options.length && recordSubmit.length && hasRecordChanges(recordForm, config.recordModel)) {
                    error.text(config.messages.saveBeforeResponse);
                    recordSubmit.first().trigger('focus');
                    return;
                }
                if ((decision === '1' || decision === '3') && !statusReady) {
                    checkStatus();
                    return;
                }

                const response = byId(row.id + 'ResponseTxt').val();
                if (!response) {
                    window.alert(config.messages.response);
                    return;
                }
                if (decision === '1' && nextApproverRequired && !(approvers.val() || []).length) {
                    window.alert(config.messages.approvers);
                    return;
                }
                if (decision === '3' && !window.confirm(config.messages.returnStep)) return;

                error.empty();
                busy(true);
                const data = {
                    id: row.commentId,
                    response: response,
                    approval_id: row.approvalId,
                    approval_status: decision,
                    approval_step_id: config.stepId
                };
                if (decision === '1' && nextApproverRequired) {
                    data.next_approver_ids = approvers.val();
                } else if (decision !== '1' && decision !== '3' && !replyRecipient.prop('disabled')) {
                    data.to = replyRecipient.val();
                }
                function sendResponse(token) {
                    if (token) data.submit_auth_token = token;
                    const enabledOptions = options.filter(':enabled').prop('disabled', true);
                    $.ajax({
                        url: config.baseUrl + 'add_response',
                        type: 'POST',
                        dataType: 'html',
                        data: data
                    }).done(function (data, status, xhr) {
                        const reply = responseMessage(data);
                        if (!reply.length) {
                            showError(xhr, config.messages.submitError);
                            return;
                        }
                        const savedStepId = reply.attr('data-saved-approval-step-id');
                        clearPreview();
                        if (savedStepId !== undefined) {
                            steps.removeClass('active').removeAttr('aria-current');
                            stepWithId(savedStepId).addClass('active').attr('aria-current', 'step');
                        }
                        button.remove();
                        recordSubmit.show();
                        byId(row.id + '_td_to_update').empty().append(reply);
                        if (recordForm.length && savedStepId !== undefined && savedStepId !== config.stepId) {
                            window.setTimeout(function () { window.location.reload(); }, 800);
                        } else if (decision === '3' && savedStepId) {
                            window.setTimeout(function () { window.location.replace(window.location.href); }, 800);
                        }
                    }).fail(function (xhr) {
                        const returnError = decision === '3' && xhr.status === 409;
                        if (returnError) {
                            statusReady = false;
                            clearPreview();
                        }
                        const message = returnError || xhr.status === 412 ? responseMessage(xhr.responseText).text() : null;
                        showError(xhr, message || config.messages.submitError);
                    }).always(function () {
                        enabledOptions.prop('disabled', false);
                        busy(false);
                    });
                }

                if (config.submitAuthConfigId) {
                    const authConfig = window.document.getElementById(config.submitAuthConfigId);
                    if (!authConfig || !window.PulseSubmitAuth) {
                        busy(false);
                        error.text(config.messages.submitError);
                        return;
                    }
                    window.PulseSubmitAuth.request(JSON.parse(authConfig.textContent)).then(function (token) {
                        if (token) sendResponse(token);
                        else busy(false);
                    }, function () {
                        busy(false);
                        error.text(config.messages.submitError);
                    });
                } else {
                    sendResponse();
                }
            });
        });
    };
}(window, window.jQuery));
