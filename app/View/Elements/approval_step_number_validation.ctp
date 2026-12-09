<script>
    (function () {
        var duplicateMessage = <?php echo json_encode(__('Step numbers must be unique.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        function checkStepNumbers(form) {
            var fields = form.querySelectorAll('.approval-step-number');
            var used = new Set();
            for (var field of fields) {
                if (field.disabled || field.value.trim() === '') {
                    continue;
                }
                var number = Number(field.value);
                if (used.has(number)) {
                    window.alert(duplicateMessage);
                    field.focus();
                    return false;
                }
                used.add(number);
            }
            return true;
        }

        document.addEventListener('submit', function (event) {
            if (event.target.hasAttribute('data-approval-step-form') && !checkStepNumbers(event.target)) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        }, true);

        jQuery(function ($) {
            var $form = $('form[data-approval-step-form]');
            $form.find('#submit-indicator').hide();
            $form.validate({
                submitHandler: function (form) {
                    if (!checkStepNumbers(form)) {
                        return;
                    }
                    $(form).find('#submit_id').prop('disabled', true);
                    $(form).find('#submit-indicator').show();
                    form.submit();
                }
            });
        });
    }());
</script>
