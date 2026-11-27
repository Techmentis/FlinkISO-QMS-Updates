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
        var form = window.document.getElementById(config.model + 'EditForm');
        if (!form || form.querySelector('.approval-step-required-error')) return;

        var notice = window.document.createElement('div');
        notice.className = 'alert alert-danger approval-step-required-error';
        notice.setAttribute('role', 'alert');
        notice.tabIndex = -1;
        notice.hidden = true;
        form.insertBefore(notice, form.firstChild);

        var fieldNames = Object.keys(config.fields);
        var prefix = 'data[' + config.model + '][';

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

        function check(event) {
            var controls = controlsByField();
            var labels = new Set();
            fieldNames.forEach(function (name) {
                if (controls[name] && !controls[name].some(hasValue)) labels.add(config.fields[name]);
            });

            notice.hidden = labels.size === 0;
            if (notice.hidden) return;
            notice.textContent = config.message + ' ' + Array.from(labels).join(', ');
            if (event) {
                event.preventDefault();
                event.stopImmediatePropagation();
                notice.focus();
            }
        }

        form.addEventListener('click', function (event) {
            var button = event.target.closest('button, input[type="submit"], input[type="image"]');
            if (button && button.form === form && (button.type === 'submit' || button.type === 'image')) check(event);
        }, true);
        form.addEventListener('submit', check, true);
        if (window.jQuery) window.jQuery(form).on('submit.approvalStepRequired', check);
        ['input', 'change'].forEach(function (type) {
            form.addEventListener(type, function () {
                if (!notice.hidden) check();
            });
        });
    };
}(window));
