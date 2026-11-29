<?php
$subscriptionRequired = isset($result['error_type']) && $result['error_type'] === 'subscription_required';
$legacyExpiration = !empty($result['error']) && !empty($result['end_date']);
if ($subscriptionRequired || $legacyExpiration) {
    echo $this->element('form_builder_pricing');
} else {
    $apiMessage = isset($result['message']) && is_string($result['message']) ? $result['message'] : '';
    ?>
    <div class="alert alert-danger" role="alert">
        <strong><?php echo h(__('The form builder could not load.')); ?></strong>
        <?php echo h($apiMessage !== '' ? $apiMessage : __('The configured FlinkISO API did not return a form builder. Reload this page to retry.')); ?>
    </div>
    <?php
}
?>
<script>
    $(function () {
        $('#submit_id').prop('disabled', true).hide();
    });
</script>
