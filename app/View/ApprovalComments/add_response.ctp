<span class="text-success" data-approval-response<?php if (isset($savedApprovalStepId)) { ?>
    data-saved-approval-step-id="<?php echo h($savedApprovalStepId); ?>"<?php } ?><?php if (isset($savedApprovalStepSender)) { ?>
    data-saved-approval-step-sender="<?php echo h($savedApprovalStepSender); ?>"<?php } ?>><?php echo h($responseresult ?? ''); ?></span>
