<?php
echo $this->Form->hidden('Access.skip_access_check',array('default'=>1));
echo $this->Form->hidden('Access.allow_access_user',array('default'=>$this->Session->read('User.id')));
echo $this->Form->hidden('Approval.'.$approvalModel.'.approval_step_id',array('type'=>'text', 'default'=>$currentStep['ApprovalStep']['id']));
$showmessage = false;
$showpanel = true;

if($this->request->data[Inflector::classify($this->request->controller)]['prepared_by'])$prepared_by = $this->request->data[Inflector::classify($this->request->controller)]['prepared_by'];
else if($this->request->params['named']['prepared_by'])$prepared_by = $this->request->params['named']['prepared_by'];

?>
<style>
	.btn-success{
		background-color:#5cb85c !important;
		color: #fff !important;
	}
</style>
<?php if($approvals){ ?>	
	<style type="text/css">
		.font-weight-bold{
			color: #333 !important;
		}
		.table-border-dark{border: 1px solid #000;}
		.btn .badge{position: absolute;top: -10px;}
		
		.approval-history-current-step {
			display: block;
			color: #333 !important;
			font-weight: 700;
			margin: 2px 0 8px 0;
		}
		.text-black, .text-gray-dark{
			font-size: 80%;
		}
	</style>
	<?php
	$lastapproval = reset($approvals);
	$workflowSteps = array_column($approvalProcess['ApprovalStep'] ?? array(), null, 'id');
	$approvalGroups = array();
	foreach ($approvals as $historyApproval) {
		$stepId = (string)($historyApproval['Approval']['approval_step_id'] ?? '');
		$approvalGroups[$stepId][] = $historyApproval;
	}

	$historyModel = Inflector::classify($this->request->controller);
	$historyRecord = $this->viewVars[Inflector::variable($historyModel)][$historyModel]
		?? $this->request->data[$historyModel] ?? array();
	$currentHistoryStepId = $historyRecord['approval_step_id'] ?? '';
	if (!$currentHistoryStepId) {
		foreach ($approvals as $historyApproval) {
			$row = $historyApproval['Approval'];
			if (!empty($row['approval_step_id']) && (int)($row['status'] ?? 0) === 0
				&& (int)($row['approval_status'] ?? 0) === 0) {
				$currentHistoryStepId = $row['approval_step_id'];
				break;
			}
		}
	}
	$historyStep = $workflowSteps[$currentHistoryStepId]
		?? $approvalGroups[$currentHistoryStepId][0]['ApprovalStep'] ?? array();
	if (!$historyStep && $currentHistoryStepId && $currentHistoryStepId === ($currentStep['ApprovalStep']['id'] ?? null)) {
		$historyStep = $currentStep['ApprovalStep'];
	}
	$historyStepTitle = trim((string)($historyStep['title'] ?? ''));
	if ($historyStepTitle !== '' && !empty($historyStep['process_step'])) {
		$historyStepTitle = __('Step %s: %s', $historyStep['process_step'], $historyStepTitle);
	}
	?>
	<div class="row">
		<div class="col-md-12">
			<div class="box box-warning">
				<div class="box-header with-border">
					<?php
						if(isset($customTable) && $customTable['CustomTable']['name'])$approvalPanelTitle = $customTable['CustomTable']['name'];
						else $approvalPanelTitle = Inflector::humanize($this->request->controller);
					?>
					<h3 class="box-title">
						<?php if ($historyStepTitle !== ''): ?>
							<span class="approval-history-current-step"><?php echo h($historyStepTitle); ?></span>
						<?php endif; ?>
						<span class="text-black"> <?php echo $approvalPanelTitle;?></span><span class="text-gray-dark"> <?php echo h(__('Approval History')); ?></span>
						</h3>
					<div class="pull-right">
					<?php if ($this->action === 'edit'): ?>
						
						<small><?php echo h(__('Prepared By')); ?><br />
							<span class="approval-history-prepared-by"><?php echo $this->element('approval_person', array(
								'personId' => $this->request->data['PreparedBy']['id'] ?? $historyRecord['prepared_by'] ?? '',
								'fallbackName' => $this->request->data['PreparedBy']['name'] ?? '',
							)); ?></span>
						</small>					
					<?php endif; ?>
					<i class="fa  fa-clock-o pull-right hide"></i>
					</div>
				</div>
				<div class="box-body" style="padding: 0;">
					<table cellpadding="0" cellspacing="0" class="table table-responsive">
						<thead>
						<tr>
							<th><?php echo h(__('Date/time')); ?></th>
							<th><?php echo h(__('From')); ?></th>
							<th><?php echo h(__('To')); ?></th>
							<th><?php echo h(__('Comment')); ?></th>
							<th class="text-right"><?php echo h(__('Approve / Reject')); ?></th>
						</tr>
						
						</thead>
						<?php foreach ($approvalGroups as $stepId => $stepApprovals):
							$step = $workflowSteps[$stepId] ?? ($stepApprovals[0]['ApprovalStep'] ?? array());
							$stepTitle = $step['title'] ?? '';
							if (!empty($step['process_step']) && $stepTitle !== '') {
								$heading = __('Step %s: %s', $step['process_step'], $stepTitle);
							} else {
								$heading = $stepTitle !== '' ? $stepTitle : ($stepId === '' ? __('No workflow step') : __('Approval step'));
							}
						?>
						<tbody>
							<tr class="active">
								<th scope="rowgroup" colspan="5"><?php echo h($heading); ?></th>
							</tr>
							<?php foreach ($stepApprovals as $approval):
								if($approval['Approval']['approval_mode'] == 1 && $approval['Approval']['approval_status'] == 0){ 
									if($this->viewVars['customTable']['CustomTable']['table_name']){
									?>
									<script type="text/javascript">
										$().ready(function(){
											$(".approval_checkbox_div").html(<?php echo json_encode(__('<div class="text-danger">You can not Publish this record unless everyone approves it as Approval Type is ALL.<br /></div>'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);										
										})
									
									</script>
								<?php } }

								$appClass = '';
								$badgeClass = ' btn-default';
								if($approval['Approval']['id'] == $current_approval)$class = ' font-weight-bold';
								else $class = '';

								if($approval['Approval']['approval_status'] == 3)$appClass = ' text-warning';
								elseif($approval['Approval']['status'] == 1)$appClass = ' text-success';
								elseif($approval['Approval']['status'] == 2)$appClass = ' text-danger';

								if($approval['Approval']['approval_status'] == 3)$badgeClass = ' btn-warning';
								elseif($approval['Approval']['status'] == 1)$badgeClass = ' btn-success';
								elseif($approval['Approval']['status'] == 2)$badgeClass = ' btn-danger';
								else $badgeClass = ' bg-red';


								if($badgeClass == ' bg-red')$showmessage = true;	

								if(!$currentStep['ApprovalStep']['id'])$approval_step_id = $approval['Approval']['approval_step_id'];
								else $approval_step_id = $currentStep['ApprovalStep']['id'];

								?>
								<?php if($class == ' font-weight-bold'){ ?>					
									<script type="text/javascript">
										$().ready(function(){
											$('#<?php echo $approval['Approval']['id'];?>_div').load('<?php echo Router::url('/', true); ?>approval_comments/approval_comments/approval_id:<?php echo $approval['Approval']['id'];?>/action:<?php echo $this->action;?>/approval_step_id:<?php echo $approval_step_id;?>/prepared_by:<?php echo $prepared_by;?>');
										});
									</script>
								<?php } ?>				
								<tr class="<?php echo $class;?> <?php echo $appClass;?>" onclick="showcomments('<?php echo $approval['Approval']['id']?>','<?php echo $approval['Approval']['id']?>_i','<?php echo $approval_step_id; ?>');" style="cursor: pointer;">
									<td><?php echo h($approval['Approval']['created']); ?>&nbsp;</td>
									<td><?php echo $this->element('approval_person', array(
										'personId' => $approval['Approval']['from'] ?? '',
										'fallbackName' => $approval['From']['name'] ?? '',
									)); ?></td>
									<td><?php echo $this->element('approval_person', array(
										'personId' => $approval['Approval']['user_id'] ?? '',
										'fallbackName' => $approval['User']['name'] ?? $approval['Employee']['name'] ?? '',
									)); ?></td>
									<td>
										<?php echo h($approval['Approval']['comments']);?>
										<?php if($approval['Approval']['approval_status'] == 3){ ?><span class="label label-warning"><?php echo h(__('Returned to Previous Step')); ?></span><?php } ?>
									</td>
									<td>
										<?php if($approval['Approval']['user_id'] == $this->Session->read('User.id') && $approval['Approval']['status'] != 1){ ?>
											<div class="btn-group pull-right">
												<?php if(count($approval['ApprovalComment']) == 0)$cnt = 1;
												else $cnt = count($approval['ApprovalComment']);
												?>									
												<span class="badge btn-sm <?php echo $badgeClass;?>"><?php echo $cnt;?></span>&nbsp;&nbsp;&nbsp;&nbsp;
											</div>
										<?php } else { ?>
											<div class="btn-group pull-right">
												<?php if(count($approval['ApprovalComment']) == 0)$cnt = 1;
												else $cnt = count($approval['ApprovalComment']);?>
												<span class="badge badge-sm <?php echo $badgeClass;?>"><?php echo $cnt;?></span>&nbsp;&nbsp;&nbsp;&nbsp;
											</div>
										<?php } ?>
									</td>
								</tr>
								<tr>
									<td colspan="5" style="padding:0" id="<?php echo $approval['Approval']['id'];?>_tr">
										<div id="<?php echo $approval['Approval']['id'];?>_div"></div>
									</td>
								</tr>	

							<?php if($approval['Approval']['approval_status'] == 0)$showpanel = false;?>
							<?php endforeach; ?>
						</tbody>
						<?php endforeach; ?>
						<?php if($showmessage == true){ ?>						
						<tfoot>
							<tr>
								<td colspan="5"><?php echo h(__('Click on the message to respond.')); ?></td>
							</tr>
						</tfoot>
						<?php } ?>
					</table>
				</div>
			</div>
		</div>
	</div>	

<?php 
$approval = array();?>
<?php echo $this->Html->script('approval-response.js?v=' . filemtime(WWW_ROOT . 'js/approval-response.js'), array('plugin' => false)); ?>
	<script type="text/javascript">	
        function approve(approval_id, comments, status) {
            if (!confirm(<?php echo json_encode(__('Are you sure you want to approve this record?'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>)) return false;
            var panel = $(document.getElementById(approval_id + '_div'));
            var resumeSubmit = window.blockApprovalFormSubmissions(panel.parents('form'));
            panel.load('<?php echo Router::url('/', true); ?>approvals/action/id:' + approval_id + '/comments:' + comments, resumeSubmit);
        }

		function reject(approval_id,comments){
			
		}

		function showcomments(approval_id,fa_id,approval_step_id){
			$("#"+fa_id).removeClass('fa-list').addClass('fa-refresh fa-spin');				
			
			if($('#'+approval_id+'_div').html().length == 0){			
				$('#'+approval_id+'_div').load('<?php echo Router::url('/', true); ?>approval_comments/approval_comments/approval_id:'+approval_id +'/custom_table_id:<?php echo $customTable["CustomTable"]["id"];?>'+'/approval_step_id:'+approval_step_id+'/prepared_by:<?php echo $prepared_by;?>', function(responseTxt, statusTxt, xhr){			
					if(statusTxt == 'success'){
						$("#"+fa_id).removeClass('fa-refresh fa-spin').addClass('fa-check');	
					}
				});	
			}else{
				$('#'+approval_id+'_div').html('');
			}
		}							
	</script>
<?php }else{ ?> 
	<!-- add 1st response -->
<?php } ?>

<?php
$activeResponse = false;
foreach ((array)($approvals ?? array()) as $historyApproval) {
    $row = $historyApproval['Approval'];
    if (($row['id'] ?? null) === ($current_approval ?? null) && !empty($row['id'])
        && (int)($row['status'] ?? 0) !== 1 && (int)($row['approval_status'] ?? 0) === 0) {
        $activeResponse = true;
        break;
    }
}
if (!$activeResponse && ($showpanel || ($lastapproval['Approval']['approval_step_id'] ?? null) !== ($currentStep['ApprovalStep']['id'] ?? null))) {
    echo $this->element('approval_form', array('approval' => $approval, 'showpanel' => $showpanel));
}
?>
