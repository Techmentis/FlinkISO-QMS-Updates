<?php
$person = $approvalPeople[$personId ?? ''] ?? array();
$name = $person['name'] ?? $fallbackName ?? '';
$designation = $person['designation'] ?? '';
echo h($name);
if ($name !== '' && $designation !== ''):
?>
    <small class="approval-person-designation"><?php echo h($designation); ?></small>
<?php endif; ?>
