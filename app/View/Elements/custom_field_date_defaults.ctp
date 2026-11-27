<?php
App::uses('CustomFieldDateDefault', 'Lib');

if (!in_array($this->action, array('add', 'edit'), true)
    || empty($customTable['CustomTable']['fields']) || empty($customTable['CustomTable']['table_name'])) return;

$fields = json_decode($customTable['CustomTable']['fields'], true);
if (!is_array($fields)) return;

$model = Inflector::classify($customTable['CustomTable']['table_name']);
$dateDefaults = array();
foreach ($fields as $field) {
    $source = $field['default_date_from'] ?? '';
    if (!in_array((int)($field['field_type'] ?? 0), array(5, 6), true)
        || empty($field['field_name']) || $source === '' || (string)$source === '-1') continue;

    if ($source === 'Today') {
        if ($this->action === 'add') {
            $dateDefaults[] = array(
                'fieldId' => $model.Inflector::classify($field['field_name']),
                'value' => CustomFieldDateDefault::calculate(date('Y-m-d'), $field),
            );
        }
        continue;
    }

    $dateDefaults[] = array(
        'fieldId' => $model.Inflector::classify($field['field_name']),
        'sourceId' => $model.Inflector::classify($source),
        'offset' => array_intersect_key($field, array_flip(array('field_type', 'default_date_number', 'default_date_type'))),
    );
}
if (!$dateDefaults) return;

$endpoint = Router::url(array('controller' => $this->request->controller, 'action' => 'add_date_new'));
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<script>
(function ($) {
    var endpoint = <?php echo json_encode($endpoint, $jsonFlags); ?>;
    <?php echo json_encode($dateDefaults, $jsonFlags); ?>.forEach(function (rule) {
        var target = document.getElementById(rule.fieldId);
        if (!target) return;
        if (!rule.sourceId) {
            if (!target.value && !target.disabled && !target.readOnly) target.value = rule.value;
            return;
        }

        var source = document.getElementById(rule.sourceId);
        if (!source || source.form !== target.form) return;
        $(source).on('change', function () {
            if (!source.value || target.disabled || target.readOnly) return;
            var sourceValue = source.value;
            $.post(endpoint, {fromDate: sourceValue, linkedTos: rule.offset}, function (value) {
                if (source.value === sourceValue && !target.disabled && !target.readOnly) target.value = value;
            }, 'text');
        });
    });
}(jQuery));
</script>
