<h2><?php echo h($childTableName); ?></h2>
<table class="table table-bordered">
    <tbody>
        <?php foreach ($details as $detail) { ?>
            <tr>
                <th scope="row"><?php echo h($detail['label']); ?></th>
                <td><?php echo nl2br(h((string)$detail['value'])); ?></td>
            </tr>
        <?php } ?>
    </tbody>
</table>
