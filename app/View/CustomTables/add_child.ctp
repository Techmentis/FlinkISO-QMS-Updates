<?php echo $this->Html->script(array('jquery.validate.min', 'jquery-form.min')); ?>
<?php echo $this->fetch('script'); ?>

<?php echo $this->Html->css(array('dragdrop')); ?>
<?php echo $this->fetch('css'); ?>

<style type="text/css">
	#dropHere {padding: 0px;width:100%;height: 736px;border: 1px solid #dddddd;margin: 10px 0;border-radius: 2px;background-image: url('<?php echo Router::url('/', true); ?>img/vline.svg'); background-repeat: repeat-y;background-size: 100% 100%;
	}
</style>
<div id="customTables_ajax">
	<?php echo $this->Session->flash();?>
	<div class="customTables ">
		<?php echo $this->element('nav-header-lists',array('postData'=>array('pluralHumanName'=>__('Custom Tables'),'modelClass'=>'CustomTable','options'=>array(),'pluralVar'=>'customTables'))); ?>

		<div class="row">
			<div class="col-md-12">
				<div class="box box-default collapsed-box">
					<div class="box-header with-border"><h3 class="box-title" style="width:100%"><?php echo h(__('Parent Table Details')); ?></h3>
						<div class="box-tools pull-right">
							<button type="button" class="btn btn-box-tool" data-widget="collapse"><i class="fa fa-plus"></i></button>
						</div>
					</div>
					<div class="box-body">		
						<table class="table table-responsive">
							<tr><th><?php echo h(__('Name')); ?></th><td><?php echo $customTable['CustomTable']['name']?></td></tr>
							<tr><th><?php echo h(__('Table Name')); ?></th><td><?php echo $customTable['CustomTable']['table_name']?></td></tr>
							<tr><th><?php echo h(__('Table Version')); ?></th><td><?php echo $customTable['CustomTable']['table_version']?></td></tr>
							<tr><th><?php echo h(__('Fields')); ?></th><td>
								<ul><?php 
								$fields = json_decode($customTable['CustomTable']['fields'],true);
								foreach($fields as $field){
									echo "<li>" . $field['field_name'] . "</li>";
								}
							?></ul></td></tr>
							<tr><th><?php echo h(__('Linked To')); ?></th><td><ul><?php 
							
							$fields = json_decode($customTable['CustomTable']['fields'],true);
							foreach($fields as $field){
								if($field['linked_to'] != -1){
									echo "<li>".$field['field_name'] . " : <strong>".$field['linked_to']."</strong> </li>";
								}
								
							}				
						?></ul></td></tr>
						<tr><th><?php echo h(__('Status')); ?></th><td><?php echo $customTable['CustomTable']['table_locked']? 'Unlocked':'Locked';?></td></tr>					
					</table>
				</div>
			</div>
		</div>
	</div>

	<div class="nav panel panel-default">
		<div class="customTables form col-md-12">
			<?php echo $this->Form->create('CustomTable',array('role'=>'form','class'=>'form')); ?>
			<div class="row">
				<?php 
				if($this->request->params['named']['qc_document_id'])
					echo "<div class='col-md-12'>".$this->element('qc_doc_header',array('document'=>$qcDocument))."</div>"; 
				else if($this->request->params['named']['process_id'])
					echo "<div class='col-md-12'>".$this->element('process_doc_header',array('document'=>$process))."</div>"; 
				?>
				
				<?php echo "<div class='col-md-4'>".$this->Form->input('name',array('class'=>'form-control','required','default'=>Inflector::Humanize($table_name))) . '</div>'; ?>
				<?php echo "<div class='col-md-3'>".$this->Form->input('table_name',array('class'=>'form-control', 'readonly', 'default'=>$table_name)) . '</div>'; ?>
				<?php echo "<div class='col-md-1'>".$this->Form->input('table_version',array('label'=>__('Version'), 'class'=>'form-control', 'readonly', 'default'=>$table_version)) . '</div>'; ?>
				<?php echo "<div class='col-md-12 hide'>".$this->Form->hidden('fields',array('class'=>'form-control',)) . '</div>'; ?>
				
				<?php echo "<div class='col-md-2'>".$this->Form->input('password',array('type'=>'password', 'class'=>'form-control',)) . '</div>'; ?>
				<?php echo "<div class='col-md-2'>".$this->Form->input('re-password',array('type'=>'password', 'class'=>'form-control',)) . '</div>'; ?>	

				<?php echo "<div class='col-md-12 hide'>".$this->Form->input('description',array('class'=>'form-control',)) . '</div>'; ?>	
				<?php 
				if(!empty($this->request->params['named']['qc_document_id'])){
					echo "<div class='col-md-12 hide'>".$this->Form->input('qc_document_id',array('class'=>'form-control','default'=> $this->request->params['named']['qc_document_id'])) . '</div>';					
				}
				if(!empty($this->request->params['named']['process_id'])){
					echo "<div class='col-md-12 hide'>".$this->Form->input('process_id',array('class'=>'form-control','default'=>$process['Process']['id'])) . '</div>';					
				}
				?>
			</div>			
				<div class="hide">
					<div class="col-md-12">
						<?php echo $this->element('available_forms',array('availableForms'=>$availableForms,'type'=>'child')); ?>
					</div>
				</div>
				<div class="">
					<div class="col-md-12">						
						<?php echo $this->element('custom_forms');?>
						<?php echo $this->element('custom_form_builder_actions'); ?>
					</div>
				</div>
			</div>

			<?php		
			if($this->request->params['named']['qc_document_id']){
				echo $this->Form->hidden('qc_document_id',array('default'=>$this->request->params['named']['qc_document_id']));	
				echo $this->Form->hidden('table_type',array('default'=>0));	
			}else if($this->request->params['named']['process_id']){
				echo $this->Form->hidden('process_id',array('default'=>$this->request->params['named']['process_id']));
				echo $this->Form->hidden('table_type',array('default'=>1));	
			}
			echo $this->Form->hidden('count',array('default'=>1));
			echo $this->Form->hidden('custom_table_id',array('default'=>$this->request->params['named']['custom_table_id']));
			echo $this->Form->hidden('qc_document_id',array('default'=>$this->request->params['named']['qc_document_id']));
			echo $this->Form->hidden('process_id',array('default'=>$this->request->params['named']['process_id']));
			echo $this->Form->hidden('table_name',array('default'=>$tableName));
			echo $this->Form->hidden('History.pre_post_values', array('value'=>json_encode($this->data)));
			echo $this->Form->input('branchid', array('type' => 'hidden', 'value' => $this->Session->read('User.branch_id')));
			echo $this->Form->input('departmentid', array('type' => 'hidden', 'value' => $this->Session->read('User.department_id')));		
			?>


			<div class="">
				<div class="col-md-4">
					<?php echo $this->Form->input('form_layout',array('type'=>'radio','options'=>array(1=>__('Regular'),2=>__('Table')),'default'=>2));?>
				</div>
				<div class="col-md-4">
					<?php echo $this->Form->input('publish', array('label' => __('Publish')));?>
				</div>
				<div class="col-md-4">
					<div class=""><?php echo $this->Form->submit(__('Submit'), array('div' => false, 'class' => 'btn btn-primary btn-success pull-right','id'=>'submit_id')); ?></div>
				</div>
				<?php echo $this->Html->image('indicator.gif', array('id' => 'submit-indicator')); ?>
				<?php echo $this->Form->end(); ?>
				<?php echo $this->fetch('formBuilderCheckout'); ?>

				<?php echo $this->Js->writeBuffer();?>
			</div>
		</div>
	</div>
