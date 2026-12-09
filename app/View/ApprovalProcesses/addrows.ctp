<tr class="colrows thiscol<?php echo $i?>">
	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.process_step',array('class'=>'form-control approval-step-number','label'=>false,'default'=>$i,'required'=>$required)) ?></td>
	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.title',array('class'=>'form-control','label'=>false,'default'=>'Step-'.$i,'required'=>$required)) ?></td>
	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.comments',array('rows'=>2, 'class'=>'form-control','label'=>false,'required'=>$required)) ?></td>
	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.who_can_approve', array('type'=>'select', 'label'=>false, 'class'=>'form-control', 'options'=>array('creator'=>__('Creator'), 'respondent'=>__('Respondent / Approvers'), 'any'=>__('Any')), 'value'=>'respondent')); ?></td>

	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_reviwers',array('checkbox'=>'checkbox','label'=>false, 'checked'=>true, 
	'onchange'=>'udpatecheck('.$i.',"reviewer",this);')) ?></td>										
	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_approvers',array('checkbox'=>'checkbox','label'=>false,
	'onchange'=>'udpatecheck('.$i.',"publisher",this);')) ?></td>
	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_department_hod',array('checkbox'=>'form-control','label'=>false,
	'onchange'=>'udpatecheck('.$i.',"hods",this);')) ?></td>										
	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_admins',array('checkbox'=>'checkbox','label'=>false,
	'onchange'=>'udpatecheck('.$i.',"admins",this);')) ?></td>

	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_designation',array('name'=>'data[ApprovalStep][steps]['.$i.'][send_to_designation][]', 'class'=>'form-control', 'multiple'=>true, 'options'=>$PublishedDesignationList,  'label'=>false,
	'onchange'=>'udpatecheck('.$i.',"designation",this);')) ?></td>										
	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_users[]',array('name'=>'data[ApprovalStep][steps]['.$i.'][send_to_users][]', 'class'=>'form-control', 'multiple', 'options'=>$PublishedUserList, 'label'=>false,'onchange'=>'udpatecheck('.$i.',"users",this);')) ?></td>	

	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_publishers',array('checkbox'=>'checkbox','label'=>false,
	'onchange'=>'udpatecheck('.$i.',"publisher",this);')) ?></td>			

	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.approval_mode',array('class'=>'','type'=>'radio', 'legend'=>false, 'options'=>array(0=>__('View Only'),1=>__('Edit')),'default'=>1)) ?></td>
	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.approval_type',array('class'=>'','type'=>'radio', 'legend'=>false, 'options'=>array(0=>__('All'),1=>__('Any')),'default'=>1));?></td>

	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.ignore_department',array('class'=>'','type'=>'radio', 'legend'=>false, 'options'=>array(0=>__('Yes'),1=>__('No')),'default'=>1));?></td>
	<td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.ignore_branch',array('class'=>'','type'=>'radio', 'legend'=>false, 'options'=>array(0=>__('Yes'),1=>__('No')),'default'=>1));?></td>
	<td><?php echo h(__('Remove')); ?></td>
</tr>
