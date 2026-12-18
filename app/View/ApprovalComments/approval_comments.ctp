<style type="text/css">.response-table{margin-left: 10px;}.response-table div{margin: 0 !important;padding: 0;}.timeline{margin-top: 20px;}</style>
<?php
$approvalRecipientIds = array_filter(array($this->Session->read('User.id'), $this->Session->read('User.employee_id')));
$approval_step_id = $currentStep['ApprovalStep']['id'] ?? $this->request->params['named']['approval_step_id'] ?? '';
$renderApprovalPerson = function ($message, $model, $role) {
    $row = $message[$model];
    $field = $role === 'From' ? 'from' : 'user_id';
    return $this->element('approval_person', array(
        'personId' => $row[$field] ?? '',
        'approvalPeople' => $this->viewVars['approvalPeople'] ?? array(),
        'fallbackName' => $message[$role]['name'] ?? '',
    ));
};
$responseButtons = array();
$hasPendingComment = false;
$responsePanelId = 'approval-response-' . bin2hex(random_bytes(8));
$nextApproverLabel = array(
    'text' => h(!empty($nextApprovalStep['ApprovalStep']['title']) ? $nextApprovalStep['ApprovalStep']['title'] : __('Select next approvers')),
    'data-next-approver-label' => '1',
);
?>
<div class="row" id="<?php echo h($responsePanelId); ?>">
    <?php $approvalStatuses = array(0=>__('Pending'),1=>__('Approved'),2=>__('Not Approved')); if(!empty($previousApprovalStep['ApprovalStep'])) $approvalStatuses[3] = __('Return to Previous Step'); ?>
    <?php if ($approvalComments) { ?>
        <div class="col-md-12">
            <ul class="timeline">
                <?php
                $approvalComments = array_values($approvalComments);
                foreach ($approvalComments as $index => $approvalComment):
                    $comment = $approvalComment['ApprovalComment'];
                    $commentPending = (int)$comment['response_status'] === 0 && empty($comment['soft_delete']);
                    $hasPendingComment = $hasPendingComment || $commentPending;
                    $nextComment = $approvalComments[$index + 1]['ApprovalComment'] ?? null;
                    // The reply is copied into the next message when the conversation changes hands.
                    $replyIsNextMessage = (int)$comment['response_status'] === 1
                        && $nextComment
                        && $comment['response'] === $nextComment['comments']
                        && $comment['user_id'] === $nextComment['from']
                        && $comment['from'] === $nextComment['user_id'];
                    if($approvalComment['ApprovalComment']['response_status'] == 2){ ?>
                        <li>
                            <i class="fa fa-check bg-green"></i>
                            <div class="timeline-item timeline-item-yellow">
                                <span class="time">
                                    <?php
                                    if($approvalComment['Approval']['status'] != 1 && empty($approvalComment['ApprovalComment']['response']) && $approvalComment['ApprovalComment']['response_status'] != 1){
                                        echo '<span class=\'text-danger\'><strong><i>' . h(__('Response pending from')) . ' ' . $renderApprovalPerson($approvalComment, 'ApprovalComment', 'User') . "</i></strong></span>";
                                    }else{ ?>
                                        <i class="fa fa-clock-o"></i> <?php echo h($approvalComment['ApprovalComment']['created']); ?>
                                    <?php } ?>&nbsp;
                                </span>
                                <div class="timeline-body" id="<?php echo $approvalComment['ApprovalComment']['id']?>_td_to_update">
                                <p><?php echo h($approvalComment['ApprovalComment']['comments']); ?><br />-<?php echo $renderApprovalPerson($approvalComment, 'ApprovalComment', 'From'); ?></p>
                                <hr />
                                <?php echo h($approvalComment['ApprovalComment']['response']); ?> <span class="pull-right"><i class="fa fa-check text-green"></i>&nbsp;<small><?php echo date('Y-m-d H:i:s',strtotime($approvalComment['ApprovalComment']['created'])) ?>&nbsp;&nbsp;</small></span>
                                <br />-<?php echo $renderApprovalPerson($approvalComment, 'ApprovalComment', 'User'); ?>
                            </div>
                        </div>
                    </li>
                <?php }else{
                    if($approvalComment['ApprovalComment']['user_id'] == $this->Session->read('User.id') || $approvalComment['ApprovalComment']['user_id'] == $this->Session->read('User.employee_id')){
                        $replayClass = 'fa-mail-forward';
                        $iClass = 'yellow';
                    }else{
                        $replayClass = 'fa-mail-reply';
                        $iClass = 'green';
                    }
                    $isCommentRecipient = in_array($approvalComment['ApprovalComment']['user_id'], $approvalRecipientIds, true);
                    $canReplyToComment = $approvalComment['Approval']['status'] != 1
                        && $commentPending && $isCommentRecipient;
                    if($approvalComment['Approval']['status'] != 1 && empty($approvalComment['ApprovalComment']['response']) && $approvalComment['ApprovalComment']['response_status'] != 1){
                        $replayClass = $replayClass .' bg-yellow';
                    }?>
                    <li>
                        <i class="fa <?php echo $replayClass;?>"></i>
                    <div class="timeline-item timeline-item-<?php echo $iClass;?>">
                    <span class="time">
                        <?php
                        if($approvalComment['Approval']['status'] != 1 && empty($approvalComment['ApprovalComment']['response']) && $approvalComment['ApprovalComment']['response_status'] != 1){
                            echo '<span class=\'text-danger\'><strong><i>' . h(__('Response pending from')) . ' ' . $renderApprovalPerson($approvalComment, 'ApprovalComment', 'User') . "</i></strong></span>";
                        }else{ ?>
                            <i class="fa fa-clock-o"></i> <?php echo h($approvalComment['ApprovalComment']['created']); ?>
                        <?php } ?>&nbsp;
                    </span>
                    <h3 class="timeline-header"><?php echo $renderApprovalPerson($approvalComment, 'ApprovalComment', 'From'); ?></h3>
                    <div class="timeline-body" id="<?php echo $approvalComment['ApprovalComment']['id']?>_td_to_update">
                    <div class="row">
                        <div class="col-md-12">
                            <?php echo h($approvalComment['ApprovalComment']['comments']); ?>&nbsp;
                            <?php
                            if($canReplyToComment){
                                echo $this->Form->input('ApprovalComment.'.$approvalComment['ApprovalComment']['id'].'.response',array(
                                'id'=>$approvalComment['ApprovalComment']['id'].'ResponseTxt',
                                'type'=>'textarea','class'=>'form-control'));
                            }else{
                                if($approvalComment['ApprovalComment']['response']){

                                }else{

                                }
                            } ?>
                        </div>
                        <?php if($canReplyToComment && $canDecideApproval){ ?>
                            <div class="col-md-12">
                                <?php echo $this->Form->hidden('comments',
                                array(
                                'div'=>false,
                                'placeholder'=>__('add comments for accept/reject'),
                                'class'=>'form-control',
                                'label'=>false,
                                'type'=>'text',
                                'id'=>'Approval'.$approval['Approval']['id'].'Comments',

                                ));?>
                                <?php
                                echo $this->Form->input('ApprovalComment.'.$approvalComment['ApprovalComment']['id'].'.approval_status', array(
                                    'type' => 'radio',
                                    'options' => $approvalStatuses,
                                    'default' => $approvalComment['Approval']['approval_status'],
                                ));
                                if(!empty($nextApprovalStep['ApprovalStep'])){
                                    echo '<div id="'.$approvalComment['ApprovalComment']['id'].'NextApproverWrap" style="display:'.(!empty($nextApproverRequired) ? 'block' : 'none').'">';
                                        echo $this->Form->input('ApprovalComment.'.$approvalComment['ApprovalComment']['id'].'.next_approver_ids',array(
                                        'id'=>$approvalComment['ApprovalComment']['id'].'NextApproverId',
                                        'type'=>'select','multiple'=>true,'options'=>$nextApproversList,'data-placeholder'=>'Select next approvers',
                                        'label'=>$nextApproverLabel,'class'=>'form-control'
                                        ));
                                        if(empty($nextApproversList)) echo '<small class="text-danger">' . h(__('No eligible users are configured for the next step.')) . '</small>';
                                        echo '</div>';
                                }?>
                            </div>
                        <?php } ?>
                        <div class="col-md-12">
                            <?php
                            if($canReplyToComment){
                                echo '<br />'.$this->Form->input(
                                'ApprovalComment.'.$approvalComment['ApprovalComment']['id'].'.user_id',array(
                                'id'=>$approvalComment['ApprovalComment']['id'].'UserTo',
                                'default'=>$approvalComment['From']['id'],
                                'type'=>'hidden',
                                'label'=>false));

                            }else{

                                if(!$replyIsNextMessage && $approvalComment['ApprovalComment']['response']){
                                    echo '<p>'.h($approvalComment['ApprovalComment']['response']).'</p>';
                                    echo '- <strong>' . $renderApprovalPerson($approvalComment, 'ApprovalComment', 'User') . '</strong>';
                                    echo ' | <small><i class="fa fa-clock-o"></i> <span class="time">'.$approvalComment['ApprovalComment']['modified'].'</span></small>';
                                }else{
                                    // echo "<span class='text-danger'>Response pending...</span>";
                                }
                            }?>&nbsp;

                            <?php
                            if($canReplyToComment){
                                echo '</div><div class="col-md-12">';
                                $responseButtons[] = array('id' => $approvalComment['ApprovalComment']['id'], 'buttonSuffix' => '_link', 'approvalId' => $approvalComment['ApprovalComment']['approval_id'], 'commentId' => $approvalComment['ApprovalComment']['id']);
                                echo '<button type="button" class="btn btn-sm btn-success" id="'.h($approvalComment['ApprovalComment']['id']).'_link">'.h(__('Respond')).'</button>';

                                echo "<i class='' id='".$approvalComment['ApprovalComment']['id']."_fa'></i>";
                                echo '<div id="'.h($approvalComment['ApprovalComment']['id']).'_response_error" class="text-danger" role="alert"></div>';
                            }else{
                                // echo '<l class="fa fa-check pull-right"></i>';
                            }?>&nbsp;
                        </div>
                    </div>
                </div>
            </div>
        </li>
    <?php } ?>
<?php endforeach; ?>
<?php
if($approvalComment['Approval']['status'] != 1 && empty($approvalComment['ApprovalComment']['response']) && $approvalComment['ApprovalComment']['response_status'] != 1){
    $replayClass = ' fa-exclamation-triangle bg-red';
}else{
    $replayClass = ' fa-trophy bg-green';
}	?>
<li><i class="fa <?php echo $replayClass;?>"></i></li>
</ul>
</div>
<?php }
$isApprovalRecipient = in_array($approval['Approval']['user_id'], $approvalRecipientIds, true);
$canActOnApproval = $isApprovalRecipient || (!empty($creatorCanApprove) && !empty($approval['Approval']['user_id']));
$decisionOnly = !empty($approvalComments);
$isOpenApproval = (int)($approval['Approval']['approval_status'] ?? 0) === 0
    && (int)($approval['Approval']['status'] ?? 0) === 0;
