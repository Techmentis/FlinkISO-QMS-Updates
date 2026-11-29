<?php 
$response =  $this->requestAction(array('action'=>'curl','post','custom_forms','elements','data'=>json_encode(array(
  $existingFields,
  $fieldDetails,
  array('has_type_ii_forms'=>!empty($hasTypeIIForms), 'departments'=>isset($departments) ? $departments : array()),
  isset($designations) ? $designations : array()
))));
$result = is_string($response) ? json_decode($response, true) : null;
if (empty($response) || is_array($result)) {
  echo $this->element('form_builder_load_error', array('result' => $result));
} else {
  echo $response;
}
?>
