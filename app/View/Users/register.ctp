<div class="main">
    <?php echo $this->Session->flash(); ?>
    <div class="row">
        <div class="col-sm-8 col-md-6">
            <h1><?php echo h(__('Register FlinkISO')); ?></h1>
            <p><?php echo h(__('Enter the email address registered with FlinkISO and choose a password for the first administrator and the starter custom forms.')); ?></p>
            <?php
            echo $this->Form->create('register', array('url' => array('controller' => 'users', 'action' => 'register')));
            echo $this->Form->hidden('token', array('value' => $registrationToken));
            echo $this->Form->input('email', array(
                'label' => __('FlinkISO account email'), 'type' => 'email', 'class' => 'form-control',
                'autocomplete' => 'email', 'maxlength' => 240, 'required' => true
            ));
            echo $this->Form->input('department', array(
                'label' => __('Department'), 'type' => 'text', 'class' => 'form-control',
                'maxlength' => 120, 'required' => true
            ));
            echo $this->Form->input('designation', array(
                'label' => __('Designation'), 'type' => 'text', 'class' => 'form-control',
                'maxlength' => 120, 'required' => true
            ));
            echo '<p class="help-block">' . h(__('You can change your department and designation later.')) . '</p>';
            echo $this->Form->input('password', array(
                'label' => __('Password'), 'type' => 'password', 'class' => 'form-control',
                'autocomplete' => 'new-password', 'required' => true
            ));
            echo $this->Form->input('password_confirmation', array(
                'label' => __('Confirm password'), 'type' => 'password', 'class' => 'form-control',
                'autocomplete' => 'new-password', 'required' => true
            ));
            echo $this->Form->submit(__('Register'), array('class' => 'btn btn-primary'));
            echo $this->Form->end();
            ?>
        </div>
    </div>
</div>