</div>
<script>
	$(function() {
		$(".sortable").sortable({
			revert: true
		});
	});

	function addrow(f){
		var f = parseInt($("#CustomTableCount").val());
		f = f + 1;
		$.ajax({
			url: "<?php echo Router::url('/', true); ?><?php echo $this->request->params['controller'] ?>/add_fields/"+f,
			success: function(data, result) {						    		
				$("#fieldstable").append(data);
				$("#CustomTableCount").val(f);
				var rowCount = $('#fieldstable tr').length;
				if(rowCount > 1){
					$("#1stbtn").hide()
				}
			},
		});	
	}

	function delrow(f){
		$("#"+f+"_tr").remove();
		var rowCount = $('#fieldstable tr').length;		
		if(rowCount == 2){
			$("#1stbtn").show()
		}
	}

	var escapeRegExp = function(strToEscape) {
	    // Escape special characters for use in a regular expression
		return strToEscape.replace(/[\-\[\]\/\{\}\(\)\*\+\?\.\\\^\$\|]/g, "\\$&");
	};

	function cleanname(name,id,f){

		$("#newID"+f).removeClass(' fieldholder').addClass(' fieldholderok');

		var path = name;
		path1 = path.trim();
		str1 = path1.replace('/','_');		
		str2 = str1.replace('.','');
		str3 = str2.replace(/[` ~!@#$%^&*()|+\-=?;:'",.<>\{\}\[\]\\]/gi,'_');		
		str4 = str3.replace(/__/g,'_');
		str5 = str4.replace(/\s/g,'');		
		str6 = str5.replace(/\//g,'/');
		str7 = str6.replace(/--/g,'-');		
		str8 = escapeRegExp(str7);
		

		let str = str8;
		if(str.charAt(str.length-1) == "_"){
			str = str.substring(0, str.length - 1);
		}

		str = str.toLowerCase();
		
		$("#"+id).val(str);

		if($("#"+id).val != ''){
			$("#CustomTableFields"+f+"FieldType").prop("greaterThanZero", function(value, element) {
			}, <?php echo json_encode(__('Please select the value'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);


			$("#CustomTableFields"+f+"Length").prop('required',true);			
		}

		let llabel = str8;
		label = llabel.replace(/_/g,' ');
		
		$("#CustomTableFields"+f+"FieldLabel").val(label);		
		
		$("label[for='CustomTableFields"+f+"Dummy']").text(label);
		$(".radio"+f).find('legend').text(label);
		$(".date"+f).prev('label').text(label);
		$(".datetime"+f).prev('label').text(label);
		$(".checkbox"+f).find('legend').text(label);

	}

	
	function getfields(model,f){		
		// $('#'+f+'_div').load('<?php echo Router::url('/', true); ?>custom_tables/get_linked_to_fields/model:'+ model+'/f:'+f);
	}

	function typelength(val,f){			
		if($("#CustomTableFields"+f+"DisplayType").val() != 4){
			$("#CustomTableFields"+f+"Length").val(36);			
			$("#CustomTableFields"+f+"FieldType").val(0).trigger('chosen:updated');	
		}else{
			$("#CustomTableFields"+f+"Length").val("");			
			$("#CustomTableFields"+f+"FieldType").val(1).trigger('chosen:updated');	
		}
		
	}
	
	$.validator.setDefaults({
		ignore: null,
		errorPlacement: function(error, element) {
			$(element).after(error);
		},
	});
	
	$().ready(function() {     	

		jQuery.validator.addMethod("greaterThanZero", function(value, element) {
			return this.optional(element) || (parseInt(value) != -1);
		}, <?php echo json_encode(__('This field is required.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);

		jQuery.validator.addMethod("varchar", function(value, element) {
			return this.optional(element) || (parseFloat(value) < 256);
		}, "Max 255");

		jQuery.validator.addMethod("int", function(value, element) {
			return this.optional(element) || (parseFloat(value) < 12);
		}, "Max 11");

		jQuery.validator.addMethod("float", function(value, element) {
			return this.optional(element) || (parseFloat(value) != "11,2");
		}, "Only 11,2");

		jQuery.validator.addMethod("tinyint", function(value, element) {
			return this.optional(element) || (parseFloat(value) == 1);
		}, "Max 1");

		$('#CustomTableAddChildForm').validate();	

		$('select').each(function() {	
			if($(this).prop('required') == true){
				$(this).rules('add', {
					greaterThanZero: true
				});
			}
			
		});

		function check_multiple_defaults(ckid){
			var i = 0;
			$(".default_field input[type=checkbox]").each(function(val){                    
				var id;
				var ck;
				id = this.id;
				ck = $("#"+id).prop('checked');           
				if(ck == true){
					i++;
				}

			});           
			

			if(i != 1){
				alert(<?php echo json_encode(__('You must add one default field. Only one default field is allowed.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
				$("#"+ckid).prop('checked',false);
				return false;
			}else{
				
			}
			
		}


		$("#submit-indicator").hide();
		$("#submit_id").click(function(){        	
			var result;
			result = check_multiple_defaults();
			if(result == false){        		
				return false;        	
				e.preventDefault();	
			}

			if($('#CustomTableAddChildForm').valid()){
				$("#submit_id").prop("disabled",true);
				$("#submit-indicator").show();
				$('#CustomTableAddChildForm').submit();
			}else{
				
			}

		});
	});    

</script>
