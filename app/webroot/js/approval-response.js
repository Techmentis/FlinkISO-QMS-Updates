(function (window, $) {
    'use strict';

    if (window.bindApprovalResponses) return;

    const pendingForms = new WeakMap();

    window.blockApprovalFormSubmissions = function (forms) {
        forms.each(function () {
            const form = this;
            const pending = pendingForms.get(form);
            if (pending) {
                pending.count++;
                return;
            }

            const buttons = Array.from(form.elements).filter(function (control) {
                return (control.type === 'submit' || control.type === 'image') && !control.disabled;
            });
            buttons.forEach(function (control) { control.disabled = true; });

            function preventSubmit(event) {
                if (event.target !== form) return;
                event.preventDefault();
                event.stopImmediatePropagation();
            }

            form.addEventListener('submit', preventSubmit, true);
            $(form).on('submit.approvalResponse', preventSubmit);
            pendingForms.set(form, {count: 1, buttons: buttons, preventSubmit: preventSubmit});
        });

        return function () {
            forms.each(function () {
                const pending = pendingForms.get(this);
                if (--pending.count !== 0) return;
                this.removeEventListener('submit', pending.preventSubmit, true);
                $(this).off('submit.approvalResponse', pending.preventSubmit);
                pending.buttons.forEach(function (control) { control.disabled = false; });
                pendingForms.delete(this);
            });
        };
    };

    window.bindApprovalResponses = function (config) {
        const panel = $(window.document.getElementById(config.panelId));
        if (!panel.length) return;

        // The approval controls can be rendered inside one or more record forms.
        // Explicitly give them no form owner so they are only sent by the reply request.
        const detachedControls = '[data-approval-response-control]';
        panel.find('input, select, textarea, button').attr({'form': '', 'data-approval-response-control': ''});

        // Legacy jQuery Validate searches descendants even if they have no form owner.
        // Preserve the record validator's existing exclusions while skipping reply controls.
        panel.parents('form').each(function () {
            const validator = $.data(this, 'validator');
            if (!validator || validator.approvalResponseControlsIgnored) return;
            const recordForm = this;
            const previousIgnore = validator.settings.ignore;
            validator.settings.ignore = function (index, element) {
                if (element.form !== recordForm) return true;
                return typeof previousIgnore === 'function'
                    ? previousIgnore.call(this, index, element)
                    : !!previousIgnore && $(element).is(previousIgnore);
            };
            validator.approvalResponseControlsIgnored = true;
        });

        // The legacy validator also listens for field events on the enclosing form.
        panel.off('.approvalResponseValidation').on(
            'focusin.approvalResponseValidation focusout.approvalResponseValidation ' +
            'keyup.approvalResponseValidation click.approvalResponseValidation',
            detachedControls, function (event) {
                event.stopPropagation();
            }
        );

        function byId(id) {
            return panel.find('[id="' + id + '"]');
        }

        config.buttons.forEach(function (row) {
            const button = byId(row.id + row.buttonSuffix);
            const error = byId(row.id + '_response_error');
            const spinner = byId(row.id + '_fa');
            const options = panel.find('[name="data[ApprovalComment][' + row.id + '][approval_status]"]');
            const approvers = byId(row.id + 'NextApproverId');
            const replyRecipient = byId(row.id + 'UserTo');
            const picker = byId(row.id + 'NextApproverWrap');
            const recordForm = $(window.document.getElementById(config.recordModel + 'EditForm'));
            const recordForms = button.parents('form').add(recordForm);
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
                stepWithId(id).not('[data-approval-progress-step]').attr('data-step-preview-for', row.id).addClass('list-group-item-warning')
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
                    recordSubmit.filter('input').val(config.messages.saveChanges);
                    recordSubmit.filter('button').text(config.messages.saveChanges);
                }
                checkStatus();
            }

            button.off('click.approvalResponse').on('click.approvalResponse', function (event) {
                event.preventDefault();
                event.stopPropagation();
                if (button.prop('disabled')) return;
                const decision = options.filter(':checked').val();
                if (options.length && decision === undefined) return;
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
                const allowRecordSubmissions = window.blockApprovalFormSubmissions(recordForms);
                function finishResponse() {
                    allowRecordSubmissions();
                    busy(false);
                }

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
                        const progress = steps.filter('[data-approval-progress-step]');
                        const previous = progress.filter('[aria-current="step"]');
                        const target = stepWithId(savedStepId);
                        const current = target.filter('[data-approval-progress-step]');
                        if (previous.length && previous[0] !== current[0]) {
                            if (decision === '1') previous.addClass('is-complete');
                            if (current.length) current.nextAll().addBack().removeClass('is-complete');
                        }
                        const sender = decision === '3' ? config.approvalSender : reply.attr('data-saved-approval-step-sender');
                        if (sender) current.find('[data-approval-progress-sender]').text(sender);
                        steps.removeClass('active').removeAttr('aria-current');
                        target.addClass('active').attr('aria-current', 'step');
                    }
                    button.remove();
                    byId(row.id + '_td_to_update').empty().append(reply);
                    recordSubmit.show();
                }).fail(function (xhr) {
                    const stepConflict = (decision === '1' || decision === '3') && xhr.status === 409;
                    if (stepConflict) {
                        statusReady = false;
                        clearPreview();
                    }
                    const message = xhr.status === 409
                        ? responseMessage(xhr.responseText).text() : null;
                    showError(xhr, message || config.messages.submitError);
                }).always(function () {
                    enabledOptions.prop('disabled', false);
                    finishResponse();
                });
            });
        });
    };
}(window, window.jQuery));
