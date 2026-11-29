<?php
$docarray = array('doc','docx');
$sheetarray = array('xls','xlsx');
$pdfarray = array('pdf');
$pptarray = array('ppt','pptx');
?>
<style type="text/css">
  .callout-default{background-color:#fbf6d1 !important ;}
  .callout{border-left: 5px solid #f3e791}
  .box-header>.box-tools{top: 10px;}
  .small-box .icon{font-size: 60px; top:10px}
  .small-box:hover .icon {font-size: 70px;}
  #shared-custom-forms > .box-header {display:flex;align-items:center;flex-wrap:wrap;}
  #shared-custom-forms > .box-header > .box-tools {position:static;margin-left:auto;display:flex;flex-wrap:wrap;gap:4px;}
  #shared-custom-forms .form-schedule-filter {border-radius:0;padding:3px 12px;font-weight:600;color:#777;background:transparent !important;box-shadow:none;opacity:1;}
  #shared-custom-forms .form-schedule-filter[aria-pressed="true"] {border-color:var(--site-blue, #00c0ef);}
  #shared-custom-forms .form-schedule-count {margin-left:4px;}
</style>
<?php echo $this->Session->flash();?>
<div class="row">
  <div class="col-xs-12">
    <h3><?php echo h(__('Dashboard')); ?></h3>
    <div class="">
      <div class="row">
        <div class="col-md-7 text-left">
          <?php
          echo $this->Html->link('<i class="fa fa-sitemap"></i>',array('controller'=>'branches', 'action'=>'index','timestamp'=>date('ymdhis')),
            array('class'=>'tooltip1 btn btn btn-app btn-sm btn-default','escape'=>false,
              'data-toggle'=>'tooltip', 'data-trigger'=>'hover', 'data-placement'=>'bottom', 'title'=> __('List of Branches')
            ));
          echo $this->Html->link('<i class="fa fa-industry"></i>',array('controller'=>'departments', 'action'=>'index','timestamp'=>date('ymdhis')),
            array('class'=>'tooltip1 btn btn btn-app btn-sm btn-default','escape'=>false ,
              'data-toggle'=>'tooltip', 'data-trigger'=>'hover', 'data-placement'=>'bottom', 'title'=> __('List of Departments')
            ));
          echo $this->Html->link('<i class="fa fa-briefcase"></i>',array('controller'=>'designations', 'action'=>'index','timestamp'=>date('ymdhis')),
            array('class'=>'tooltip1 btn btn btn-app btn-sm btn-default','escape'=>false,
              'data-toggle'=>'tooltip', 'data-trigger'=>'hover', 'data-placement'=>'bottom', 'title'=> __('List of Designations')
            ));
          echo $this->Html->link('<i class="fa fa-users"></i>',array('controller'=>'employees', 'action'=>'index','timestamp'=>date('ymdhis')),
            array('class'=>'tooltip1 btn btn btn-app btn-sm btn-default','escape'=>false,'data-toggle'=>'tooltip', 'data-trigger'=>'hover', 
              'data-placement'=>'bottom', 'title'=> __('List of Employees')
            ));
          echo $this->Html->link('<i class="fa fa-user"></i>',array('controller'=>'users', 'action'=>'index','timestamp'=>date('ymdhis')),
            array('class'=>'tooltip1 btn btn btn-app btn-sm btn-default','escape'=>false,
              'data-toggle'=>'tooltip', 'data-trigger'=>'hover', 'data-placement'=>'bottom', 'title'=> __('List of Users')
            ));
          echo $this->Html->link('<i class="fa fa-user-secret"></i>',array('controller'=>'user_sessions', 'action'=>'index','timestamp'=>date('ymdhis')),
            array('class'=>'tooltip1 btn btn btn-app btn-sm btn-default','escape'=>false,
              'data-toggle'=>'tooltip', 'data-trigger'=>'hover', 'data-placement'=>'bottom', 'title'=> __('System User Audit Trail')
            ));
          ?>
          </div>
        </div>
      </div>
    </div>
  </div>
<div class="row">
    <div class="col-lg-3 col-xs-3"><div class="small-box bg-aqua"><div class="inner"><h3><?php echo $totalDocs;?></h3><p><?php echo h(__('Documents Created')); ?></p></div>
        <div class="icon"><i class="fa fa-folder-open"></i></div></div>
    </div>
    <div class="col-lg-3 col-xs-3"><div class="small-box bg-green"><div class="inner"><h3><?php echo $totalTables;?></h3><p><?php echo h(__('HTML Forms Created')); ?></p></div>
        <div class="icon"><i class="fa fa-database"></i></div></div>
    </div>
    <div class="col-lg-3 col-xs-3"><div class="small-box bg-yellow"><div class="inner"><h3><?php echo $totalFiles;?></h3><p><?php echo h(__('Total Files Created')); ?></p></div>
        <div class="icon"><i class="fa fa-file-o"></i></div></div>
    </div>
    <div class="col-lg-3 col-xs-3"><div class="small-box bg-red"><div class="inner"><h3><?php echo $totalFileSize;?><sup style="font-size: 20px"><?php echo h(__('mb')); ?></sup></h3><p><?php echo h(__('Total Files Size')); ?></p></div>
        <div class="icon"><i class="fa fa-folder-open"></i></div></div>
    </div>
  </div>
  <?php if($this->Session->read('User.is_mr') == true || $this->Session->read('User.is_hod') == true ){ ?>
    <div class="pie" id="pie" style="margin-bottom:0; padding: 0;">
      <script type="text/javascript">$("#pie").load("<?php echo Router::url('/', true); ?>graph_panels/index");</script>
    </div>
  <?php } ?>
  <div class="row">
    <div class="col-xs-12">
      <?php
      $formSchedules = array();
      $formScheduleKeys = array();
      foreach ((array)$schedules as $scheduleKey => $scheduleName) {
        $normalizedName = strtolower(trim($scheduleName));
        $groupKey = in_array($normalizedName, array('', 'none', 'unscheduled'), true) ? '__none' : (string)$scheduleKey;
        $formScheduleKeys[(string)$scheduleKey] = $groupKey;
        $formSchedules[$groupKey] = $groupKey === '__none' ? __('None') : $scheduleName;
      }
      $formScheduleCounts = array_fill_keys(array_keys($formSchedules), 0);
      foreach ((array)$customTables as $scheduledForm) {
        $rawScheduleKey = isset($scheduledForm['QcDocument']['schedule_id']) ? (string)$scheduledForm['QcDocument']['schedule_id'] : '';
        $scheduleKey = isset($formScheduleKeys[$rawScheduleKey]) ? $formScheduleKeys[$rawScheduleKey] : '__none';
        if (!isset($formSchedules[$scheduleKey])) {
          $formSchedules[$scheduleKey] = __('None');
          $formScheduleCounts[$scheduleKey] = 0;
        }
        $formScheduleCounts[$scheduleKey]++;
      }
      $activeFormSchedule = null;
      foreach ($formSchedules as $scheduleKey => $scheduleName) {
        if ($formScheduleCounts[$scheduleKey] > 0) {
          if ($activeFormSchedule === null) $activeFormSchedule = (string)$scheduleKey;
          if (strcasecmp(trim($scheduleName), 'Daily') === 0) {
            $activeFormSchedule = (string)$scheduleKey;
            break;
          }
        }
      }
      ?>
      <div class="box box-info" id="shared-custom-forms">
        <div class="box-header">
          <h3 class="box-title"><?php echo h(__('Shared Custom Forms')); ?></h3>
          <div class="box-tools">
            <?php foreach ($formSchedules as $scheduleKey => $scheduleName):
              $scheduleCount = $formScheduleCounts[$scheduleKey];
              if ($scheduleCount === 0) continue;
              $scheduleSelected = (string)$scheduleKey === $activeFormSchedule;
            ?>
              <button type="button" class="btn btn-default btn-xs form-schedule-filter"
                data-form-schedule="<?php echo h($scheduleKey); ?>" aria-pressed="<?php echo $scheduleSelected ? 'true' : 'false'; ?>"><?php echo h($scheduleName); ?> <span class="form-schedule-count"><?php echo (int)$scheduleCount; ?></span></button>
            <?php endforeach; ?>
          </div>
        </div>
        <!-- /.box-header -->
        <div class="box-body table-responsive no-padding">
          <table class="table table-hover">
            <tbody><tr>
              <th><?php echo h(__('Document')); ?></th>
              <!-- <th>Data Update Type</th> -->
              <th><?php echo h(__('Last Updated')); ?></th>
              <th><?php echo h(__('Updated By')); ?></th>
              <th><?php echo h(__('Status')); ?></th>              
              <th class="text-right"></th>
            </tr>
            <?php 
            $dataUpdateType= array(
              0=>__('Any user should update a single document for a defined schedule'),
              1=>__('Every user should update a saperate document for a defined schedule'),
              2=>__('Multiple users should update a single document for a defined schedule'),
            );
            foreach($customTables as $customTable){
              $last_updated = $this->requestAction(array(
                'controller'=>'custom_tables', 
                'action'=>'last_updated_record',
                $customTable['CustomTable']['table_name'],
                $this->Session->read('User.id'),
                $customTable['QcDocument']['data_update_type'],
                $customTable['QcDocument']['schedule_id']
              ));
                
              if(!$last_updated || $last_updated['updated_by'] == null){
                $chk = 0;
                $label = 'Pending';
                $class = "label-danger";
              }else
                if($last_updated['updated_by'] != $this->Session->read('User.id')){
                  $chk = 2;
                  $label = 'Pending';
                $class = "label-info";
                }else if($last_updated['updated_by'] == $this->Session->read('User.id')){{
                  $chk = 1;
                  $label = 'Updated';
                  $class = "label-success";
                }
              }

              ?>
              <?php
              $rawScheduleKey = isset($customTable['QcDocument']['schedule_id']) ? (string)$customTable['QcDocument']['schedule_id'] : '';
              $rowScheduleKey = isset($formScheduleKeys[$rawScheduleKey]) ? $formScheduleKeys[$rawScheduleKey] : '__none';
              ?>
              <tr data-form-schedule-row="<?php echo h($rowScheduleKey); ?>"<?php echo $rowScheduleKey === $activeFormSchedule ? '' : ' style="display:none"'; ?>>
                <td>
                    <strong><?php echo $customTable['CustomTable']['name'];?></strong><br /><small><?php echo $customTable['QcDocument']['name'];?> : <?php echo $customTable['QcDocument']['document_number'];?>-<?php echo $customTable['QcDocument']['revision_number'];?>.<?php echo $customTable['QcDocument']['file_type'];?></small></td>
                    <!-- <td><small><?php echo $dataUpdateType[$customTable['QcDocument']['data_update_type']];?></small></td> -->
                    <td><?php
                    if($last_updated['created']){
                      echo $this->Time->timeAgoInWords($last_updated['created']);
                    }else{
                      echo __("NIL");
                    }?>
                </td>
                <td><?php echo $PublishedUserList[$last_updated['created_by']] ?></td>
                <td>
                  <!-- <?php echo $chk;?> -->
                  <span class="label <?php echo $class;?>"><?php echo $label;?></span>
                </td>
                <th class="text-right">
                  <div class="btn-group btn-light btn-no-border" style="width:105px">
                      <?php
                      if($chk == 0){
                          echo $this->Html->link('<i class="fa fa-plus fa-lg"></i>',array('controller'=>''.$customTable['CustomTable']['table_name'].'','action'=>'add',
                            'custom_table_id'=> $customTable['CustomTable']['id'],'qc_document_id'=> $customTable['CustomTable']['qc_document_id'],'custom_table_id'=>$customTable['CustomTable']['id']),array('escape'=>false,'class'=>'btn btn-default btn-xs tooltip1','data-toggle'=>'tooltip', 'data-trigger'=>'hover', 'data-placement'=>'bottom', 'title'=> __('Add New Record')));
                      }

                      if($chk ==  1){
                          echo $this->Html->link('<i class="fa fa-edit fa-lg"></i>',array(
                            'controller'=>$customTable['CustomTable']['table_name'],
                            'action'=>'edit',$last_updated['id'],
                            'qc_document_id'=>$customTable['CustomTable']['qc_document_id'],
                            'custom_table_id'=>$customTable['CustomTable']['id']
                          ),array('escape'=>false,'class'=>'btn btn-default btn-xs tooltip1','data-toggle'=>'tooltip', 'data-trigger'=>'hover', 'data-placement'=>'bottom', 'title'=> __('Update Record')));
                      }

                      if($chk ==  2){
                          echo $this->Html->link('<i class="fa fa-edit fa-lg"></i>',array(
                            'controller'=>$customTable['CustomTable']['table_name'],
                            'action'=>'edit',$last_updated['id'],
                            'qc_document_id'=>$customTable['CustomTable']['qc_document_id'],
                            'custom_table_id'=>$customTable['CustomTable']['id']
                          ),array('escape'=>false,'class'=>'btn btn-default btn-xs tooltip1','data-toggle'=>'tooltip', 'data-trigger'=>'hover', 'data-placement'=>'bottom', 'title'=> __('Update Record')));
                      }
                    ?>
                </th>
              </tr>
            <?php } ?>
              <tr>
                <td colspan="5"><small><?php echo h(__('To add new record click')); ?> <i class="fa fa-plus"></i> <?php echo h(__('button. To Updated last added record click')); ?> <i class="fa fa-edit"></i>  <?php echo h(__('button or to view the record click')); ?> <i class="fa fa-desktop"></i> <?php echo h(__('button.')); ?>
                <!-- To see all records added by you click <?php echo $this->Html->link(__('here'),array('controller'=>'records','action'=>'index'));?> -->
                    </small>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <!-- /.box-body -->
      </div>
          <!-- /.box -->
    </div>
  </div>
    <?php
    $scheduleFilterScript = $this->webroot . 'js/dashboard-schedule-filters.js';
    $scheduleFilterScript .= '?v=' . filemtime(WWW_ROOT . 'js' . DS . 'dashboard-schedule-filters.js');
    ?>
    <script src="<?php echo h($scheduleFilterScript); ?>" defer></script>
    <?php
    $renderDisplayFields = function ($fields) {
      foreach ($fields as $recordDetail) { ?>
        <strong><?php echo h($recordDetail['label']); ?>:</strong>
        <?php echo h($recordDetail['value']); ?><br />
      <?php }
    };
    $renderApprovalRecord = function ($approval) use ($renderDisplayFields) {
      if (!empty($approval['record_details'])) {
        $renderDisplayFields($approval['record_details']);
      } else {
        echo h($approval['title'] ?? '');
      }
      if (!empty($approval['parent_record_details'])) { ?>
        <div class="text-muted"><small><?php echo h(__('Parent record')); ?></small></div>
        <?php $renderDisplayFields($approval['parent_record_details']); ?>
      <?php }
    };
    if($approvals){ ?>
      <div class="row">
        <div class="col-md-12">
          <div class="box box-default">
            <div class="box-header ">
              <h3 class="box-title"><?php echo h(__('Approvals')); ?></h3>
              <?php echo $this->Html->link('<i class="fa fa-list"></i>',array('controller'=>'approvals','action'=>'index'),array('escape'=>false,'class'=>'pull-right'));?>
            </div>
            <div class="box-body" style="padding:0">
              <div class="table-responsive">
                <table cellpadding="0" cellspacing="0" class="table table-hover">
                  <tr>
                    <th><?php echo h(__('Table')); ?></th>
                    <th><?php echo h(__('Date/time')); ?></th>
                    <th><?php echo h(__('Record')); ?></th>
                    <th><?php echo h(__('From')); ?></th>
                    <th><?php echo h(__('Comments')); ?></th>
                    <th><?php echo h(__('Current step')); ?></th>
                    <th width="90" class="text-right"></th>
                  </tr>

                  <?php foreach ($approvals as $approval):
                    if(!$approval['ApprovalComment'] && $approval['ApprovalComment'][0]['user_id'] != $this->Session->read('User.id')){?>
                      <tr>
                        <td><?php echo h($approval['Approval']['model_name']); ?>&nbsp;</td>
                        <td><?php echo h($approval['Approval']['created']); ?>&nbsp;</td>
                        <td><?php $renderApprovalRecord($approval['Approval']); ?></td>
                        <td><?php echo h($approval['From']['name']); ?>&nbsp;</td>
                        <td><?php echo h($approval['Approval']['display_comments']); ?>&nbsp;</td>
                        <td><?php echo h($approval['Approval']['step_title']); ?></td>
                        <td class="text-right">
                          <?php
                          $action = $approval['Approval']['dashboard_action'];
                          $aClass = $action === 'edit' ? 'success' : 'warning';

                          $names = '';
                          $names .= '/approval_id:'.$approval['Approval']['id'];
                          $names .= '/qc_document_id:'.$approval['Approval']['qc_document_id'];
                          $names .= '/custom_table_id:'.$approval['Approval']['custom_table_id'];

                          echo $this->Form->create($approval['Approval']['controller_name'],array('controller'=>$approval['Approval']['controller_name'],'action'=>$action. '/'.$approval['Approval']['record'].$names));
                          echo $this->Form->hidden('Access.skip_access_check',array('default'=>1));
                          echo $this->Form->hidden('Access.allow_access_user',array('default'=>$this->Session->read('User.id')));
                          if ($action === 'view') echo $this->Form->hidden('Access.dashboard_approval_view', array('value' => 1));
                          echo $this->Form->submit($action === 'view' ? __('View') : __('Edit'), array('class' => 'btn btn-xs btn-'.$aClass));
                          echo $this->Form->end();
                          ?>
                        </td>
                      </tr>
                    <?php } endforeach; ?>
                  </table>
                </div>
              </div>
              <div class="box-footer"><small><?php echo h(__('List of approvals sent/received by you.')); ?></small></div>
            </div>
    <?php }else{ ?>
    <?php } ?>
    <?php if($approvalComments){ ?>
      <div class="row">
        <div class="col-md-12">
          <div class="box box-danger">
            <div class="box-header ">
              <h3 class="box-title"><?php echo h(__('Approval Responses')); ?></h3>
              <div class="box-tools">
                <!-- <i class="fa fa-mail-reply fa-sm pull-right"></i> -->
              </div>
            </div>
            <div class="box-body" style="padding:0">
              <div class="table-responsive">
                <table cellpadding="0" cellspacing="0" class="table table-hover">
                  <tr>
                    <th><?php echo h(__('Table')); ?></th>
                    <th><?php echo h(__('Date/time')); ?></th>
                    <th><?php echo h(__('Record')); ?></th>
                    <th><?php echo h(__('From')); ?></th>
                    <th><?php echo h(__('Comments')); ?></th>
                    <th><?php echo h(__('Current step')); ?></th>
                    <th width="90" class="text-right"></th>
                  </tr>

                  <?php foreach ($approvalComments as $approvalComment): ?>
                    <tr>
                      <td><?php echo h($approvalComment['Approval']['model_name']); ?>&nbsp;</td>
                      <td><?php echo h($approvalComment['ApprovalComment']['created']); ?>&nbsp;</td>
                      <td><?php $renderApprovalRecord($approvalComment['Approval']); ?></td>
                      <td><?php echo h($approvalComment['From']['name']); ?>&nbsp;</td>
                      <td><?php echo h($approvalComment['ApprovalComment']['comments']); ?>&nbsp;</td>
                      <td><?php echo h($approvalComment['Approval']['step_title']); ?></td>
                      <td class="text-right">
                        <?php
                        $action = $approvalComment['Approval']['dashboard_action'];
                        
                        $names = '';
                        $names = '';
                        if($recs[Inflector::classify($approvalComment['Approval']['controller_name'])]['qc_document_id'])$names .= '/qc_document_id:'.$recs[Inflector::classify($data['controller'])]['qc_document_id'];
                          
                          if($recs[Inflector::classify($approvalComment['Approval']['controller_name'])]['process_id'])$names .= '/process_id:'.$recs[Inflector::classify($data['controller'])][
                            'process_id'];

                            $names .= '/approval_id:'.$approvalComment['Approval']['id'].'/approval_comment_id:'.$approvalComment['ApprovalComment']['id'];
                            $names .= '/approval_step_id:'.$approvalComment['Approval']['approval_step_id'];
                            $names .= '/qc_document_id:'.$approvalComment['ApprovalComment']['qc_document_id'];
                            $names .= '/custom_table_id:'.$approvalComment['ApprovalComment']['custom_table_id'];
                            // debug($approvalComment['Approval']['record']);
                            echo $this->Form->create($approvalComment['Approval']['controller_name'],array('controller'=>$approvalComment['Approval']['controller_name'],'action'=>$action.'/'.$approvalComment['Approval']['record'].$names,'id'=>false),array('class'=>'form-control'));
                            echo $this->Form->hidden('Access.approval_mode', array('value' => $action === 'edit' ? 1 : 0));
                            echo $this->Form->hidden('Access.skip_access_check',array('default'=>1));
                            echo $this->Form->hidden('Access.allow_access_user',array('default'=>$this->Session->read('User.id')));
                            if ($action === 'view') echo $this->Form->hidden('Access.dashboard_approval_view', array('value' => 1));
                            echo $this->Form->submit($action === 'view' ? __('View') : __('Edit'), array('class' => 'btn btn-xs btn-danger'));
                            echo $this->Form->end();
                            ?>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </table>
                  </div>
                  <div class="box-footer"><small><?php echo h(__('List of approvals responses sent/received by you.')); ?></small></div>
                </div>
              </div>
            </div>
          </div>
        <?php }else{ ?>
        <?php } ?>
  <div id="customtabletasks"><i class="fa fa-refresh fa-spin"></i></div>
  <script type="text/javascript">$("#customtabletasks").load("<?php echo Router::url('/', true); ?>custom_table_tasks/assigned_tasks/");</script>
  <?php if($qcDocForCoEdit){ ?>
    <div class="row">
      <div class="col-md-12">
        <div class="box box-info">
          <div class="box-header ">
            <h3 class="box-title"><?php echo h(__('Documents shared with you for co-authoring and in Draft mode.')); ?></h3>
            <div class="box-tools">
              <i class="fa fa-share-alt fa-lg pull-right"></i>
            </div>
          </div>
          <div class="box-body" style="padding:0">
            <div class="table-responsive">
              <table class="table">
                <tr>
                  <th><?php echo h(__('Document Name')); ?></th>
                  <th><?php echo h(__('Number')); ?></th>
                  <th><?php echo h(__('Standard')); ?></th>
                  <th><?php echo h(__('Clause')); ?></th>
                  <th><?php echo h(__('Prepared By')); ?></th>
                  <th><?php echo h(__('Created')); ?></th>
                  <th><?php echo h(__('Last Modified')); ?></th>
                  <th width="120"></th>
                </tr>
                <?php
                foreach($qcDocForCoEdit as $qcDocument){ ?>
                  <tr>
                    <td><?php echo $qcDocument['QcDocument']['name']?></td>
                    <td><?php echo $qcDocument['QcDocument']['document_number']?></td>
                    <td><?php echo $qcDocument['Standard']['name']?></td>
                    <td><?php echo $qcDocument['Clause']['title']?></td>
                    <td><?php echo $qcDocument['PreparedBy']['name']?></td>
                    <td><?php echo $qcDocument['QcDocument']['created']?></td>
                    <td><?php echo $qcDocument['QcDocument']['modified']?></td>
                    <td><?php echo $this->Html->link(__('Collaborate'),array('controller'=>'qc_documents','action'=>'edit',$qcDocument['QcDocument']['id'],'timestamp'=>date('ymdhis')),array('class'=>'btn btn-xs btn-info'))?></td>
                  </tr>
                <?php } ?>
              </table>
            </div>
          </div>
          <div class="box-footer"><small><?php echo h(__('To turn off Co-authring for a document, change document status to "Published/Issued".')); ?></small></div>
        </div>
      </div>
    </div>
    <?php } ?>
    <?php if($this->Session->read('User.is_mr') == 1){ ?>
      <?php if(!empty($lockedUsers)){ 
          echo '<div class="row"><div class="col-md-12"><h4>' . h(__('Locked Users')) . ' <small>' . h(__('Click on user to unlock.')) . '</small></h4><ul>';
          foreach($lockedUsers as $lockedUser => $name){
            echo '<li>'.$this->Html->link(__('Uplock ') .$name,  array('action'=>'locked_users',$lockedUser)).'</li>';
          }
          echo '</ul></div></div>';
      }?>          

      <div class="row"><div class="col-md-12">
        <?php echo $this->element('miles',array('masters'=>$masters));?>
      </div>
    <?php } ?>    
  </div>
<?php echo $this->element('custom_triggers',array('customTrigers'=>$customTrigers));?>
  
</div>
