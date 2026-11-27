<span class="text-success" data-approval-response<?php if (isset($savedApprovalStepId)) { ?>
    data-saved-approval-step-id="<?php echo h($savedApprovalStepId); ?>"<?php } ?>><?php echo h($responseresult ?? ''); ?></span>
