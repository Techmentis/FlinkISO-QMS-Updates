<?php echo $this->Html->script('approval-step-required.js?v=' . filemtime(WWW_ROOT . 'js/approval-step-required.js'), array('plugin' => false)); ?>
<script>
window.bindApprovalStepRequiredFields(<?php echo json_encode(array(
    'model' => Inflector::classify($this->request->controller),
    'action' => $this->request->action,
    'fields' => $approvalStepRequiredFields,
), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
</script>
