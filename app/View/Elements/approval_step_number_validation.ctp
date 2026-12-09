<script>
    jQuery(function ($) {
        var duplicateMessage = <?php echo json_encode(__('Step numbers must be unique.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        $.validator.addMethod('uniqueApprovalStepNumber', function (value, element) {
            if (this.optional(element)) {
                return true;
            }

            return !$(element.form).find('.approval-step-number').not(element).filter(function () {
                return this.value.trim() !== '' && Number(this.value) === Number(value);
            }).length;
        }, duplicateMessage);

        $.validator.addClassRules('approval-step-number', {uniqueApprovalStepNumber: true});

        var $form = $('#ApprovalProcessAddForm, #ApprovalProcessEditForm');
        $form.find('#submit-indicator').hide();
        $form.validate({
            invalidHandler: function (event, validator) {
                var duplicate = validator.errorList.some(function (error) {
                    return error.message === duplicateMessage;
                });
                if (duplicate) {
                    window.alert(duplicateMessage);
                }
            },
            submitHandler: function (form) {
                $(form).find('#submit_id').prop('disabled', true);
                $(form).find('#submit-indicator').show();
                form.submit();
            }
        });
    });
</script>
