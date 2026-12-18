<?php
echo $this->Html->css('flinkiso-updater');
echo $this->Html->script('flinkiso-updater', array('defer' => true));
$stages = array(
    __('Authentication'), __('Connecting to repository'), __('Downloading'),
    __('Checking directory permissions'), __('Running SQL and copying files'), __('Final result')
);
?>
<section class="flinkiso-updater" id="flinkiso-updater"
    data-url="<?php echo h($this->Html->url(array('action' => 'index'))); ?>"
    data-token="<?php echo h($updaterToken); ?>">
    <br />
    <h1><?php echo h(__('FlinkISO Updater')); ?></h1>
    <div class="panel panel-default">
        <div class="panel-body">
            <div class="updater-preview">
                <strong><?php echo h(__('Latest GitHub commit')); ?></strong>
                <p id="updater-commit"><?php echo h(__('Looking up the commit message…')); ?></p>
                <p id="updater-availability" role="status"></p>
            </div>
            <ol class="updater-stage-list" aria-label="<?php echo h(__('Update stages')); ?>">
                <?php foreach ($stages as $index => $stage): ?>
                    <li>
                        <button type="button" class="updater-stage" data-stage="<?php echo $index; ?>"
                            aria-controls="updater-stage-panel" aria-pressed="<?php echo $index === 0 ? 'true' : 'false'; ?>"
                            <?php if ($index !== 0): ?>disabled<?php endif; ?>>
                            <span class="updater-stage-number"><?php echo $index + 1; ?></span>
                            <span class="updater-stage-title"><?php echo h($stage); ?></span>
                        </button>
                    </li>
                <?php endforeach; ?>
            </ol>
            <section id="updater-stage-panel" class="updater-stage-panel" aria-labelledby="updater-stage-heading">
                <h2 id="updater-stage-heading"><?php echo h($stages[0]); ?></h2>
                <pre id="updater-stage-detail"><?php echo h(__('Administrator session verified.')); ?></pre>
            </section>
            <div id="updater-log-path" class="updater-log-path" hidden>
                <strong><?php echo h(__('Server log path')); ?></strong>
                <code></code>
            </div>
            <p id="updater-status" role="status" aria-live="polite"></p>
            <button type="button" id="updater-start" class="btn btn-primary"><?php echo h(__('Back up and update')); ?></button>
        </div>
    </div>
    <section aria-labelledby="updater-history-heading">
        <h2 id="updater-history-heading"><?php echo h(__('Local update history')); ?></h2>
        <p id="updater-history-status" role="status" aria-live="polite"></p>
        <div id="updater-history" tabindex="-1">
            <?php echo $this->element('flinkiso_update_history'); ?>
        </div>
    </section>
</section>
