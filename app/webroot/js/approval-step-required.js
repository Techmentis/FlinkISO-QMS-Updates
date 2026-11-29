(function (window) {
    'use strict';

    function enabledControl(control) {
        return control.type !== 'hidden' && !control.matches(':disabled') && !control.readOnly &&
            !control.closest('[data-tab-hidden="1"], [data-tab-readonly="1"], [hidden], .hide');
    }

    function hasValue(control) {
        switch (control.type) {
            case 'radio':
            case 'checkbox':
                return control.checked;
            case 'file':
                return control.files.length > 0;
            case 'select-one':
            case 'select-multiple':
                return Array.from(control.selectedOptions).some(function (option) {
                    return !option.disabled && option.value.trim() !== '' && option.value !== '-1';
                });
            default:
                return control.value.trim() !== '';
        }
    }

    window.bindApprovalStepRequiredFields = function (config) {
        var formAction = config.action === 'add' ? 'Add' : 'Edit';
        var form = window.document.getElementById(config.model + formAction + 'Form');
        if (!form || form.hasAttribute('data-approval-step-validation')) return;
        form.setAttribute('data-approval-step-validation', '');

        var fieldNames = Object.keys(config.fields);
        var prefix = 'data[' + config.model + '][';
        var addedRequired = new Set();
        var requiredWrappers = new Map();
        var errorControls = new Set();
        var addedErrors = new Set();

        function controlsByField() {
            var controls = Object.create(null);
            Array.from(form.elements).forEach(function (control) {
                if (control.name.indexOf(prefix) !== 0 || !enabledControl(control)) return;
                var name = control.name.slice(prefix.length).split(']')[0];
                if (!Object.prototype.hasOwnProperty.call(config.fields, name)) return;
                if (!controls[name]) controls[name] = [];
                controls[name].push(control);
            });
            return controls;
        }

        function syncRequiredIndicators() {
            var controls = controlsByField();
            var activeControls = new Set();
            var activeWrappers = new Set();
            fieldNames.forEach(function (name) {
                var group = controls[name];
                if (!group) return;
                // Grouped choices and repeated inputs are validated together.
                var control = group[0];
                if (group.length === 1 && typeof control.required === 'boolean') {
                    activeControls.add(control);
                    if (!control.required) {
                        control.setAttribute('required', 'required');
                        addedRequired.add(control);
                    }
                }
                group.forEach(function (input) {
                    var wrapper = input.closest('.input, .form-group') || input.parentElement;
                    activeWrappers.add(wrapper);
                    if (!requiredWrappers.has(wrapper)) {
                        requiredWrappers.set(wrapper, wrapper.classList.contains('required'));
                        wrapper.classList.add('required', 'approval-step-required');
                    }
                });
            });
            addedRequired.forEach(function (control) {
                if (activeControls.has(control)) return;
                control.required = false;
                addedRequired.delete(control);
            });
            requiredWrappers.forEach(function (wasRequired, wrapper) {
                if (activeWrappers.has(wrapper)) return;
                wrapper.classList.remove('approval-step-required');
                if (!wasRequired) wrapper.classList.remove('required');
                requiredWrappers.delete(wrapper);
            });
        }

        function chosenContainer(control) {
            var next = control.nextElementSibling;
            return next && next.classList.contains('chosen-container') ? next : null;
        }

        function check(event) {
            var controls = controlsByField();
            var errors = new Set();
            var firstInvalidControl;
            fieldNames.forEach(function (name) {
                var group = controls[name];
                if (!group || group.some(hasValue)) return;
                group.forEach(function (control) {
                    if (!event && !errorControls.has(control)) return;
                    errors.add(control);
                    var chosen = chosenContainer(control);
                    if (chosen) errors.add(chosen);
                    if (!firstInvalidControl) firstInvalidControl = control;
                });
            });

            addedErrors.forEach(function (element) {
                if (errors.has(element)) return;
                element.classList.remove('error');
                addedErrors.delete(element);
            });
            errors.forEach(function (element) {
                if (element.classList.contains('error')) return;
                element.classList.add('error');
                addedErrors.add(element);
            });
            errorControls = errors;

            if (event && errors.size) {
                event.preventDefault();
                event.stopImmediatePropagation();
                if (chosenContainer(firstInvalidControl) && window.jQuery) {
                    window.jQuery(firstInvalidControl).trigger('chosen:activate');
                } else {
                    firstInvalidControl.focus();
                }
            }
        }

        form.addEventListener('click', function (event) {
            var button = event.target.closest('button, input[type="submit"], input[type="image"]');
            if (button && button.form === form && (button.type === 'submit' || button.type === 'image')) check(event);
        }, true);
        form.addEventListener('submit', check, true);
        form.addEventListener('invalid', function (event) {
            if (addedRequired.has(event.target) && event.target.validity.valueMissing) check(event);
        }, true);
        function refreshErrors() {
            if (errorControls.size) check();
        }
        if (window.jQuery) {
            // Chosen reports selections through jQuery's change event.
            window.jQuery(form).on('submit.approvalStepRequired', check).on('change.approvalStepRequired', refreshErrors);
        } else {
            form.addEventListener('change', refreshErrors);
        }
        form.addEventListener('input', refreshErrors);

        syncRequiredIndicators();
        if (window.MutationObserver) {
            new window.MutationObserver(function () {
                syncRequiredIndicators();
                refreshErrors();
            }).observe(form, {
                subtree: true,
                attributes: true,
                attributeFilter: ['disabled', 'readonly', 'hidden', 'class', 'data-tab-hidden', 'data-tab-readonly']
            });
        }
    };
}(window));
