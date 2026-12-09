<?php
echo $this->Html->script('form-submit-auth.js?v=' . filemtime(WWW_ROOT . 'js/form-submit-auth.js'),
    array('plugin' => false));
$formSubmitAuthConfig = array(
    'url' => Router::url(array('controller' => 'users', 'action' => 'authorize_form_submission')),
    'tableId' => $tableId,
    'purpose' => $purpose,
    'childModels' => $childModels ?? array(),
    'messages' => array(
        'title' => $purpose === 'record' ? __('Sign to save this record') : __('Confirm your password'),
        'password' => __('Login password'),
        'cancel' => __('Cancel'),
        'continue' => $purpose === 'record' ? __('Fetch signature') : __('Continue'),
        'signAndSave' => __('Sign and save'),
        'failed' => __('Could not verify your password. Check your session and try again.'),
    )
);
?>
<?php if (!empty($formIds)) { ?>
<script>
window.PulseSubmitAuth.bindForms(
    <?php echo json_encode($formIds, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    <?php echo json_encode($formSubmitAuthConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
);
</script>
<?php } else { ?>
<script type="application/json" id="<?php echo h($configId); ?>"><?php
echo json_encode($formSubmitAuthConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?></script>
<?php } ?>
