<?php
App::uses('CustomFieldDateDefault', 'Lib');

$table = $customTable['CustomTable'] ?? array();
if (empty($table['fields']) || empty($table['table_name'])) return;

// Recreated child tables can retain the original document table type.
$isChildRow = isset($i) && ((int)($table['table_type'] ?? 0) === 2
    || strpos($table['table_name'], 'chd_') === 0);
$actions = $isChildRow ? array('add', 'add_fields', 'edit') : array('add', 'edit');
if (!in_array($this->action, $actions, true)) return;
$isNewRow = $this->action === 'add' || $this->action === 'add_fields';

$fields = json_decode($table['fields'], true);
if (!is_array($fields)) return;

$model = Inflector::classify($table['table_name']);
$fieldPrefix = $model . ($isChildRow ? (int)$i : '');
$dateDefaults = array();
foreach ($fields as $field) {
    $source = $field['default_date_from'] ?? '';
    if (!in_array((int)($field['field_type'] ?? 0), array(5, 6), true)
        || empty($field['field_name']) || $source === '' || (string)$source === '-1') continue;

    if ($source === 'Today') {
        if ($isNewRow) {
            $dateDefaults[] = array(
                'fieldId' => $fieldPrefix.Inflector::camelize($field['field_name']),
                'value' => CustomFieldDateDefault::calculate(date('Y-m-d'), $field),
            );
        }
        continue;
    }

    $dateDefaults[] = array(
        'fieldId' => $fieldPrefix.Inflector::camelize($field['field_name']),
        'sourceId' => $fieldPrefix.Inflector::camelize($source),
        'initialise' => $isChildRow && $isNewRow,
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
        function updateDate(onlyIfEmpty) {
            if (!source.value || target.disabled || target.readOnly) return;
            var sourceValue = source.value;
            $.post(endpoint, {fromDate: sourceValue, linkedTos: rule.offset}, function (value) {
                if (source.value === sourceValue && !target.disabled && !target.readOnly
                    && (!onlyIfEmpty || !target.value)) target.value = value;
            }, 'text');
        }
        $(source).on('change', function () { updateDate(false); });
        if (rule.initialise && !target.value) updateDate(true);
    });
}(jQuery));
</script>
