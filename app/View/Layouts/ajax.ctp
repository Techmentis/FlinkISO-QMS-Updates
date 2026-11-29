<?php
/**
 * CakePHP(tm) : Rapid Development Framework (http://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (http://cakefoundation.org)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright (c) Cake Software Foundation, Inc. (http://cakefoundation.org)
 * @link          http://cakephp.org CakePHP(tm) Project
 * @package       app.View.Layouts
 * @since         CakePHP(tm) v 0.10.0.1076
 * @license       http://www.opensource.org/licenses/mit-license.php MIT License
 */
?>
<?php echo $this->fetch('content'); ?>
<?php if (!empty($approvalStepRequiredFields)) echo $this->element('approval_step_required_fields'); ?>
<?php
if (!empty($recordSubmitAuth['submit_auth_required'])) {
    $formId = $this->request->action === 'view' ? 'ApprovalViewForm' :
        Inflector::classify($this->request->controller) . ucfirst($this->request->action) . 'Form';
    echo $this->element('form_submit_auth', array('tableId' => $recordSubmitAuth['id'], 'purpose' => 'record',
        'formIds' => array($formId)));
}
?>
<?php
	if($customTable){
		if($this->action == 'add'){
			echo "<script type=\"text/javascript\">";
			echo $customTable['CustomTable']['add_form_script'];
			echo "</script>";			
		}

		if($this->action == 'edit'){
			echo "<script type=\"text/javascript\">";
			echo $customTable['CustomTable']['edit_form_script'];
			echo "</script>";			
		}
		
	}
?>
<script>
	function donothing(){

	}
</script>
<?php if (!empty($customTable)) echo $this->element('custom_field_date_defaults'); ?>
