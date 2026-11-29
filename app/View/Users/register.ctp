<?php echo $this->Html->script(array('chosen.min', 'jquery.validate.min')); ?>
<div class="main">
    <?php echo $this->Session->flash(); ?>
    <div class="row">
        <div class="col-md-12">
            <div class="panel panel-default">
                <div class="box-header with-border">
                    <h3 class="box-title"><?php echo h(__('Activate your FlinkISO Instance')); ?></h3>
                    <p><?php echo h(__('Enter the email address registered with FlinkISO and choose a password for the first administrator and the starter custom forms.')); ?></p>
                    <p class="text-danger"><?php echo h(__('You can change your department and designation later.')); ?></p>
                </div>
                <div class="panel-body">
                    <div class="row">
                        <div class="col-sm-12 col-md-12">
                            <div class="row">
                                <?php
                                echo $this->Form->create('register', array('url' => array('controller' => 'users', 'action' => 'register')));
                                echo $this->Form->hidden('token', array('value' => $registrationToken)); ?>

                                <div class="col-md-4">
                                    <?php echo $this->Form->input('email', array(
                                        'label' => __('FlinkISO account email'), 'type' => 'email', 'class' => 'form-control',
                                        'autocomplete' => 'email', 'maxlength' => 240, 'required' => true
                                    )); ?>
                                </div>
                                <div class="col-md-4">
                                    <?php echo $this->Form->input('department_id', array(
                                        'label' => __('Department'), 'type' => 'select', 'options' => $departments, 'empty' => __('Select a department'),
                                        'required' => true
                                    )); ?>
                                </div>
                                <div class="col-md-4">
                                    <?php echo $this->Form->input('designation_id', array(
                                        'label' => __('Designation'), 'type' => 'select', 'options' => $designations, 'empty' => __('Select a designation'),
                                        'required' => true
                                    )); ?>
                                </div>
                                <div class="col-md-4">
                                    <?php echo $this->Form->input('password', array(
                                        'label' => __('Password'), 'type' => 'password', 'class' => 'form-control',
                                        'autocomplete' => 'new-password', 'required' => true
                                    )); ?>
                                </div>
                                <div class="col-md-4">
                                    <?php echo $this->Form->input('password_confirmation', array(
                                        'label' => __('Confirm password'), 'type' => 'password', 'class' => 'form-control',
                                        'autocomplete' => 'new-password', 'required' => true
                                    )); ?>
                                </div>
                                <div class="col-md-4">
                                    <br />
                                    <?php echo $this->Form->submit(__('Register'), array('class' => 'btn btn-success btn-lg'));
                                    echo $this->Form->end(); ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
    jQuery(function ($) {
        var form = $('#registerRegisterForm');
        var selects = form.find('select');
        selects.chosen({width: '100%'});

        var validator = form.validate({
            ignore: ':hidden:not(select)',
            rules: {
                'data[register][password_confirmation]': {equalTo: '#registerPassword'}
            },
            errorPlacement: function (error, element) {
                var chosen = element.next('.chosen-container');
                error.insertAfter(chosen.length ? chosen : element);
            }
        });

        selects.on('change', function () {
            validator.element(this);
        });
    });
</script>
