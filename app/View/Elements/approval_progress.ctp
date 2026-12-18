<?php
$steps = array_filter((array)($approvalProcess['ApprovalStep'] ?? array()), function ($step) {
    return !empty($step['id']) && (int)($step['publish'] ?? 0) === 1 && empty($step['soft_delete']);
});
$recordId = $record['id'] ?? '';
$isNewRecord = !empty($isNewRecord) && !$recordId;
if (!$steps || (!$recordId && !$isNewRecord)) return;

$singleStep = count($steps) === 1;

$currentId = $isNewRecord ? reset($steps)['id'] : ($record['approval_step_id'] ?? '');
$currentNumber = null;
$latestByStep = array();
foreach ((array)($approvals ?? array()) as $entry) {
    $row = $entry['Approval'] ?? array();
    $stepId = $row['approval_step_id'] ?? '';
    if (!$stepId || !empty($row['soft_delete'])) continue;

    $created = $row['created'] ?? '';
    if (!isset($latestByStep[$stepId]) || $created > $latestByStep[$stepId]['created']) {
        $latestByStep[$stepId] = array(
            'created' => $created,
            'sender' => trim((string)($entry['From']['name'] ?? '')),
            'receiver' => trim((string)($entry['User']['name'] ?? '')),
            'approved' => (int)($row['approval_status'] ?? 0) === 1,
        );
    }
}

foreach ($steps as $step) {
    if ($step['id'] === $currentId) {
        $currentNumber = (int)$step['process_step'];
        break;
    }
}
?>
<div class="approval-progress"<?php if ($recordId): ?> data-approval-steps-for="<?php echo h($recordId); ?>"<?php endif; ?>>
    <ol class="approval-progress__steps" aria-label="<?php echo h(__('Approval progress')); ?>">
        <?php foreach ($steps as $step):
            $history = $latestByStep[$step['id']] ?? array();
            $sender = $history['sender'] ?? '';
            $receiver = $history['receiver'] ?? '';
            $number = (int)$step['process_step'];
            $active = $step['id'] === $currentId;
            $complete = !empty($history['approved']) && ($currentNumber === null || $number < $currentNumber);
        ?>
            <?php if ($singleStep): ?>
                <li class="approval-progress__step<?php if ($sender !== '') echo ' is-complete'; ?>">
                    <span class="approval-progress__number" aria-hidden="true"><i class="fa fa-paper-plane"></i></span>
                    <span class="approval-progress__sender"><?php echo h($sender !== '' ? __('Sender: %s', $sender) : __('Sender')); ?></span>
                </li>
            <?php endif; ?>
            <li class="approval-progress__step<?php echo $active ? ' active' : ($complete ? ' is-complete' : ''); ?>"
                data-approval-progress-step data-approval-step-id="<?php echo h($step['id']); ?>"
                title="<?php echo h($step['title']); ?>"<?php if ($active) echo ' aria-current="step"'; ?>>
                <span class="sr-only"><?php echo h(__('Step %s: %s', $number, $step['title'])); ?></span>
                <span class="approval-progress__number" aria-hidden="true"><?php echo h($number); ?></span>
                <?php if ($singleStep): ?>
                    <span class="approval-progress__sender"><?php echo h($receiver !== '' ? __('Receiver: %s', $receiver) : __('Receiver')); ?></span>
                <?php else: ?>
                    <span class="approval-progress__sender" data-approval-progress-sender><?php echo h($sender); ?></span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
</div>
