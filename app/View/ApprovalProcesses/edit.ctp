<?php echo $this->Html->script(array('jquery.validate.min', 'jquery-form.min')); ?>
<?php echo $this->fetch('script'); ?>
<?php echo $this->element('approval_step_number_validation'); ?><div id="approvalProcesses_ajax">
    <?php echo $this->Session->flash();?>

    <div class="approvalProcesses ">
        <?php echo $this->element('nav-header-lists',array('postData'=>array('pluralHumanName'=>__('Approval Processes'),'modelClass'=>'ApprovalProcess','options'=>array(),'pluralVar'=>'approvalProcesses'))); ?>

        <div class="nav panel panel-default">
            <div class="approvalProcesses form col-md-12">
                <?php echo $this->Form->create('ApprovalProcess',array('role'=>'form','class'=>'form')); ?>
                <div class="row">
                    <?php
                    echo "<div class='col-md-12'>".$this->Form->input('title',array('class'=>'form-control',)) . '</div>';
                    echo "<div class='col-md-12'>".$this->Form->input('process_description',array('class'=>'form-control',)) . '</div>';
                    echo "<div class='col-md-12'>".$this->Form->input('applicable_to',array('name'=>'data[ApprovalProcess][applicable_to][]', 'class'=>'form-control','multiple', 'value'=> json_decode($this->request->data['ApprovalProcess']['applicable_to'],true) , 'options'=>$customTables)) . '</div>';


                    ?>
                </div>

                <div class="row">
                    <div class="col-md-12">
                        <h4><?php echo h(__('Approval Steps')); ?></h4>
                        <div class=" table-responsive">
                            <table class="table table-bordered table-condenced" id="apptble" style="min-width: 1800px;">
                                <thead>
                                    <tr>
                                        <th rowspan="2" width="80">#</th>
                                        <th rowspan="2" width="300px"><?php echo h(__('Title')); ?></th>
                                        <th rowspan="2"  width="400px"><?php echo h(__('Comment')); ?></th>
                                        <th rowspan="2"><?php echo h(__('Who can approve?')); ?></th>
                                        <th colspan="7"><?php echo h(__('Send To')); ?></th>
                                        <th colspan="2"><?php echo h(__('Settings')); ?></th>
                                        <th colspan="2"><?php echo h(__('Ignore')); ?></th>
                                    </tr>
                                    <tr>
                                        <th><?php echo h(__('Reviwer')); ?></th>
                                        <th><?php echo h(__('Approver')); ?></th>
                                        <th><?php echo h(__('HOD')); ?></th>
                                        <th><?php echo h(__('Admin')); ?></th>
                                        <th width="300px"><?php echo h(__('Designation')); ?></th>
                                        <th width="300px"><?php echo h(__('Users')); ?></th>
                                        <th><?php echo h(__('Publisher')); ?></th>
                                        <th width="290"><?php echo h(__('Mode')); ?><br /><small style="font-weight:400">Record should be open in View or Edit mode.</small></th>
                                        <th width="260"><?php echo h(__('Type')); ?><br /><small style="font-weight:400">Everyone should approve the record or any of the approver can approve?</small></th>
                                        <th width="260"><?php echo h(__('Department')); ?><br /><small style="font-weight:400">Ignore department while fetching the approver list</small> </th>
                                        <th width="260"><?php echo h(__('Branch')); ?><br /><small style="font-weight:400">Ignore branch while fetching the approver list</small> </th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php $i = 0;?>
                                    <?php foreach($this->request->data['ApprovalStep'] as $approvalStep){ ?>
                                        <tr class="colrows thiscol<?php echo $i?>">
                                        <td>
                                            <?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.id',array('class'=>'form-control','label'=>false,'default'=>$approvalStep['id'],'required'=>$required)) ?>
                                            <?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.process_step',array('class'=>'form-control approval-step-number','label'=>false,'default'=>$approvalStep['process_step'],'required'=>$required)) ?></td>
                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.title',array('class'=>'form-control','label'=>false,'default'=>$approvalStep['title'],'required'=>$required)) ?></td>
                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.comments',array('rows'=>2, 'class'=>'form-control','default'=>$approvalStep['comments'],'label'=>false,'required'=>$required)) ?></td>
                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.who_can_approve', array('type'=>'select', 'label'=>false, 'class'=>'form-control', 'options'=>array('creator'=>__('Creator'), 'respondent'=>__('Respondent / Approvers'), 'any'=>__('Any')), 'value'=>($approvalStep['who_can_approve'] ?? 'respondent'))); ?></td>

                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_reviwers',array('checkbox'=>'checkbox','default'=>$approvalStep['send_to_reviwers'], 'label'=>false,
                                            'onchange'=>'udpatecheck('.$i.',"reviewer",this);')) ?></td>

                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_approvers',array('checkbox'=>'checkbox','default'=>$approvalStep['send_to_approvers'], 'label'=>false,
                                            'onchange'=>'udpatecheck('.$i.',"publisher",this);')) ?></td>

                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_department_hod',array('checkbox'=>'form-control', 'default'=>$approvalStep['send_to_department_hod'], 'label'=>false,
                                            'onchange'=>'udpatecheck('.$i.',"hods",this);')) ?></td>

                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_admins',array('checkbox'=>'checkbox','default'=>$approvalStep['send_to_admins'], 'label'=>false,
                                            'onchange'=>'udpatecheck('.$i.',"admins",this);')) ?></td>

                                        <?php $selectedDesignations = json_decode($approvalStep['send_to_designation'], true); if(!is_array($selectedDesignations)) $selectedDesignations = array_filter(array($approvalStep['send_to_designation'])); $flatSelectedDesignations = array(); array_walk_recursive($selectedDesignations, function($designation) use (&$flatSelectedDesignations){ $flatSelectedDesignations[] = $designation; }); ?>
                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_designation',array('name'=>'data[ApprovalStep][steps]['.$i.'][send_to_designation][]', 'class'=>'form-control', 'multiple'=>true, 'options'=>$PublishedDesignationList, 'selected'=>$flatSelectedDesignations, 'label'=>false,
                                            'onchange'=>'udpatecheck('.$i.',"designation",this);')) ?></td>
                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_users[]',array('name'=>'data[ApprovalStep][steps]['.$i.'][send_to_users][]', 'class'=>'form-control', 'multiple', 'selected'=>json_decode($approvalStep['send_to_users'],true), 'options'=>$PublishedUserList, 'label'=>false,'onchange'=>'udpatecheck('.$i.',"users",this);')) ?></td>

                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.send_to_publishers',array('checkbox'=>'checkbox','default'=>$approvalStep['send_to_publishers'], 'label'=>false,
                                            'onchange'=>'udpatecheck('.$i.',"publisher",this);')) ?></td>

                                        <?php
                                        if($approvalStep['approval_mode'] == 0)$val = $approvalStep['approval_mode'];
                                        else $val = 1;
                                        ?>

                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.approval_mode',array('class'=>'','type'=>'radio', 'legend'=>false, 'options'=>array(0=>__('View Only'),1=>__('Edit')),'default'=>$val)) ?></td>

                                        <?php
                                        if($approvalStep['approval_type'] == 0)$val = $approvalStep['approval_type'];
                                        else $val = 1;
                                        ?>
                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.approval_type',array('class'=>'', 'type'=>'radio', 'legend'=>false, 'options'=>array(0=>__('All'),1=>__('Any')),'default'=>$val));?></td>

                                        <?php
                                        if($approvalStep['ignore_department'] == 0)$val = $approvalStep['ignore_department'];
                                        else $val = 1;
                                        ?>
                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.ignore_department',array('class'=>'','type'=>'radio', 'legend'=>false, 'options'=>array(0=>__('Yes'),1=>__('No')),'default'=>$val));?></td>

                                        <?php
                                        if($approvalStep['ignore_branch'] == 0)$val = $approvalStep['ignore_branch'];
                                        else $val = 1;
                                        ?>
                                        <td><?php echo $this->Form->input('ApprovalStep.steps.'.$i.'.ignore_branch',array('class'=>'','type'=>'radio', 'legend'=>false, 'options'=>array(0=>__('Yes'),1=>__('No')),'default'=>$val));?></td>
                                        <td>
                                            <?php echo $this->Form->postLink('<i class="fa fa-minus btn-remove-record"></i>',
                                            array('controller'=>'approval_steps','action'=>'delete',$approvalStep['id']),
                                            array('confirm'=>__('Are you sure you want to delete this record?'),'class'=>'btn btn-xs btn-default','escape'=>false));
                                            ?>
                                        </td>
                                    </tr>
                                    <?php $i++; }?>

                            </tbody>
                            <footer>
                                <tr><td colspan="16" class="text-right"><?php echo $this->Html->link(__('Add'),'#',array('onClick'=>'addrows('.$i.')'))?></td></tr>
                            </footer>
                        </table>
                    </div>
                </div>
            </div>
            <?php
            echo $this->Form->input('id');
            echo $this->Form->hidden('num_cnt',array('default'=>$i,'type'=>'number'));
            echo $this->Form->hidden('History.pre_post_values', array('value'=>json_encode($this->data)));
            echo $this->Form->input('branchid', array('type' => 'hidden', 'value' => $this->Session->read('User.branch_id')));
            echo $this->Form->input('departmentid', array('type' => 'hidden', 'value' => $this->Session->read('User.department_id')));
            echo $this->Form->input('master_list_of_format_id', array('type' => 'hidden', 'value' => $documentDetails['MasterListOfFormat']['id']));
            ?>


            <div class="">
                <?php echo $this->Form->submit(__('Submit'), array('div' => false, 'class' => 'btn btn-primary btn-success','id'=>'submit_id')); ?>
                <?php echo $this->Html->image('indicator.gif', array('id' => 'submit-indicator')); ?>
                <?php echo $this->Form->end(); ?>

                <?php echo $this->Js->writeBuffer();?>
            </div>
        </div>
        <script>
            $("[name*='date']").datepicker({
                changeMonth: true,
                changeYear: true,
                dateFormat:'yy-mm-dd',
            }); </script>
    </div>