if (!$decisionOnly || ($isOpenApproval && $canActOnApproval && $canDecideApproval && !$hasPendingComment)) {
if ($isOpenApproval) { ?>
    <div class="col-md-12">
        <ul class="timeline">
            <li>
                <i class="fa fa-mail-reply"></i>
                <div class="timeline-item timeline-item-yellow">
                    <span class="time"><i class="fa fa-clock-o"></i> <?php echo h($approval['Approval']['created']); ?></span>
                    <h3 class="timeline-header"><?php echo $renderApprovalPerson($approval, 'Approval', 'From'); ?></h3>
                    <div class="timeline-body">
                        <?php echo h($approval['Approval']['comments']); ?>
                    </div>
                    <div class="timeline-footer">
                        <div class="row">
                            <div class="col-md-12">
                                <?php if($isApprovalRecipient && !$decisionOnly){
                                    $replyTo = $approval['Approval']['from'];
                                    $fixedRecipient = !empty($approval['Approval']['approval_step_id']);
                                    echo $this->Form->input('approval.'.$approval['Approval']['id'].'.user_id', array(
                                        'id' => $approval['Approval']['id'].'UserTo',
                                        'label' => false,
                                        'options' => $fixedRecipient ? array($replyTo => $approval['From']['name']) : $approversLists,
                                        'default' => $replyTo,
                                        'disabled' => $fixedRecipient,
                                    ));
                                    if ($fixedRecipient && !empty($approvalPeople[$replyTo]['designation'])) {
                                        echo '<small class="approval-person-designation">' . h($approvalPeople[$replyTo]['designation']) . '</small>';
                                    }
                                }elseif(!$decisionOnly){
                                    echo $renderApprovalPerson($approval, 'Approval', 'User');
                                }
                                ?>&nbsp;
                                <?php if($canActOnApproval){
                                    echo $this->Form->input('approval.'.$approval['Approval']['id'].'.response',array(
                                    'id'=>$approval['Approval']['id'].'ResponseTxt',
                                    'label'=>false,'type'=>'textarea','class'=>'form-control'));
                                }else{

                                }?>
                            </div>
                            <div class="col-md-12">
                                <?php if(empty($approval['Approval']['response']) && $approval['Approval']['response_status'] != 1)echo '<small><span class=\'text-danger\'>' . h(__('pending ...')) . '</span></small>';?>&nbsp;
                            </div>
                            <div class="col-md-12">

                                <?php
                                if ($canDecideApproval && $canActOnApproval) {
                                    $rowStatuses = $approvalStatuses;
                                    if ($decisionOnly || !$isApprovalRecipient) unset($rowStatuses[0]);
                                    echo $this->Form->input('ApprovalComment.'.$approval['Approval']['id'].'.approval_status', array(
                                        'type' => 'radio',
                                        'options' => $rowStatuses,
                                        'default' => $decisionOnly ? null : 0,
                                    ));
                                }
                                if(!empty($nextApprovalStep['ApprovalStep']) && $canDecideApproval && $canActOnApproval){
                                    echo '<div id="'.$approval['Approval']['id'].'NextApproverWrap" style="display:'.(!empty($nextApproverRequired) ? 'block' : 'none').'">';
                                        echo $this->Form->input('ApprovalComment.'.$approval['Approval']['id'].'.next_approver_ids',array(
                                        'id'=>$approval['Approval']['id'].'NextApproverId',
                                        'type'=>'select','multiple'=>true,'options'=>$nextApproversList,'data-placeholder'=>'Select next approvers',
                                        'label'=>$nextApproverLabel,'class'=>'form-control'
                                        ));
                                        if(empty($nextApproversList)) echo '<small class="text-danger">' . h(__('No eligible users are configured for the next step.')) . '</small>';
                                        echo '</div>';
                                }?>
                            </div>
                            <div class="col-md-12">
                                <div id="<?php echo $approval['Approval']['id']?>_td_to_update"><?php
                                if($canActOnApproval){
                                    $responseButtons[] = array('id' => $approval['Approval']['id'], 'buttonSuffix' => '_link_new', 'approvalId' => $approval['Approval']['id']);
                                    $buttonLabel = $decisionOnly ? __('Submit decision') : __('Reply');
                                    echo '<button type="button" class="btn btn-sm btn-success" id="'.h($approval['Approval']['id']).'_link_new">'.h($buttonLabel).'</button>';

                                    echo "<i class='' id='".$approval['Approval']['id']."_fa'></i>";
                                    echo '<div id="'.h($approval['Approval']['id']).'_response_error" class="text-danger" role="alert"></div>';
                                }else{
                                    // echo '<l class="fa fa-check"></i>';
                                }?>&nbsp;
                            </div>
                        </div>
                        <!-- need to pass comment id, to and response only  -->
                    </div>
                </div>
            </div>
        </li>
    </ul>
</div>
<?php }else{ ?>
<div class="col-md-12">
    <ul class="timeline">
        <li>
            <i class="fa fa-check bg-green"></i>
            <div class="timeline-item timeline-item-yellow">
                <span class="time"><i class="fa fa-clock-o"></i> <?php echo h($approval['Approval']['created']); ?></span>
                <h3 class="timeline-header"><?php echo $renderApprovalPerson($approval, 'Approval', 'From'); ?></h3>
                <div class="timeline-body">
                    <?php echo h($approval['Approval']['comments']); ?>
                    <br />-<?php echo $renderApprovalPerson($approval, 'Approval', 'From'); ?>
                </div>
                <div class="timeline-footer">
                    <div class="row">
                        <div class="col-md-12">
                        </div>
                        <div class="col-md-12">
                            <?php echo h($approval['Approval']['approver_comments']); ?>&nbsp;
                            <br />-<?php echo $creatorApprovalMode ? h(__('Record creator')) : $renderApprovalPerson($approval, 'Approval', 'User'); ?>&nbsp;
                        </div>
                        <div class="col-md-12">

                        </div>
                        <div class="col-md-12">

                        </div>
                        <!-- need to pass comment id, to and response only  -->

                    </div>
                </li>
                <li><i class="fa fa-trophy bg-green"></i></li>
            </ul>
        </div>
    </div>
</li>
</ul>
<?php } ?>
<?php } ?>
</div>
<?php if ($responseButtons) { ?>
    <?php echo $this->Html->script('approval-response.js?v=' . filemtime(WWW_ROOT . 'js/approval-response.js'), array('plugin' => false)); ?>
    <script>
        window.bindApprovalResponses(<?php echo json_encode(array(
            'buttons' => $responseButtons,
            'panelId' => $responsePanelId,
            'baseUrl' => Router::url('/', true).'approval_comments/',
            'recordId' => $approval['Approval']['record'],
            'recordModel' => $approval['Approval']['model_name'],
            'approvalSender' => $approval['From']['name'] ?? '',
            'stepId' => $approval_step_id,
            'messages' => array(
                'session' => __('Your session has expired. Sign in again to respond.'),
                'permission' => __('This approval is unavailable or you do not have permission to respond.'),
                'statusError' => __('Could not check the next approval step. Click the response button to retry.'),
                'previousStatusError' => __('Could not check the previous approval step. Click the response button to retry.'),
                'submitError' => __('Could not send the approval response. Please try again.'),
                'saveChanges' => __('Save changes'),
                'response' => __('Add Response'),
                'approvers' => __('Select one or more next approvers.'),
                'returnStep' => __('Return this record to the previous approval step?'),
            ),
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
    </script>
<?php } ?>
<script type="text/javascript">
    $().ready(function(){
        // Approval fields can be hidden at initialization; avoid a zero-width Chosen control.
        $('select').chosen({ width: '100%' });
    });
</script>
