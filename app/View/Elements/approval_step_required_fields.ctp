<?php echo $this->Html->script('approval-step-required'); ?>
<script>
window.bindApprovalStepRequiredFields(<?php echo json_encode(array(
    'model' => Inflector::classify($this->request->controller),
    'fields' => $approvalStepRequiredFields,
    'message' => __('Complete the required fields for this approval step.'),
), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
</script>