</div>
<script>
    $.validator.setDefaults({
        ignore: null,
        errorPlacement: function(error, element) {
            if(element.is('select.form-control.error')){
                $(element).next().after(error);
            }else{
                $(element).after(error);
            }
        },
    });

    $().ready(function() {
        jQuery.validator.addMethod("greaterThanZero", function(value, element) {
            return this.optional(element) || (parseFloat(value) > 0);
        }, <?php echo json_encode(__('Please select the value'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);

        $('#ApprovalProcessEditForm').validate({
            rules: {

            }
        });

        $("#submit-indicator").hide();
        $("#submit_id").click(function(){
            if($('#ApprovalProcessEditForm').valid()){
                $("#submit_id").prop("disabled",true);
                $("#submit-indicator").show();
                $('#ApprovalProcessEditForm').submit();
            }

        });


    });

    function udpatecheck(i, selectedchoice, el) {
        var $container = $('.thiscol' + i);

        // If checkbox triggered
        if ($(el).is(':checkbox')) {

            // Uncheck all checkboxes
            $container.find('input[type="checkbox"]').prop('checked', false);

            // Reset all selects
            $container.find('select').not('[name$="[who_can_approve]"]')
            .val('')
            .trigger('chosen:updated');

            // Optionally re-check current one (if needed)
            $(el).prop('checked', true);
        }

        // If select triggered
        else if ($(el).is('select')) {

            var currentVal = $(el).val();

            // Uncheck all checkboxes
            $container.find('input[type="checkbox"]').prop('checked', false);

            // Reset ALL selects first
            $container.find('select').not('[name$="[who_can_approve]"]')
            .not(el)
            .val('')
            .trigger('chosen:updated');

            // Restore current select value
            $(el)
            .val(currentVal)
            .trigger('chosen:updated');
        }
    }

    function addrows(i){
        var i = parseFloat($("#ApprovalProcessNumCnt").val());
        $.ajax({
            url: "<?php echo Router::url('/', true); ?><?php echo $this->request->params['controller'] ?>/addrows/"+i,
            success: function(data, result) {
                $("#apptble").append(data);
                i = i+1;
                $("#ApprovalProcessNumCnt").val(i);
                $("select").chosen();
            },
        });
    }
</script>
