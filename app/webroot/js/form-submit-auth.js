(function (window, $) {
    'use strict';

    if (window.PulseSubmitAuth) return;

    function request(config) {
        return new Promise(function (resolve) {
            var messages = config.messages;
            var signingRecord = config.purpose === 'record';
            var signingToken = null;
            var dialog = $('<dialog class="panel panel-default submit-auth-dialog">')
                .attr('aria-label', messages.title).appendTo('body')[0];
            var form = $('<div class="panel-body">').appendTo(dialog);
            $('<h4>').text(messages.title).appendTo(form);
            var label = $('<label>').text(messages.password).appendTo(form);
            var password = $('<input type="password" required autocomplete="current-password" class="form-control">').appendTo(label);
            var signaturePreview = signingRecord ? $('<div>').hide().appendTo(form) : null;
            var error = $('<p class="text-danger" role="alert">').appendTo(form);
            var cancel = $('<button type="button" class="btn btn-default">').text(messages.cancel).appendTo(form);
            var submit = $('<button type="button" class="btn btn-primary">').text(messages.continue).appendTo(form);
            var previousFocus = window.document.activeElement;
            var busy = false;

            function close(token) {
                password.val('');
                dialog.close();
                dialog.remove();
                if (previousFocus && previousFocus.isConnected) previousFocus.focus();
                resolve(token);
            }
            function cancelDialog(event) {
                event.preventDefault();
                if (!busy) close(null);
            }

            $(dialog).on('cancel', cancelDialog);
            cancel.on('click', cancelDialog);
            submit.on('click', verifyPassword);
            password.on('keydown', function (event) {
                if (event.key === 'Enter') verifyPassword(event);
            });

            function verifyPassword(event) {
                event.preventDefault();
                event.stopPropagation();
                if (busy) return;
                if (signingToken) {
                    close(signingToken);
                    return;
                }
                if (!password.val()) return;
                busy = true;
                submit.add(cancel).prop('disabled', true);
                error.empty();

                var payload = {table_id: config.tableId, purpose: config.purpose, password: password.val()};
                password.val('');
                var verification = $.ajax({
                    url: config.url, type: 'POST', dataType: 'json', data: payload, timeout: 20000
                });
                delete payload.password;
                verification.done(function (result) {
                    if (!result || typeof result.token !== 'string' || !/^[a-f0-9]{64}$/.test(result.token)
                        || (signingRecord && typeof result.signature !== 'string')) {
                        error.text(messages.failed);
                        return;
                    }
                    if (!signingRecord) {
                        close(result.token);
                        return;
                    }
                    signingToken = result.token;
                    label.hide();
                    signaturePreview.html(result.signature).show();
                    submit.text(messages.signAndSave);
                }).fail(function (xhr) {
                    error.text(xhr.responseJSON && xhr.responseJSON.message || messages.failed);
                }).always(function () {
                    busy = false;
                    submit.add(cancel).prop('disabled', false);
                    if (dialog.isConnected) (signingToken ? submit : password).trigger('focus');
                });
            }

            dialog.showModal();
            password.trigger('focus');
        });
    }

    function trackGeneratedSubmit(form) {
        var submissions = Array.from(form.elements).filter(function (control) {
            return control.id.indexOf('submit_id_') === 0;
        }).map(function (button) {
            return {
                button: button,
                indicator: window.document.getElementById(button.id.replace('submit_id_', 'submit-indicator_')),
                disabled: button.disabled
            };
        });
        if (!submissions.length) return function () {};

        var model = form.id.replace(/(?:Add|Edit|View)Form$/, '');
        var publish = window.document.getElementById('Approval' + model + 'Publish');
        if (publish && publish.form !== form) publish = null;
        var publishDisabled = publish && publish.disabled;

        function isSaving(submission) {
            return submission.button.disabled && submission.indicator &&
                window.getComputedStyle(submission.indicator).display !== 'none';
        }

        // The generated submit handler disables these controls and shows the indicator.
        // Retain their idle state even if that handler runs before the password prompt.
        function rememberIdleState() {
            if (submissions.some(isSaving)) return;
            submissions.forEach(function (submission) { submission.disabled = submission.button.disabled; });
            if (publish) publishDisabled = publish.disabled;
        }

        if (window.MutationObserver) {
            var observer = new window.MutationObserver(rememberIdleState);
            submissions.forEach(function (submission) {
                observer.observe(submission.button, {attributeFilter: ['disabled']});
                if (submission.indicator) observer.observe(submission.indicator, {attributeFilter: ['style']});
            });
            if (publish) observer.observe(publish, {attributeFilter: ['disabled']});
        }

        return function () {
            var saving = submissions.filter(isSaving);
            if (!saving.length) return;
            saving.forEach(function (submission) {
                submission.indicator.style.display = 'none';
                submission.button.disabled = submission.disabled;
            });
            if (publish) publish.disabled = publishDisabled;
            var enabled = saving.find(function (submission) { return !submission.button.disabled; });
            if (enabled && enabled.button.isConnected) enabled.button.focus();
        };
    }

    function requiresConfirmation(form, childModels) {
        if (!childModels || !Object.keys(childModels).length) return true;
        return Array.from(new FormData(form)).some(function (entry) {
            var field = /^data\[([^\]]+)\]\[\d+\]\[([^\]]+)\]/.exec(entry[0]);
            return field && Object.prototype.hasOwnProperty.call(childModels, field[1]) &&
                childModels[field[1]].indexOf(field[2]) !== -1 &&
                (typeof entry[1] === 'string' ? entry[1] !== '' : !!entry[1].name);
        });
    }

    function bindForm(form, config) {
        if (!form || form.hasAttribute('data-submit-auth-bound')) return;
        form.setAttribute('data-submit-auth-bound', '');
        var pending = false;
        var authorized = false;
        var restoreGeneratedSubmit = trackGeneratedSubmit(form);

        function authorize(event, replay) {
            if (authorized || !requiresConfirmation(form, config.childModels)) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            if (pending) return;

            var $form = $(form);
            if ((typeof $form.valid === 'function' && !$form.valid())
                || (typeof form.reportValidity === 'function' && !form.reportValidity())) {
                restoreGeneratedSubmit();
                return;
            }
            pending = true;
            function cancelSubmission() {
                pending = false;
                restoreGeneratedSubmit();
            }
            request(config).then(function (token) {
                if (!token) {
                    cancelSubmission();
                    return;
                }
                pending = false;
                if (!form.isConnected) return;
                var input = $('<input type="hidden" name="submit_auth_token">').val(token).appendTo(form);
                authorized = true;
                try {
                    replay();
                } finally {
                    authorized = false;
                    input.remove();
                }
            }, cancelSubmission);
        }

        form.addEventListener('click', function (event) {
            var button = event.target.closest('button, input[type="submit"], input[type="image"]');
            if (button && button.form === form && (button.type === 'submit' || button.type === 'image')) {
                authorize(event, function () { button.click(); });
            }
        }, true);
        form.addEventListener('submit', function (event) {
            authorize(event, function () { form.requestSubmit(event.submitter || undefined); });
        }, true);
        $(form).on('submit.submitAuth', function (event) {
            if (!event.originalEvent) authorize(event, function () { $(form).trigger('submit'); });
        });
    }

    window.PulseSubmitAuth = {
        request: request,
        bindForms: function (ids, config) {
            ids.forEach(function (id) { bindForm(window.document.getElementById(id), config); });
        }
    };
}(window, window.jQuery));
