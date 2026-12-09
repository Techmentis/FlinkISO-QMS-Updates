<script>
    jQuery(function ($) {
        $.validator.addMethod('uniqueApprovalStepNumber', function (value, element) {
            if (this.optional(element)) {
                return true;
            }

            return !$(element.form).find('.approval-step-number').not(element).filter(function () {
                return this.value.trim() !== '' && Number(this.value) === Number(value);
            }).length;
        }, <?php echo json_encode(__('Step numbers must be unique.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);

        $.validator.addClassRules('approval-step-number', {uniqueApprovalStepNumber: true});
    });
</script>
