<?php if(!empty($approvalProcess)){ ?>
    <?php $approvalRecordId = $this->request->data[Inflector::classify($this->request->controller)]['id']
        ?? $this->request->params['pass'][0] ?? ''; ?>
    <div class="box box-default" data-approval-steps-for="<?php echo h($approvalRecordId); ?>">
        <div class="box-header with-border data-header" data-widget="collapse">
            <h3 class="box-title">
                <span class="text-gray-dark"><?php echo $approvalProcess['ApprovalProcess']['title'];?></span>
            </h3>
            <p><?php echo nl2br($approvalProcess['ApprovalProcess']['process_description']);?></p>
        </div>
        <div class="box-body no-padding">
            <ul class="list-group">        	
            <?php foreach($approvalProcess['ApprovalStep'] as $approvalStep){ ?>
                <?php
                    $active = $approvalStep['id'] === ($currentStep['ApprovalStep']['id'] ?? null);
                ?>
                <li class="list-group-item<?php echo $active ? ' active' : ''; ?>"
                    data-approval-step-id="<?php echo h($approvalStep['id']); ?>"<?php if ($active) echo ' aria-current="step"'; ?>>
                    <strong><?php echo $approvalStep['title'];?></strong>
                    <span class="label label-warning hide" data-next-approval-step-label><?php echo h(__('Next step')); ?></span>
                    <span class="label label-warning hide" data-previous-approval-step-label><?php echo h(__('Previous step')); ?></span>
                    <p class="text" style="font-weight: 400"><?php echo nl2br($approvalStep['comments']);?></p>
                </li>   
            <?php } ?>
            </ul>
        </div>
    </div>
<?php } ?>
