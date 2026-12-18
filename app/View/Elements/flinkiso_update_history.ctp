<?php
$results = array(
    'running' => __('Running'), 'completed' => __('Completed'),
    'completed_with_errors' => __('Completed with SQL errors'), 'failed' => __('Failed')
);
$this->Paginator->options(array('data-updater-history-link' => 'true'));
?>
<div data-updater-history-page="<?php echo (int)$this->Paginator->current(); ?>">
    <?php if (!$history): ?>
        <p><?php echo h(__('No updates have been recorded.')); ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-striped">
                <thead><tr>
                    <th scope="col"><?php echo h(__('Started')); ?></th>
                    <th scope="col"><?php echo h(__('Finished')); ?></th>
                    <th scope="col"><?php echo h(__('Run by')); ?></th>
                    <th scope="col"><?php echo h(__('Result')); ?></th>
                    <th scope="col"><?php echo h(__('Commit and log')); ?></th>
                </tr></thead>
                <tbody>
                    <?php foreach ($history as $item): $run = $item['FlinkisoUpdate']; ?>
                    <tr>
                        <td><?php echo h($run['started_at']); ?></td>
                        <td><?php echo h($run['finished_at'] ?: '—'); ?></td>
                        <td><?php echo h($run['user_name']); ?></td>
                        <td><?php echo h(isset($results[$run['result']]) ? $results[$run['result']] : $run['result']); ?></td>
                        <td>
                            <details>
                                <summary><?php echo h($run['commit_sha'] ? substr($run['commit_sha'], 0, 10) : __('Run details')); ?></summary>
                                <?php if ($run['commit_sha']): ?>
                                    <div><code><?php echo h($run['commit_sha']); ?></code></div>
                                    <?php if (!empty($run['commit_author']) || !empty($run['commit_date'])): ?>
                                        <div><?php echo h(implode(' · ', array_filter(array($run['commit_author'], $run['commit_date'])))); ?></div>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($run['commit_message']): ?><pre><?php echo h($run['commit_message']); ?></pre><?php endif; ?>
                                <?php if ($run['log_path'] && $run['error_log']): ?><code><?php echo h($run['log_path']); ?></code><?php endif; ?>
                                <?php if ($run['error_log']): ?><pre><?php echo h($run['error_log']); ?></pre><?php endif; ?>
                            </details>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <p><?php echo $this->Paginator->counter(array(
        'format' => __('Page {:page} of {:pages}, showing {:current} records out of {:count} total, starting on record {:start}, ending on {:end}')
    )); ?></p>
    <nav aria-label="<?php echo h(__('Update history pages')); ?>">
        <ul class="pagination">
            <li class="previous"><?php echo $this->Paginator->prev('< ' . __('previous'), array(), null, array('class' => 'prev disabled')); ?></li>
            <li><?php echo $this->Paginator->numbers(array('separator' => '')); ?></li>
            <li class="next"><?php echo $this->Paginator->next(__('next') . ' >', array(), null, array('class' => 'next disabled')); ?></li>
        </ul>
    </nav>
</div>
