<?php 
$builderChildTables = array();
foreach ((array)$childTables as $childTable) {
  if (empty($childTable['CustomTable']['id'])) continue;
  $childTable['CustomTable']['edit_url'] = Router::url(array(
    'controller' => 'custom_tables',
    'action' => 'unlock',
    $childTable['CustomTable']['id'],
    'next_action' => 'recreate_child'
  ), true);
  $builderChildTables[] = $childTable;
}
$recreatePayload = json_encode(array(
    $existingFields,
    $fieldDetails,
    $builderChildTables,
    $thisTable,
    $linkedTosWithDisplay,
    $hasMany,
    array('has_type_ii_forms' => !empty($hasTypeIIForms), 'departments'=>isset($departments) ? $departments : array()),
    isset($approvalSteps) ? $approvalSteps : array(),
    isset($designations) ? $designations : array()
  ));
$response = $this->requestAction(
  array('action'=>'curl','post','custom_forms','recreate'),
  array('data'=>array(
    'payload'=>$recreatePayload,
    'linkedTosWithDisplay'=>json_encode($linkedTosWithDisplay)
  ))
);
$result = is_string($response) ? json_decode($response, true) : null;
$hasBuilder = is_string($response) && strpos($response, 'id="fieldSettingsPanelBody"') !== false;
if (!$hasBuilder) {
  echo $this->element('form_builder_load_error', array('result' => $result));
} else {
  echo $response; ?>
  <script type="text/javascript">
    $("#loadbelongstos").load("<?php echo Router::url('/', true); ?>custom_tables/loadbelongstos/<?php echo $customTable['CustomTable']['id'];?>");
  </script>
<?php }?>
