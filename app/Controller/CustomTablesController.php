<?php
App::uses('AppController', 'Controller');
App::uses('Folder', 'Utility');
App::uses('File', 'Utility');
App::uses('Cache', 'Cache');
/**
 * CustomTables Controller
 *
 * @property CustomTable $CustomTable
 * @property PaginatorComponent $Paginator
 */
class CustomTablesController extends AppController {
    /**
     * Components
     *
     * @var array
     */
    public $components = array('Paginator','AvailableForms','CreateModel', 'CreateView', 'CreateChildModel');

    protected $_moduleRuleRebuild = false;
    private $_validatedDateRangeTables = array();

    public $reserved_fields = array("id", "prepared_by", "approved_by", "created", "modified", "sr_no", "qc_document_id", "file_id", "file_key", "parent_id", "additional_files", "approval_step_id", "created_by", "modified_by", "status_user_id", "record_status", "branchid", "departmentid", "company_id", "soft_delete", "process_id", "publish", "custom_table_id");

    public function beforeFilter(){
        // ONLYOFFICE sends signed callbacks outside the editor's browser session.
        if ($this->action === 'save_rec_doc') return;
        if (in_array($this->action, array('save_doc', 'save_custom_table_doc'), true)
            && isset($this->request->params['named']['builder_signature'])) return;
        $this->_check_login();
        // These actions concern shared record lists or user access, rather than
        // executable form definitions. Every builder endpoint requires the role.
        $nonBuilderActions = array('index', 'child', 'custom_table_list', 'update_access', 'updateaccess', 'last_updated_record', 'reports', 'linked_child_record');
        if(!in_array($this->action, $nonBuilderActions, true)) $this->_require_super_user();
        parent::beforeFilter();

        $passwordActions = array('recreate', 'recreate_child', 'add_child', 'update_field', 'update_child_field', 'save_scripts', 'update_tab_settings', 'update_child_form_settings', 'rebuild_module');
        if(in_array($this->action, $passwordActions, true)){
            $id = !empty($this->request->params['pass'][0]) ? $this->request->params['pass'][0] : null;
            if(!$id && !empty($this->request->data['CustomTable']['id'])) $id = $this->request->data['CustomTable']['id'];
            if(!$id && !empty($this->request->params['named']['custom_table_id'])) $id = $this->request->params['named']['custom_table_id'];
            if(!empty($this->request->data['CustomTable']['id']) && (string)$this->request->data['CustomTable']['id'] !== (string)$id){
                throw new BadRequestException(__('The submitted form does not match the requested form.'));
            }
            if ($this->action === 'rebuild_module' && $this->request->is('post')) {
                try {
                    $module = $this->_rule_module_tables($id);
                } catch (NotFoundException $e) {
                    $this->_availability_json(false, $e->getMessage(), 404)->send();
                    $this->_stop();
                }
                $id = $module['root']['id'];
            }
            $isRecreate = in_array($this->action, array('recreate', 'recreate_child'), true);
            $recreateSubmit = $isRecreate && ($this->request->is('post') || $this->request->is('put'));
            if(!$this->_has_form_password_access($id, $recreateSubmit)){
                if ($id && $this->action === 'rebuild_module' && $this->request->is('ajax') && $this->request->is('post')) {
                    $this->response->type('json');
                    $this->response->statusCode(403);
                    $this->response->body(json_encode(array(
                        'success' => false,
                        'message' => __('Unlock this form with its password, then retry Rebuild Module.'),
                        'password_required' => true
                    )));
                    $this->response->send();
                    $this->_stop();
                }
                if($this->request->is('get') && !$this->request->is('ajax')){
                    return $this->redirect(array('action'=>'unlock', $id, 'next_action'=>$this->action));
                }
                throw new ForbiddenException(__('Unlock this form with its password before re-creating or modifying it.'));
            }
            if ($isRecreate) {
                $grantKey = 'FormPassword.' . $id;
                $grant = $this->Session->read($grantKey);
                if ($this->request->is('get')) {
                    $grant['recreate_open'] = true;
                } elseif ($recreateSubmit) {
                    $grant['expires'] = time() + 1800;
                }
                $this->Session->write($grantKey, $grant);
            }
        }
    }
    
    public function _get_system_table_id() {
        $this->loadModel('SystemTable');
        $this->SystemTable->recursive = - 1;
        $systemTableId = $this->SystemTable->find('first', array('conditions' => array('SystemTable.system_name' => $this->request->params['controller'])));
        return $systemTableId['SystemTable']['id'];
    }

    private function _approval_steps_for_table($customTable) {
        $approvalProcessId = isset($customTable['CustomTable']['approval_process_id']) ? $customTable['CustomTable']['approval_process_id'] : null;
        if(empty($approvalProcessId)) return array();

        $this->loadModel('ApprovalStep');
        return $this->ApprovalStep->find('all', array(
            'recursive' => -1,
            'conditions' => array(
                'ApprovalStep.approval_process_id' => $approvalProcessId,
                'ApprovalStep.publish' => 1,
                'ApprovalStep.soft_delete' => 0
            ),
            'fields' => array('ApprovalStep.id', 'ApprovalStep.title', 'ApprovalStep.process_step'),
            'order' => array('ApprovalStep.process_step' => 'ASC')
        ));
    }

    private function _encode_field_approval_step_rules($rules) {
        for($decodePass = 0; $decodePass < 3 && is_string($rules); $decodePass++){
            $decodedRules = json_decode($rules, true);
            if(json_last_error() !== JSON_ERROR_NONE) break;
            $rules = $decodedRules;
        }
        if(!is_array($rules)) return json_encode(array());

        $clean = array();
        foreach($rules as $stepId => $access){
            if($stepId !== '' && in_array($access, array('editable', 'readonly', 'hidden'), true)){
                $clean[$stepId] = $access;
            }
        }
        return json_encode($clean);
    }

    private function _encode_field_approval_step_required($steps) {
        App::uses('TabAccessPolicy', 'Lib');
        $required = array_filter(TabAccessPolicy::decode($steps), function ($value) {
            return in_array($value, array(1, '1', true), true);
        });
        return json_encode(array_fill_keys(array_keys($required), 1));
    }

    private function _encode_field_editors($editors) {
        for($decodePass = 0; $decodePass < 3 && is_string($editors); $decodePass++){
            $decodedEditors = json_decode($editors, true);
            if(json_last_error() !== JSON_ERROR_NONE) break;
            $editors = $decodedEditors;
        }
        if(!is_array($editors)) $editors = array();
        $editors = array_values(array_filter($editors, function($editor){
            return $editor !== '' && $editor !== 0 && $editor !== '0';
        }));
        return json_encode($editors);
    }
    public function _commons($creator = null) {
        if ($this->action == 'view' || $this->action == 'recreate') $this->set('approvals', $this->get_approvals());

        

        $preparedBies = $approvedBies = $this->CustomTable->PreparedBy->find('list', array('conditions' => array('PreparedBy.publish' => 1, 'PreparedBy.soft_delete' => 0)));
        $createdBies = $modifiedBies = $this->CustomTable->CreatedBy->find('list', array('conditions' => array('CreatedBy.publish' => 1, 'CreatedBy.soft_delete' => 0)));
        $qcDocuments = $this->CustomTable->QcDocument->find('list', array('conditions' => array('QcDocument.publish' => 1, 'QcDocument.soft_delete' => 0)));
        $users = $this->_get_user_list();
        $approvers = $this->_get_approver_list();
        $designations = $this->_get_designation_list();
        $this->set(compact('companies', 'preparedBies', 'approvedBies', 'createdBies', 'modifiedBies','users','approvers','designations'));
        $count = $this->CustomTable->find('count');
        $publish = $this->CustomTable->find('count', array('conditions' => array('CustomTable.publish' => 1)));
        $unpublish = $this->CustomTable->find('count', array('conditions' => array('CustomTable.publish' => 0)));
        $fieldTypes = $this->CustomTable->customArray['fieldTypes'];
        $displayTypes = $this->CustomTable->customArray['displayTypes'];
        //get all tables
        $controllers = array();
        $aCtrlClasses = App::objects('controller');
        $skip = array('AppController', 'ApprovalsController', 'ApprovalCommentsController', 'CustomTablesController', 'FilesController', 'RecordsController', 'UserSessionsController');
        foreach ($aCtrlClasses as $controller) {
            if (!in_array($controller, $skip)) {
                $controller = str_replace('Controller', '', $controller);
                $name = $this->CustomTable->find('first', array('recursive' => 1, 'conditions' => array('CustomTable.table_name LIKE' => "%" . Inflector::underscore($controller)), 'fields' => array('CustomTable.id', 'CustomTable.name', 'CustomTable.table_version')));
                // App::objects('controller') returns plural controller names, while
                // CustomTableFields.linked_to stores singular CakePHP model names.
                $modelName = Inflector::classify(Inflector::singularize($controller));
                if ($name) {
                    $linkedTos[$modelName] = $name['CustomTable']['name'] . " ver " . $name['CustomTable']['table_version'];
                } else {
                    $linkedTos[$modelName] = $modelName;
                }
            }
        }

        $customArray = $this->CustomTable->customArray;
        $dataTypes = array('text','phone','email','textarea','checkbox','radio','dropdown-s','dropdown-m','date','datetime','number','file');
        $bootstrapSizes = array(1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12);
        $this->set(compact('count', 'publish', 'unpublish', 'fieldTypes', 'bootstrapSizes', 'linkedTos', 'displayTypes', 'qcDocuments','dataTypes','customArray'));
        // add creator
        if ($this->request->params['named']['approval_id']) {
            $this->get_approval($this->request->params['named']['approval_id'], $creator);
            $this->_get_approval_comnments($this->request->params['named']['approval_id'], $creator);
        }
        $this->_get_approver_list($creator);
        $processes = $this->CustomTable->Process->find('list', array('recursive' => -1, 'conditions' => array()));
        $standards = $this->CustomTable->QcDocument->Standard->find('list', array('recursive' => -1, 'conditions' => array('Standard.publish'=>1)));
        $clauses = $this->CustomTable->QcDocument->Standard->Clause->find('list', array('recursive' => -1, 'conditions' => array()));
        $departments = $this->_get_department_list();
        $branches = $this->_get_branch_list();
        $usernames = $this->_get_usernames();
        $schedules = $this->CustomTable->QcDocument->Schedule->find('list');
        $approvalProcesses = $this->CustomTable->ApprovalProcess->find('list');
        $this->set(compact('processes','standards','clauses','departments','branches','schedules','approvalProcesses'));
        $reserved_fields = array("id", "name", "prepared_by", "approved_by", "created", "modified", "sr_no", "qd_document_id", "file_id", "file_key" ,"created_by" ,"modified_by" ,"status_user_id" ,"record_status" ,"branchid" ,"departmentid" ,"company_id" ,"soft_delete" ,"process_id");

        $this->set('branches', $branches);
        $this->set('departments', $departments);
        $this->set('designations', $designations);
        $this->set('usernames', $usernames);

    }
    /**
     * index method
     *
     * @return void
     */
    public function index() {
        if($this->request->params['named']['qc_document_id']){
            $accessConditions = array('CustomTable.qc_document_id'=>$this->request->params['named']['qc_document_id']);
        }else{
            $accessConditions = array();
        }

        if ($this->request->is('post')) {
            $tablesearch = array(
                'OR'=>array(
                    'CustomTable.table_name LIKE' => '%'.$this->request->data['search'].'%',
                    'CustomTable.name LIKE' => '%'.$this->request->data['search'].'%')
                );                
        }else{
            $tablesearch = array();
        }

        $conditions = $this->_check_request();
        $tableType = (int)($this->request->params['named']['table_type'] ?? 4);
        $showChildRows = !in_array($tableType, array(2, 3, 5), true);

        $this->CustomTable->virtualFields = array(
            'linked' => 'select count(*) from `custom_tables` where `custom_tables`.`custom_table_id` LIKE CustomTable.id ',
            'childDoc' => 'select count(*) from `qc_documents` where QcDocument.parent_document_id LIKE `qc_documents`.id ',
            'srct' => $this->_qc_document_access_virtual_field(),
            'user_access' => $this->_custom_table_access_virtual_field()
        );

        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $tableAccessConditions = array(
                'CustomTable.srct >' => 0,
                'CustomTable.user_access >' => 0
            );
            $documentAccessValues = array(
                'QcDocument.departments' => $this->Session->read('User.department_id'),
                'QcDocument.branches' => $this->Session->read('User.branch_id'),
                'QcDocument.user_id' => $this->Session->read('User.id'),
                'QcDocument.editors' => $this->Session->read('User.id')
            );
            foreach($documentAccessValues as $field => $value){
                if($value !== null && $value !== '') {
                    $tableAccessConditions[] = $this->_qc_document_json_member_sql($field, $value);
                }
            }
            $accessConditions[] = array('OR'=>$tableAccessConditions);
        }else{
            $accessConditions[] = array();
        }

        if($this->request->params['named']['standard_id']){
            $accessConditions[] = array(
                'QcDocument.standard_id'=>$this->request->params['named']['standard_id']
            );
        }
        
        $indexConditions = array($accessConditions, $conditions, $tablesearch);
        $showChildRows = $showChildRows && !$tablesearch && empty($this->request->params['named']['qc_document_id']);
        if($tableType === 1){
            $indexConditions[] = array('QcDocument.parent_document_id' => -1);
        }elseif(in_array($tableType, array(2, 3), true)){
            $indexConditions[] = array('CustomTable.table_type' => $tableType);
        }elseif($tableType === 5){
            $indexConditions[] = array(
                'CustomTable.table_type !=' => 2,
                'OR' => array('TRIM(CustomTable.custom_table_id)' => '', 'CustomTable.custom_table_id' => null),
                'QcDocument.parent_document_id NOT IN' => array('', '-1')
            );
        }else{
            $this->request->params['named']['table_type'] = 4;
            $indexConditions[] = array('CustomTable.table_type' => $showChildRows ? array(0, 1) : array(0, 1, 2));
        }
        if($showChildRows){
            $indexConditions[] = array('OR' => array(
                'TRIM(CustomTable.custom_table_id)' => '',
                'CustomTable.custom_table_id' => null
            ));
            $indexConditions[] = array('OR' => array(
                'QcDocument.parent_document_id' => array('', '-1'),
                'QcDocument.parent_document_id IS NULL'
            ));
        }
        $this->paginate = array(
            'order' => array('CustomTable.name' => 'ASC'),
            'conditions' => $indexConditions
        );
        $this->CustomTable->recursive = 0;
        $customTables = $this->paginate();
        if($showChildRows && $customTables){
            $parentIds = Hash::extract($customTables, '{n}.CustomTable.id');
            $documentIds = array_values(array_filter(Hash::extract($customTables, '{n}.QcDocument.id')));
            $childConditions = array(array(
                'CustomTable.table_type' => 2,
                'CustomTable.custom_table_id' => $parentIds
            ));
            if($documentIds){
                $childConditions[] = array(
                    'CustomTable.table_type !=' => 2,
                    'OR' => array('TRIM(CustomTable.custom_table_id)' => '', 'CustomTable.custom_table_id' => null),
                    'QcDocument.parent_document_id' => $documentIds
                );
            }
            $children = $this->CustomTable->find('all', array(
                'recursive' => 0,
                'conditions' => array($accessConditions, $conditions, array('OR' => $childConditions)),
                'order' => array('CustomTable.name' => 'ASC')
            ));
            $childTables = array();
            $childDocuments = array();
            foreach($children as $child){
                $child['isChildRow'] = true;
                if((int)$child['CustomTable']['table_type'] === 2){
                    $childTables[$child['CustomTable']['custom_table_id']][] = $child;
                }else{
                    $childDocuments[$child['QcDocument']['parent_document_id']][] = $child;
                }
            }
            $rows = array();
            $shown = array();
            $pageIds = array_fill_keys($parentIds, true);
            foreach($customTables as $parent){
                $rows[] = $parent;
                $children = array_merge(
                    $childTables[$parent['CustomTable']['id']] ?? array(),
                    $childDocuments[$parent['QcDocument']['id'] ?? ''] ?? array()
                );
                foreach($children as $child){
                    $id = $child['CustomTable']['id'];
                    if(isset($shown[$id]) || isset($pageIds[$id])) continue;
                    $rows[] = $child;
                    $shown[$id] = true;
                }
            }
            $customTables = $rows;
        }

        $this->set('customTables', $customTables);
        $schedules = $this->CustomTable->QcDocument->Schedule->find('list');
        $customArray = $this->CustomTable->customArray;
        $this->set(array('schedules'=>$schedules,'customArray'=>$customArray));
        $this->_get_count();
        $standards = $this->CustomTable->QcDocument->Standard->find('list', array('recursive' => -1, 'conditions' => array('Standard.publish'=>1)));
        $this->set('standards',$standards);
        // table count
        foreach($standards as $standard_id => $standard_name){
            $cTableCount[$standard_id] = $this->CustomTable->find('count',array('conditions'=>array('QcDocument.standard_id'=>$standard_id)));
        }
        $this->set('cTableCount',$cTableCount);

        if ($this->request->is('post')) {
            $this->layout = "ajax";
        }
    }
    
    public function linked_child_record($id = null) {
        if (!$this->request->is('get')) throw new MethodNotAllowedException();
        $this->response->disableCache();

        $companyId = $this->Session->read('User.company_id');
        $childTableId = $this->request->params['named']['child_table_id'] ?? null;
        if (!$id || !$childTableId || !$companyId) throw new NotFoundException(__('Record unavailable.'));

        $child = $this->CustomTable->find('first', array('recursive'=>-1, 'conditions'=>array(
            'CustomTable.id'=>$childTableId, 'CustomTable.company_id'=>$companyId,
            'CustomTable.soft_delete'=>0
        )));
        if (empty($child['CustomTable']['custom_table_id'])) throw new NotFoundException(__('Record unavailable.'));
        $child = $child['CustomTable'];
        // Older inline child tables can retain their parent's table type.
        if ((int)$child['table_type'] !== 2 && strpos($child['table_name'], 'chd_') !== 0) {
            throw new NotFoundException(__('Record unavailable.'));
        }
        $parent = $this->CustomTable->find('first', array('recursive'=>-1, 'conditions'=>array(
            'CustomTable.id'=>$child['custom_table_id'], 'CustomTable.company_id'=>$companyId,
            'CustomTable.soft_delete'=>0
        )));
        if (empty($parent['CustomTable'])) throw new NotFoundException(__('Record unavailable.'));
        $parent = $parent['CustomTable'];

        if (!$this->_is_super_user() && !$this->Session->read('User.is_mr')) {
            $userId = $this->Session->read('User.id');
            $parentViewers = json_decode((string)$parent['viewers'], true);
            $childViewers = json_decode((string)$child['viewers'], true);
            if (!in_array($userId, (array)$parentViewers, true)
                || (!empty($childViewers) && !in_array($userId, (array)$childViewers, true))) {
                throw new ForbiddenException(__('You do not have access to this record.'));
            }
        }

        $childModel = ClassRegistry::init(Inflector::classify($child['table_name']));
        $parentModel = ClassRegistry::init(Inflector::classify($parent['table_name']));
        $row = $childModel->find('first', array('recursive'=>-1, 'conditions'=>array(
            $childModel->alias.'.id'=>$id, $childModel->alias.'.company_id'=>$companyId,
            $childModel->alias.'.soft_delete'=>0
        )));
        $record = $row[$childModel->alias] ?? array();
        if (empty($record['parent_id']) || !$parentModel->find('count', array('recursive'=>-1, 'conditions'=>array(
            $parentModel->alias.'.id'=>$record['parent_id'], $parentModel->alias.'.company_id'=>$companyId,
            $parentModel->alias.'.soft_delete'=>0
        )))) throw new NotFoundException(__('Record unavailable.'));

        $details = array();
        foreach ((array)json_decode($child['fields'], true) as $field) {
            $name = $field['field_name'] ?? '';
            $type = (int)($field['display_type'] ?? 0);
            if (!array_key_exists($name, $record) || in_array($type, array(5, 6, 7, 8, 9, 10), true)) continue;
            $label = $field['field_label'] ?? '';
            if ($this->_isBase64Encoded($label)) $label = base64_decode($label);
            $value = $record[$name];
            if ($type === 3 && $value !== null && $value !== '') {
                $alias = Inflector::classify(str_replace('_id', '', $name));
                if (isset($childModel->belongsTo[$alias])) {
                    $linkedModel = $childModel->{$alias};
                    $conditions = array($linkedModel->alias.'.'.$linkedModel->primaryKey=>$value);
                    if ($linkedModel->hasField('company_id')) $conditions[$linkedModel->alias.'.company_id'] = $companyId;
                    $displayValue = $linkedModel->field($linkedModel->displayField, $conditions);
                    if ($displayValue !== false) $value = $displayValue;
                }
            } elseif (in_array($type, array(2, 4), true)) {
                $values = json_decode((string)$value, true);
                if (is_array($values)) $value = implode(', ', array_filter($values, 'is_scalar'));
            }
            $details[] = array('label'=>$label ?: Inflector::humanize($name), 'value'=>$value);
        }
        $this->set(array('childTableName'=>$child['name'], 'details'=>$details));
    }

    public function child($custom_table_id = null) {
        $conditions = $this->_check_request();
        $this->paginate = array('order' => array('CustomTable.name' => 'ASC'), 'conditions' => array($conditions, 'CustomTable.custom_table_id' => $this->request->params['named']['custom_table_id']));
        $this->CustomTable->recursive = 0;
        $customTables = $this->paginate();
        $this->set('customTables', $customTables);
        $this->_get_count();
    }
    /**
     * view method
     *
     * @throws NotFoundException
     * @param string $id
     * @return void
     */
    public function view($id = null) {
        if (!$this->CustomTable->exists($id)) {
            throw new NotFoundException(__('Invalid Table'));
        }

        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            if($this->request->is('ajax') == false){
                $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
                $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
            }else{
                echo '<br />' . h(__('You are not authorized to view this form')) . '<br /><br />';
                exit;
            }
        }

        $this->CustomTable->virtualFields = array('linked' => 'select count(*) from `custom_tables` where `custom_tables`.`custom_table_id` LIKE CustomTable.id ',);
        $options = array('recursive'=>0, 'conditions' => array('CustomTable.' . $this->CustomTable->primaryKey => $id));
        $customTable = $this->CustomTable->find('first', $options);
        $this->set('customTable', $this->CustomTable->find('first', $options));
        if ($this->_show_approvals()) {
            $this->loadModel('User');
            $this->User->recursive = 0;
            $userids = $this->User->find('list', array('order' => array('User.name' => 'ASC'), 'conditions' => array('User.publish' => 1, 'User.soft_delete' => 0, 'User.is_approver' => 1)));
            $this->set(array('userids' => $userids));
            $this->set(array('showApprovals' => $this->_show_approvals()));
        }

        if(!$this->_is_super_user() && $customTable['CustomTable']['created_by'] != $this->Session->read('User.id')){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }

        if ($this->request->params['named']['approval_id']) {
            $this->redirect(array('action' => 'recreate', $id, 'approval_id' => $this->request->params['named']['approval_id']));
        }
        
        // check if file exists, if not, add from latest qc file
        $qcDocument = $this->_qc_document_header($customTable['CustomTable']['qc_document_id']);        
        $file_type = $qcDocument['QcDocument']['file_type'];
        $file_name = $qcDocument['QcDocument']['title'];
        $document_number = $qcDocument['QcDocument']['document_number'];
        $document_version = $qcDocument['QcDocument']['revision_number'];        
        $file_name = $document_number . '-' . $file_name . '-' . $document_version;
        $file_name = $this->_clean_table_names($file_name);
        $file_name = $file_name . '.' . $file_type;
        $tableFile = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . 'custom_tables' . DS . $id . DS . $file_name;
        if(!file_exists($tableFile)){
            $qcfile = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . 'qc_documents' . DS . $qcDocument['QcDocument']['id'] . DS . $file_name;;
            if(file_exists($qcfile)){
                // copy file
                copy($qcfile,$tableFile);
            }else{
                $this->set('doc_not_found',true);
            }
        }

        // get branch users
        $this->loadModel('User');
        $this->loadModel('Employee');
        $this->Employee->Behaviors->load('Containable');
        $branchUsers = $this->User->find('list',array('conditions'=>array('User.branch_id'=> json_decode($qcDocument['QcDocument']['branches'],true))));
        $departmentUsers = $this->User->find('list',array('conditions'=>array('User.department_id'=> json_decode($qcDocument['QcDocument']['departments'],true))));
        
        $this->Employee->contain('User.id','User.name');
        $dUsers = $this->Employee->find('all',array(
            'fields'=>array('Employee.id','Employee.designation_id'),
            'recursive'=>0,            
            'conditions'=>array('Employee.designation_id'=> json_decode($qcDocument['QcDocument']['designations'],true))));
        if($dUsers){
            foreach($dUsers as $dusers){
                foreach($dusers['User'] as $duser){
                    $designationUsers[$duser['id']] = $duser['name'];
                }
            }
        }

        $this->set('branchUsers','departmentUsers','designationUsers');
        $this->set('qcDocument', $qcDocument);
        $this->set('process', $this->_process_header($customTable['CustomTable']['process_id']));
        $this->_commons($this->Session->read('User.id'));
        // get child 
        $childs = $this->CustomTable->find('all',array('conditions'=>array('CustomTable.custom_table_id'=>$id)));
        $this->set('childs',$childs);
        $childDocumentForms = $this->CustomTable->find('all', array(
            'recursive' => 0,
            'conditions' => array(
                'QcDocument.parent_document_id' => $customTable['CustomTable']['qc_document_id'],
                'CustomTable.table_type !=' => 2,
                'OR' => array('TRIM(CustomTable.custom_table_id)' => '', 'CustomTable.custom_table_id' => null)
            ),
            'order' => array('QcDocument.title' => 'ASC', 'CustomTable.name' => 'ASC')
        ));
        $this->set('childDocumentForms', $childDocumentForms);
        $customTriggers = $this->CustomTable->CustomTrigger->find('all',array('conditions'=>array('CustomTrigger.custom_table_id'=>$customTable['CustomTable']['id'])));
        $this->set('customTriggers',$customTriggers);
        $key = $this->_generate_onlyoffice_key($customTable['CustomTable']['id'] . date('Ymdhis'));
        $this->set('filekey', $key);
        $updateTable = false;
        if($customTable['CustomTable']['creators'] == null)$customTable['CustomTable']['creators'] = $qcDocument['QcDocument']['editors'];$updateTable = true;
        if($customTable['CustomTable']['viewers'] == null)$customTable['CustomTable']['viewers'] = $qcDocument['QcDocument']['user_id'];$updateTable = true;
        if($customTable['CustomTable']['editors'] == null)$customTable['CustomTable']['editors'] = $qcDocument['QcDocument']['editors'];$updateTable = true;
        if($customTable['CustomTable']['approvers'] == null)$customTable['CustomTable']['approvers'] = $qcDocument['QcDocument']['editors'];$updateTable = true;
        if($updateTable == true){
            $this->CustomTable->create();
            $this->CustomTable->save($customTable['CustomTable'],false);
        }
    }
    
    public function view_tab($id = null, $tab = 'main') {
        $this->response->disableCache();
        if (!$this->request->is('ajax')) {
            throw new NotFoundException(__('Invalid request'));
        }

        $allowedTabs = array('main', 'tab_configuration', 'child_tables', 'child_document_forms', 'rebuild_module', 'data_entry', 'permissions', 'charts_panels', 'email_triggers', 'create_tasks', 'javascript');
        if (!in_array($tab, $allowedTabs, true)) {
            throw new NotFoundException(__('Invalid tab'));
        }

        // Reuse the existing access checks and view-data preparation. Calling
        // an action directly does not render it; this action renders only the
        // selected element below.
        $this->view($id);

        $customTable = $this->CustomTable->find('first', array(
            'recursive' => 0,
            'conditions' => array('CustomTable.id' => $id)
        ));
        $this->set('customTable', $customTable);

        $childs = $this->CustomTable->find('all', array('conditions' => array('CustomTable.custom_table_id' => $id)));
        $this->set('childs', $childs);

        $childDocumentForms = $this->CustomTable->find('all', array(
            'recursive' => 0,
            'conditions' => array(
                'QcDocument.parent_document_id' => $customTable['CustomTable']['qc_document_id'],
                'CustomTable.table_type !=' => 2,
                'OR' => array('TRIM(CustomTable.custom_table_id)' => '', 'CustomTable.custom_table_id' => null)
            ),
            'order' => array('QcDocument.title' => 'ASC', 'CustomTable.name' => 'ASC')
        ));
        $this->set('childDocumentForms', $childDocumentForms);
        $customTableFields = json_decode($customTable['CustomTable']['fields'], true);
        if (!is_array($customTableFields)) $customTableFields = array();
        $savedTabSettings = !empty($customTable['CustomTable']['tab_settings']) ? json_decode($customTable['CustomTable']['tab_settings'], true) : array();
        if (!is_array($savedTabSettings)) $savedTabSettings = array();
        $tabSettings = isset($savedTabSettings['tabs']) && is_array($savedTabSettings['tabs']) ? $savedTabSettings['tabs'] : $savedTabSettings;
        $childDocumentSettings = isset($savedTabSettings['child_documents']) && is_array($savedTabSettings['child_documents']) ? $savedTabSettings['child_documents'] : array();
        $formTabs = array();
        $visibilityFields = array();
        foreach ($customTableFields as $field) {
            $tabName = isset($field['tab_name']) ? trim($field['tab_name']) : '';
            if ($tabName !== '' && $tabName !== '-1' && !isset($formTabs[$tabName])) {
                $formTabs[$tabName] = array('name' => $tabName, 'group' => isset($field['tab_group']) ? $field['tab_group'] : '', 'sequence' => isset($field['tab_sequence']) ? $field['tab_sequence'] : '');
            }
        }
        $visibilityFields = $this->_tab_visibility_fields($customTableFields);
        $availabilityRuleFields = $this->_availability_rule_fields($customTableFields, $customTable['CustomTable']);
        $tabConfigurationRows = array();
        foreach ($formTabs as $formTab) {
            $tabConfigurationRows[] = array('type' => 'tab', 'key' => $formTab['name'], 'name' => $formTab['name'], 'position' => 'Group '.($formTab['group'] !== '' ? $formTab['group'] : '-').' / #'.($formTab['sequence'] !== '' ? $formTab['sequence'] : '-'));
        }
        foreach ($childDocumentForms as $childDocumentForm) {
            $tabConfigurationRows[] = array('type' => 'child_document', 'key' => $childDocumentForm['CustomTable']['id'], 'name' => $childDocumentForm['CustomTable']['name'], 'position' => 'Child document');
        }
        $this->set(compact('tabSettings', 'childDocumentSettings', 'visibilityFields', 'tabConfigurationRows', 'availabilityRuleFields'));
        $this->set('schedules', $this->CustomTable->QcDocument->Schedule->find('list'));
        $this->set('customArray', $this->CustomTable->customArray);
        $this->loadModel('User');
        // $users = $this->User->find('list', array('conditions' => array('User.publish' => 1, 'User.soft_delete' => 0), 'order' => array('User.name' => 'ASC')));
        $usersData = $this->User->find('all', array(
            'conditions' => array(
                'User.publish' => 1,
                'User.soft_delete' => 0
            ),
            'fields' => array(
                'User.id',
                'User.name',
                'Department.name',
                'Branch.name'
            ),
            'order' => array(
                'User.name' => 'ASC'
            ),
            'recursive' => 0
        ));

        $users = array();

        foreach ($usersData as $user) {
            $users[$user['User']['id']] =
                $user['User']['name'] . ' - ' .
                $user['Department']['name'] . ' - ' .
                $user['Branch']['name'];
        }

        $this->set(compact('users'));
        $this->set('users', $users);

        $documentDefaults = !empty($customTable['QcDocument']) ? $customTable['QcDocument'] : array();
        foreach (array('creators', 'viewers', 'editors', 'approvers') as $accessField) {
            $fallback = $accessField === 'viewers' ? (isset($documentDefaults['user_id']) ? $documentDefaults['user_id'] : '[]') : (isset($documentDefaults['editors']) ? $documentDefaults['editors'] : '[]');
            $value = !empty($customTable['CustomTable'][$accessField]) ? $customTable['CustomTable'][$accessField] : $fallback;
            $this->set($accessField, json_decode($value, true));
        }
        $this->layout = 'ajax';
        $this->render('/Elements/custom_table_view_tab');
    }

    /**
     * Rebuild one main table and every form that belongs to its module, using
     * each CustomTable record's already saved JSON definition.
     */
    public function rebuild_module($id = null) {
        $this->autoRender = false;
        $this->response->type('json');

        if (!$this->request->is('post')) {
            throw new MethodNotAllowedException(__('Invalid request'));
        }
        if ($this->Session->read('User.is_mr') == false && !$this->_is_super_user()) {
            $this->response->statusCode(403);
            echo json_encode(array('success' => false, 'message' => __('You are not authorized to rebuild this module.')));
            return;
        }

        try {
            $module = $this->_rule_module_tables($id);
        } catch (NotFoundException $e) {
            return $this->_availability_json(false, $e->getMessage(), 404);
        }

        $rebuilt = array();
        $this->_moduleRuleRebuild = true;
        @set_time_limit(300);
        try{
            foreach ($module['tables'] as $table) {
                $isChild = !empty($table['custom_table_id']);
                $type = $table['id'] === $module['root']['id'] ? 'Main table'
                    : ($isChild ? 'Child form' : 'Child document form');
                $this->_rebuild_saved_table(array('CustomTable' => $table), $isChild);
                $rebuilt[] = array('type' => $type, 'name' => $table['name']);
            }

            $this->_clear_cake_cache();
            return $this->_availability_json(true,__('Module rebuilt successfully.'),200,array('rebuilt'=>$rebuilt));
        }catch(Throwable $e){
            CakeLog::write('error','Module rebuild failed: '.$e->getMessage());
            return $this->_availability_json(false,__('Module rebuild failed: ').$e->getMessage(),500,array('rebuilt'=>$rebuilt));
        }finally{
            $this->_moduleRuleRebuild = false;
        }
    }


    public function ai_rebuild() {
        $this->autoRender = false;
        $this->response->type('json');

        if (!$this->request->is('post')) {
            return $this->_ai_rebuild_response(false, __('Only POST requests are accepted.'), 405);
        }
        if ($this->Session->read('User.is_mr') != true && !$this->_is_super_user()) {
            return $this->_ai_rebuild_response(false, __('You are not authorized to rebuild this form.'), 403);
        }

        $token = isset($this->request->data['token']) ? trim($this->request->data['token']) : '';
        if ($token === '' || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
            return $this->_ai_rebuild_response(false, __('The AI rebuild request is invalid.'), 422);
        }

        $sessionKey = 'FlinkisoAI.pending.'.$token;
        $cacheKey = 'flinkiso_ai_pending_'.$token;
        $pending = $this->_read_ai_pending_file($token);
        if (!is_array($pending)) $pending = Cache::read($cacheKey, 'default');
        // Accept an in-flight token created before the cache migration.
        if (!is_array($pending)) $pending = $this->Session->read($sessionKey);
        if (!is_array($pending) || empty($pending['expires']) || $pending['expires'] < time()) {
            $this->Session->delete($sessionKey);
            Cache::delete($cacheKey, 'default');
            $this->_delete_ai_pending_file($token);
            return $this->_ai_rebuild_response(false, __('This AI rebuild request has expired. Please submit it again.'), 410);
        }
        if (empty($pending['user_id']) || $pending['user_id'] !== $this->Session->read('User.id')) {
            return $this->_ai_rebuild_response(false, __('This AI rebuild request belongs to another user.'), 403);
        }
        $companyId = $this->Session->read('User.company_id');
        if (!empty($pending['company_id']) && $pending['company_id'] !== $companyId) {
            return $this->_ai_rebuild_response(false, __('This AI rebuild request belongs to another company.'), 403);
        }

        if (isset($pending['operation']) && $pending['operation'] === 'create_form') {
            if (!empty($pending['child_tables'])) {
                $confirmed = !empty($this->request->data['confirm_child_tables']);
                $parentOnly = !empty($this->request->data['parent_only']);
                if (!$confirmed && !$parentOnly) {
                    return $this->_ai_rebuild_response(false, __('Confirm whether the detected child tables should be created.'), 409);
                }
                if ($parentOnly) $pending['child_tables'] = array();
            }
            // Keep the one-time proposal available until the complete form has
            // actually been generated. Consuming it before MVC generation made
            // a recoverable API failure look like an expired request on retry.
            $pending['expires'] = time() + 900;
            $this->Session->write($sessionKey, $pending);
            Cache::write($cacheKey, $pending, 'default');
            $this->_write_ai_pending_file($token, $pending);
            $response = $this->_create_ai_form($pending, $companyId);
            $this->_record_ai_rebuild_history($pending, $response);
            $body = $response instanceof CakeResponse ? json_decode($response->body(), true) : array();
            // A child-generation error can still return a successfully created
            // parent ID. Consume that request too, otherwise Retry would create
            // a duplicate parent version. Failures with no retained parent keep
            // the proposal and are safe to retry.
            if (is_array($body) && (!empty($body['success']) || !empty($body['custom_table_id']))) {
                $this->Session->delete($sessionKey);
                Cache::delete($cacheKey, 'default');
                $this->_delete_ai_pending_file($token);
            }
            return $response;
        }
        if (empty($pending['custom_table_id']) || empty($pending['source_controller']) || empty($pending['fields']) || !is_array($pending['fields'])) {
            return $this->_ai_rebuild_response(false, __('The saved AI rebuild request is incomplete.'), 422);
        }
        if(!$this->_has_form_password_access($pending['custom_table_id'])){
            return $this->_ai_rebuild_response(false, __('Unlock this form with its password before applying AI changes.'), 403);
        }

        $conditions = array(
            'CustomTable.id' => $pending['custom_table_id'],
            'CustomTable.table_name' => $pending['source_controller']
        );
        if ($companyId) $conditions['CustomTable.company_id'] = $companyId;
        $customTable = $this->CustomTable->find('first', array('recursive' => -1, 'conditions' => $conditions));
        if (empty($customTable)) {
            $response = $this->_ai_rebuild_response(false, __('The generated form could not be found.'), 404);
            $this->_record_ai_rebuild_history($pending, $response);
            return $response;
        }

        $currentFields = json_decode($customTable['CustomTable']['fields'], true);
        $currentHash = is_array($currentFields) ? hash('sha256', json_encode(array_values($currentFields))) : '';
        if (empty($pending['base_fields_hash']) || !hash_equals($pending['base_fields_hash'], $currentHash)) {
            $response = $this->_ai_rebuild_response(false, __('The form changed after the AI proposal was created. Submit the request again to avoid overwriting newer changes.'), 409);
            $this->_record_ai_rebuild_history($pending, $response);
            return $response;
        }

        // Keep the table-level display field synchronized with the one field
        // marked default in the JSON definition. The generators use both.
        $normalizedFields = array_values($pending['fields']);
        $resolvedDefaultField = $this->_resolve_child_default_field($normalizedFields);
        if (!$resolvedDefaultField) {
            $response = $this->_ai_rebuild_response(false, __('The updated form has no usable default field.'), 422);
            $this->_record_ai_rebuild_history($pending, $response);
            return $response;
        }
        $pending['fields'] = $normalizedFields;
        $customTable['CustomTable']['default_field'] = $resolvedDefaultField;
        $customTable['CustomTable']['fields'] = json_encode($normalizedFields);
        $isChildForm = strpos($customTable['CustomTable']['table_name'], 'chd_') === 0 || !empty($customTable['CustomTable']['custom_table_id']);
        // Consume the proposal before invoking the generator so a repeated or
        // concurrent browser request cannot rebuild the form twice.
        $this->Session->delete($sessionKey);
        Cache::delete($cacheKey, 'default');
        $this->_delete_ai_pending_file($token);
        $bufferLevel = ob_get_level();
        ob_start();
        try {
            $result = $this->_rebuild_saved_table($customTable, $isChildForm);
            while (ob_get_level() > $bufferLevel) ob_end_clean();
            if ($result instanceof CakeResponse && $result->statusCode() >= 400) {
                $body = json_decode($result->body(), true);
                $message = !empty($body['message']) ? $body['message'] : __('The API could not rebuild the form.');
                $response = $this->_ai_rebuild_response(false, $message, $result->statusCode());
                $this->_record_ai_rebuild_history($pending, $response);
                return $response;
            }
        } catch (Exception $exception) {
            while (ob_get_level() > $bufferLevel) ob_end_clean();
            CakeLog::write('error', 'AI form rebuild failed: '.$exception->getMessage());
            $response = $this->_ai_rebuild_response(false, __('The API could not rebuild the form. No generated MVC files were replaced.'), 502);
            $this->_record_ai_rebuild_history($pending, $response);
            return $response;
        }

        $saved = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'conditions' => array('CustomTable.id' => $pending['custom_table_id']),
            'fields' => array('CustomTable.fields')
        ));
        $savedFields = !empty($saved['CustomTable']['fields']) ? json_decode($saved['CustomTable']['fields'], true) : null;
        $expectedVerificationFields = $this->_canonical_ai_field_definition($pending['fields']);
        $savedVerificationFields = $this->_canonical_ai_field_definition($savedFields);
        if ($expectedVerificationFields === null || $savedVerificationFields === null ||
            hash('sha256', json_encode($savedVerificationFields)) !== hash('sha256', json_encode($expectedVerificationFields))) {
            CakeLog::write('error', 'AI rebuilt field verification mismatch for custom table '.$pending['custom_table_id'].'.');
            $response = $this->_ai_rebuild_response(false, __('The API finished, but the rebuilt field definition could not be verified.'), 500);
            $this->_record_ai_rebuild_history($pending, $response);
            return $response;
        }

        $this->_clear_cake_cache();
        // Document/process-backed forms must be opened with their named IDs.
        // Without them AppController::_prepare_update() cannot resolve the
        // CustomTable or load the matching ONLYOFFICE document.
        $hasQcDocument = !empty($customTable['CustomTable']['qc_document_id']);
        $hasProcess = !empty($customTable['CustomTable']['process_id']);
        $openAction = ($hasQcDocument || $hasProcess) ? 'add' : 'index';
        $formRoute = array('controller' => $pending['source_controller'], 'action' => $openAction);
        if ($openAction === 'add') {
            $formRoute['custom_table_id'] = $pending['custom_table_id'];
            if ($hasQcDocument) $formRoute['qc_document_id'] = $customTable['CustomTable']['qc_document_id'];
            if ($hasProcess) $formRoute['process_id'] = $customTable['CustomTable']['process_id'];
        }
        $response = $this->_ai_rebuild_response(true, __('Form rebuilt successfully. Reload this page to use the updated form.'), 200, array(
            'custom_table_id' => $pending['custom_table_id'],
            'controller' => $pending['source_controller'],
            'form_url' => Router::url($formRoute, true),
            'design_url' => Router::url(array('controller' => 'custom_tables', 'action' => 'recreate', $pending['custom_table_id']), true)
        ));
        $this->_record_ai_rebuild_history($pending, $response);
        return $response;
    }

    private function _record_ai_rebuild_history($pending, $response) {
        if (empty($pending['ai_id'])) return;
        try {
            $this->loadModel('Ai');
            $conditions = array(
                'Ai.id' => $pending['ai_id'],
                'Ai.company_id' => $this->Session->read('User.company_id'),
                'Ai.user_id' => $this->Session->read('User.id')
            );
            $history = $this->Ai->find('first', array('recursive' => -1, 'conditions' => $conditions));
            if (empty($history['Ai']['id'])) return;
            $body = $response instanceof CakeResponse ? json_decode($response->body(), true) : array();
            if (!is_array($body)) $body = array('success' => false, 'message' => __('The rebuild returned an unreadable response.'));
            $this->Ai->id = $history['Ai']['id'];
            $this->Ai->save(array('Ai' => array(
                'rebuild_response' => json_encode($body),
                'status' => !empty($body['success']) ? 'applied' : 'failed',
                'error_details' => empty($body['success']) && !empty($body['message']) ? $body['message'] : '',
                'http_status' => $response instanceof CakeResponse ? (int)$response->statusCode() : 500,
                'modified' => date('Y-m-d H:i:s')
            )), false);
        } catch (Exception $exception) {
            CakeLog::write('error', 'AI rebuild history update failed: '.$exception->getMessage());
        }
    }

    private function _ai_rebuild_response($success, $message, $statusCode, $extra = array()) {
        $this->response->type('json');
        $this->response->statusCode($statusCode);
        $this->response->body(json_encode(array_merge(array(
            'success' => (bool)$success,
            'message' => $message
        ), $extra)));
        return $this->response;
    }

    /**
     * Compare generated form definitions by meaning instead of raw JSON.
     *
     * The regular builder normalizes empty editor lists from an absent value
     * or an empty string to "[]", and adds the designation list when it was
     * omitted. Those representations are equivalent and must not turn a
     * successful rebuild into an HTTP 500.
     */
    private function _canonical_ai_field_definition($fields) {
        if (!is_array($fields)) return null;
        $canonical = array();
        foreach (array_values($fields) as $field) {
            if (!is_array($field) || empty($field['field_name'])) return null;
            $field['who_can_edit'] = $this->_encode_field_editors(
                isset($field['who_can_edit']) ? $field['who_can_edit'] : array()
            );
            $field['who_can_edit_designations'] = $this->_encode_field_editors(
                isset($field['who_can_edit_designations']) ? $field['who_can_edit_designations'] : array()
            );
            $field['who_can_edit_departments'] = $this->_encode_field_editors(
                isset($field['who_can_edit_departments']) ? $field['who_can_edit_departments'] : array()
            );
            if (array_key_exists('approval_step_rules', $field)) {
                $field['approval_step_rules'] = $this->_encode_field_approval_step_rules($field['approval_step_rules']);
            }
            if (array_key_exists('approval_step_required', $field)) {
                $field['approval_step_required'] = $this->_encode_field_approval_step_required($field['approval_step_required']);
                if ($field['approval_step_required'] === '[]') unset($field['approval_step_required']);
            }
            if (array_key_exists('child_tables', $field)) {
                $childTables = $field['child_tables'];
                for ($pass = 0; $pass < 3 && is_string($childTables); $pass++) {
                    $decoded = json_decode($childTables, true);
                    if (json_last_error() !== JSON_ERROR_NONE) break;
                    $childTables = $decoded;
                }
                $field['child_tables'] = json_encode(is_array($childTables) ? $childTables : array());
            }
            ksort($field);
            $canonical[] = $field;
        }
        return $canonical;
    }

    private function _read_ai_pending_file($token) {
        $path = TMP.'flinkiso_ai'.DS.$token.'.json';
        if (!is_file($path) || !is_readable($path)) return null;
        $pending = json_decode(file_get_contents($path), true);
        return is_array($pending) ? $pending : null;
    }

    private function _delete_ai_pending_file($token) {
        $path = TMP.'flinkiso_ai'.DS.$token.'.json';
        if (is_file($path)) @unlink($path);
    }

    private function _write_ai_pending_file($token, $pending) {
        $directory = TMP.'flinkiso_ai'.DS;
        if (!is_dir($directory) && !@mkdir($directory, 0700, true)) return false;
        if (!is_writable($directory)) return false;
        $json = json_encode($pending);
        if ($json === false) return false;
        return @file_put_contents($directory.$token.'.json', $json, LOCK_EX) !== false;
    }

    private function _create_ai_form($pending, $companyId) {
        if (empty($pending['qc_document_id']) || empty($pending['fields']) || !is_array($pending['fields'])) {
            return $this->_ai_rebuild_response(false, __('The saved AI form creation request is incomplete.'), 422);
        }

        $documentConditions = array('QcDocument.id' => $pending['qc_document_id']);
        if ($companyId) $documentConditions['QcDocument.company_id'] = $companyId;
        $qcDocument = $this->CustomTable->QcDocument->find('first', array(
            'recursive' => -1,
            'conditions' => $documentConditions
        ));
        if (empty($qcDocument)) {
            return $this->_ai_rebuild_response(false, __('The source Quality Document could not be found.'), 404);
        }

        $fields = array_values($pending['fields']);
        $defaultField = $this->_resolve_child_default_field($fields);
        if (!$defaultField) {
            return $this->_ai_rebuild_response(false, __('The generated form has no usable default field.'), 422);
        }

        $tableNameVersion = $this->_make_ai_table_name($qcDocument['QcDocument'], $companyId);
        if (empty($tableNameVersion[0])) {
            return $this->_ai_rebuild_response(false, __('FlinkISO could not generate a table name for this document.'), 422);
        }
        $userId = $this->Session->read('User.id');
        $formName = !empty($pending['form_name']) ? trim($pending['form_name']) : $qcDocument['QcDocument']['title'];
        $password = Security::hash(uniqid((string)mt_rand(), true), 'md5', true);
        $record = array('CustomTable' => array(
            'name' => $formName,
            'description' => __('Created from Quality Document by FlinkISO AI.'),
            'table_name' => $tableNameVersion[0],
            'table_version' => $tableNameVersion[1],
            'table_type' => 0,
            'form_layout' => 2,
            'qc_document_id' => $pending['qc_document_id'],
            'default_field' => $defaultField,
            'fields' => json_encode($fields),
            'belongs_to' => json_encode(array()),
            'has_many' => json_encode(array()),
            'creators' => json_encode(array($userId)),
            'password' => $password,
            're-password' => $password,
            'publish' => 1,
            'soft_delete' => 0,
            'company_id' => $companyId,
            'created_by' => $userId,
            'modified_by' => $userId
        ));

        $this->CustomTable->create();
        if (!$this->CustomTable->save($record, false)) {
            CakeLog::write('error', 'AI form record creation failed: '.json_encode($this->CustomTable->validationErrors));
            return $this->_ai_rebuild_response(false, __('FlinkISO could not save the generated form definition.'), 500);
        }
        $customTableId = $this->CustomTable->id;
        $sourceDocumentCopied = $this->_copy_ai_form_source_document(
            $qcDocument['QcDocument'],
            $customTableId,
            $companyId
        );
        $saved = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'conditions' => array('CustomTable.id' => $customTableId)
        ));

        $bufferLevel = ob_get_level();
        ob_start();
        try {
            $result = $this->_rebuild_saved_table($saved, false);
            while (ob_get_level() > $bufferLevel) ob_end_clean();
            if ($result instanceof CakeResponse && $result->statusCode() >= 400) {
                $body = json_decode($result->body(), true);
                $message = !empty($body['message']) ? $body['message'] : __('The API could not create the form.');
                $this->_cleanup_failed_ai_form($customTableId, $tableNameVersion[0], $companyId);
                return $this->_ai_rebuild_response(false, $message, $result->statusCode());
            }
        } catch (Exception $exception) {
            while (ob_get_level() > $bufferLevel) ob_end_clean();
            CakeLog::write('error', 'AI form creation failed: '.$exception->getMessage());
            $this->_cleanup_failed_ai_form($customTableId, $tableNameVersion[0], $companyId);
            return $this->_ai_rebuild_response(false, __('The API could not generate the form. The incomplete definition was removed; you can retry this request.'), 502);
        }

        // Child tables are created only after the MR user explicitly confirms
        // the detected repeatable structure in the AI panel.
        $createdChildren = array();
        if (!empty($pending['child_tables']) && is_array($pending['child_tables'])) {
            $childResult = $this->_create_ai_child_tables($saved, $pending['child_tables'], $qcDocument['QcDocument'], $companyId, $userId);
            if (empty($childResult['success'])) {
                CakeLog::write('error', 'AI child form creation failed for parent '.$customTableId.': '.implode(' ', $childResult['errors']));
                return $this->_ai_rebuild_response(false, __('The parent form was created, but FlinkISO could not create its confirmed child table(s): %s', implode(' ', $childResult['errors'])), 502, array(
                    'custom_table_id' => $customTableId,
                    'controller' => $tableNameVersion[0]
                ));
            }
            $createdChildren = $childResult['tables'];
        }

        $this->_clear_cake_cache();
        $creationMessage = $createdChildren
        ? __('Form version %s and %s confirmed child table(s) created successfully.', $tableNameVersion[1], count($createdChildren))
        : __('Form version %s created successfully.', $tableNameVersion[1]);
        return $this->_ai_rebuild_response(true, $creationMessage, 200, array(
            'custom_table_id' => $customTableId,
            'controller' => $tableNameVersion[0],
            'table_version' => $tableNameVersion[1],
            'form_url' => Router::url(array(
                'controller' => $tableNameVersion[0],
                'action' => 'add',
                'custom_table_id' => $customTableId,
                'qc_document_id' => $pending['qc_document_id']
            ), true),
            'design_url' => Router::url(array('controller' => 'custom_tables', 'action' => 'recreate', $customTableId), true),
            'source_document_copied' => $sourceDocumentCopied,
            'child_tables' => $createdChildren
        ));
    }

    /**
     * Remove only the artifacts belonging to a newly-created AI form whose
     * initial schema/MVC generation failed. Existing forms never use this path.
     */
    private function _cleanup_failed_ai_form($customTableId, $tableName, $companyId) {
        if (empty($customTableId) || empty($tableName) || !preg_match('/^[a-zA-Z0-9_]+$/', $tableName)) return;

        try {
            $this->CustomTable->query('DROP TABLE IF EXISTS `'.$tableName.'`');
        } catch (Exception $exception) {
            CakeLog::write('error', 'Failed AI table cleanup for '.$tableName.': '.$exception->getMessage());
        }

        $controllerFile = APP.'Controller'.DS.Inflector::pluralize(Inflector::classify($tableName)).'Controller.php';
        $modelFile = APP.'Model'.DS.Inflector::classify($tableName).'.php';
        foreach (array($controllerFile, $modelFile) as $path) {
            if (is_file($path) && !@unlink($path)) CakeLog::write('error', 'Failed AI file cleanup: '.$path);
        }

        $viewPath = APP.'View'.DS.Inflector::pluralize(Inflector::classify($tableName));
        if (is_dir($viewPath)) {
            $viewFolder = new Folder($viewPath);
            if (!$viewFolder->delete()) CakeLog::write('error', 'Failed AI view cleanup: '.$viewPath);
        }
        if (!empty($companyId)) {
            $uploadPath = WWW_ROOT.'files'.DS.$companyId.DS.'custom_tables'.DS.$customTableId;
            if (is_dir($uploadPath)) {
                $uploadFolder = new Folder($uploadPath);
                if (!$uploadFolder->delete()) CakeLog::write('error', 'Failed AI upload cleanup: '.$uploadPath);
            }
        }

        try {
            $this->CustomTable->deleteAll(array('CustomTable.id' => $customTableId), false, false);
        } catch (Exception $exception) {
            CakeLog::write('error', 'Failed AI definition cleanup for '.$customTableId.': '.$exception->getMessage());
        }
    }

    private function _create_ai_child_tables($parent, $plans, $qcDocument, $companyId, $userId) {
        $result = array('success' => true, 'tables' => array(), 'errors' => array());
        if (count($plans) > 5) return array('success' => false, 'tables' => array(), 'errors' => array(__('A maximum of five child tables can be generated from one document.')));

        foreach ($plans as $plan) {
            $friendlyName = !empty($plan['name']) ? trim((string)$plan['name']) : '';
            $fields = !empty($plan['fields']) && is_array($plan['fields']) ? array_values($plan['fields']) : array();
            if ($friendlyName === '' || !$fields || count($fields) > 60) {
                $result['success'] = false;
                $result['errors'][] = __('A detected child table had an invalid name or field count.');
                break;
            }
            $defaultField = $this->_resolve_child_default_field($fields);
            if (!$defaultField) {
                $result['success'] = false;
                $result['errors'][] = __('Child table %s has no usable default field.', $friendlyName);
                break;
            }

            $existingChildren = $this->CustomTable->find('all', array(
                'recursive' => -1,
                'conditions' => array('CustomTable.custom_table_id' => $parent['CustomTable']['id']),
                'fields' => array('CustomTable.table_name', 'CustomTable.name', 'CustomTable.table_version')
            ));
            $tableNameVersion = $this->_make_child_table_name($qcDocument['id'], 'qc_documents', count($existingChildren));
            if (empty($tableNameVersion[0])) {
                $result['success'] = false;
                $result['errors'][] = __('FlinkISO could not allocate a table name for %s.', $friendlyName);
                break;
            }

            $hasMany = array();
            foreach ($existingChildren as $existingChild) {
                $hasMany[] = array(
                    'table_name' => $existingChild['CustomTable']['table_name'],
                    'friendly_name' => $existingChild['CustomTable']['name'],
                    'table_version' => $existingChild['CustomTable']['table_version']
                );
            }
            $hasMany[] = array('table_name' => $tableNameVersion[0], 'friendly_name' => $friendlyName, 'table_version' => $tableNameVersion[1]);

            $password = Security::hash(uniqid((string)mt_rand(), true), 'md5', true);
            $childData = array('CustomTable' => array(
                'name' => $friendlyName,
                'description' => __('Detected as a repeatable document section by FlinkISO AI.'),
                'table_name' => $tableNameVersion[0],
                'table_version' => $tableNameVersion[1],
                'table_type' => 0,
                'form_layout' => 2,
                'qc_document_id' => $qcDocument['id'],
                'custom_table_id' => $parent['CustomTable']['id'],
                'default_field' => $defaultField,
                'fields' => json_encode($fields),
                'belongs_to' => json_encode(array()),
                'has_many' => json_encode(array()),
                'creators' => json_encode(array($userId)),
                'password' => $password,
                're-password' => $password,
                'publish' => 1,
                'soft_delete' => 0,
                'company_id' => $companyId,
                'created_by' => $userId,
                'modified_by' => $userId
            ), 'CustomTableFields' => $fields);

            $this->CustomTable->create();
            if (!$this->CustomTable->save($childData, false)) {
                $result['success'] = false;
                $result['errors'][] = __('FlinkISO could not save child table %s.', $friendlyName);
                break;
            }
            $childId = $this->CustomTable->id;
            $dataSource = $this->CustomTable->getDataSource();
            // Do not publish the association yet. If schema/MVC generation
            // fails, publishing it here makes CakePHP load a child model whose
            // table or model file is not ready and breaks the parent form.
            $parent['CustomTable']['has_many'] = json_encode(array_values($hasMany));
            $parent['CustomTable']['has_many_existing'] = json_encode(array_values($hasMany));

            $childData['linkedTos'] = json_encode($this->_rebuild_linked_tos());
            $childData['linkedTosWithDisplay'] = json_encode($this->_returnDetaultField($fields));
            $generationChildData = $this->_date_range_generation_request($childData);
            $apiPayload = array($generationChildData, $tableNameVersion[0], $friendlyName, $defaultField, $this->_date_range_generation_request($parent));
            $apiResponse = json_decode($this->curl('post', 'custom_forms', 'create_child', $apiPayload), true);
            if (!$apiResponse || !empty($apiResponse['error']) || empty($apiResponse['response']['finalResult'])) {
                $result['success'] = false;
                $result['errors'][] = __('API V2 could not generate child table %s.', $friendlyName);
                $this->_cleanup_failed_ai_form($childId, $tableNameVersion[0], $companyId);
                break;
            }
            $generated = json_decode($apiResponse['response']['finalResult'], true);
            if (!is_array($generated) || !$this->_generated_code_is_safe($generated) || !$this->_generated_child_code_is_complete($generated)) {
                $result['success'] = false;
                $result['errors'][] = __('API V2 returned unsafe or incomplete code for child table %s.', $friendlyName);
                $this->_cleanup_failed_ai_form($childId, $tableNameVersion[0], $companyId);
                break;
            }
            $sqld = "`qc_document_id` varchar(36) NOT NULL DEFAULT ".$dataSource->value($qcDocument['id'], 'string').",\n";
            $sqld .= "`custom_table_id` varchar(36) NOT NULL DEFAULT ".$dataSource->value($childId, 'string').",";
            // _add_new_table deliberately refuses to reconcile a schema when
            // request data names a different table. During AI parent creation
            // the active request still names the parent, so provide the child
            // payload for this one schema operation and restore it afterwards.
            $parentRequestData = $this->request->data;
            $this->request->data = $childData;
            try {
                $childTableCreated = $this->_add_new_table($tableNameVersion[0], $defaultField, $sqld, $fields, true);
            } catch (Exception $exception) {
                $childTableCreated = false;
                CakeLog::write('error', 'AI child table schema creation failed for '.$tableNameVersion[0].': '.$exception->getMessage());
            }
            $this->request->data = $parentRequestData;
            if (!$childTableCreated) {
                $result['success'] = false;
                $result['errors'][] = __('FlinkISO could not create the physical child table %s.', $friendlyName);
                $this->_cleanup_failed_ai_form($childId, $tableNameVersion[0], $companyId);
                break;
            }
            // Publish the generated child and updated parent MVC files only
            // after the child schema exists, so the parent cannot reference a
            // model whose table has not been created.
            if (!$this->_write_ai_child_files($tableNameVersion[0], $parent['CustomTable']['table_name'], $generated)) {
                $result['success'] = false;
                $result['errors'][] = __('FlinkISO could not publish the generated files for child table %s.', $friendlyName);
                $this->_cleanup_failed_ai_form($childId, $tableNameVersion[0], $companyId);
                break;
            }
            $this->CustomTable->updateAll(
                array('CustomTable.has_many' => $dataSource->value(json_encode(array_values($hasMany)))),
                array('CustomTable.id' => $parent['CustomTable']['id'])
            );
            $result['tables'][] = array('id' => $childId, 'name' => $friendlyName, 'controller' => $tableNameVersion[0], 'field_count' => count($fields));
        }
        return $result;
    }

    private function _write_ai_child_files($tableName, $parentTableName, $generated) {
        $parentModelPath = APP.'Model'.DS.Inflector::classify($parentTableName).'.php';
        $originalParentModel = is_file($parentModelPath) ? file_get_contents($parentModelPath) : false;
        if (!empty($generated['controller'])) {
            $folder = APP.'Controller';
            $this->_write_to_file($folder, $folder.DS.Inflector::pluralize(Inflector::classify($tableName)).'Controller.php', $generated['controller']);
        }
        if (!empty($generated['model'])) {
            $folder = APP.'Model';
            $this->_write_to_file($folder, $folder.DS.Inflector::classify($tableName).'.php', $generated['model']);
        }
        $viewFolder = APP.'View'.DS.Inflector::pluralize(Inflector::classify($tableName));
        $folder = new Folder();
        $folder->create($viewFolder);
        foreach (array('index' => 'index.ctp', 'api' => 'json.ctp', 'xml' => 'xml.ctp') as $key => $fileName) {
            if (!empty($generated[$key])) $this->_write_to_file($viewFolder, $viewFolder.DS.$fileName, $generated[$key]);
        }
        if (!empty($generated['formFile'])) {
            $forms = json_decode($generated['formFile'], true);
            foreach ((array)$forms as $fileName => $code) $this->_write_to_file($viewFolder, $viewFolder.DS.$fileName.'.ctp', $code);
        }
        if (!empty($generated['parentModelFile'])) {
            $folder = APP.'Model';
            $this->_write_to_file($folder, $folder.DS.Inflector::classify($parentTableName).'.php', $generated['parentModelFile']);
        }

        $modelFile = APP.'Model'.DS.Inflector::classify($tableName).'.php';
        $controllerFile = APP.'Controller'.DS.Inflector::pluralize(Inflector::classify($tableName)).'Controller.php';
        $parentModelFile = $parentModelPath;
        $published = is_file($modelFile) && is_file($controllerFile) && is_file($parentModelFile);
        $modelCode = is_file($modelFile) ? file_get_contents($modelFile) : false;
        $published = $published && $modelCode !== false && strpos($modelCode, "public \$useTable = '".$tableName."'") !== false;
        $forms = json_decode($generated['formFile'], true);
        $published = $published && is_array($forms) && !empty($forms);
        foreach ((array)$forms as $fileName => $code) {
            if (!is_file($viewFolder.DS.$fileName.'.ctp')) $published = false;
        }
        if (!$published && $originalParentModel !== false) {
            $this->_write_to_file(APP.'Model', $parentModelPath, $originalParentModel);
        }
        return $published;
    }

    private function _generated_child_code_is_complete($generated) {
        if (!is_array($generated)) return false;
        foreach (array('controller', 'model', 'formFile', 'parentModelFile') as $key) {
            if (empty($generated[$key]) || !is_string($generated[$key])) return false;
        }
        $forms = json_decode($generated['formFile'], true);
        return is_array($forms) && !empty($forms);
    }

    /**
     * Allocate the next form version for an AI-generated Quality Document form.
     *
     * _make_table_name() uses a matching-record count. That can reuse an existing
     * number when versions have gaps (for example, V1 and V3 exist but V2 was
     * deleted). AI generation must always advance beyond the highest version.
     */
    private function _make_ai_table_name($qcDocument, $companyId) {
        if (empty($qcDocument['id'])) return array(null, null);

        $conditions = array('CustomTable.qc_document_id' => $qcDocument['id']);
        if ($companyId) $conditions['CustomTable.company_id'] = $companyId;

        $existingVersions = $this->CustomTable->find('all', array(
            'recursive' => -1,
            'conditions' => $conditions,
            'fields' => array('CustomTable.table_version')
        ));
        $highestVersion = 0;
        foreach ($existingVersions as $existingVersion) {
            $highestVersion = max($highestVersion, (int)$existingVersion['CustomTable']['table_version']);
        }
        $version = $highestVersion + 1;

        $baseName = trim($qcDocument['title'].'_'.$qcDocument['revision_number']);
        $baseName = 'tbl_'.$this->_clean_table_names($baseName);

        // Table/controller names are shared identifiers. Avoid an exact collision
        // even if another document happens to have the same title and revision.
        do {
            $tableName = Inflector::pluralize($baseName.'_v'.$version);
            $nameInUse = $this->CustomTable->find('count', array(
                'recursive' => -1,
                'conditions' => array('CustomTable.table_name' => $tableName)
            ));
            if ($nameInUse) $version++;
        } while ($nameInUse);

        return array($tableName, $version);
    }

    /**
     * Generated form views load ONLYOFFICE through AppController::_prepare_update().
     * That method expects the source QC document in the custom table directory.
     */
    private function _copy_ai_form_source_document($qcDocument, $customTableId, $companyId) {
        if (empty($qcDocument['id']) || empty($qcDocument['file_type']) || empty($customTableId) || empty($companyId)) {
            CakeLog::write('error', 'AI form source document copy skipped because its identifiers are incomplete.');
            return false;
        }

        $fileType = strtolower(ltrim($qcDocument['file_type'], '.'));
        $fileBase = $qcDocument['document_number'].'-'.$this->_clean_table_names($qcDocument['title']).'-'.$qcDocument['revision_number'];
        $fileName = $this->_clean_table_names($fileBase).'.'.$fileType;
        $sourceFolder = WWW_ROOT.'files'.DS.$companyId.DS.'qc_documents'.DS.$qcDocument['id'];
        $sourceFile = $sourceFolder.DS.$fileName;

        // Older document uploads can retain a slightly different cleaned name.
        // Use the sole current file of the same type when the canonical name is absent.
        if (!is_file($sourceFile)) {
            $matches = glob($sourceFolder.DS.'*.'.$fileType);
            if (count((array)$matches) === 1 && is_file($matches[0])) {
                $sourceFile = $matches[0];
            }
        }

        if (!is_file($sourceFile)) {
            CakeLog::write('error', 'AI form source document was not found: '.$sourceFile);
            return false;
        }

        $targetFolder = WWW_ROOT.'files'.DS.$companyId.DS.'custom_tables'.DS.$customTableId;
        $folder = new Folder();
        if (!$folder->create($targetFolder, 0777)) {
            CakeLog::write('error', 'AI form source document directory could not be created: '.$targetFolder);
            return false;
        }

        $targetFile = $targetFolder.DS.$fileName;
        if (!copy($sourceFile, $targetFile)) {
            CakeLog::write('error', 'AI form source document could not be copied to: '.$targetFile);
            return false;
        }
        @chmod($targetFile, 0666);
        return true;
    }

    private function _rebuild_saved_table($customTable, $isChildForm = false) {
        $table = $customTable['CustomTable'];
        $fields = json_decode($table['fields'], true);
        if (!is_array($fields)) $fields = array();

        // Start with the complete saved row so rebuilding cannot discard newer
        // configuration columns such as tab_settings.
        $payload = array('CustomTable' => $table, 'CustomTableFields' => array());
        if (!isset($payload['CustomTable']['re-password'])) $payload['CustomTable']['re-password'] = '';

        foreach ($fields as $field) {
            if (!empty($field['field_label'])) $field['field_label'] = base64_decode($field['field_label']);
            $field['who_can_edit'] = json_decode($this->_encode_field_editors(isset($field['who_can_edit']) ? $field['who_can_edit'] : array()), true);
            $field['who_can_edit_designations'] = json_decode($this->_encode_field_editors(isset($field['who_can_edit_designations']) ? $field['who_can_edit_designations'] : array()), true);
            $field['who_can_edit_departments'] = json_decode($this->_encode_field_editors(isset($field['who_can_edit_departments']) ? $field['who_can_edit_departments'] : array()), true);
            if(isset($field['approval_step_rules'])) $field['approval_step_rules'] = json_decode($this->_encode_field_approval_step_rules($field['approval_step_rules']), true);
            if(isset($field['approval_step_required'])) $field['approval_step_required'] = json_decode($this->_encode_field_approval_step_required($field['approval_step_required']), true);
            if(isset($field['child_tables']) && is_string($field['child_tables'])){
                $decodedChildTables = json_decode($field['child_tables'], true);
                if(is_array($decodedChildTables)) $field['child_tables'] = $decodedChildTables;
            }
            if (isset($field['data_type']) && $field['data_type'] === 'comments' && !empty($field['show_comments'])) {
                $field['show_comments'] = base64_decode($field['show_comments']);
                if ($this->_isBase64Encoded($field['show_comments'])) $field['show_comments'] = base64_decode($field['show_comments']);
            }
            $payload['CustomTableFields'][] = $field;
        }
        $linkedTos = $this->_rebuild_linked_tos();
        // Preserve every saved relationship even when its controller is supplied
        // by a plugin or is otherwise absent from App::objects('controller').
        foreach ($fields as $field) {
            if (!empty($field['linked_to']) && $field['linked_to'] !== '-1' && $field['linked_to'] !== -1) {
                $modelName = Inflector::classify(Inflector::singularize($field['linked_to']));
                if (!isset($linkedTos[$modelName])) $linkedTos[$modelName] = $modelName;
            }
        }
        $payload['linkedTos'] = json_encode($linkedTos);
        $payload['linkedTosWithDisplay'] = json_encode($this->_returnDetaultField($fields));

        if ($isChildForm) return $this->recreate_child($table['id'], true, $payload);

        // A brand-new AI form has no physical table yet. Create/rebuild it first,
        // then add the document-link columns. Inspecting columns before creation
        // caused SHOW COLUMNS to abort every first-time generation.
        $result = $this->recreate($table['id'], true, $payload);
        if (!empty($table['qc_document_id']) && !empty($table['id'])) {
            $this->_ensure_ai_form_link_columns($table['table_name'], $table['qc_document_id'], $table['id']);
        }
        return $result;
    }

    private function _ensure_ai_form_link_columns($tableName, $qcDocumentId, $customTableId) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $tableName)) {
            throw new InvalidArgumentException(__('Invalid generated table name.'));
        }
        $columns = array();
        foreach ((array)$this->CustomTable->query('SHOW COLUMNS FROM `'.$tableName.'`') as $row) {
            foreach ((array)$row as $details) {
                if (is_array($details) && isset($details['Field'])) $columns[$details['Field']] = true;
            }
        }
        $dataSource = $this->CustomTable->getDataSource();
        $alter = array();
        if (!isset($columns['qc_document_id'])) {
            $alter[] = 'ADD `qc_document_id` varchar(36) NOT NULL DEFAULT '.$dataSource->value($qcDocumentId, 'string');
        }
        if (!isset($columns['custom_table_id'])) {
            $alter[] = 'ADD `custom_table_id` varchar(36) NOT NULL DEFAULT '.$dataSource->value($customTableId, 'string');
        }
        if ($alter) $this->CustomTable->query('ALTER TABLE `'.$tableName.'` '.implode(', ', $alter));
    }

    private function _resolve_child_default_field(&$fields) {
        $active = array();
        foreach((array)$fields as $index => $field){
            if(empty($field['field_name']) || !empty($field['drop']) || ($field['data_type'] ?? '') === 'date-range' || in_array((int)$field['display_type'], array(5, 7, 8, 9, 10), true)) continue;
            $active[$field['field_name']] = $index;
            if(!empty($field['default_field'])) return $this->_clean_table_names($field['field_name']);
        }

        $defaultfield = null;
        foreach(array('text', 'date') as $preferredType){
            foreach($active as $fieldName => $index){
                if(isset($fields[$index]['data_type']) && $fields[$index]['data_type'] === $preferredType){
                    $defaultfield = $fieldName;
                    break 2;
                }
            }
        }
        if(!$defaultfield && $active) $defaultfield = key($active);
        if($defaultfield) $fields[$active[$defaultfield]]['default_field'] = 1;
        return $defaultfield ? $this->_clean_table_names($defaultfield) : null;
    }

    private function _rebuild_linked_tos() {
        $linkedTos = array();
        $skip = array('AppController', 'ApprovalsController', 'ApprovalCommentsController', 'CustomTablesController', 'FilesController', 'RecordsController', 'UserSessionsController');
        foreach (App::objects('controller') as $controller) {
            if (in_array($controller, $skip)) continue;
            $controller = str_replace('Controller', '', $controller);
            $table = $this->CustomTable->find('first', array(
                'recursive' => -1,
                'conditions' => array('CustomTable.table_name LIKE' => '%' . Inflector::underscore($controller)),
                'fields' => array('CustomTable.name', 'CustomTable.table_version')
            ));
            $className = Inflector::classify(Inflector::singularize($controller));
            $linkedTos[$className] = $table ? $table['CustomTable']['name'] . ' ver ' . $table['CustomTable']['table_version'] : $className;
        }
        return $linkedTos;
    }

    /**
     * Never replace working MVC files with a malformed API response.
     * `$--` is emitted when the API receives an unresolved linked-model display
     * mapping and produces PHP that cannot be parsed.
     */
    private function _generated_code_is_safe($value) {
        if (is_array($value)) {
            foreach ($value as $child) {
                if (!$this->_generated_code_is_safe($child)) return false;
            }
            return true;
        }
        return !is_string($value) || strpos($value, '$--') === false;
    }

    private function _ajax_generation_response($success, $message, $statusCode = 200) {
        if($this->_moduleRuleRebuild && !$success) throw new InternalErrorException($message);
        if (!$this->request->is('ajax')) return false;
        $this->autoRender = false;
        $this->response->type('json');
        if ($statusCode === 422 && $this->response->httpCodes(422) === null) {
            $this->response->httpCodes(array(422 => 'Unprocessable Content'));
        }
        $this->response->statusCode($statusCode);
        $this->response->body(json_encode(array(
            'success' => (bool)$success,
            'message' => $message
        )));
        return true;
    }

    private function _ensure_generated_child_tabs($code) {
        if (!is_string($code) || strpos($code, "id='linked-child-forms-source'") === false) return $code;
        if (strpos($code, 'change-request-child-tabs') !== false) return $code;
        $marker = "\t\t// Remove the staging area only after every linked child was placed.";
        if (strpos($code, $marker) === false) return $code;
        $tabs = "\t\tif(\$('#linked-child-forms-source .linked-child-form').length > 0){\n"
            . "\t\t\tvar childTabs = \$('<div id=\"change-request-child-tabs\"><ul></ul></div>');\n"
            . "\t\t\t\$('#linked-child-forms-source').before(childTabs);\n"
            . "\t\t\t\$('#linked-child-forms-source .linked-child-form').each(function(index){\n"
            . "\t\t\t\tvar panelId = 'change-request-child-tab-' + index;\n"
            . "\t\t\t\t\$(this).attr('id', panelId).appendTo(childTabs);\n"
            . "\t\t\t\t\$('<li></li>').append(\$('<a></a>', {href:'#' + panelId, text:\$(this).attr('data-child-name')})).appendTo(childTabs.children('ul'));\n"
            . "\t\t\t});\n"
            . "\t\t\t\$('#linked-child-forms-source').remove();\n"
            . "\t\t\tchildTabs.tabs();\n"
            . "\t\t}\n";
        return str_replace($marker, $tabs . $marker, $code);
    }

    private function _remove_generated_child_tab_titles($code) {
        if (!is_string($code) || strpos($code, "class='linked-child-form'") === false) return $code;
        return preg_replace(
            '~\s*<div><h4><\?php\s+echo\s+\$linkedTable\[\'CustomTable\'\]\[\'name\'\];\s*\?></h4></div>~',
            '',
            $code
        );
    }

    private function _avoid_single_child_nested_tabs($code) {
        if (!is_string($code) || strpos($code, "placement.prepend(tabs);") === false) return $code;
        $old = "\t\t\tif(tabs.children().length > 0){\n"
            . "\t\t\t\tplacement.prepend(tabs);\n"
            . "\t\t\t\tactivateGeneratedChildTabs(placement);\n"
            . "\t\t\t}";
        $new = "\t\t\tif(tabs.children().length > 0){\n"
            . "\t\t\t\t// The containing form tab already supplies the title when this\n"
            . "\t\t\t\t// Child Table field has only one child. A second tab repeats it.\n"
            . "\t\t\t\tif(placement.closest('.custom-form-tabs').length && tabs.children().length === 1) return;\n"
            . "\t\t\t\tplacement.prepend(tabs);\n"
            . "\t\t\t\tactivateGeneratedChildTabs(placement);\n"
            . "\t\t\t}";
        return str_replace($old, $new, $code);
    }
    

    public function edit($id = null) {
        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }
        $this->redirect(array('action' => 'view', $id));
    }

    public function _make_table_name($qc_doc_id = null,$type = null) {
        if($type == 'qc_documents'){
            $qcDocument = $this->CustomTable->QcDocument->find('first', array('recursive' => 0, 'conditions' => array('QcDocument.id' => $qc_doc_id),));
            $tableName = $qcDocument['QcDocument']['title'] . '_' . $qcDocument['QcDocument']['revision_number'];
            $tableName = $this->_clean_table_names($tableName);
            $tableName = $tableName . '_v';
            // check if any other tables is already created.
            $version = $this->CustomTable->find('count', array('conditions' => array('CustomTable.table_name LIKE' => '%' . $tableName . '%')));
            if($version)$version = $version + 1;
            else $version = 1;
            $tableName = $qcDocument['QcDocument']['title'] . '_' . $qcDocument['QcDocument']['revision_number'];
            $tableName = ltrim(rtrim($tableName));
            $tableName = 'tbl_'.$this->_clean_table_names($tableName);
            $tableName = Inflector::pluralize($tableName . '_v' . $version);
            return array($tableName, $version);
        }else if($type == 'processes'){
            $process = $this->CustomTable->Process->find('first', array('recursive' => 0, 'conditions' => array('Process.id' => $qc_doc_id),));
            $tableName = $process['Process']['name'];
            $tableName = ltrim(rtrim($tableName));
            $tableName = $this->_clean_table_names($tableName);
            $tableName = $tableName . '_v';
            // check if any other tables is already created.
            $version = $this->CustomTable->find('count', array('conditions' => array('CustomTable.table_name LIKE' => '%' . $tableName . '%')));
            if($version)$version = $version + 1;
            else $version = 1;
            $tableName = $tableName = $process['Process']['name'].'_'. $version;
            $tableName = 'tbl_'.$this->_clean_table_names($tableName);
            $tableName = Inflector::pluralize($tableName . '_v' . $version);
            return array($tableName, $version);
        }else if($type == 'masters'){            
            $tableName = $this->request->data['CustomTable']['name'];
            $tableName = ltrim(rtrim($tableName));
            $tableName = $this->_clean_table_names($tableName);
            $tableName = $tableName . '_v';
            // check if any other tables is already created.
            $version = $this->CustomTable->find('count', array('conditions' => array('CustomTable.table_name LIKE' => '%' . $tableName . '%')));
            $version = 1;
            $tableName = 'tbl_'.$this->_clean_table_names($tableName);
            $tableName = Inflector::pluralize($tableName .$version);
            return array($tableName, $version);
        }        
    }
    
    public function _make_child_table_name($qc_doc_id = null, $type = null, $linked = null) {
        if($type == 'qc_documents'){
            $qcDocument = $this->CustomTable->QcDocument->find('first', array('recursive' => 0, 'conditions' => array('QcDocument.id' => $qc_doc_id),));
            $linked = $linked + 1;
            $tableName = $qcDocument['QcDocument']['title'] . '' . $qcDocument['QcDocument']['revision_number'];
            $tableName = $this->_clean_table_names(ltrim(rtrim($tableName)));
            $tableName = $tableName . '_child_' . $linked . '_v';
            // check if any other tables is already created.
            $version = $this->CustomTable->find('count', array('conditions' => array('CustomTable.table_name LIKE' => '%' . $tableName . '%')));
            $version = $version + 1;
            $tableName = $qcDocument['QcDocument']['title'] . '' . $qcDocument['QcDocument']['revision_number'];
            $tableName = 'chd_'.$this->_clean_table_names($tableName);
            $tableName = Inflector::pluralize($tableName . '_child_' . $linked . '_v' . $version);
        }else if($type == 'processes'){
            $process = $this->CustomTable->Process->find('first', array('recursive' => 0, 'conditions' => array('Process.id' => $qc_doc_id),));
            $tableName = 'chd_'.$this->_clean_table_names(trim($process['Process']['name']));
            $tableName = $tableName;            
            $version = $this->CustomTable->find('count', array('conditions' => array('CustomTable.custom_table_id !='=>'', 'CustomTable.table_name LIKE' => '%' . $tableName .'%' )));
            $version = $version + 1;
            $tableName = 'chd_'.$this->_clean_table_names($process['Process']['name'].'_'. $version);
            $tableName = Inflector::pluralize($tableName . '_child_' . $linked . '_v' . $version);
        }
        return array($tableName, $version);
    }
    
    public function add_fields($type = null, $id = null, $f = null) {
        
    }

    public function existing_fields($type = null, $id = null, $f = null,$field = null,$custom_table_id = null) {
        $this->set('f', $f);
        $this->set('id', $id);
        $this->set('type', $type);
        $field_name = base64_decode($field);        
        $table = $this->CustomTable->find('first',array('conditions'=>array('CustomTable.id'=>$custom_table_id),'recursive'=>-1,'fields'=>array('CustomTable.id','CustomTable.fields')));
        $fields = json_decode($table['CustomTable']['fields'],true);
        foreach($fields as $field){
            if($field['field_name'] == $field_name){
                $fieldDetails = $field;
            }
        }
        $this->set('fieldDetails', $fieldDetails);
        $this->_commons($this->Session->read('User.id'));
    }

    /**
     * A date range is kept as one logical builder field, but generated forms
     * and physical tables use two ordinary DATE fields. This keeps the rest of
     * the legacy form generator compatible with the new composite control.
     */
    private function _expand_date_range_fields($fields) {
        $expanded = array();
        foreach ((array)$fields as $field) {
            if (empty($field['data_type']) || $field['data_type'] !== 'date-range') {
                $expanded[] = $field;
                continue;
            }

            $baseName = !empty($field['field_name']) ? $this->_clean_field_names($field['field_name']) : '';
            if ($baseName === '' || strlen($baseName) > 58 || !empty($field['default_field'])) {
                throw new BadRequestException(__('Date Range needs a field name of up to 58 characters and cannot be the default display field.'));
            }

            $oldBaseName = !empty($field['old_field_name']) && $field['old_field_name'] !== '0'
                ? $this->_clean_field_names($field['old_field_name'])
                : $baseName;
            $baseLabel = !empty($field['field_label']) ? $field['field_label'] : '';
            if ($baseLabel !== '' && $this->_isBase64Encoded($baseLabel)) $baseLabel = base64_decode($baseLabel);
            if ($baseLabel === '') $baseLabel = Inflector::humanize($baseName);
            $labels = array(
                'start' => !empty($field['date_range_start_label']) ? $field['date_range_start_label'] : $baseLabel . ' - Start',
                'end' => !empty($field['date_range_end_label']) ? $field['date_range_end_label'] : $baseLabel . ' - End'
            );
            $allowOpen = !empty($field['date_range_allow_open']) ? 1 : 0;
            $rangeSize = max(1, (int)floor((!empty($field['size']) ? (int)$field['size'] : 12) / 2));

            foreach (array('start', 'end') as $role) {
                $dateField = $field;
                $otherRole = $role === 'start' ? 'end' : 'start';
                $dateField['field_name'] = $baseName . '_' . $role;
                $dateField['old_field_name'] = $oldBaseName . '_' . $role;
                $dateField['field_label'] = base64_encode($labels[$role]);
                $dateField['data_type'] = 'date';
                $dateField['field_type'] = 5;
                $dateField['display_type'] = 0;
                $dateField['size'] = $rangeSize;
                $dateField['default_field'] = 0;
                $dateField['linked_to'] = -1;
                $dateField['date_range_group'] = $baseName;
                $dateField['date_range_role'] = $role;
                $dateField['date_range_other_field'] = $baseName . '_' . $otherRole;
                $dateField['date_range_allow_open'] = $allowOpen;
                $expanded[] = $dateField;
            }
        }
        return $expanded;
    }

    private function _date_range_generation_request($requestData) {
        $fields = $requestData['CustomTableFields'] ?? json_decode($requestData['CustomTable']['fields'] ?? '', true);
        if (!$fields) return $requestData;
        $requestData['CustomTableFields'] = $this->_expand_date_range_fields($fields);
        if (!empty($requestData['CustomTable'])) {
            $requestData['CustomTable']['fields'] = json_encode($requestData['CustomTableFields']);
        }
        return $requestData;
    }

    private function _validate_date_range_columns($tableName, $fields) {
        $dateFields = array_filter((array)$fields, function ($field) {
            return ($field['data_type'] ?? '') === 'date-range';
        });
        if (!$dateFields) return;
        $ordinary = array_fill_keys($this->reserved_fields, true);
        foreach ($fields as $field) {
            if (($field['data_type'] ?? '') !== 'date-range' && !empty($field['field_name'])) {
                $ordinary[$this->_clean_field_names($field['field_name'])] = true;
            }
        }

        $db = $this->CustomTable->getDataSource();
        $columns = $db->execute('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', array(), array($tableName));
        if (!$columns) throw new InternalErrorException(__('Could not verify Date Range columns.'));
        $existing = array_fill_keys($columns->fetchAll(PDO::FETCH_COLUMN), true);
        $columns->closeCursor();

        $definition = $this->CustomTable->find('first', array(
            'recursive' => -1, 'fields' => array('CustomTable.fields'),
            'conditions' => array('CustomTable.table_name' => $tableName, 'CustomTable.company_id' => $this->Session->read('User.company_id'))
        ));
        $saved = array_column(json_decode($definition['CustomTable']['fields'] ?? '', true) ?: array(), 'data_type', 'field_name');
        foreach ($this->_expand_date_range_fields($dateFields) as $endpoint) {
            $name = $endpoint['field_name'];
            $oldName = $endpoint['old_field_name'];
            $oldBase = substr($oldName, 0, strrpos($oldName, '_'));
            $savedRange = ($saved[$endpoint['date_range_group']] ?? null) === 'date-range';
            if (isset($ordinary[$name]) || (isset($existing[$name]) && !$savedRange)) {
                throw new BadRequestException(__('Date Range column %s is already in use.', h($name)));
            }
            if ($name !== $oldName && isset($existing[$oldName]) && ($saved[$oldBase] ?? null) !== 'date-range') {
                throw new BadRequestException(__('Date Range cannot rename a column from another field.'));
            }
            $ordinary[$name] = true;
        }
    }

    // 1st step add new table
    public function _add_new_table($table_name = null,$defaultfield = null,$sqld = null,$fields = null,$reconcileDeletedFields = false){
        // A child rebuild must never apply its field list to the parent table.
        // Fail closed if a reconcile call targets a different table than the
        // form currently being rebuilt.
        $requestTableName = !empty($this->request->data['CustomTable']['table_name']) ? $this->request->data['CustomTable']['table_name'] : null;
        if($reconcileDeletedFields && $requestTableName && $requestTableName !== $table_name){
            CakeLog::write('error', 'Refusing mismatched custom-table schema update. Requested: '.$requestTableName.' Target: '.$table_name);
            return false;
        }
        $definitionFields = $requestTableName === $table_name ? ($this->request->data['CustomTableFields'] ?? $fields) : $fields;
        if (!isset($this->_validatedDateRangeTables[$table_name])) {
            $this->_validate_date_range_columns($table_name, $definitionFields);
            $this->_validatedDateRangeTables[$table_name] = true;
        }
        $fields = $this->_expand_date_range_fields($fields);
        $updatesqls = array();
        $addsqls = array();
        $dropsqls = array();
        $sql = "CREATE TABLE IF NOT EXISTS `" . $table_name . "` ( ";
        $sql .= "`id` varchar(36) NOT NULL ,";
        $sql .= "`sr_no` int(11) NOT NULL AUTO_INCREMENT,";
        if(!empty($defaultfield)) $sql .= "`".$defaultfield."` varchar(255) NOT NULL,";
        $sql .= $sqld;
        $sql .= "
        `file_id` varchar(36) NULL,
        `file_key` varchar(50) NULL,
        `parent_id` varchar(36) NULL,
        `additional_files` text NULL,
        `publish` tinyint(1) DEFAULT '1' COMMENT '0=Un 1=Pub',
        `record_status` tinyint(1) DEFAULT '0' COMMENT '0=Un-locked, 1=Locked',
        `status_user_id` varchar(36) DEFAULT NULL,
        `approval_step_id` varchar(36) DEFAULT NULL,
        `created_by` varchar(36) NOT NULL,
        `created` datetime NOT NULL,
        `modified_by` varchar(36) NOT NULL,
        `approved_by` varchar(36) DEFAULT NULL,
        `prepared_by` varchar(36) DEFAULT NULL,
        `modified` datetime NOT NULL,
        `soft_delete` tinyint(1) NOT NULL DEFAULT '0',
        `branchid` varchar(36) DEFAULT NULL,
        `departmentid` varchar(36) DEFAULT NULL,
        `company_id` varchar(36) DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `sr_no` (`sr_no`)
        ) ENGINE=MyISAM AUTO_INCREMENT=1 DEFAULT CHARSET=utf8;
        ";

        if($this->CustomTable->query($sql)){

        }else{
            $this->Session->setFlash(__('Something went wrong'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect($this->referer());
        }
        // Rebuilds commonly receive saved fields with new=0. If an older table
        // is missing one of those columns, treating it as already present makes
        // the generated model invalid and every recursive find() returns false.
        $existingColumns = array();
        try{
            $columnRows = $this->CustomTable->query('SHOW COLUMNS FROM `'.$table_name.'`');
            foreach((array)$columnRows as $columnRow){
                foreach((array)$columnRow as $columnDetails){
                    if(is_array($columnDetails) && isset($columnDetails['Field'])) $existingColumns[$columnDetails['Field']] = $columnDetails;
                }
            }
        }catch(Exception $e){
            $existingColumns = array();
        }
        // run above sql first and then add alter table commands one by one
        foreach ($fields as $chkd) {
            $isMandatory = isset($chkd['mandatory']) ? $chkd['mandatory'] : (isset($chkd['mandetory']) ? $chkd['mandetory'] : 0);
            // Users outside the configured designation cannot submit these two fields.
            $allowOmissionOnAdd = $table_name === 'tbl_annexure_i_change_control_v1s'
                && in_array($chkd['field_name'] ?? '', array('expected_completion_date', 'identification_of_change'), true);
            $m = $isMandatory == 1 && !$allowOmissionOnAdd && empty($chkd['date_range_role']) ? ' NOT ' : '';

            $isRangeEndpoint = !empty($chkd['date_range_role']);
            if($chkd['new'] == 0 && !empty($chkd['field_name']) && !empty($chkd['old_field_name'])
                && (!$isRangeEndpoint || isset($existingColumns[$chkd['old_field_name']]))){
                switch ($chkd['field_type']) {
                    case 0: // varchar
                    $type = 'varchar('.$chkd['length'].')';
                    break;
                    case 1: // text
                    $type = 'text';
                    break;
                    case 2: // int
                    $type = 'int('.$chkd['length'].')';
                    break;
                    case 3: // tinyint
                    $type = 'tinyint('.$chkd['length'].')';
                    break;
                    case 4: // float
                    $type = 'float('.$chkd['length'].')';
                    break;
                    case 5: // date
                    $type = 'date';
                    break;
                    case 6: // datetime
                    $type = 'datetime';
                    break;
                    case 7: // file/upload metadata
                    $type = 'varchar('.max(255, (int)$chkd['length']).')';
                    break;
                default: // text
                $type = 'text';
                break;
            }


            if(!in_array($chkd['field_name'],$this->reserved_fields))$updatesqls[] = 'ALTER TABLE `'.$table_name.'` CHANGE `'.$chkd['old_field_name'].'` `'.$chkd['field_name'].'` '.$type. ' '. $m.' NULL;';
        }

        if($chkd['drop'] == 1){
            if(!in_array($chkd['field_name'],$this->reserved_fields))$dropsqls[] = 'ALTER TABLE `'.$table_name.'` DROP `'.$chkd['field_name'].'`;';
        }

        $columnMissing = !empty($existingColumns) && !isset($existingColumns[$chkd['field_name']]);
        $rangeRename = !empty($chkd['date_range_role']) && empty($chkd['new'])
            && isset($existingColumns[$chkd['old_field_name']]);
        if(($chkd['new'] == 1 || $columnMissing) && !$rangeRename
            && (!$isRangeEndpoint || !isset($existingColumns[$chkd['field_name']]))){
            switch ($chkd['field_type']) {
            case 0: // varchar
            $type = 'varchar('.$chkd['length'].')';
            break;
            case 1: // text
            $type = 'text';
            break;
            case 2: // int
            $type = 'int('.$chkd['length'].')';
            break;
            case 3: // tinyint
            $type = 'tinyint('.$chkd['length'].')';
            break;
            case 4: // float
            $type = 'float('.$chkd['length'].')';
            break;
            case 5: // date
            $type = 'date';
            break;
            case 6: // datetime
            $type = 'datetime';
            break;
            default: // text
            $type = 'text';
            break;
            case 7: // file/upload metadata
            $type = 'varchar('.max(255, (int)$chkd['length']).')';
            break;
        }

        if($chkd['display_type'] != 7 && $chkd['display_type'] != 5 && $chkd['display_type'] != 10){
            if(!in_array($chkd['field_name'],$this->reserved_fields)){
                $addsqls[] =  'ALTER TABLE `'.$table_name.'` ADD `'.$chkd['field_name'].'` '.$type.' '. $m .' NULL AFTER `sr_no`;';
                $existingColumns[$chkd['field_name']] = array('Field' => $chkd['field_name']);
            }
        }
    }
}

    if($updatesqls){
        foreach($updatesqls as $updatesql){
            try{
                $this->CustomTable->query($updatesql);
            }catch(Exception $e){
                CakeLog::write('error', 'Custom table column update failed: '.$e->getMessage().' SQL: '.$updatesql);
            }
        }
    }

    // Any non-system column absent from the saved field JSON is a deleted
    // custom field. Remove it from the physical table as part of rebuilding.
    if($reconcileDeletedFields){
        $configuredColumns = array();
        foreach((array)$fields as $configuredField){
            if(!empty($configuredField['field_name'])) $configuredColumns[$configuredField['field_name']] = true;
            if(!empty($configuredField['old_field_name'])) $configuredColumns[$configuredField['old_field_name']] = true;
        }
        foreach($existingColumns as $existingColumn => $columnDetails){
            if(in_array($existingColumn, $this->reserved_fields) || isset($configuredColumns[$existingColumn])) continue;
            $dropsqls[] = 'ALTER TABLE `'.$table_name.'` DROP `'.$existingColumn.'`;';
        }
    }

    foreach(array_unique($dropsqls) as $dropsql){
        try{
            $this->CustomTable->query($dropsql);
        }catch(Exception $e){
            CakeLog::write('error', 'Custom table column drop failed: '.$e->getMessage().' SQL: '.$dropsql);
        }
    }

    if($addsqls){
        foreach($addsqls as $addsql){
            try{
            $this->CustomTable->query($addsql);
            }catch(Exception $e){
               
            }
        }
    }
    return true;
}
    /**
     * add method
     *
     * @return void
     */
    public function add() {
        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }

        if(empty($this->request->params['named']['qc_document_id']) && empty($this->request->params['named']['process_id'])){
            $this->Session->setFlash(__('Select Document/Process first'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'custom_tables', 'action' => 'index',$n));
        }

        if ($this->_show_approvals()) {
            $this->loadModel('User');
            $this->User->recursive = 0;
            $userids = $this->User->find('list', array('order' => array('User.name' => 'ASC'), 'conditions' => array('User.publish' => 1, 'User.soft_delete' => 0, 'User.is_approver' => 1)));
            $this->set(array('userids' => $userids));
            $this->set(array('showApprovals' => $this->_show_approvals()));
        }
        // block adding table if document is not available
        if($this->request->params['named']['qc_document_id']){
            $options = array('recursive' => - 1, 'conditions' => array('QcDocument.id' => $this->request->params['named']['qc_document_id']));
            $qcDoc = $this->CustomTable->QcDocument->find('first', $options);
            $this->set('qcDoc', $qcDoc);
            $file_type = $qcDoc['QcDocument']['file_type'];
            $file_name = $qcDoc['QcDocument']['title'];
            $document_number = $qcDoc['QcDocument']['document_number'];
            $document_version = $qcDoc['QcDocument']['revision_number'];
            
            // $file_name = $document_number . '-' . $file_name . '-' . $document_version . '.' . $file_type;

            $file_name = $document_number . '-' . $file_name . '-' . $document_version;
            $file_name = $this->_clean_table_names($file_name);
            $file_name = $file_name . '.' . $file_type;

            $qcpfile = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . 'qc_documents' . DS . $this->request->params['named']['qc_document_id'] . DS . $file_name;
            if (!file_exists($qcpfile)) {
                $this->Session->setFlash(__('You are creating HTML form without any document.'));                
            }                
        }else{
            $this->Session->setFlash(__('You are creating HTML form without any document.'));            
        }        

        $this->_commons($this->Session->read('User.id'));
        
        // after form submit
        if ($this->request->is('post')) {
            
            $this->_commons($this->Session->read('User.id'));
            
            $this->_normalize_submit_auth_required();
            $this->request->data['CustomTable']['password'] = Security::hash($this->request->data['CustomTable']['password'], 'md5', true);
            
            foreach($this->request->data['CustomTableFields'] as $fields){
                if($fields['default_field'] == 1){
                    $defaultfield = $this->_clean_table_names($fields['field_name']);
                }
            }

            if ($defaultfield == '') {
                $this->Session->setFlash(__('Default field missing'));
                $this->redirect(array('action' => 'add', $id, 'qc_document_id' => $this->request->params['named']['qc_document_id']));
            }

            $fieldTypes = $this->CustomTable->customArray['fieldTypes'];
            
            if(isset($this->request->params['named']['qc_document_id'])){
                $table_name_version = $this->_make_table_name($this->request->data['CustomTable']['qc_document_id'],'qc_documents');

            // for processes                
            }else if(isset($this->request->params['named']['process_id'])){                
                $table_name_version = $this->_make_table_name($this->request->data['CustomTable']['process_id'],'processes');
            // if none
            }else{
                
            }

            $this->request->data['CustomTable']['table_name'] = $table_name_version[0];
            $this->request->data['CustomTable']['table_version'] = $table_name_version[1];
            $table_name = $table_name_version[0];
            //prepare sql
            $this->request->data['CustomTable']['fields'] = json_encode($this->request->data['CustomTableFields']);
            $this->request->data['CustomTable']['system_table_id'] = $this->_get_system_table_id();

            $this->CustomTable->create();
            // move new onlyoffice document to new location
            if($this->request->data['CustomTable']['qc_document_id']){
                $options = array('recursive' => - 1, 'conditions' => array('QcDocument.id' => $this->request->data['CustomTable']['qc_document_id']));
                $qcDoc = $this->CustomTable->QcDocument->find('first', $options);
                $this->set('qcDoc', $qcDoc);
                $file_type = $qcDoc['QcDocument']['file_type'];
                $file_name = $qcDoc['QcDocument']['title'];
                $document_number = $qcDoc['QcDocument']['document_number'];
                $document_version = $qcDoc['QcDocument']['revision_number'];
                // $file_name = $document_number . '-' . $file_name . '-' . $document_version . '.' . $file_type;

                $file_name = $document_number . '-' . $file_name . '-' . $document_version;
                $file_name = $this->_clean_table_names($file_name);
                $file_name = $file_name . '.' . $file_type;

                $qcpfile = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . 'custom_tables' . DS . $this->request->data['CustomTable']['qc_document_id'] . DS . $file_name;
                if (!file_exists($qcpfile)) {
                    
                }    
            }else if($this->request->data['CustomTable']['process_id']){
                $options = array('recursive' => - 1, 'conditions' => array('Process.id' => $this->request->data['CustomTable']['process_id']));
                $proDoc = $this->CustomTable->Process->find('first', $options);
                $this->set('proDoc', $proDoc);
                $file_type = $proDoc['Process']['file_type'];
                $file_name = $proDoc['Process']['file_name'];
                
                $file_name = $file_name;
                $qcpfile = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . 'custom_tables' . DS . $this->request->data['CustomTable']['process_id'] . DS . $file_name;
                if (!file_exists($qcpfile)) {                    
                    
                }
            }
            
            $newFields = array();
            foreach($this->request->data['CustomTableFields'] as $fields){
                if($fields['drop'] == 1){
                    unset($fields);
                }else{
                    $fields['who_can_edit'] = $this->_encode_field_editors(isset($fields['who_can_edit']) ? $fields['who_can_edit'] : array());
                    $fields['who_can_edit_designations'] = $this->_encode_field_editors(isset($fields['who_can_edit_designations']) ? $fields['who_can_edit_designations'] : array());
                    $fields['who_can_edit_departments'] = $this->_encode_field_editors(isset($fields['who_can_edit_departments']) ? $fields['who_can_edit_departments'] : array());
                    if(isset($fields['approval_step_rules'])) $fields['approval_step_rules'] = $this->_encode_field_approval_step_rules($fields['approval_step_rules']);
                    if(isset($fields['approval_step_required'])) $fields['approval_step_required'] = $this->_encode_field_approval_step_required($fields['approval_step_required']);
                    if((int)$fields['display_type'] === 7 && !empty($fields['show_comments'])) $fields['show_comments'] = base64_encode($fields['show_comments']);
                    if(isset($fields['child_tables']) && is_array($fields['child_tables'])) $fields['child_tables'] = json_encode($fields['child_tables']);
                    if(!empty($fields['field_name'])) $fields['field_name'] = $this->_clean_field_names($fields['field_name']);
                    // $fields['field_label'] = Inflector::humanize($this->_clean_table_names($fields['field_label']));
                    $fields['field_label'] = base64_encode($fields['field_label']);
                    $newFields[] = $fields;        
                }                
            }
            
            if(is_array($newFields)){
                $this->request->data['CustomTableFields'] = $newFields;
                $this->request->data['CustomTable']['fields'] = json_encode($newFields);    
            }

            if ($this->CustomTable->save($this->request->data)) {
                $qcDocument = $this->CustomTable->QcDocument->find('first',array('conditions'=>array('QcDocument.id'=>$this->request->data['CustomTable']['qc_document_id']),'recursive'=>-1,));
                if($qcDocument){
                    $qcDocument['QcDocument']['schedule_id'] = $this->request->data['QcDocument']['schedule_id'];
                    $qcDocument['QcDocument']['data_type'] = $this->request->data['QcDocument']['data_type'];
                    $qcDocument['QcDocument']['data_update_type'] = $this->request->data['QcDocument']['data_update_type'];
                    $this->CustomTable->QcDocument->save($qcDocument,false);
                }

                // update approval process 
                $this->loadModel('ApprovalProcess');
                $apprpvalProcess = $this->ApprovalProcess->find('first',array('conditions'=>array('ApprovalProcess.id'=>$this->request->data['CustomTable']['approval_process_id'])));
                if($apprpvalProcess){
                    $applicableTos = json_decode($apprpvalProcess['ApprovalProcess']['applicable_to'],true);
                    if(!is_array($applicableTos)) $applicableTos = array();
                    $customTableId = $this->CustomTable->id;
                    if(!in_array($customTableId, $applicableTos)){
                        $applicableTos[] = $customTableId;
                        $apprpvalProcess['ApprovalProcess']['applicable_to'] = json_encode($applicableTos);
                        $this->ApprovalProcess->create();
                        $this->ApprovalProcess->save($apprpvalProcess,false);
                    }
                }

                // update qc document schedule & types
                
                $file = Configure::read('path') . DS . $this->CustomTable->id . DS . $file_name;
                
                if (!file_exists(Configure::read('path') . DS . $this->CustomTable->id)) {
                    $pathfolder = new Folder();
                    // create folder
                    if ($pathfolder->create(Configure::read('path') . DS . $this->CustomTable->id)) {
                        chmod(Configure::read('path') . DS . $this->CustomTable->id,0777);
                        
                        if(file_exists($qcpfile)){
                            if (copy($qcpfile, $file)) {
                                $key = $this->_generate_onlyoffice_key($this->CustomTable->id . date('Ymdhis'));
                                $this->set('file_key', $key);

                            } else {
                                $this->Session->setFlash(__('Copy file failed'));
                                $this->redirect(array('action' => 'index', 'qc_document_id' => $this->request->params['named']['qc_document_id'],'process_id' => $this->request->params['named']['process_id']));
                            }    
                        }

                        $rec = $this->CustomTable->find('first', array('recursive' => - 1, 'conditions' => array('CustomTable.id' => $this->CustomTable->id)));
                        $rec['CustomTable']['file_key'] = $key;
                        $this->CustomTable->create();
                        $this->CustomTable->save($rec['CustomTable']);
                        
                        if($this->request->data['CustomTable']['qc_document_id']){
                            $sqld.= "`qc_document_id` varchar(36) NOT NULL DEFAULT '" . $this->request->data['CustomTable']['qc_document_id'] . "',
                            ";
                        }else if($this->request->data['CustomTable']['process_id']){
                            $sqld.= "`process_id` varchar(36) NOT NULL DEFAULT '" . $this->request->data['CustomTable']['process_id'] . "',
                            ";
                            $sqld.= "`qc_document_id` varchar(36) NULL',
                            ";
                        }
                        
                        $sqld .= "`custom_table_id` varchar(36) NOT NULL DEFAULT '" . $this->CustomTable->id . "',
                        ";
                        
                        $friendlyName = $this->request->data['CustomTable']['name'];
                        
                        unset($this->request->data['History']);
                        $generationRequest = $this->_date_range_generation_request($this->request->data);
                        $data = array($generationRequest,$table_name,$friendlyName,$defaultfield);

                        $result = $this->curl('post','custom_forms', 'create',$data);
                        $result = json_decode($result,true);
                        
                        if(!$result || $result['error'] == 1){
                            echo __("Something went wrong. Please try again");
                        }else{                            
                            $result = json_decode($result['response']['finalResult'],true);
                            if (!$this->_generated_code_is_safe($result)) {
                                $message = __('API returned invalid linked-field PHP. Generated MVC files were not written.');
                                CakeLog::write('error', $message . ' Table: ' . $table_name);
                                throw new InternalErrorException($message);
                            }
                            if($result['controller']){
                                $controller_file_name = Inflector::pluralize(Inflector::Classify($table_name)) . 'Controller.php';
                                $folder = APP . 'Controller';
                                $file = $folder .  DS . $controller_file_name;
                                $this->_write_to_file($folder,$file,$result['controller']);
                            }

                            if($result['model']){
                                $name = Inflector::Classify($table_name) . '.php';
                                $folder = APP . 'Model';
                                $file = $folder . DS . $name;
                                $this->_write_to_file($folder,$file,$result['model']);
                            }                            

                            $viewCode = json_decode($result['viewFile'],true);

                            chmod(APP . 'View', 0777);
                            $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name));        
                            $modelFolder = new Folder();
                            $modelFolder->create($folder);
                            chmod($folder, 0777);

                            if($viewCode['index']){
                                $file = $folder . DS . 'index.ctp';
                                $this->_write_to_file($folder,$file,$viewCode['index']);
                            }

                            if($viewCode['index']){
                                $file = $folder . DS . 'view.ctp';                                
                                $this->_write_to_file($folder,$file,$viewCode['view']);
                                
                            }

                            $addCode = json_decode($result['formFile'],true);

                            if($addCode['add']){
                                $file = $folder . DS . 'add.ctp';                                
                                $this->_write_to_file($folder,$file,$addCode['add']);
                                
                            }

                            if($addCode['edit']){
                                $file = $folder . DS . 'edit.ctp';                                
                                $this->_write_to_file($folder,$file,$addCode['edit']);
                                
                            }
                        }

                        $sqlresult = $this->_add_new_table($table_name,$defaultfield,$sqld,$this->request->data['CustomTableFields'],true);
                        // $this->_clear_cake_cache();
                        // everything run properly -- now create table
                        if ($this->_show_approvals()) $this->_save_approvals($this->CustomTable->id);
                        $this->Session->setFlash(__('Form created'));
                        $this->redirect(array('action' => 'recreate',$this->CustomTable->id, 'qc_document_id' => $this->request->params['named']['qc_document_id'],'process_id' => $this->request->params['named']['process_id']));
                        
                    } else {
                        echo __("failed folder - 1") . Configure::read('path');
                        $this->Session->setFlash(__('Custom Table id folder could not be created'));
                        $this->redirect(array('action' => 'index', 'qc_document_id' => $this->request->params['named']['qc_document_id'],'process_id' => $this->request->params['named']['process_id']));
                    }
                } else {
                    $this->Session->setFlash(__('Custom Table id folder already exixts'));
                    $this->redirect(array('action' => 'index', 'qc_document_id' => $this->request->params['named']['qc_document_id'],'process_id' => $this->request->params['named']['process_id']));
                }
                $this->redirect(array('action' => 'index', 'qc_document_id' => $this->request->params['named']['qc_document_id'],'process_id' => $this->request->params['named']['process_id']));
            } else {
                $this->Session->setFlash(__('The custom table '.$this->request->data['CustomTable']['table_name'].' could not be saved. Please, try again.'));
            }
        }
        if ($this->request->params['named']['qc_document_id'] || $this->request->params['named']['process_id']) {
            // generate table name
            // for documets
            if(isset($this->request->params['named']['qc_document_id'])){
                $qcDocument = $this->CustomTable->QcDocument->find('first', array('recursive' => 0, 'conditions' => array('QcDocument.id' => $this->request->params['named']['qc_document_id']),));
                $table_name_version = $this->_make_table_name($this->request->params['named']['qc_document_id'],'qc_documents');
                $this->set('qcDocument', $qcDocument);
                $this->set('name', $qcDocument['QcDocument']['name']);
                $this->set('table_name', $table_name_version[0]);
                $this->set('table_version', $table_name_version[1]);
                $this->_set_file($this->request->params['named']['qc_document_id'],'qc_documents');

            // for processes                
            }else if(isset($this->request->params['named']['process_id'])){
                $process = $this->CustomTable->Process->find('first', array('recursive' => 0, 'conditions' => array('Process.id' => $this->request->params['named']['process_id']),));
                $table_name_version = $this->_make_table_name($this->request->params['named']['process_id'],'processes');
                $this->set('process', $process);
                $this->set('table_name', $table_name_version[0]);
                $this->set('table_version', $table_name_version[1]);
                $this->_set_file($this->request->params['named']['process_id'],'processes');
            // if none
            }else{
                
            }
            
            if($qcDocument['QcDocument']['parent_document_id']){
                $parent = $this->CustomTable->find('first',array(
                    'recursive'=>-1,
                    'fields'=>array('CustomTable.id','CustomTable.fields'),
                    'conditions'=>array('CustomTable.qc_document_id'=>$qcDocument['QcDocument']['parent_document_id'])));
                
                if($parent){
                    $parentFields = json_decode($parent['CustomTable']['fields'],true);                    
                    foreach ($parentFields as $f) {                        
                        if($f["data_type"] == 'radio')$fieldNames[$f["field_name"]] = $f["field_name"];
                        $fields[$f["field_name"]] = $f;
                        $this->set("fieldNames", $fieldNames);
                        $this->set("fields", $fields);   
                        $this->set("parent",$parent);                     
                    }
                }

            }

            if(!$qcDocument && !$process){
                $this->Session->setFlash(__('Select Document/Process first'), 'default', array('class' => 'alert alert-warning'));
                $this->redirect(array('controller' => 'custom_tables', 'action' => 'index',$n));   
            }
            
        } else {
            $this->Session->setFlash(__('Chose document first to create table. Tables are linked with documents and document must be present before adding table.'));
            $this->redirect(array('controller' => 'qc_documents', 'action' => 'index'));
        }        
    }

    public function _set_file($id = null,$type = null){        
        // before form submit
        // create call back folder
        $folder = WWW_ROOT . 'files' . DS . $this->Session->read('User.company_id') . DS . 'save_doc' . DS . $id;
        
        $callbackFolder = new Folder();
        $callbackFolder->create($folder);
        // generate key
        // move new onlyoffice document to new location
        if($type  == 'qc_documents'){
            $options = array('recursive' => - 1, 'conditions' => array('QcDocument.id' => $this->request->params['named']['qc_document_id']));
            $qcDoc = $this->CustomTable->QcDocument->find('first', $options);
            $this->set('qcDoc', $qcDoc);    

            $file_type = $qcDoc['QcDocument']['file_type'];
            $file_name = $qcDoc['QcDocument']['title'];
            $document_number = $qcDoc['QcDocument']['document_number'];
            $document_version = $qcDoc['QcDocument']['revision_number'];
            // $file_name = $document_number . '-' . $file_name . '-' . $document_version . '.' . $file_type;

            $file_name = $document_number . '-' . $file_name . '-' . $document_version;
            $file_name = $this->_clean_table_names($file_name);
            $file_name = $file_name . '.' . $file_type;

        }else if($type == 'processes'){
            $options = array('recursive' => - 1, 'conditions' => array('Process.id' => $id));
            $process = $this->CustomTable->Process->find('first', $options);
            $this->set('process', $process);    

            $file_type = $process['Process']['file_type'];
            $file_name = $process['Process']['file_name'];
        }
        
        
        
        $qcpfile = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . $type . DS . $id . DS . $file_name;
        $tofile = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . 'custom_tables' . DS . $id . DS . $file_name;
        $tofolder = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . 'custom_tables' . DS . $id . DS;

        if(file_exists($tofolder)){
            unlink($tofolder);
        }


        if (file_exists($qcpfile)) {
            $folder = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . 'custom_tables' . DS . $id;
            $tmpfolder = new Folder();
            if ($tmpfolder->create($folder)) {
                if (copy($qcpfile, $tofile)) {
                } else {
                    $this->Session->setFlash(__('File copy failed'));
                    $this->redirect(array('action' => 'index', 'qc_document_id' => $this->request->params['named']['qc_document_id'],'process_id' => $this->request->params['named']['process_id']));
                }
            } else {
                $this->Session->setFlash(__('Folder creation failed'));
                $this->redirect(array('action' => 'index', 'qc_document_id' => $this->request->params['named']['qc_document_id'],'process_id' => $this->request->params['named']['process_id']));
            }
        } else {        
            $this->Session->setFlash(__('You are creating HTML form without any document.'));            
        }
        $this->set('key', $this->_generate_onlyoffice_key($id));
    }
    /**
     * add method
     *
     * @return void
     */
    public function add_child() {

        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }

        if(empty($this->request->params['named']['qc_document_id']) && empty($this->request->params['named']['process_id'])){
            $this->Session->setFlash(__('Select Document/Process first'), 'default', array('class' => 'alert alert-warning'));
            $this->redirect(array('controller' => 'custom_tables', 'action' => 'index',$n));   
        }

        if ($this->_show_approvals()) {
            $this->loadModel('User');
            $this->User->recursive = 0;
            $userids = $this->User->find('list', array('order' => array('User.name' => 'ASC'), 'conditions' => array('User.publish' => 1, 'User.soft_delete' => 0, 'User.is_approver' => 1)));
            $this->set(array('userids' => $userids));
            $this->set(array('showApprovals' => $this->_show_approvals()));
        }
        $this->_commons($this->Session->read('User.id'));
        $this->CustomTable->virtualFields = array(
            'linked' => 'select count(*) from `custom_tables` where `custom_tables`.`custom_table_id` LIKE CustomTable.id ',
            'childDoc' => 'select count(*) from `qc_documents` where QcDocument.parent_document_id LIKE `qc_documents`.id ',
        );

        $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.id' => $this->request->params['named']['custom_table_id'])));
        // Recover a recent failed draft for this user and parent form. History
        // already contains the submitted builder payload, so field rows should
        // not disappear merely because the CustomTable insert failed.
        if(!$this->request->is('post')){
            $this->loadModel('History');
            $draftHistory = $this->History->find('first', array(
                'recursive' => -1,
                'conditions' => array(
                    'History.controller_name' => 'custom_tables',
                    'History.action' => 'add_child',
                    'History.created_by' => $this->Session->read('User.id'),
                    'History.created >=' => date('Y-m-d H:i:s', strtotime('-30 minutes')),
                    'History.post_values LIKE' => '%CustomTableFields%'
                ),
                'order' => array('History.created' => 'DESC')
            ));
            $draftEnvelope = !empty($draftHistory['History']['post_values']) ? json_decode($draftHistory['History']['post_values'], true) : array();
            $draft = isset($draftEnvelope[0]) && is_array($draftEnvelope[0]) ? $draftEnvelope[0] : array();
            if(
                !empty($draft['CustomTableFields']) &&
                !empty($draft['CustomTable']['custom_table_id']) &&
                $draft['CustomTable']['custom_table_id'] === $customTable['CustomTable']['id']
            ){
                unset($draft['CustomTable']['password'], $draft['CustomTable']['re-password'], $draft['CustomTable']['table_name'], $draft['CustomTable']['fields']);
                $this->request->data['CustomTable'] = $draft['CustomTable'];
                $this->request->data['CustomTableFields'] = array_values($draft['CustomTableFields']);
                $this->set('fieldDetails', $this->request->data['CustomTableFields']);
            }
        }
        // afert form submit
        if ($this->request->is('post')) {            

            $this->request->data['CustomTable']['password'] = Security::hash($this->request->data['CustomTable']['password'], 'md5', true);

            $defaultfield = null;
            foreach($this->request->data['CustomTableFields'] as $fields){
                if($fields['default_field'] == 1){
                    $defaultfield = $this->_clean_table_names($fields['field_name']);
                }
            }

            if (empty($defaultfield)) {
                $this->Session->setFlash(__('Default field missing'));
                $this->redirect(array('action' => 'add_child', 'custom_table_id' => $customTable['CustomTable']['id'], 'qc_document_id' => $this->request->params['named']['qc_document_id'], 'process_id' => $this->request->params['named']['process_id']));
            }

            $fieldTypes = $this->CustomTable->customArray['fieldTypes'];
            $friendlyName = $this->request->data['CustomTable']['name'];

            if($this->request->params['named']['qc_document_id'] != ''){                
                $qcDocument = $this->CustomTable->QcDocument->find('first', array('recursive' => 0, 'conditions' => array('QcDocument.id' => $this->request->params['named']['qc_document_id']),));
                $table_name_version = $this->_make_child_table_name($this->request->params['named']['qc_document_id'],'qc_documents',$customTable['CustomTable']['linked']);
            // for processes                
            }else if($this->request->params['named']['process_id'] != ''){
                $process = $this->CustomTable->Process->find('first', array('recursive' => 0, 'conditions' => array('Process.id' => $this->request->params['named']['process_id']),));
                $table_name_version = $this->_make_child_table_name($this->request->params['named']['process_id'],'processes',$customTable['CustomTable']['linked']);                
            }else{
                
            }

            
            $this->request->data['CustomTable']['table_name'] = $table_name_version[0];
            $this->request->data['CustomTable']['table_version'] = $table_name_version[1];
            $table_name = $table_name_version[0];
            //prepare sql
            $this->request->data['CustomTable']['fields'] = json_encode($this->request->data['CustomTableFields']);
            $this->request->data['CustomTable']['system_table_id'] = $this->_get_system_table_id();
            
            // Build the relationship list from child records that actually exist.
            // Never trust stale has_many JSON left by an earlier failed attempt.
            $existingChildren = $this->CustomTable->find('all', array(
                'recursive' => -1,
                'conditions' => array('CustomTable.custom_table_id' => $customTable['CustomTable']['id']),
                'fields' => array('CustomTable.table_name', 'CustomTable.name', 'CustomTable.table_version')
            ));
            $hasMany = array();
            foreach($existingChildren as $existingChild){
                $hasMany[] = array(
                    'table_name' => $existingChild['CustomTable']['table_name'],
                    'friendly_name' => $existingChild['CustomTable']['name'],
                    'table_version' => $existingChild['CustomTable']['table_version']
                );
            }
            $hasMany[] = array('table_name' => $this->request->data['CustomTable']['table_name'], 'friendly_name' => $this->request->data['CustomTable']['name'], 'table_version' => $this->request->data['CustomTable']['table_version']);
            $hasMany = array_values(array_unique($hasMany, SORT_REGULAR));
            
            $newFields = array();
            foreach($this->request->data['CustomTableFields'] as $fields){
                if($fields['drop'] == 1){
                    unset($fields);
                }else{
                    $fields['who_can_edit'] = $this->_encode_field_editors(isset($fields['who_can_edit']) ? $fields['who_can_edit'] : array());
                    $fields['who_can_edit_designations'] = $this->_encode_field_editors(isset($fields['who_can_edit_designations']) ? $fields['who_can_edit_designations'] : array());
                    $fields['who_can_edit_departments'] = $this->_encode_field_editors(isset($fields['who_can_edit_departments']) ? $fields['who_can_edit_departments'] : array());
                    if(isset($fields['approval_step_rules'])) $fields['approval_step_rules'] = $this->_encode_field_approval_step_rules($fields['approval_step_rules']);
                    if(isset($fields['approval_step_required'])) $fields['approval_step_required'] = $this->_encode_field_approval_step_required($fields['approval_step_required']);
                    if((int)$fields['display_type'] === 7 && !empty($fields['show_comments'])) $fields['show_comments'] = base64_encode($fields['show_comments']);
                    if(isset($fields['child_tables']) && is_array($fields['child_tables'])) $fields['child_tables'] = json_encode($fields['child_tables']);
                    if(!empty($fields['field_name'])) $fields['field_name'] = $this->_clean_field_names($fields['field_name']);
                    $fields['field_label'] = base64_encode($fields['field_label']);
                    $newFields[] = $fields;                    
                }                
            }
            
            if(is_array($newFields)){
                $this->request->data['CustomTable']['fields'] = json_encode($newFields);    
                $this->request->data['CustomTableFields'] = $newFields;
            }
            
            $customTable['CustomTable']['has_many_existing'] = json_encode($hasMany);
            
            // The parent lookup/save above may leave Model::id populated. Always
            // reset model state so this operation is an INSERT for the new child.
            $this->CustomTable->create();
            if ($this->CustomTable->save($this->request->data)) {
                $childTableId = $this->CustomTable->id;
                $dataSource = $this->CustomTable->getDataSource();
                $this->CustomTable->updateAll(
                    array('CustomTable.has_many' => $dataSource->value(json_encode($hasMany))),
                    array('CustomTable.id' => $customTable['CustomTable']['id'])
                );
                $customTable['CustomTable']['has_many'] = json_encode($hasMany);
                $this->CustomTable->id = $childTableId;
                
                $customTable['CustomTable']['has_many_existing'] = json_encode($hasMany);
                $generationRequest = $this->_date_range_generation_request($this->request->data);
                $data = array($generationRequest,$table_name,$friendlyName,$defaultfield,$this->_date_range_generation_request($customTable));
                $result = $this->curl('post','custom_forms','create_child',$data);
                $result = json_decode($result,true);
                

                if(!$result || $result['error'] == 1){
                    echo __("Something went wrong. Please try again");
                }else{
                    $result = json_decode($result['response']['finalResult'],true);
                    if (!$this->_generated_code_is_safe($result)) {
                        $message = __('API returned invalid linked-field PHP. Generated MVC files were not written.');
                        CakeLog::write('error', $message . ' Table: ' . $table_name);
                        throw new InternalErrorException($message);
                    }
                    
                    if($result['controller']){
                        $controller_file_name = Inflector::pluralize(Inflector::Classify($table_name)) . 'Controller.php';
                        $folder = APP . 'Controller';
                        $file = $folder . DS . $controller_file_name;
                        $this->_write_to_file($folder,$file,$result['controller']);
                    }

                    if($result['model']){

                        $name = Inflector::Classify($table_name) . '.php';
                        $folder = APP . 'Model';
                        $file = $folder . DS . $name;
                        $this->_write_to_file($folder,$file,$result['model']);
                    }

                    // $viewCode = json_decode($result['viewFile'],true);

                    $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name));
                    $modelFolder = new Folder();
                    $modelFolder->create($folder);

                    if($result['index']){
                        $file = $folder . DS . 'index.ctp';
                        $this->_write_to_file($folder,$file,$result['index']);
                    }

                    if($result['api']){
                        $file = $folder . DS . 'json.ctp';
                        $this->_write_to_file($folder,$file,$result['api']);
                    }

                    if($result['xml']){
                        $file = $folder . DS . 'xml.ctp';
                        $this->_write_to_file($folder,$file,$result['xml']);
                    }

                    $addCode = json_decode($result['formFile'],true);
                    
                    foreach($addCode as $file => $code){
                        $file = $folder . DS . $file.'.ctp';
                        $this->_write_to_file($folder,$file,$code);
                    }
                    
                    if($result['parentModelFile']){

                        $name = Inflector::Classify($customTable['CustomTable']['table_name']) . '.php';
                        $folder = APP . 'Model';
                        $file = $folder . DS . $name;
                        $this->_write_to_file($folder,$file,$result['parentModelFile']);
                    }                    
                }



                if($this->request->data['CustomTable']['qc_document_id']){
                    $sqld.= "`qc_document_id` varchar(36) NOT NULL DEFAULT '" . $this->request->data['CustomTable']['qc_document_id'] . "',
                    ";
                }else if($this->request->data['CustomTable']['process_id']){
                    $sqld.= "`process_id` varchar(36) NOT NULL DEFAULT '" . $this->request->data['CustomTable']['process_id'] . "',
                    ";
                    $sqld.= "`qc_document_id` varchar(36) NULL',
                    ";
                }
                
                $sqld.= "`custom_table_id` varchar(36) NOT NULL DEFAULT '" . $this->CustomTable->id . "',";

                $sqlresult = $this->_add_new_table($table_name,$defaultfield,$sqld,$this->request->data['CustomTableFields'],true);

                if ($this->_show_approvals()) $this->_save_approvals($this->CustomTable->id);
                $this->Session->setFlash(__('Form created'));
                $this->redirect(array('action' => 'recreate_child',$this->CustomTable->id, 'qc_document_id' => $this->request->params['named']['qc_document_id']));
            } else {
                $this->set('fieldDetails', $this->request->data['CustomTableFields']);
                CakeLog::write('error', 'Child custom table definition save failed. Table: '.$this->request->data['CustomTable']['table_name'].' Validation: '.json_encode($this->CustomTable->validationErrors));
                $this->Session->setFlash(__('The custom table '.$this->request->data['CustomTable']['table_name'].' could not be saved. Please, try again.'));
            }
        }
        
        if ($this->request->params['named']['qc_document_id'] || $this->request->params['named']['process_id']) {
            
            // generate table name
            // for documets
            if($this->request->params['named']['qc_document_id'] != ''){
                $qcDocument = $this->CustomTable->QcDocument->find('first', array('recursive' => 0, 'conditions' => array('QcDocument.id' => $this->request->params['named']['qc_document_id']),));
                $table_name_version = $this->_make_child_table_name($this->request->params['named']['qc_document_id'],'qc_documents',$customTable['CustomTable']['linked']);
                $this->set('qcDocument', $qcDocument);
                $this->set('table_name', $table_name_version[0]);
                $this->set('table_version', $table_name_version[1]);
                $this->_set_file($this->request->params['named']['qc_document_id'],'qc_documents');

            // for processes                
            }else if($this->request->params['named']['process_id'] != ''){
                $process = $this->CustomTable->Process->find('first', array('recursive' => 0, 'conditions' => array('Process.id' => $this->request->params['named']['process_id']),));
                $table_name_version = $this->_make_child_table_name($this->request->params['named']['process_id'],'processes',$customTable['CustomTable']['linked']);
                $this->set('process', $process);
                $this->set('table_name', $table_name_version[0]);
                $this->set('table_version', $table_name_version[1]);
                $this->_set_file($this->request->params['named']['process_id'],'processes');
            // if none
            }else{
                
            }

            if(!$qcDocument && !$process){
                $this->Session->setFlash(__('Select Document/Process first'), 'default', array('class' => 'alert alert-warning'));
                $this->redirect(array('controller' => 'custom_tables', 'action' => 'index',$n));   
            }
            
        } else {
            $this->Session->setFlash(__('Chose document first to create table. Tables are linked with documents and document must be present before adding table.'));
            $this->redirect(array('controller' => 'qc_documents', 'action' => 'index'));
        }
        $this->set('key', $this->_generate_onlyoffice_key($qcDocument['QcDocument']['id']));
        // $customTable = $this->CustomTable->find('first',array('conditions'=>array('CustomTable.id'=>$this->request->params['named']['custom_table_id']),'recursive'=>-1));
        $this->set('customTable',$customTable);
    }
    /**
     * edit method
     *
     * @throws NotFoundException
     * @param string $id
     * @return void
     */
    public function get_linked_to_fields($model = null) {
        $model = $this->request->params['named']['model'];
        $this->loadModel($model);
        $this->$model->schema();
        $this->set('f', $f);
        $this->set('fields', array_keys($this->$model->schema()));
    }
    public function delete($id = null) {
        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }

        if ($this->request->is('post') || $this->request->is('put')) {
            if (empty($this->request->data['CustomTable']['password'])) {
                $this->Session->setFlash(__('Enter password'));
                $this->redirect(array('action' => 'index'));
            } else {                
                $found = $this->check_before_delete($this->data['CustomTable']['id']);
                if(!$found){            
                    $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.password' => trim(Security::hash($this->data['CustomTable']['password'], 'md5', true)), 'CustomTable.id' => $this->data['CustomTable']['id'])));

                    if ($customTable) {                            
                            // check if this field exists in any other tables
                        $allTables = $this->CustomTable->find('all',array('recursive'=>-1));
                        foreach($allTables as $allTable){
                            $model = $allTable['CustomTable']['table_name'];
                            $model = Inflector::classify($model);
                            try{
                                $this->loadModel($model);                    
                                if(in_array(Inflector::classify($customTable['CustomTable']['name']),array_keys($this->$model->belongsTo) )){
                                    $this->Session->setFlash(__('Can not delete this table due to dependency on '. $allTable['CustomTable']['name'] . ' table'));
                                    $this->redirect(array('action' => 'view',$this->data['CustomTable']['id']));    
                                }    
                            }catch(Exception $e){

                            }
                        }

                        if ($customTable['CustomTable']['table_locked'] == 0) {
                            $this->Session->setFlash(__('Can not recreate/delete locked table'));
                            $this->redirect(array('action' => 'index'));
                        }

                            // also delete child
                        foreach (json_decode($customTable['CustomTable']['has_many'], true) as $childs) {                        
                                // delete files
                            $folder = APP . 'Controller';
                            $name = Inflector::pluralize(Inflector::Classify($childs['table_name'])) . 'Controller.php';
                            if ($name) {
                                unlink($folder . DS . $name);
                            }
                            $folder = APP . 'Model';
                            $name = Inflector::singularize(Inflector::Classify($childs['CustomTable']['table_name'])) . '.php';
                            if ($name) {
                                unlink($folder . DS . $name);
                            }
                            $folder = APP . 'View';
                            $name = Inflector::pluralize(Inflector::Classify($childs['table_name']));
                            $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($childs['table_name']));
                            if ($folder != APP . 'View') {
                                $modelFolder = new Folder();
                                $modelFolder->delete($folder);
                                $this->CustomTable->delete(array('CustomTable.id' => $id));
                            }
                            $sql = 'DROP TABLE `' . $childs['table_name'] . '`';
                            try {
                                $q = $this->CustomTable->query($sql);
                            }
                            catch(Exception $e) {
                            }
                            $this->CustomTable->delete(array('CustomTable.table_name' => $childs['table_name']));
                        }   

                        
                        if ($customTable['CustomTable']['name']) {
                                // delete files
                            $folder = APP . 'Controller';
                            $name = Inflector::pluralize(Inflector::Classify($customTable['CustomTable']['table_name'])) . 'Controller.php';
                            if ($name) {
                                unlink($folder . DS . $name);
                            }
                            $folder = APP . 'Model';
                            $name = Inflector::singularize(Inflector::Classify($customTable['CustomTable']['table_name'])) . '.php';
                            if ($name) {
                                unlink($folder . DS . $name);
                            }
                            $folder = APP . 'View';
                            $name = Inflector::pluralize(Inflector::Classify($customTable['CustomTable']['table_name']));
                            $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($customTable['CustomTable']['table_name']));
                            if ($folder != APP . 'View') {
                                $modelFolder = new Folder();
                                $modelFolder->delete($folder);
                                $this->CustomTable->delete(array('CustomTable.id' => $id));
                            }
                            
                            $path = Configure::read('files') .  DS . 'custom_tables' . DS . $customTable['CustomTable']['id'];
                            $filesFolder = new Folder($path);
                            $filesFolder->delete();

                                // delete all records from files table
                            $this->loadModel('File');
                            $this->File->delete(array('File.controller' => $customTable['CustomTable']['table_name']));
                            
                            $sql = 'DROP TABLE `' . $customTable['CustomTable']['table_name'] . '`';

                            try {
                                $q = $this->CustomTable->query($sql);
                            }
                            catch(Exception $e) {
                                
                            }

                                // must also delete approvals
                            $this->loadModel('Approval');
                            
                                // get child tables
                            $child_tables = $this->CustomTable->find('all',array('conditions'=>array('CustomTable.custom_table_id'=>$this->data['CustomTable']['id'])));
                            foreach($child_tables as $child_table){
                                    // delete files
                                $folder = APP . 'Controller';
                                $name = Inflector::pluralize(Inflector::Classify($child_table['CustomTable']['table_name'])) . 'Controller.php';
                                if ($name) {
                                    unlink($folder . DS . $name);
                                }
                                $folder = APP . 'Model';
                                $name = Inflector::singularize(Inflector::Classify($child_table['CustomTable']['table_name'])) . '.php';
                                if ($name) {
                                    unlink($folder . DS . $name);
                                }
                                $folder = APP . 'View';
                                $name = Inflector::pluralize(Inflector::Classify($child_table['CustomTable']['table_name']));
                                $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($child_table['CustomTable']['table_name']));
                                if ($folder != APP . 'View') {
                                    $modelFolder = new Folder();
                                    $modelFolder->delete($folder);
                                    $this->CustomTable->delete(array('CustomTable.id' => $id));
                                }
                                    // delete all folders in files folder
                                $path = Configure::read('files') . DS . 'custom_tables' . DS . $child_table['CustomTable']['id'];
                                $filesFolder = new Folder($path);                                    
                                $filesFolder->delete();
                                
                                $path = Configure::read('files') . DS . 'custom_tables' . DS . $child_table['CustomTable']['table_name'];
                                $filesFolder = new Folder($path);
                                $filesFolder->delete();
                                    // delete all records from files table
                                $this->loadModel('File');
                                $this->File->delete(array('File.controller' => $child_table['CustomTable']['table_name']));
                                
                                $sql = 'DROP TABLE `' . $child_table['CustomTable']['table_name'] . '`';
                                try {                                
                                    $q = $this->CustomTable->query($sql);
                                }
                                catch(Exception $e) {                                        
                                }
                                
                                $this->Approval->deleteAll(array('Approval.controller_name'=>$child_table['CustomTable']['table_name']),true);
                            }

                                // delete approvals

                                // delete tables from custom_tables
                            $this->CustomTable->deleteAll(array('CustomTable.custom_table_id'=>$this->data['CustomTable']['id']));


                            try{
                                $this->CustomTable->delete($customTable['CustomTable']['id']);
                            }catch (Exception $e){
                                
                            }
                            try{
                                $this->Approval->deleteAll(array('Approval.controller_name'=>$customTable['CustomTable']['table_name']),true);
                            }catch (Exception $e){
                                
                            }
                            

                            $this->CustomTable->CustomTrigger->deleteAll(array('CustomTrigger.custom_table_id'=>$customTable['CustomTable']['id']));
                            $this->CustomTable->RecordLock->deleteAll(array('RecordLock.lock_table_id'=>$customTable['CustomTable']['id']));
                            $this->CustomTable->CustomTableTask->deleteAll(array('CustomTableTask.custom_table_id'=>$customTable['CustomTable']['id']));
                            $this->CustomTable->GraphPanel->deleteAll(array('GraphPanel.custom_table_id'=>$customTable['CustomTable']['id']));
                            $this->CustomTable->File->deleteAll(array('File.custom_table_id'=>$customTable['CustomTable']['id']));
                            $this->CustomTable->CustomCode->deleteAll(array('CustomCode.custom_table_id'=>$customTable['CustomTable']['id']));
                            $this->CustomTable->CustomTableProcess->deleteAll(array('CustomTableProcess.custom_table_id'=>$customTable['CustomTable']['id']));

                            $this->Session->setFlash(__('Table Deleted'));
                            $this->redirect(array('action' => 'index'));
                        }

                    } else {
                        $this->Session->setFlash(__('Incorrect Password'));
                        $this->redirect(array('action' => 'delete', $this->request->data['CustomTable']['id']));
                    }
                }else{
                    $this->Session->setFlash(__('Can not delete this table.'));
                    $this->Set('found',$found);
                }
            }            
        }        
        
    }
    private function _normalize_submit_auth_required() {
        $table = &$this->request->data['CustomTable'];
        if (!array_key_exists('submit_auth_required', $table)) return;
        $required = in_array($table['submit_auth_required'], array(1, '1', true), true);
        if ($required && !$this->CustomTable->hasField('submit_auth_required')) {
            throw new BadRequestException(__('Install the submit password database update before enabling this setting.'));
        }
        $table['submit_auth_required'] = (int)$required;
    }

    private function _validate_recreate_submission($id) {
        // The form ID is the last builder value. PHP can truncate larger POSTs.
        if (!$id || ($this->request->data['CustomTable']['id'] ?? null) !== $id) {
            throw new BadRequestException(__('The form submission was incomplete. Reload the editor and check the server PHP input limit if this keeps happening.'));
        }
    }

    private function _prepare_recreate_password() {
        $table = &$this->request->data['CustomTable'];
        $password = $table['password'] ?? '';
        $confirmation = $table['re-password'] ?? '';
        unset($table['password'], $table['re-password']);
        if ($password === '' && $confirmation === '') return null;
        if (!is_string($password) || trim($password) === '' || $password !== $confirmation) {
            throw new BadRequestException(__('Enter matching new passwords or leave both fields blank.'));
        }
        $table['password'] = Security::hash($password, 'md5', true);
        return $table['password'];
    }

    private function _refresh_recreate_password_grant($id, $passwordHash) {
        if ($passwordHash === null) return;
        $key = 'FormPassword.'.$id;
        $grant = $this->Session->read($key);
        if (!is_array($grant)) return;
        $grant['password_hash'] = $passwordHash;
        $this->Session->write($key, $grant);
    }

    private function _prepare_field_conversions($id) {
        $fields =& $this->request->data['CustomTableFields'];
        if (!is_array($fields)) return array();
        $requested = array_filter($fields, function ($field) {
            return !empty($field['convert_to_linked']);
        });
        foreach ($fields as &$field) {
            unset($field['convert_to_linked'], $field['convert_dropdown_type']);
        }
        unset($field);
        if (!$requested) return array();

        $table = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'conditions' => array('CustomTable.id' => $id, 'CustomTable.company_id' => $this->Session->read('User.company_id'))
        ));
        $posted = $this->request->data['CustomTable'];
        if (!$table || ($posted['id'] ?? null) !== $id || ($posted['table_name'] ?? null) !== $table['CustomTable']['table_name']
            || !preg_match('/^[a-zA-Z0-9_]+$/D', $posted['table_name'])
            || (string)($posted['custom_table_id'] ?? '') !== (string)($table['CustomTable']['custom_table_id'] ?? '')) {
            throw new BadRequestException(__('Invalid conversion table.'));
        }
        $stored = array_column(json_decode($table['CustomTable']['fields'], true) ?: array(), null, 'field_name');
        $available = $this->_rebuild_linked_tos();
        $changes = array();
        $convertedFields = array();

        foreach ($requested as $key => $field) {
            $name = isset($field['old_field_name']) ? $field['old_field_name'] : '';
            if (!is_string($name)) throw new BadRequestException(__('Invalid conversion field.'));
            $linked = $field['convert_to_linked'];
            $original = isset($stored[$name]) ? $stored[$name] : array();
            if (!is_string($linked) || !isset($available[$linked]) || !preg_match('/^[a-zA-Z0-9_]+$/D', $name)
                || ($field['field_name'] ?? null) !== $name || $this->_clean_field_names($name) !== $name
                || in_array($name, $this->reserved_fields, true) || isset($changes[$name])
                || !empty($original['default_field']) || !empty($field['default_field']) || !empty($field['drop'])
                || empty($original['data_type']) || !in_array($original['data_type'], array('text', 'textarea'), true)) {
                throw new BadRequestException(__('This field cannot be converted. Reload the form and check the linked table.'));
            }
            foreach ($fields as $otherKey => $other) {
                if ($otherKey !== $key && ($this->_clean_field_names($other['field_name']) === $name
                    || (!empty($other['old_field_name']) && $other['old_field_name'] === $name))) {
                    throw new BadRequestException(__('The conversion field name must be unique.'));
                }
            }

            $this->loadModel($linked);
            $display = $this->$linked->displayField;
            if (!$this->$linked->hasField($this->$linked->primaryKey)
                || (!$this->$linked->hasField($display) && !$this->$linked->isVirtualField($display))) {
                throw new BadRequestException(__('Choose a linked table with a record ID and display field.'));
            }

            $targetType = $field['convert_dropdown_type'] ?? ($original['data_type'] === 'textarea' ? 'dropdown-m' : 'dropdown-s');
            if (!in_array($targetType, array('dropdown-s', 'dropdown-m'), true)
                || ($original['data_type'] === 'textarea' && $targetType !== 'dropdown-m')) {
                throw new BadRequestException(__('Invalid dropdown type for this field.'));
            }
            $multiple = $targetType === 'dropdown-m';
            unset($field['convert_to_linked'], $field['convert_dropdown_type']);
            $convertedFields[$name] = array_replace($field, array(
                'linked_to' => $linked,
                'data_type' => $targetType,
                'display_type' => $multiple ? 4 : 3,
                'field_type' => $multiple ? 1 : 0,
                'length' => $multiple ? 0 : 36,
                'old_field_name' => '',
                'new' => 0
            )) + array(
                'showdocs' => 0,
                'showdocs_mode' => 0,
                'showdocs_copy' => 0
            );
            $fields[$key] = $convertedFields[$name];
            $changes[$name] = $multiple ? 'TEXT' : 'VARCHAR(36)';
        }

        $layoutTypes = array('break', 'comments', 'belogsTos', 'linked_documents');
        $storedColumns = array_filter($stored, function ($field) use ($layoutTypes) {
            return !in_array($field['data_type'] ?? '', $layoutTypes, true)
                && strpos($field['field_name'], 'linked_documents') !== 0;
        });
        $submitted = array();
        foreach ($fields as $field) {
            $name = $this->_clean_field_names($field['field_name'] ?? '');
            if (in_array($field['data_type'] ?? '', $layoutTypes, true) && !isset($storedColumns[$name])) continue;
            $original = $storedColumns[$name] ?? null;
            if (!$original || isset($submitted[$name]) || !empty($field['drop'])
                || (!empty($field['old_field_name']) && $field['old_field_name'] !== $name)
                || (!isset($changes[$name]) && (($field['data_type'] ?? '') !== $original['data_type']
                    || (int)($field['field_type'] ?? 0) !== (int)($original['field_type'] ?? 0)
                    || (int)($field['length'] ?? 0) !== (int)($original['length'] ?? 0)
                    || !empty($field['mandatory'] ?? $field['mandetory'] ?? 0)
                        !== !empty($original['mandatory'] ?? $original['mandetory'] ?? 0)))) {
                throw new BadRequestException(__('Save other column changes before converting fields.'));
            }
            $submitted[$name] = true;
        }
        if (array_diff_key($storedColumns, $submitted)) {
            throw new BadRequestException(__('Save other column changes before converting fields.'));
        }

        // The builder indexes existing fields in saved order. Moving a settings
        // panel or prepending its conversion input changes the POST key order.
        ksort($fields, SORT_NUMERIC);
        $this->request->data['linkedTosWithDisplay'] = json_encode($this->_returnDetaultField($fields));
        return array('table' => $table['CustomTable'], 'columns' => $changes, 'fields' => $convertedFields);
    }

    private function _conversion_code_is_valid($result, $child) {
        if (empty($result['controller']) || empty($result['model']) || empty($result['formFile'])) return false;
        $forms = json_decode($result['formFile'], true);
        if (empty($forms['add']) || empty($forms['edit'])) return false;
        $views = $child
            ? array_intersect_key($result, array_flip(array('index', 'api', 'xml', 'parentModelFile')))
            : json_decode(isset($result['viewFile']) ? $result['viewFile'] : '', true);
        if (!is_array($views) || empty($views['index'])) return false;
        try {
            foreach (array_merge(array($result['controller'], $result['model']), array_values($forms), array_values($views)) as $code) {
                if (!is_string($code)) return false;
                token_get_all($code, TOKEN_PARSE);
            }
        } catch (ParseError $e) {
            CakeLog::write('error', 'Generated field conversion code could not be parsed: ' . $e->getMessage());
            return false;
        }
        return true;
    }

    private function _apply_field_conversions($conversion) {
        $table = $conversion['table'];
        $db = $this->CustomTable->getDataSource();
        $tableSql = $db->name($table['table_name']);
        $metadataSql = $db->fullTableName($this->CustomTable);
        $metadataSchema = $this->CustomTable->schema();
        $columns = array_map(array($db, 'name'), array_keys($conversion['columns']));
        $directory = APP . 'field-conversion-backups';
        $backup = null;
        $file = null;
        $locked = false;
        $metadataSaved = false;
        $altered = false;

        try {
            if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
                throw new RuntimeException('Cannot create the field conversion backup directory.');
            }
            $backup = $directory . DS . $table['table_name'] . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.jsonl';
            $file = fopen($backup, 'xb');
            if (!$file || !chmod($backup, 0600)) throw new RuntimeException('Cannot secure the field conversion backup.');

            // Lock both tables so the backup includes every value up to the schema change
            // and a second conversion cannot act on the same saved definition.
            if ($db->execute("LOCK TABLES $tableSql WRITE, $metadataSql WRITE") === false) {
                throw new RuntimeException('Cannot lock the conversion tables.');
            }
            $locked = true;
            $current = $db->execute("SELECT fields FROM $metadataSql WHERE id = ?", array(), array($table['id']));
            $currentFields = $current ? $current->fetchColumn() : false;
            if ($current) $current->closeCursor();
            if ($currentFields !== $table['fields']) {
                throw new RuntimeException('The form changed while preparing the conversion. Reload the form.');
            }

            $rows = $db->execute('SELECT `id`, ' . implode(', ', $columns) . " FROM $tableSql");
            if (!$rows) throw new RuntimeException('Cannot read the original field values.');
            while (($row = $rows->fetch(PDO::FETCH_ASSOC)) !== false) {
                $line = json_encode($row, JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($file, $line) !== strlen($line)) throw new RuntimeException('Cannot write the field conversion backup.');
            }
            $rows->closeCursor();
            if (!fflush($file) || (function_exists('fsync') && !fsync($file))) throw new RuntimeException('Cannot flush the field conversion backup.');
            fclose($file);
            $file = null;

            // Persist the normal model fields without callbacks while tables are locked.
            // Restore the previous metadata if the atomic ALTER statement fails.
            $updated = array_intersect_key($this->request->data['CustomTable'], $metadataSchema, $table);
            unset($updated['id'], $updated['created'], $updated['created_by']);
            $updated['modified'] = date('Y-m-d H:i:s');
            $updated['modified_by'] = $this->Session->read('User.id');
            $set = array();
            foreach (array_keys($updated) as $key) $set[] = $db->name($key) . ' = ?';
            $updateSql = "UPDATE $metadataSql SET " . implode(', ', $set) . ' WHERE id = ?';
            if ($db->execute($updateSql, array(), array_merge(array_values($updated), array($table['id']))) === false) {
                throw new RuntimeException('Cannot save the converted form definition.');
            }
            $metadataSaved = true;

            $alter = array();
            foreach ($conversion['columns'] as $column => $type) {
                $column = $db->name($column);
                $alter[] = "DROP COLUMN $column";
                $alter[] = "ADD COLUMN $column $type NULL";
            }
            if ($db->execute("ALTER TABLE $tableSql " . implode(', ', $alter)) === false) {
                throw new RuntimeException('Cannot recreate the converted columns.');
            }
            $altered = true;
            $this->CustomTable->id = $table['id'];
        } catch (Throwable $e) {
            if ($metadataSaved && !$altered) {
                $previous = array_intersect_key($table, $updated);
                $previous = array_replace($updated, $previous);
                try {
                    if ($db->execute($updateSql, array(), array_merge(array_values($previous), array($table['id']))) === false) {
                        throw new RuntimeException('Metadata restore returned false.');
                    }
                } catch (Exception $restoreError) {
                    CakeLog::write('error', 'Field conversion metadata restore failed for ' . $table['id'] . ': ' . $restoreError->getMessage());
                }
            }
            CakeLog::write('error', 'Field conversion failed: ' . $e->getMessage());
            $message = __('Field conversion failed. Reload the form before trying again.');
            if ($this->_ajax_generation_response(false, $message, 409)) return false;
            throw new BadRequestException($message);
        } finally {
            if ($locked) {
                try {
                    $db->execute('UNLOCK TABLES');
                } catch (Throwable $unlockError) {
                    CakeLog::write('error', 'Field conversion table unlock failed: ' . $unlockError->getMessage());
                }
            }
            if (is_resource($file)) fclose($file);
            if (!$metadataSaved && $backup && is_file($backup)) unlink($backup);
        }
        return basename($backup);
    }

    public function recreate($id = null,$skip = false, $data = null) {
        $this->_clear_cake_cache();
        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }

        if($skip == true){
            $this->request->data = $data;
        }

        if ($this->request->is('post') || $this->request->is('put') || $skip == true) {
            $newPasswordHash = null;
            if (!$skip) {
                try {
                    $this->_validate_recreate_submission($id);
                    $this->_normalize_submit_auth_required();
                    $newPasswordHash = $this->_prepare_recreate_password();
                } catch (BadRequestException $e) {
                    if ($this->_ajax_generation_response(false, $e->getMessage(), 400)) return $this->response;
                    $this->Session->setFlash($e->getMessage());
                    return $this->redirect(array('action' => 'recreate', $id) + $this->request->params['named']);
                }
            }

            $conversion = array();
            $conversionBackup = null;
            if (!$skip) {
                try {
                    $conversion = $this->_prepare_field_conversions($id);
                } catch (BadRequestException $e) {
                    if ($this->_ajax_generation_response(false, $e->getMessage(), 422)) return $this->response;
                    $this->Session->setFlash($e->getMessage());
                    return $this->redirect(array('action' => 'recreate', $id) + $this->request->params['named']);
                }
            }

            $updatesql = '';
            $dropsql = '';
            $addsql = '';            
            foreach($this->request->data['CustomTableFields'] as $fields){
                if($fields['default_field'] == 1){
                    $defaultfield = $this->_clean_table_names($fields['field_name']);                  
                }
            }

            if ($defaultfield == '') {
                $message = __('Default field missing');
                $this->Session->setFlash($message);
                if ($this->_ajax_generation_response(false, $message, 422)) return $this->response;
                $this->redirect(array('action' => 'recreate', $id, 'qc_document_id' => $this->request->params['named']['qc_document_id']));
            }

            $fieldTypes = $this->CustomTable->customArray['fieldTypes'];
            $table_name = $this->request->data['CustomTable']['table_name'];
            
            $newFields = array();
            foreach($this->request->data['CustomTableFields'] as $fields){
                if($fields['drop'] == 1){
                    $toDrop[] = $fields;                    
                    unset($fields);
                }else{
                    $fields['who_can_edit'] = $this->_encode_field_editors(isset($fields['who_can_edit']) ? $fields['who_can_edit'] : array());
                    $fields['who_can_edit_designations'] = $this->_encode_field_editors(isset($fields['who_can_edit_designations']) ? $fields['who_can_edit_designations'] : array());
                    $fields['who_can_edit_departments'] = $this->_encode_field_editors(isset($fields['who_can_edit_departments']) ? $fields['who_can_edit_departments'] : array());
                    if(isset($fields['approval_step_rules'])) $fields['approval_step_rules'] = $this->_encode_field_approval_step_rules($fields['approval_step_rules']);
                    if(isset($fields['approval_step_required'])) $fields['approval_step_required'] = $this->_encode_field_approval_step_required($fields['approval_step_required']);
                    if($fields['show_comments'])$fields['show_comments'] = base64_encode($fields['show_comments']);
                    if(isset($fields['child_tables']) && is_array($fields['child_tables'])) $fields['child_tables'] = json_encode($fields['child_tables']);
                    $fields['field_name'] = $this->_clean_field_names($fields['field_name']);
                    // $fields['field_label'] = Inflector::humanize($this->_clean_table_names($fields['field_label']));
                    if($fields['field_label'])$fields['field_label'] = base64_encode($fields['field_label']);
                    $newFields[] = $fields;                    
                }

                if($fields['display_type'] == 3 || $fields['display_type'] == 4){
                    $belongsTo[$fields['field_name']] = $fields['linked_to'];
                }
            }
            if (!$conversion) $sqlresult = $this->_add_new_table($table_name,$defaultfield,null,$toDrop);
            
            if(is_array($newFields)){
                $this->request->data['CustomTable']['fields'] = json_encode($newFields);    
                $this->request->data['CustomTableFields'] = $newFields;
            }
            
            $this->request->data['CustomTable']['system_table_id'] = $this->_get_system_table_id();

            
            $this->CustomTable->create();

            $this->request->data['CustomTable']['belongs_to'] = json_encode($belongsTo);
            $belongsTo = null;
            if ($conversion || $this->CustomTable->save($this->request->data,false)) {
                if (!$conversion) $this->_refresh_recreate_password_grant($id, $newPasswordHash);

                unset($this->request->data['History']);
                unset($this->request->data['CustomTable']['pre_fields']);
                
                $friendlyName = $this->request->data['CustomTable']['name'];
                $hasMany = $this->request->data['CustomTable']['has_many'];

                //add permissions
                chmod(APP . 'Controller', 0777);
                chmod(APP . 'Model', 0777);
                chmod(APP . 'View', 0777);
                
                $dir_writable_controller = substr(sprintf('%o', fileperms(APP . 'Controller')), -3) == "777"  ? true : false;
                $dir_writable_model = substr(sprintf('%o', fileperms(APP . 'Model')), -3) == "777"  ? true : false;
                $dir_writable_view = substr(sprintf('%o', fileperms(APP . 'View')), -3) == "777"  ? true : false;
                
                if($dir_writable_controller == false || $dir_writable_model == false || $dir_writable_view == false){
                    $this->Session->setFlash(__('Unable to change directory permissions. Please manually change app/Controller, app/Model & app/View directories to writable.(0777)'));
                    if($skip == false) $this->redirect(array('action' => 'recreate',$this->request->data['CustomTable']['id']));
                    else { if($this->_moduleRuleRebuild) throw new InternalErrorException(__('Generated form directories are not writable.')); echo __("Unable to change directory permissions. Please manually change app/Controller, app/Model & app/View directories to writable.(0777)"); }exit;
                }else{

                }

                // run update quieries
                if (!$conversion) $sqlresult = $this->_add_new_table($table_name,$defaultfield,null,$this->request->data['CustomTableFields'],true);
                $findChilds = $this->CustomTable->find('all',array(
                    'conditions'=>array(
                        'CustomTable.custom_table_id'=>$id
                    ),
                    'recursive'=>-1,
                    'fields'=>array(
                        'CustomTable.id',
                        'CustomTable.table_name',
                        'CustomTable.name',
                        'CustomTable.custom_table_id',
                        'CustomTable.table_version',
                    ))
                );

                if($findChilds){
                    $hasMany = array();
                    foreach($findChilds as $findChild){                        
                        $hasMany[] = array('table_name'=>$findChild['CustomTable']['table_name'],'friendly_name'=>$findChild['CustomTable']['name'],'table_version'=>$findChild['CustomTable']['table_version']);
                    }                    
                }
                
                $generationRequest = $this->_date_range_generation_request($this->request->data);
                $data = array($generationRequest,$table_name,$friendlyName,$defaultfield,json_encode($hasMany));
                $result = $this->curl('post','custom_forms','create',$data);
                $result = json_decode($result,true);
                
                if(!$result || $result['error'] == 1){
                    $message = __('Something went wrong. Please try again');
                    $this->Session->setFlash($message);
                    if ($this->_ajax_generation_response(false, $message, 502)) return $this->response;
                    $this->redirect(array('action' => 'recreate',$this->request->data['CustomTable']['id']));
                }else{
                    $result = json_decode($result['response']['finalResult'],true);
                    if($this->_moduleRuleRebuild && (!is_array($result) || empty($result['controller']) || empty($result['model']) || empty($result['formFile']))) throw new InternalErrorException(__('The API returned incomplete generated form files.'));
                    if (!empty($result['formFile'])) {
                        $generatedForms = json_decode($result['formFile'], true);
                        if (is_array($generatedForms)) {
                            foreach ($generatedForms as $generatedAction => $generatedCode) {
                                $generatedCode = $this->_ensure_generated_child_tabs($generatedCode);
                                $generatedCode = $this->_remove_generated_child_tab_titles($generatedCode);
                                $generatedForms[$generatedAction] = $this->_avoid_single_child_nested_tabs($generatedCode);
                            }
                            $result['formFile'] = json_encode($generatedForms);
                        }
                    }
                    if (!$this->_generated_code_is_safe($result) || ($conversion && !$this->_conversion_code_is_valid($result, false))) {
                        $message = __('API returned invalid linked-field PHP. Existing MVC files were not overwritten.');
                        CakeLog::write('error', $message . ' Table: ' . $table_name);
                        if ($skip == true) throw new InternalErrorException($message);
                        $this->Session->setFlash($message);
                        if ($this->_ajax_generation_response(false, $message, 502)) return $this->response;
                        $this->redirect(array('action' => 'recreate', $this->request->data['CustomTable']['id']));
                    }
                    if ($conversion) {
                        $conversionBackup = $this->_apply_field_conversions($conversion);
                        if (!$conversionBackup) return $this->response;
                        $this->_refresh_recreate_password_grant($id, $newPasswordHash);
                    }

                    if($result['controller']){
                        $controller_file_name = Inflector::pluralize(Inflector::Classify($table_name)) . 'Controller.php';
                        $folder = APP . 'Controller';
                        $file = $folder .  DS . $controller_file_name;
                        $this->_write_to_file($folder,$file,$result['controller']);                                
                    }

                    if($result['model']){

                        $name = Inflector::Classify($table_name) . '.php';
                        $folder = APP . 'Model';
                        $file = $folder . DS . $name;
                        $this->_write_to_file($folder,$file,$result['model']);
                    }                            

                    $viewCode = json_decode($result['viewFile'],true);

                    chmod(APP . 'View', 0777);
                    $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name));        
                    $modelFolder = new Folder();
                    $modelFolder->create($folder);
                    chmod($folder, 0777);
                    
                    if($viewCode['index']){
                        $file = $folder . DS . 'index.ctp';
                        $this->_write_to_file($folder,$file,$viewCode['index']);
                    }

                    if($viewCode['index']){
                        $file = $folder . DS . 'view.ctp';                                
                        $this->_write_to_file($folder,$file,$viewCode['view']);
                        
                    }

                    if($viewCode['json']){
                        $file = $folder . DS . 'json.ctp';                                
                        $this->_write_to_file($folder,$file,$viewCode['json']);
                        
                    }

                    if($viewCode['xml']){
                        $file = $folder . DS . 'xml.ctp';                                
                        $this->_write_to_file($folder,$file,$viewCode['xml']);
                        
                    }

                    $addCode = json_decode($result['formFile'],true);

                    if($addCode['add']){
                        $file = $folder . DS . 'add.ctp';                                
                        $this->_write_to_file($folder,$file,$addCode['add']);
                        
                    }

                    if($addCode['edit']){
                        $file = $folder . DS . 'edit.ctp';                                
                        $this->_write_to_file($folder,$file,$addCode['edit']);
                        
                    }                    
                }

                $this->_clear_cake_cache();
                // update approval process
                $this->loadModel('ApprovalProcess');
                $apprpvalProcess = $this->ApprovalProcess->find('first',array('conditions'=>array('ApprovalProcess.id'=>$this->request->data['CustomTable']['approval_process_id'])));
                if($apprpvalProcess){
                    $applicableTos = json_decode($apprpvalProcess['ApprovalProcess']['applicable_to'],true);
                    if(!in_array($this->request->data['CustomTable']['id'], $applicableTos)){
                        $applicableTos[] = $this->request->data['CustomTable']['id'];
                        $apprpvalProcess['ApprovalProcess']['applicable_to'] = json_encode($applicableTos);
                        $this->ApprovalProcess->create();
                        $this->ApprovalProcess->save($apprpvalProcess,false);
                    }
                }
                if($skip == false) {
                    if ($this->_show_approvals()) $this->_save_approvals($this->CustomTable->id);
                    $message = __('Form updated successfully');
                    if ($conversionBackup) {
                        $message .= ' ' . __('Previous values saved in app/field-conversion-backups/%s.', $conversionBackup);
                    }
                    $this->Session->setFlash($message);
                    if ($this->_ajax_generation_response(true, $message)) return $this->response;
                    $this->redirect(array('action' => 'recreate',$this->request->data['CustomTable']['id']));    
                }
                
            } else {
                if($skip == false) {
                    $message = __('The custom table '.$this->request->data['CustomTable']['table_name'].' could not be saved. Please, try again.');
                    $this->Session->setFlash($message);
                    if ($this->_ajax_generation_response(false, $message, 422)) return $this->response;
                }else{
                    if($this->_moduleRuleRebuild) throw new InternalErrorException(__("The custom table could not be saved. Please, try again."));
                    echo __("The custom table ").$this->request->data['CustomTable']['table_name']." could not be saved. Please, try again.";
                }
            }
        }
        
        $customTable = $this->CustomTable->find('first', array('recursive' => 0, 'conditions' => array('CustomTable.id' => $id)));
        $customTable['CustomTable']['fields'] = str_replace('\/','',$customTable['CustomTable']['fields']);
        
        // find child tables
        $customTable['ChildTables'] = $this->CustomTable->find('all',array(
            'conditions'=>array('CustomTable.custom_table_id'=>$customTable['CustomTable']['id']),
            'fields'=>array('CustomTable.id','CustomTable.name','CustomTable.fields','CustomTable.table_name'),
            'recursive'=>-1)
    );
        
        $this->set('customTable', $customTable);
        $this->set('approvalSteps', $this->_approval_steps_for_table($customTable));
        $this->request->data = $customTable;
        
        $qcDocument = $this->CustomTable->QcDocument->find('first', array('recursive' => 0, 'conditions' => array('QcDocument.id' => $customTable['CustomTable']['qc_document_id']),));
        $process = $this->CustomTable->Process->find('first', array('recursive' => 0, 'conditions' => array('Process.id' => $customTable['CustomTable']['process_id']),));
        
        $this->set('qcDocument', $qcDocument);
        $this->set('process', $process);
        if ($this->_show_approvals()) {
            $this->loadModel('User');
            $this->User->recursive = 0;
            $userids = $this->User->find('list', array('order' => array('User.name' => 'ASC'), 'conditions' => array('User.publish' => 1, 'User.soft_delete' => 0, 'User.is_approver' => 1)));
            $this->set(array('userids' => $userids));
            $this->set(array('showApprovals' => $this->_show_approvals()));
        }

        $fields = json_decode($customTable['CustomTable']['fields'],true);
        foreach($fields as $field){
            $fieldDetails[] = $field;
        }        
        
        $this->set('fieldDetails', $fieldDetails);

        $key = $this->_generate_onlyoffice_key($customTable['CustomTable']['id'] . date('Ymdhis'));
        $this->set('filekey', $customTable['CustomTable']['file_key']);

        $this->_commons($this->Session->read('User.id'));  
        $this->set('linkedTosWithDisplay',$this->_returnDetaultField($fields));

        if($qcDocument['QcDocument']['parent_document_id']){
            $parent = $this->CustomTable->find('first',array(
                'recursive'=>-1,
                'fields'=>array('CustomTable.id','CustomTable.fields'),
                'conditions'=>array('CustomTable.qc_document_id'=>$qcDocument['QcDocument']['parent_document_id'])));

            if($parent){
                $parentFields = json_decode($parent['CustomTable']['fields'],true);                    
                foreach ($parentFields as $f) {
                    
                    if($f["data_type"] == 'radio')$fieldNames[$f["field_name"]] = $f["field_name"];
                    $fields[$f["field_name"]] = $f;
                    $this->set("fieldNames", $fieldNames);
                    $this->set("fields", $fields);   
                    $this->set("parent",$parent);                     
                }
            }

        }
    }
    
    public function _get_hasManies($data = null, $save = true) {
        $parent = $this->CustomTable->find('first', array('conditions' => array('CustomTable.id' => $data['CustomTable']['custom_table_id'])));
        if ($parent) {
            
            $childs = $this->CustomTable->find('all', array('recursive' => - 1, 'fields' => array('CustomTable.id', 'CustomTable.table_name', 'CustomTable.table_version', 'CustomTable.name'), 'conditions' => array('CustomTable.custom_table_id' => $parent['CustomTable']['id'])));
        }
        foreach ($childs as $child) {
            $existingHasManies[] = array('table_name' => $child['CustomTable']['table_name'], 'friendly_name' => $child['CustomTable']['name'], 'table_version' => $child['CustomTable']['table_version']);
        }
        $existingHasManies[] = array('table_name' => $data['CustomTable']['table_name'], 'friendly_name' => $data['CustomTable']['name'], 'table_version' => $data['CustomTable']['table_version']);
        $existingHasManies = array_unique($existingHasManies, SORT_REGULAR);
        if ($save) {
            $this->CustomTable->read(null, $parent['CustomTable']['id']);
            $this->CustomTable->set('has_many', json_encode($existingHasManies));
            $this->CustomTable->save();
        }
        return $existingHasManies;
    }
    
    public function recreate_child($id = null,$skip = null,$data = null) {
        
        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }

        if (!$this->CustomTable->exists($id)) {
            throw new NotFoundException(__('Invalid Table'));
        }

        // Parent-table identity is authoritative server-side metadata. Do not
        // rely on the hidden custom_table_id input: it can be omitted/blank in
        // the AJAX form payload, which previously led to loadModel('').
        $childTableDefinition = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'conditions' => array('CustomTable.id' => $id)
        ));

        if($skip == true){
            $this->request->data = $data;
        }


        if ($this->request->is('post') || $this->request->is('put')  || $skip == true) {
            $newPasswordHash = null;
            if (!$skip) {
                try {
                    $this->_validate_recreate_submission($id);
                    $this->_normalize_submit_auth_required();
                    $newPasswordHash = $this->_prepare_recreate_password();
                } catch (BadRequestException $e) {
                    if ($this->_ajax_generation_response(false, $e->getMessage(), 400)) return $this->response;
                    $this->Session->setFlash($e->getMessage());
                    return $this->redirect(array('action' => 'recreate_child', $id) + $this->request->params['named']);
                }
            }

            $parentTableId = !empty($childTableDefinition['CustomTable']['custom_table_id'])
                ? $childTableDefinition['CustomTable']['custom_table_id']
                : null;
            if (empty($parentTableId)) {
                $message = __('The child form is not linked to a parent form. It could not be saved.');
                CakeLog::write('error', $message . ' Child table: ' . $id);
                $this->Session->setFlash($message);
                if ($this->_ajax_generation_response(false, $message, 422)) return $this->response;
                $this->redirect(array('action' => 'recreate_child', $id));
                return;
            }
            $this->request->data['CustomTable']['custom_table_id'] = $parentTableId;
            $conversion = array();
            $conversionBackup = null;
            if (!$skip) {
                try {
                    $conversion = $this->_prepare_field_conversions($id);
                } catch (BadRequestException $e) {
                    if ($this->_ajax_generation_response(false, $e->getMessage(), 422)) return $this->response;
                    $this->Session->setFlash($e->getMessage());
                    return $this->redirect(array('action' => 'recreate_child', $id) + $this->request->params['named']);
                }
            }

            
            foreach ($this->request->data['CustomTableFields'] as $chkd) {
                if ($chkd['field_name']) $chkarray[] = $chkd['field_name'];
            }

			// A removed child field may no longer be present in CustomTableFields at
			// all. Compare the submitted form with its pre-edit definition so the
			// obsolete database column is dropped instead of silently blocking inserts.
			$preFields = !empty($this->request->data['CustomTable']['pre_fields']) ? json_decode($this->request->data['CustomTable']['pre_fields'], true) : array();
			$currentFieldNames = array();
			foreach((array)$this->request->data['CustomTableFields'] as $currentField){
                if (!empty($currentField['field_name'])) $currentFieldNames[$currentField['field_name']] = true;
                if (($currentField['data_type'] ?? '') === 'date-range' && !empty($currentField['old_field_name'])) {
                    $currentFieldNames[$currentField['old_field_name']] = true;
                }
			}
			foreach((array)$preFields as $preField){
				$preFieldName = !empty($preField['field_name']) ? $preField['field_name'] : '';
				if($preFieldName === '' || isset($currentFieldNames[$preFieldName]) || in_array($preFieldName, $this->reserved_fields)) continue;
				$preField['drop'] = 1;
				$toDrop[] = $preField;
			}

            $defaultfield = $this->_resolve_child_default_field($this->request->data['CustomTableFields']);

            if (empty($defaultfield)) {
                $message = __('Child form has no usable field for its default display value');
                $this->Session->setFlash($message);
                if ($this->_ajax_generation_response(false, $message, 422)) return $this->response;
                $this->redirect(array('action' => 'recreate_child', $id));
            }

            $fieldTypes = $this->CustomTable->customArray['fieldTypes'];
            $table_name = $this->request->data['CustomTable']['table_name'];

            $newFields = array();
            foreach($this->request->data['CustomTableFields'] as $fields){
                if($fields['drop'] == 1){
                    $toDrop[] = $fields;                    
                    unset($fields);
                }else{
                    $fields['who_can_edit'] = $this->_encode_field_editors(isset($fields['who_can_edit']) ? $fields['who_can_edit'] : array());
                    $fields['who_can_edit_designations'] = $this->_encode_field_editors(isset($fields['who_can_edit_designations']) ? $fields['who_can_edit_designations'] : array());
                    $fields['who_can_edit_departments'] = $this->_encode_field_editors(isset($fields['who_can_edit_departments']) ? $fields['who_can_edit_departments'] : array());
                    if(isset($fields['approval_step_rules'])) $fields['approval_step_rules'] = $this->_encode_field_approval_step_rules($fields['approval_step_rules']);
                    if(isset($fields['approval_step_required'])) $fields['approval_step_required'] = $this->_encode_field_approval_step_required($fields['approval_step_required']);
                    if($fields['show_comments'])$fields['show_comments'] = base64_encode($fields['show_comments']);
                    if(isset($fields['child_tables']) && is_array($fields['child_tables'])) $fields['child_tables'] = json_encode($fields['child_tables']);
                    $fields['field_name'] = $this->_clean_field_names($fields['field_name']);
                    // $fields['field_label'] = Inflector::humanize($this->_clean_table_names($fields['field_label']));
                    if($fields['field_label'])$fields['field_label'] = base64_encode($fields['field_label']);
                    $newFields[] = $fields;
                }

                if($fields['display_type'] == 3 || $fields['display_type'] == 4){
                    $belongsTo[$fields['field_name']] = $fields['linked_to'];
                }
            }

            $this->request->data['CustomTable']['belongs_to'] = json_encode($belongsTo);
            $belongsTo = null;

            if (!$conversion) $sqlresult = $this->_add_new_table($table_name,$defaultfield,null,$toDrop);
            
            if(is_array($newFields)){
                $this->request->data['CustomTable']['fields'] = json_encode($newFields);    
                $this->request->data['CustomTableFields'] = $newFields;
            }           
            
            $this->request->data['CustomTable']['system_table_id'] = $this->_get_system_table_id();
            

            
            $customTable = $this->CustomTable->find('first', array('recursive'=>-1, 'conditions' => array('CustomTable.id' => $parentTableId)));
            if (empty($customTable['CustomTable']['table_name'])) {
                $message = __('The parent form for this child form was not found. It could not be saved.');
                CakeLog::write('error', $message . ' Child table: ' . $id . '; parent table: ' . $parentTableId);
                $this->Session->setFlash($message);
                if ($this->_ajax_generation_response(false, $message, 422)) return $this->response;
                $this->redirect(array('action' => 'recreate_child', $id));
                return;
            }
            
            $hasMany = json_decode($customTable['CustomTable']['has_many'], true);
            $model = Inflector::classify($customTable['CustomTable']['table_name']);
            
            $this->loadModel($model);
            $hasManyExisting = $this->$model->hasMany;
            
            $hasMany[] = array('table_name' => $this->request->data['CustomTable']['table_name'], 'friendly_name' => $this->request->data['CustomTable']['name'], 'table_version' => $this->request->data['CustomTable']['table_version']);

            $this->CustomTable->create();
            
            if ($conversion || $this->CustomTable->save($this->request->data,false)) {
                if (!$conversion) $this->_refresh_recreate_password_grant($id, $newPasswordHash);
                unset($this->request->data['History']);
                unset($this->request->data['CustomTable']['pre_fields']);
                
                $friendlyName = $this->request->data['CustomTable']['name'];
                $table_name_version = $this->request->data['CustomTable']['table_name'];
                
                $hasManyExisting = $this->_get_hasManies($this->request->data, !$conversion);
                
                // recreate                
                $customTable['CustomTable']['has_many_existing'] = json_encode($hasManyExisting);
                $generationRequest = $this->_date_range_generation_request($this->request->data);
                $data = array($generationRequest,$table_name,$friendlyName,$defaultfield,$this->_date_range_generation_request($customTable));
                
                $result = $this->curl('post','custom_forms','create_child',$data);
                $result = json_decode($result,true);

                //add permissions
                chmod(APP . 'Controller', 0777);
                chmod(APP . 'Model', 0777);
                chmod(APP . 'View', 0777);
                $childViewFolder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name));
                $modelFolder = new Folder();
                $modelFolder->create($childViewFolder);
                chmod($childViewFolder,0777);
                
                
                $dir_writable_controller = substr(sprintf('%o', fileperms(APP . 'Controller')), -3) == "777"  ? true : false;
                $dir_writable_model = substr(sprintf('%o', fileperms(APP . 'Model')), -3) == "777"  ? true : false;
                $dir_writable_view = substr(sprintf('%o', fileperms(APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name)))), -3) == "777"  ? true : false;

                if($dir_writable_controller == false || $dir_writable_model == false || $dir_writable_view == false){
                    $message = __('Unable to change directory permissions. Please manually change app/Controller, app/Model & app/View directories to writable.(0777)');
                    $this->Session->setFlash($message);
                    if ($this->_ajax_generation_response(false, $message, 500)) return $this->response;
                    $this->redirect(array('action' => 'recreate_child',$this->request->data['CustomTable']['id']));
                }else{
                    
                }

                
                if(!$result || $result['error'] == 1){
                    $message = __('Something went wrong. Please try again');
                    $this->Session->setFlash($message);
                    if ($this->_ajax_generation_response(false, $message, 502)) return $this->response;
                    $this->redirect(array('action' => 'recreate_child',$this->request->data['CustomTable']['id']));
                }else{
                    $result = json_decode($result['response']['finalResult'],true);
                    if($this->_moduleRuleRebuild && (!is_array($result) || empty($result['controller']) || empty($result['model']) || empty($result['formFile']))) throw new InternalErrorException(__('The API returned incomplete generated form files.'));
                    if (!$this->_generated_code_is_safe($result) || ($conversion && !$this->_conversion_code_is_valid($result, true))) {
                        $message = __('API returned invalid linked-field PHP. Existing MVC files were not overwritten.');
                        CakeLog::write('error', $message . ' Table: ' . $table_name);
                        if ($skip == true) throw new InternalErrorException($message);
                        $this->Session->setFlash($message);
                        if ($this->_ajax_generation_response(false, $message, 502)) return $this->response;
                        $this->redirect(array('action' => 'recreate_child', $this->request->data['CustomTable']['id']));
                    }
                    if ($conversion) {
                        $conversionBackup = $this->_apply_field_conversions($conversion);
                        if (!$conversionBackup) return $this->response;
                        $this->_refresh_recreate_password_grant($id, $newPasswordHash);
                    }

                    if($result['controller']){
                        $controller_file_name = Inflector::pluralize(Inflector::Classify($table_name)) . 'Controller.php';
                        $folder = APP . 'Controller';
                        $file = $folder . DS . $controller_file_name;
                        $this->_write_to_file($folder,$file,$result['controller']);
                    }

                    if($result['model']){

                        $name = Inflector::Classify($table_name) . '.php';
                        $folder = APP . 'Model';
                        $file = $folder . DS . $name;
                        $this->_write_to_file($folder,$file,$result['model']);
                    }

                    $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name));        
                    $modelFolder = new Folder();
                    $modelFolder->create($folder);

                    if($result['index']){
                        $file = $folder . DS . 'index.ctp';
                        $this->_write_to_file($folder,$file,$result['index']);
                    }

                    if($result['api']){
                        $file = $folder . DS . 'json.ctp';
                        $this->_write_to_file($folder,$file,$result['api']);
                    }

                    if($result['xml']){
                        $file = $folder . DS . 'xml.ctp';
                        $this->_write_to_file($folder,$file,$result['xml']);
                    }

                    $addCode = json_decode($result['formFile'],true);

                    foreach($addCode as $file => $code){
                        $file = $folder . DS . $file.'.ctp';
                        $this->_write_to_file($folder,$file,$code);
                    }                    

                    if($result['parentModelFile']){

                        $name = Inflector::Classify($customTable['CustomTable']['table_name']) . '.php';
                        $folder = APP . 'Model';
                        $file = $folder . DS . $name;
                        $this->_write_to_file($folder,$file,$result['parentModelFile']);
                    }                    
                }                

                if ($conversion) {
                    $this->CustomTable->id = $id;
                } else {
                    $this->CustomTable->create();
                    $this->CustomTable->save($customTable);
                }

                if (!$conversion) $sqlresult = $this->_add_new_table($table_name,$defaultfield,$sqld,$this->request->data['CustomTableFields'],true);
                
                if($skip == true){

                }else{
                    if ($this->_show_approvals()) $this->_save_approvals($this->CustomTable->id);
                    $message = __('Child form updated successfully');
                    if ($conversionBackup) {
                        $message .= ' ' . __('Previous values saved in app/field-conversion-backups/%s.', $conversionBackup);
                    }
                    $this->Session->setFlash($message);
                    if ($this->_ajax_generation_response(true, $message)) return $this->response;
                    $this->redirect(array('action' => 'recreate_child',$this->request->params['pass'][0]));    
                }
                
            } else {                
                $message = __('The custom table '.$customTable['CustomTable']['table_name'].' could not be saved. Please, try again.');
                $this->Session->setFlash($message);
                if ($this->_ajax_generation_response(false, $message, 422)) return $this->response;
            }
        }
        $customTable = $this->CustomTable->find('first', array('recursive' => 0, 'conditions' => array('CustomTable.id' => $id)));
        $this->set('customTable', $customTable);
        $this->set('approvalSteps', $this->_approval_steps_for_table($customTable));
        $this->request->data = $customTable;
        
        if ($this->request->params['named']['qc_document_id'] || $this->request->params['named']['process_id']) {            
            // generate table name
            // for documets
            if($this->request->params['named']['qc_document_id'] != ''){
                $qcDocument = $this->CustomTable->QcDocument->find('first', array('recursive' => 0, 'conditions' => array('QcDocument.id' => $this->request->params['named']['qc_document_id']),));
                $this->set('qcDocument', $qcDocument);
            // for processes                
            }else if($this->request->params['named']['process_id'] != ''){
                $process = $this->CustomTable->Process->find('first', array('recursive' => 0, 'conditions' => array('Process.id' => $this->request->params['named']['process_id']),));
                $this->set('process', $process);                
            }else{
                
            }            
        } else {
            // $this->Session->setFlash(__('Chose document first to create table. Tables are linked with documents and document must be present before adding table.'));
            // $this->redirect(array('controller' => 'qc_documents', 'action' => 'index'));
        }

        $fields = json_decode($customTable['CustomTable']['fields'],true);
        foreach($fields as &$field){
            // Older rebuilds could JSON-encode this value more than once. The
            // remote editor requires an array when rebuilding its field rows.
            $whoCanEdit = isset($field['who_can_edit']) ? $field['who_can_edit'] : array();
            for($decodePass = 0; $decodePass < 3 && is_string($whoCanEdit); $decodePass++){
                $decodedWhoCanEdit = json_decode($whoCanEdit, true);
                if(json_last_error() !== JSON_ERROR_NONE) break;
                $whoCanEdit = $decodedWhoCanEdit;
            }
            if(!is_array($whoCanEdit)) $whoCanEdit = array();
            $field['who_can_edit'] = $this->_encode_field_editors($whoCanEdit);
            $fieldDetails[] = $field;
        }
        unset($field);
        $customTable['CustomTable']['fields'] = json_encode($fields);
        $this->request->data['CustomTable']['fields'] = $customTable['CustomTable']['fields'];
        $this->set('fieldDetails', $fieldDetails);
        $this->set('linkedTosWithDisplay',$this->_returnDetaultField($fields));
        $qcDocument = $this->CustomTable->QcDocument->find('first', array('recursive' => 0, 'conditions' => array('QcDocument.id' => $customTable['CustomTable']['qc_document_id']),));
        $this->set('qcDocument', $qcDocument);
        if ($this->_show_approvals()) {
            $this->loadModel('User');
            $this->User->recursive = 0;
            $userids = $this->User->find('list', array('order' => array('User.name' => 'ASC'), 'conditions' => array('User.publish' => 1, 'User.soft_delete' => 0, 'User.is_approver' => 1)));
            $this->set(array('userids' => $userids));
            $this->set(array('showApprovals' => $this->_show_approvals()));
        }

        $key = $this->_generate_onlyoffice_key($customTable['CustomTable']['id'] . date('Ymdhis'));
        $this->set('filekey', $key);
        $this->_commons($this->Session->read('User.id'));
    }
    
    public function save_doc() {
        $named = $this->request->params['named'];
        if (!isset($named['builder_signature'])) return parent::save_doc();

        return $this->_save_builder_document($named, false);
    }

    private function _save_builder_document($named, $recreate) {
        $this->autoRender = false;
        $this->response->type('json');
        $this->response->body('{"error":1}');
        $companyId = $named['company_id'] ?? '';
        $recordId = $named['record_id'] ?? '';
        $encodedFile = $named['builder_file'] ?? '';
        if (!$this->request->is('post') || !preg_match('/^[a-f0-9-]{36}$/iD', $companyId)
            || !preg_match('/^[a-f0-9-]{36}$/iD', $recordId) || !ctype_xdigit($encodedFile)
            || strlen($encodedFile) % 2 !== 0) return $this->response;

        $file = hex2bin($encodedFile);
        $expected = hash_hmac('sha256', 'builder-document:' . $companyId . ':' . $recordId . ':' . $file, Configure::read('Security.salt'));
        if ($recreate) {
            $userId = $named['user'] ?? '';
            if (!preg_match('/^[a-f0-9-]{36}$/iD', $userId)) return $this->response;
            $expected = hash_hmac('sha256', 'recreate-document:' . $companyId . ':' . $recordId . ':' . $userId . ':' . $file, Configure::read('Security.salt'));
        }
        if ($file !== basename($file) || !hash_equals($expected, $named['builder_signature'])) return $this->response;

        $data = json_decode($this->request->input(), true);
        $status = (int)($data['status'] ?? 0);
        if (in_array($status, array(1, 3, 4, 7), true)) {
            $this->response->body('{"error":0}');
            return $this->response;
        }
        if (!in_array($status, array(2, 6), true)) return $this->response;

        if ($recreate) {
            $table = $this->CustomTable->find('first', array(
                'recursive' => -1,
                'conditions' => array('CustomTable.id' => $recordId, 'CustomTable.company_id' => $companyId)
            ));
            if (!$table) return $this->response;
        }

        $url = $data['url'] ?? '';
        $download = is_string($url) ? parse_url($url) : false;
        $server = parse_url(Configure::read('OnlyofficePath'));
        if (empty($download['host']) || empty($server['host']) || isset($download['user']) || isset($download['pass'])
            || strtolower($download['host']) !== strtolower($server['host'])
            || ($download['scheme'] ?? '') !== ($server['scheme'] ?? '')
            || ($download['port'] ?? null) !== ($server['port'] ?? null)
            || !in_array($download['scheme'], array('http', 'https'), true)) return $this->response;

        $path = WWW_ROOT . 'files' . DS . $companyId . DS . 'custom_tables' . DS . $recordId . DS . $file;
        if (!is_file($path)) return $this->response;

        $context = stream_context_create(array('http' => array('follow_location' => 0, 'timeout' => 30)));
        $contents = @file_get_contents($url, false, $context);
        if ($contents === false || $contents === '') return $this->response;

        $temporary = tempnam(dirname($path), '.builder-save-');
        if ($temporary === false) return $this->response;
        try {
            if (file_put_contents($temporary, $contents, LOCK_EX) === strlen($contents)
                && chmod($temporary, fileperms($path) & 0777) && rename($temporary, $path)) {
                if (!$recreate || $this->_record_builder_document_save($table['CustomTable'], $status, $userId)) {
                    $this->response->body('{"error":0}');
                }
            }
        } finally {
            if (is_file($temporary)) unlink($temporary);
        }
        return $this->response;
    }

    private function _record_builder_document_save($table, $status, $userId) {
        $modified = date('Y-m-d H:i:s');
        $changes = array('id' => $table['id'], 'last_saved' => $modified, 'file_status' => 1);
        if ($status === 2) {
            $key = $this->_generate_onlyoffice_key($table['id'] . $modified);
            $versions = json_decode($table['version_keys'] ?? '', true);
            if (!is_array($versions)) $versions = array();
            $versions[] = array('version_key' => $key, 'modified' => $modified, 'by' => $userId);
            $changes['version_keys'] = json_encode($versions);
            $changes['file_key'] = $key;
        }
        $this->CustomTable->id = $table['id'];
        return (bool)$this->CustomTable->save(array('CustomTable' => $changes), false);
    }

    public function save_rec_doc() {
        $this->autoRender = false;
        $this->response->type('json');
        $this->response->body('{"error":1}');
        $named = $this->request->params['named'];
        $companyId = $named['company_id'] ?? '';
        $fileId = $named['record_id'] ?? '';
        $userId = $named['user'] ?? '';
        $mode = $named['record_mode'] ?? '';
        foreach (array($companyId, $fileId, $userId) as $id) {
            if (!is_string($id) || !preg_match('/^[a-f0-9-]{36}$/iD', $id)) return $this->response;
        }
        if (!$this->request->is('post') || !in_array($mode, array('view', 'edit'), true)) return $this->response;

        $signature = $named['record_signature'] ?? '';
        App::uses('OnlyofficeRecordCallback', 'Lib');
        $expected = OnlyofficeRecordCallback::signature($companyId, $fileId, $userId, $mode);
        if ($expected === null || !is_string($signature) || !hash_equals($expected, $signature)) return $this->response;

        $data = json_decode($this->request->input(), true);
        $status = (int)($data['status'] ?? 0);
        if (in_array($status, array(1, 3, 4, 7), true)) {
            $this->response->body('{"error":0}');
            return $this->response;
        }
        if ($mode !== 'edit' || !in_array($status, array(2, 6), true)) return $this->response;

        $directory = WWW_ROOT . 'files' . DS . $companyId . DS . 'files' . DS . $fileId;
        if (!is_dir($directory) || is_link($directory)) return $this->response;
        $lock = fopen($directory . DS . '.onlyoffice-save.lock', 'c');
        if (!$lock) return $this->response;
        try {
            if (!flock($lock, LOCK_EX)) return $this->response;
            $this->loadModel('File');
            $row = $this->File->find('first', array(
                'recursive' => -1,
                'conditions' => array('File.id' => $fileId, 'File.company_id' => $companyId, 'File.soft_delete' => 0)
            ));
            $file = $row['File'] ?? array();
            if (!$file || ($file['record_id'] === 'tmp' && $file['user_id'] !== $userId)) return $this->response;
            $key = $data['key'] ?? null;
            if (!is_string($key) || $key === '') return $this->response;
            $versions = json_decode($file['versions'] ?? '', true);
            if (!is_array($versions)) $versions = array();
            if ($key !== $file['file_key']) {
                if ($status === 2 && in_array($key, array_column($versions, 'key'), true)) {
                    $this->response->body('{"error":0}');
                }
                return $this->response;
            }
            $extension = $file['file_type'];
            if (!preg_match('/^[a-z0-9]{1,8}$/iD', $extension)) return $this->response;
            $filename = $this->_clean_table_names($file['name']) . '.' . $extension;
            $target = $directory . DS . $filename;
            if (!is_file($target) || is_link($target)) return $this->response;
            $contents = $this->_download_record_document($data['url'] ?? null);
            if ($contents === false || $contents === '') return $this->response;
            $diff = false;
            if ($status === 2 && !empty($data['changesurl'])) {
                $diff = $this->_download_record_document($data['changesurl']);
                if ($diff === false) return $this->response;
            }
            if ($this->_store_record_document($file, $target, $contents, $diff, $data, $versions, $status, $userId)) {
                $this->response->body('{"error":0}');
            }
        } catch (Exception $e) {
            CakeLog::write('error', 'ONLYOFFICE record document save failed: ' . $e->getMessage());
        } finally {
            fclose($lock);
        }
        return $this->response;
    }

    protected function _download_record_document($url) {
        $download = is_string($url) ? parse_url($url) : false;
        $server = parse_url(Configure::read('OnlyofficePath'));
        if (empty($download['host']) || empty($server['host']) || isset($download['user']) || isset($download['pass'])
            || strcasecmp($download['host'], $server['host']) !== 0
            || ($download['scheme'] ?? '') !== ($server['scheme'] ?? '')
            || ($download['port'] ?? null) !== ($server['port'] ?? null)
            || !in_array($download['scheme'], array('http', 'https'), true)) return false;

        $curl = curl_init($url);
        curl_setopt_array($curl, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30, CURLOPT_FAILONERROR => true));
        $content = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return $status === 200 ? $content : false;
    }

    private function _store_record_document($file, $target, $contents, $diff, $data, $versions, $status, $userId) {
        $directory = dirname($target);
        $staged = tempnam($directory, '.office-new-');
        $backup = tempnam($directory, '.office-old-');
        $history = null;
        $replaced = $committed = false;
        try {
            $mode = fileperms($target) & 0777;
            if (!$staged || !$backup || file_put_contents($staged, $contents) !== strlen($contents)
                || !chmod($staged, $mode) || !copy($target, $backup) || !chmod($backup, $mode)) return false;
            $now = date('Y-m-d H:i:s');
            $changes = array('id' => $file['id'], 'last_saved' => $now, 'file_status' => 1);
            if ($status === 2) {
                $newKey = bin2hex(random_bytes(16));
                $updates = json_decode($file['version_keys'] ?? '', true);
                if (!is_array($updates)) $updates = array();
                $updates[] = array('version_key' => $newKey, 'modified' => $now, 'by' => $userId);
                $version = count($updates);
                $historyPath = $target . '-hist' . DS . $version;
                if (!mkdir($historyPath, 0755, true)) return false;
                $history = $historyPath;
                $previous = $history . DS . 'prev.' . $file['file_type'];
                if (!copy($staged, $previous) ||
                    ($diff !== false && file_put_contents($history . DS . 'diff.zip', $diff) !== strlen($diff))) return false;
                $historyData = $data['history']['changes'] ?? array();
                $versions[] = array(
                    'key' => $data['key'], 'version' => $version, 'changes' => $historyData,
                    'serverVersion' => $data['history']['serverVersion'] ?? null,
                    'created' => $historyData[0]['created'] ?? $now,
                    'user' => array('id' => $historyData[0]['user']['id'] ?? $userId,
                        'name' => $historyData[0]['user']['name'] ?? '', 'url' => $previous)
                );
                $changes += array('file_key' => $newKey, 'version_keys' => json_encode($updates, JSON_THROW_ON_ERROR),
                    'versions' => json_encode($versions, JSON_THROW_ON_ERROR));
            }
            $replaced = rename($staged, $target);
            if (!$replaced) return false;
            $this->File->id = $file['id'];
            $committed = (bool)$this->File->save(array('File' => $changes), array(
                'validate' => false, 'fieldList' => array_keys($changes)
            ));
            return $committed;
        } finally {
            if (!$committed) {
                if ($replaced && rename($backup, $target)) $backup = null;
                if ($history) (new Folder($history))->delete();
            }
            if ($staged && is_file($staged)) unlink($staged);
            if ($backup && is_file($backup) && (!$replaced || $committed)) unlink($backup);
        }
    }
    public function save_custom_table_doc() {
        $named = $this->request->params['named'];
        if (isset($named['builder_signature'])) return $this->_save_builder_document($named, true);

        $this->autoRender = false;
        $local = $this->request->params['named'];
        
        if (($body_stream = file_get_contents("php://input")) === FALSE) {
            echo __("Bad Request");
        }
        $data = json_decode($body_stream, TRUE);
        
        if ($data["status"] == 2) {
            $data = json_decode($body_stream, TRUE);
            $record_id = $this->request->params['named']['record_id'];
            $path_for_save = WWW_ROOT . 'files' . DS . $local['company_id'] . DS . 'custom_tables' . DS . $local['record_id'];
            
            // $qcdoc = $this->CustomTable->QcDocument->find('first', array('recursive' => - 1, 'conditions' => array('QcDocument.id' => $this->request->params['named']['record_id'])));
            $this->loadModel('CustomTable');
            $customTable = $this->CustomTable->find('first',array('conditions'=>array('CustomTable.id'=>$local['record_id'])));
            if($customTable){

                $file_type = $customTable['QcDocument']['file_type'];
                $file_name = $customTable['QcDocument']['title'];
                $document_number = $customTable['QcDocument']['document_number'];
                $document_version = $customTable['QcDocument']['revision_number'];

                // $fileName = $document_number.'-'.$file_name.'-'.$document_version.'.'.$file_type;

                $file_name = $document_number . '-' . $file_name . '-' . $document_version;
                $file_name = $this->_clean_table_names($file_name);
                $fileName = $file_name . '.' . $file_type;

                $file_for_save = $path_for_save . DS . $fileName;
                $testfolder = new Folder($path_for_save);
                $testfolder->create($path_for_save);
                chmod($path_for_save, 0777);
                chmod($file_for_save, 0777);
                $downloadUri = $data["url"];

                if (file_get_contents($downloadUri) === FALSE) {
                    
                } else {
                    $new_data = file_get_contents($downloadUri);
                    if (file_put_contents($file_for_save, $new_data)) {
                        
                        $key = $this->_generate_onlyoffice_key($record_id . date('Ymdhis'));

                        $updates = json_decode($customTable['CustomTable']['version_keys'],true);
                        if(is_array($updates)){
                            $last_modified = date('Y-m-d H:i:s');
                            $updates[] = array('version_key'=>$key,'modified'=>$last_modified,'by'=>$local['user']);
                        }else{
                            $last_modified = date('Y-m-d H:i:s');
                            $updates[] = array('version_key'=>$key,'modified'=>$last_modified,'by'=>$local['user']);
                        }

                        $customTable['CustomTable']['version_keys'] = json_encode($updates);

                        $customTable['CustomTable']['file_key'] = $key;
                        $customTable['CustomTable']['file_status'] = 1;  
                        $customTable['CustomTable']['last_saved'] = $last_modified;                        
                        $this->CustomTable->create();
                        $this->CustomTable->save($customTable,false);

                    } else {
                        
                    }                    
                }
                
            }            
        }
        echo __("{\"error\":0}");
    }

    public function unlock($id = null) {
        if ($this->request->is('get')) return;
        if (!$this->request->is('post') && !$this->request->is('put')) throw new MethodNotAllowedException();
        if ($this->request->is('post') || $this->request->is('put')) {
            $nextAction = !empty($this->request->data['CustomTable']['next_action']) ? $this->request->data['CustomTable']['next_action'] : '';
            if (empty($this->request->data['CustomTable']['password'])) {
                $this->Session->setFlash(__('Enter password'));
                $this->redirect(array('action' => 'unlock', $this->request->data['CustomTable']['id'], 'next_action' => $nextAction));
            } else {
                $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.password' => trim(Security::hash($this->data['CustomTable']['password'], 'md5', true)), 'CustomTable.id' => $this->data['CustomTable']['id'])));
                if ($customTable) {
                    $this->Session->write('FormPassword.'.$customTable['CustomTable']['id'], array(
                        'password_hash'=>$customTable['CustomTable']['password'], 'expires'=>time()+1800
                    ));
                    $this->CustomTable->id = $customTable['CustomTable']['id'];
                    if (!$this->CustomTable->saveField('table_locked', 1, false)) {
                        throw new InternalErrorException(__('The form could not be unlocked. Please try again.'));
                    }
                    $this->Session->setFlash(__('Table unlocked'));
                    if($nextAction === 'recreate'){
                        $this->redirect(array('action' => 'recreate',$this->data['CustomTable']['id']));    
                    }elseif($nextAction === 'recreate_child'){
                        $this->redirect(array(
                            'action' => 'recreate_child',
                            $this->data['CustomTable']['id'],
                            'qc_document_id' => $customTable['CustomTable']['qc_document_id'],
                            'process_id' => $customTable['CustomTable']['process_id']
                        ));
                    }else{
                        $this->redirect(array('action' => 'view',$this->data['CustomTable']['id']));
                    }
                    
                } else {
                    $this->Session->setFlash(__('Incorrect Password'));
                    $this->redirect(array('action' => 'unlock', $this->request->data['CustomTable']['id'], 'next_action' => $nextAction));
                }
            }
        }
    }

    public function close_recreate($id = null) {
        if (!$this->request->is('post')) throw new MethodNotAllowedException();
        if (!$this->_has_form_password_access($id, true)) {
            throw new ForbiddenException(__('The form is already locked or unavailable.'));
        }

        $this->CustomTable->id = $id;
        if (!$this->CustomTable->saveField('table_locked', 0, false)) {
            throw new InternalErrorException(__('The form could not be locked. Please try again.'));
        }
        $this->Session->delete('FormPassword.'.$id);
        $this->Session->setFlash(__('Form locked.'));
        return $this->redirect(array('action' => 'view', $id));
    }

    public function lock($id = null) {
        if ($this->request->is('post') || $this->request->is('put')) {
            if (empty($this->request->data['CustomTable']['password'])) {
                $this->Session->setFlash(__('Enter password'));
                $this->redirect(array('action' => 'index'));
            } else {
                $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.password' => trim(Security::hash($this->data['CustomTable']['password'], 'md5', true)), 'CustomTable.id' => $this->data['CustomTable']['id'])));
                if ($customTable) {
                    $this->Session->delete('FormPassword.'.$customTable['CustomTable']['id']);
                    $this->CustomTable->read(null, $this->data['CustomTable']['id']);
                    $this->CustomTable->set('table_locked', 0);
                    $this->CustomTable->save();
                    $this->Session->setFlash(__('Table locked'));
                    $this->redirect(array('action' => 'view',$this->data['CustomTable']['id']));
                } else {
                    $this->Session->setFlash(__('Incorrect Password'));
                    $this->redirect(array('action' => 'view',$this->data['CustomTable']['id']));
                }
            }
        } else {
            $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.id' => $id)));
            if ($customTable) {
            }
        }
    }

    public function publish($id = null) {
        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }

        if ($this->request->is('post') || $this->request->is('put')) {
            if (empty($this->request->data['CustomTable']['password'])) {
                $this->Session->setFlash(__('Enter password'));
                $this->redirect(array('action' => 'index'));
            } else {
                $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.password' => trim(Security::hash($this->data['CustomTable']['password'], 'md5', true)), 'CustomTable.id' => $this->data['CustomTable']['id'])));
                if ($customTable) {
                    $this->CustomTable->read(null, $this->data['CustomTable']['id']);
                    $this->CustomTable->set('publish', 1);
                    $this->CustomTable->save();
                    $this->Session->setFlash(__('Table published'));
                    $this->redirect(array('action' => 'view',$this->data['CustomTable']['id']));
                } else {
                    $this->Session->setFlash(__('Incorrect Password'));
                    $this->redirect(array('action' => 'view',$this->data['CustomTable']['id']));
                }
            }
        } else {
            $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.id' => $id)));
            if ($customTable) {
            }
        }
    }

    public function hold($id = null) {
        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }

        if ($this->request->is('post') || $this->request->is('put')) {
            if (empty($this->request->data['CustomTable']['password'])) {
                $this->Session->setFlash(__('Enter password'));
                $this->redirect(array('action' => 'index'));
            } else {
                $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.password' => trim(Security::hash($this->data['CustomTable']['password'], 'md5', true)), 'CustomTable.id' => $this->data['CustomTable']['id'])));
                if ($customTable) {
                    $this->CustomTable->read(null, $this->data['CustomTable']['id']);
                    $this->CustomTable->set('publish', 0);
                    $this->CustomTable->save();
                    $this->Session->setFlash(__('Table unpublished'));
                    $this->redirect(array('action' => 'view',$this->data['CustomTable']['id']));
                } else {
                    $this->Session->setFlash(__('Incorrect Password'));
                    $this->redirect(array('action' => 'view',$this->data['CustomTable']['id']));
                }
            }
        } else {
            $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.id' => $id)));
            if ($customTable) {
            }
        }
    }

    public function delete_child($id = null) {
        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }

        if ($this->request->is('post') || $this->request->is('put')) {
            if (empty($this->request->data['CustomTable']['password'])) {
                $this->Session->setFlash(__('Enter password'));
                $this->redirect(array('action' => 'index'));
            } else {
                $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.password' => trim(Security::hash($this->data['CustomTable']['password'], 'md5', true)), 'CustomTable.id' => $this->data['CustomTable']['id'])));
                if ($customTable) {
                    if(isset($customTable['ParentTable']['has_many']) && is_array($customTable['ParentTable']['has_many'])){
                        $hasManies = array_unique(json_decode($customTable['ParentTable']['has_many'], true), SORT_REGULAR);
                        
                        foreach ($hasManies as $hasMany) {
                            if ($hasMany['table_name'] != $customTable['CustomTable']['table_name']) $newHasMany[] = $hasMany;
                        }
                    }
                    
                    // first remove hasMany from parent table
                    $this->CustomTable->read(null, $customTable['CustomTable']['custom_table_id']);
                    $this->CustomTable->set('has_many', json_encode($newHasMany));
                    $this->CustomTable->save();
                    
                    $parentTable = $this->CustomTable->find('first', array('recursive' => - 1, 'conditions' => array('CustomTable.id' => $customTable['CustomTable']['custom_table_id'])));
                    
                    $this->CreateChildModel->_create_model($parentTable, $parentTable['CustomTable']['table_name'], $parentTable['CustomTable']['name'], $parentTable['CustomTable']['default_field'], $newHasMany, null);
                    if ($customTable['CustomTable']['table_locked'] == 0) {
                        $this->Session->setFlash(__('Can not recreate/delete locked table'));
                        $this->redirect(array('action' => 'index'));
                    }
                    if ($customTable['CustomTable']['name']) {
                        // delete files
                        $folder = APP . 'Controller';
                        $name = Inflector::pluralize(Inflector::Classify($customTable['CustomTable']['table_name'])) . 'Controller.php';
                        if ($name) {
                            unlink($folder . DS . $name);
                        }
                        $folder = APP . 'Model';
                        $name = Inflector::singularize(Inflector::Classify($customTable['CustomTable']['table_name'])) . '.php';
                        if ($name) {
                            unlink($folder . DS . $name);
                        }
                        $folder = APP . 'View';
                        $name = Inflector::pluralize(Inflector::Classify($customTable['CustomTable']['table_name']));
                        $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($customTable['CustomTable']['table_name']));
                        if ($folder != APP . 'View') {
                            $modelFolder = new Folder();
                            $modelFolder->delete($folder);
                            $this->CustomTable->delete(array('CustomTable.id' => $id));
                        }
                        // delete all folders in files folder
                        $filesFolder = new Folder();
                        $path = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . $customTable['CustomTable']['id'];
                        $filesFolder->delete($path);
                        $filesFolder = new Folder();
                        $path = WWW_ROOT .  'files' . DS . $this->Session->read('User.company_id') . DS . $customTable['CustomTable']['table_name'];
                        $filesFolder->delete($path);
                        // delete all records from files table
                        $this->loadModel('File');
                        $this->File->delete(array('File.controller' => $customTable['CustomTable']['table_name']));
                        $sql = 'DROP TABLE IF EXISTS  `' . $customTable['CustomTable']['table_name'] . '`';
                        
                        $q = $this->CustomTable->query($sql);
                        $this->CustomTable->delete($customTable['CustomTable']['id']);
                        $this->Session->setFlash(__('Table Deleted'));
                        $this->redirect(array('action' => 'index'));
                    }
                } else {
                    $this->Session->setFlash(__('Incorrect Password'));
                    $this->redirect(array('action' => 'delete', $this->data['CustomTable']['id']));
                }
            }
        }        
    }

    public function update_field() {
        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }

        if ($this->data['CustomTableFields'][0]) {
            $this->_commons($this->Session->read('User.id'));
            $customTable = $this->CustomTable->find('first', array('conditions' => array(
                
                'CustomTable.id' => $this->request->params['named']['custom_table_id'])));
            if (!$customTable) {
                $this->Session->setFlash(__('Incorrect Password'));
                $this->redirect(array('action' => 'recreate', $this->request->params['named']['custom_table_id']));
            }
            $preFields = json_decode($this->data['CustomTableFields'][0]['pre_fields'], true);
            
            $fieldTypes = $this->CustomTable->customArray['fieldTypes'];
            if ($this->data['CustomTableFields'][0]['mandetory'] == 1) $n = " NULL";
            else if ($this->data['CustomTableFields'][0]['mandetory'] == 0) $n = " NOT NULL";
            $friendlyName = $customTable['CustomTable']['name'];
            $hasMany = $customTable['CustomTable']['has_many'];
            $table_name = $customTable['CustomTable']['table_name'];
            $defaultfield = $defaultfield;
            if ($preFields['field_type'] == 0 or $preFields['field_type'] == 2 or $preFields['field_type'] == 3 or $preFields['field_type'] == 4) {
                $sql = "ALTER TABLE `" . $table_name . "` CHANGE `" . $preFields['field_name'] . "` `" . $this->data['CustomTableFields'][0]['field_name'] . "` " . $fieldTypes[$preFields['field_type']] . "(" . $this->data['CustomTableFields'][0]['length'] . ")" . $n;
            } else {
                $sql = "ALTER TABLE `" . $table_name . "` CHANGE `" . $preFields['field_name'] . "` `" . $this->data['CustomTableFields'][0]['field_name'] . "` " . $fieldTypes[$preFields['field_type']] . " " . $n;
            }
            $existingFields = json_decode($customTable['CustomTable']['fields'], true);
            $x = 0;
            $newFields = array();
            foreach ($existingFields as $existingField) {
                if ($existingField['field_name'] == $this->request->params['named']['field']) {
                    // change this field
                    $newFields[$x] = $existingField;
                    $newFields[$x]['field_name'] = $this->data['CustomTableFields'][0]['field_name'];
                    $newFields[$x]['length'] = $this->data['CustomTableFields'][0]['length'];
                    $newFields[$x]['size'] = $this->data['CustomTableFields'][0]['size'];
                    $newFields[$x]['mandetory'] = $this->data['CustomTableFields'][0]['mandetory'];
                    $newFields[$x]['csvoptions'] = $this->data['CustomTableFields'][0]['csvoptions'];
                } else {
                    $newFields[$x] = $existingField;
                }
                $x++;
            }
            // save json and then update views and model and controller
            $customTable['CustomTable']['fields'] = json_encode($newFields);
            $this->CustomTable->create();
            $this->CustomTable->save($customTable, true);
            if ($customTable['CustomTable']['default_field'] == 0) {
                $defaultfield = 'name';
                foreach ($newFields as $chkd) {
                    if (in_array('name', $chkarray)) {
                        $this->Session->setFlash(__('There are duplicate fields'));
                        $this->redirect(array('action' => 'add', $id, 'qc_document_id' => $this->request->params['named']['qc_document_id']));
                    }
                }
            }
            if ($customTable['CustomTable']['default_field'] == 1) {
                $defaultfield = 'title';
                foreach ($newFields as $chkd) {
                    if (in_array('title', $chkarray)) {
                        $this->Session->setFlash(__('There are duplicate fields'));
                        $this->redirect(array('action' => 'add', $id, 'qc_document_id' => $this->request->params['named']['qc_document_id']));
                    }
                }
            }

            if ($customTable['CustomTable']['default_field'] == 2) {
                $defaultfield = $customTable['CustomTable']['default_field_other'];
                $defaultfield = $this->_clean_table_names($defaultfield);
                
                foreach ($newFields as $chkd) {
                    if (in_array($defaultfield, $chkarray)) {
                        $this->Session->setFlash(__('There are duplicate fields'));
                        $this->redirect(array('action' => 'recreate', $id, 'qc_document_id' => $this->request->params['named']['qc_document_id']));
                    }
                }                
            }

            $customTable['CustomTableFields'] = $newFields;

            $this->CustomTable->query($sql);
            $this->Session->setFlash(__('Changes Saved.'));
            $this->redirect(array('action' => 'recreate', $customTable['CustomTable']['id']));
        } else {
            $this->set('existingField', $this->data);
            $this->_commons($this->Session->read('User.id'));
        }
    }

    public function update_child_field() {
        if($this->Session->read('User.is_mr') == false && !$this->_is_super_user()){
            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
        }
        
        if ($this->data['CustomTableFields'][0]) {
            $this->_commons($this->Session->read('User.id'));
            $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.password' => trim(Security::hash($this->data['CustomTableFields'][0]['password'], 'md5', true)), 'CustomTable.id' => $this->request->params['named']['custom_table_id'])));
            if (!$customTable) {
                $this->Session->setFlash(__('Incorrect Password'));
                $this->redirect(array('action' => 'recreate_child', $this->request->params['named']['custom_table_id']));
            }
            $preFields = json_decode($this->data['CustomTableFields'][0]['pre_fields'], true);
            
            $fieldTypes = $this->CustomTable->customArray['fieldTypes'];
            if ($this->data['CustomTableFields'][0]['mandetory'] == 1) $n = " NULL";
            else if ($this->data['CustomTableFields'][0]['mandetory'] == 0) $n = " NOT NULL";
            $friendlyName = $customTable['CustomTable']['name'];
            $hasMany = $customTable['CustomTable']['has_many'];
            $table_name = $customTable['CustomTable']['table_name'];
            $defaultfield = $defaultfield;
            if ($preFields['field_type'] == 0 or $preFields['field_type'] == 2 or $preFields['field_type'] == 3 or $preFields['field_type'] == 4) {
                $sql = "ALTER TABLE `" . $table_name . "` CHANGE `" . $preFields['field_name'] . "` `" . $this->data['CustomTableFields'][0]['field_name'] . "` " . $fieldTypes[$preFields['field_type']] . "(" . $this->data['CustomTableFields'][0]['length'] . ")" . $n;
            } else {
                $sql = "ALTER TABLE `" . $table_name . "` CHANGE `" . $preFields['field_name'] . "` `" . $this->data['CustomTableFields'][0]['field_name'] . "` " . $fieldTypes[$preFields['field_type']] . " " . $n;
            }
            $existingFields = json_decode($customTable['CustomTable']['fields'], true);
            $x = 0;
            $newFields = array();
            foreach ($existingFields as $existingField) {
                if ($existingField['field_name'] == $this->request->params['named']['field']) {
                    // change this field
                    $newFields[$x] = $existingField;
                    $newFields[$x]['field_name'] = $this->data['CustomTableFields'][0]['field_name'];
                    $newFields[$x]['length'] = $this->data['CustomTableFields'][0]['length'];
                    $newFields[$x]['size'] = $this->data['CustomTableFields'][0]['size'];
                    $newFields[$x]['mandetory'] = $this->data['CustomTableFields'][0]['mandetory'];
                    $newFields[$x]['csvoptions'] = $this->data['CustomTableFields'][0]['csvoptions'];
                } else {
                    $newFields[$x] = $existingField;
                }
                $x++;
            }
            // save json and then update views and model and controller
            $customTable['CustomTable']['fields'] = json_encode($newFields);
            $this->CustomTable->create();
            $this->CustomTable->save($customTable, true);
            if ($customTable['CustomTable']['default_field'] == 0) {
                $defaultfield = 'name';
                foreach ($newFields as $chkd) {
                    if (in_array('name', $chkarray)) {
                        $this->Session->setFlash(__('There are duplicate fields'));
                        $this->redirect(array('action' => 'add', $id, 'qc_document_id' => $this->request->params['named']['qc_document_id']));
                    }
                }
            }
            if ($customTable['CustomTable']['default_field'] == 1) {
                $defaultfield = 'title';
                foreach ($newFields as $chkd) {
                    if (in_array('title', $chkarray)) {
                        $this->Session->setFlash(__('There are duplicate fields'));
                        $this->redirect(array('action' => 'add', $id, 'qc_document_id' => $this->request->params['named']['qc_document_id']));
                    }
                }
            }

            if ($customTable['CustomTable']['default_field'] == 2) {
                $defaultfield = $customTable['CustomTable']['default_field_other'];
                $defaultfield = $this->_clean_table_names($defaultfield);
                
                foreach ($newFields as $chkd) {
                    if (in_array($defaultfield, $chkarray)) {
                        $this->Session->setFlash(__('There are duplicate fields'));
                        $this->redirect(array('action' => 'recreate', $id, 'qc_document_id' => $this->request->params['named']['qc_document_id']));
                    }
                }                
            }

            $customTable['CustomTableFields'] = $newFields;
            
            $this->CreateChildController->_create_controller($this->request->data, $table_name, $friendlyName);
            // this should only update haMany
            // $hasMany = $table_name_version;
            $this->CreateChildModel->_create_model($customTable, $customTable['CustomTable']['table_name'], $customTable['CustomTable']['name'], $defaultfield, $hasMany, $hasManyExisting);
            
            $this->CreateChildForm->_create_form($customTable, $customTable['CustomTable']['table_name'], $customTable['CustomTable']['name'], $defaultfield, null, null);
            $this->CreateChildView->_create_view($this->request->data, $this->request->data['CustomTable']['table_name'], $this->request->data['CustomTable']['name'], $defaultfield, null, null);
            $this->CustomTable->query($sql);
            $this->Session->setFlash(__('Changes Saved.'));
            $this->redirect(array('action' => 'recreate_child', $customTable['CustomTable']['id']));
        } else {
            $this->set('existingField', $this->data);
            $this->_commons($this->Session->read('User.id'));
        }
    }

    public function reports() {
        $this->render('/Elements/reports');
        $this->_commons($this->Session->read('User.id'));
    }

    public function last_updated_record($table_name = null, $user_id = null,$option = null,$schedule_id = null) {
        $schedules = $this->CustomTable->QcDocument->Schedule->find('list');
        $model = Inflector::classify($table_name);
        $scheduleCondition = array();
        $branchConditionModel = array();
        $branchCondition = array();
        $branchConditionModel = array();
        $scheduleConditionModel = array();

        if(!$this->Session->read('User.is_mr')){
            if($this->Session->read('User.is_view_all') == false){
                $branchCondition = array('OR'=>array('History.branchid'=>json_decode($this->Session->read('User.assigned_branches'),true)));
                $branchConditionModel = array($model.'.branchid'=>json_decode($this->Session->read('User.assigned_branches'),true));
            }
        }else{
            $branchCondition = array();
            $branchConditionModel = array();
        }

        // for schedule
        // add schedule conditions using switch case as $schedulecondition

        // for data entry type 
        // add 1-2-3 type conditions
        // 0=>'Any user should update a single document for a defined schedule',
        // just use schedule condition

        // 1=>'Every user should update a saperate document for a defined schedule',
        // use schedule condition along with user condition

        // 2=>'Multiple users should update a single document for a defined schedule',
        // Check if current user has added any record
        // if not, check if any other user has added any record


        // 0=>'Any user should update a single document for a defined schedule',
        // 1=>'Every user should update a saperate document for a defined schedule',
        // 2=>'Multiple users should update a single document for a defined schedule',

        try{
            $this->loadModel($model);

            switch ($schedules[$schedule_id]){
            case 'Daily':            
                $scheduleCondition = array('DATE(History.created)' =>  date('Y-m-d'));
                $scheduleConditionModel = array('DATE('.$model.'.created)' =>  date('Y-m-d'));
            break;

            case 'Weekly':
                $scheduleCondition = array('WEEK(History.created)' =>  date('W'),'YEAR(History.created)' =>  date('Y'));
                $scheduleConditionModel = array('WEEK('.$model.'.created)' =>  date('W'),'YEAR('.$model.'.created)' =>  date('Y'));
            break;
            
            case 'Monthly':
                $scheduleCondition = array('MONTH(History.created)' =>  date('m'),'YEAR(History.created)' =>  date('Y'));
                $scheduleConditionModel = array('MONTH('.$model.'.created)' =>  date('m'),'YEAR('.$model.'.created)' =>  date('Y'));
            break;
            case 'Quarterly':
                $scheduleCondition = array('QUARTER(History.created)' =>  ceil(date('m',time())/3),'YEAR(History.created)' =>  date('Y'));
                $scheduleConditionModel = array('QUARTER('.$model.'.created)' =>  ceil(date('m',time())/3),'YEAR('.$model.'.created)' =>  date('Y'));
            break;

            case 'Yearly':
                $scheduleCondition = array('YEAR(History.created)' =>  date('Y'));
                $scheduleConditionModel = array('YEAR('.$model.'.created)' =>  date('Y'));
            break;

            case 'Half-Yearly':
                $scheduleCondition = array('MONTH(History.created)' =>  ceil(date('m',time())/2),'YEAR(History.created)' =>  date('Y'));
                $scheduleConditionModel = array('MONTH('.$model.'.created)' =>  ceil(date('m',time())/2),'YEAR('.$model.'.created)' =>  date('Y'));
            break;

            case 'none':

            break;
        }


        switch ($option) {
            case 0: // Any user should update a single document for a defined schedule'
            // $condition = array_merge($scheduleCondition, array($model . '.created_by' => $this->Session->read('User.id')));
            $condition = array_merge($scheduleCondition,$branchCondition);
            $conditionModel = array_merge($scheduleConditionModel,$branchConditionModel);
            break;
            case 1: // Every user should update a saperate document for a defined schedule            
            $condition = array_merge($scheduleCondition, $branchCondition, array('History.created_by' => $this->Session->read('User.id')));
            $conditionModel = array_merge($scheduleConditionModel,$branchConditionModel, array($model . '.created_by' => $this->Session->read('User.id')));
            break;
            case 2: // Multiple users should update a single document for a defined schedule                    
            // $condition = array( 'OR'=>array( $scheduleCondition, array($model . '.created_by' => $this->Session->read('User.id'))));
            $condition = array_merge($scheduleCondition,$branchCondition);
            $conditionModel = array_merge($scheduleConditionModel,$branchConditionModel);
            break;
        }

            if($option == 2){
                $this->loadModel('History');
                $history = $this->History->find('first',array(
                    'fields'=>array(
                        'History.id',
                        'History.sr_no',
                        'History.model_name',
                        'History.created_by',
                        'History.record_id',
                        'History.action',
                        'History.created',
                        'History.post_values'
                    ),
                    'recursive'=>-1,
                    'conditions'=>array(
                        $condition,
                        'History.model_name'=>$model,
                        'History.created_by'=>$this->Session->read('User.id'),
                        'OR'=>array('History.action'=>array('add','edit')),
                        'History.post_values != '=>'[[]]'
                    ),
                    'order'=>array('History.created'=>'DESC')
                ));

                if(!$history){
                    $this->loadModel('History');
                    $history = $this->History->find('first',array(
                        'fields'=>array(
                            'History.id',
                            'History.sr_no',
                            'History.model_name',
                            'History.created_by',
                            'History.record_id',
                            'History.action',
                            'History.created',
                            'History.post_values'
                        ),
                        'recursive'=>-1,
                        'conditions'=>array(
                            $condition,
                            'History.model_name'=>$model,
                            // 'History.created_by'=>$this->Session->read('User.id'),
                            'OR'=>array('History.action'=>array('add','edit')),
                            'History.post_values != '=>'[[]]'
                        ),
                        'order'=>array('History.created'=>'DESC')
                    ));
                }

            }else{
                $this->loadModel('History');
                $history = $this->History->find('first',array(
                    'fields'=>array(
                        'History.id',
                        'History.sr_no',
                        'History.model_name',
                        'History.created_by',
                        'History.record_id',
                        'History.action',
                        'History.created',
                        'History.post_values'
                    ),
                    'recursive'=>-1,
                    'conditions'=>array(
                        $condition,
                        'History.model_name'=>$model,
                        // 'History.created_by'=>$this->Session->read('User.id'),
                        'OR'=>array('History.action'=>array('add','edit')),
                        'History.post_values != '=>'[[]]'
                    ),
                    'order'=>array('History.created'=>'DESC')
                ));
            }
            
            // options
            // shared with all the users
            // shared with branches
            // shared with departments
            
            if($history){

                if($history['History']['record_id']){
                    $last_updated = $this->$model->find('first', array('fields' => array(
                        $model . '.created',
                        $model . '.id',
                        $model . '.created_by',
                    ), 
                        'conditions' => array($model.'.id'=>$history['History']['record_id']), 
                        'order' => array($model . '.created' => 'DESC')
                        )
                    );
                    $last_updated[$model]['updated_by'] = $history['History']['created_by'];
                }else{                    
                    $last_updated = $this->$model->find('first', array('fields' => array(
                        $model . '.created', 
                        $model . '.id',
                        $model . '.created_by',
                    ), 
                        'conditions' => array($conditionModel), 
                        'order' => array($model . '.created' => 'DESC')
                        )
                    );
                    $last_updated[$model]['updated_by'] = $last_updated[$model]['created_by'];
                }                
            }            
            
            
            if ($last_updated) {                
                return $last_updated[$model];
            } else { 
                return false;
            }    
        } catch (Exception $e){

        }        
    }

    public function create_master(){
        if ($this->request->is('post') || $this->request->is('put')) {            
            $this->autoRender = false;
            $this->request->data['CustomTable']['password'] = Security::hash($this->request->data['CustomTable']['password'], 'md5', true);
            $tableName = $this->_make_table_name(null,'masters');
            // check if table already exists
            $checkExisting = $this->CustomTable->find('count',array('conditions'=>array('CustomTable.table_name'=>$tableName[0])));
            if($checkExisting > 0){
                echo __("Table already exists");
                return false;
            }
            $table_name = $tableName[0];
            $friendlyName = $this->request->data['CustomTable']['table_name'];

            $this->request->data['CustomTable']['table_name'] = $tableName[0];
            $this->request->data['CustomTable']['table_version'] = $tableName[1];
            $this->request->data['CustomTable']['table_type'] = 2;
            $this->request->data['CustomTable']['display_field'] = 0;
            $this->request->data['CustomTable']['default_field'] = 0;
            $this->request->data['CustomTable']['form_layout'] = 0;
            $this->request->data['CustomTable']['table_locked'] = 0;

            $this->request->data['CustomTable']['fields'] = '[{"dummy":"","field_name":"name","field_label":"Name","old_field_name":"name","linked_to":"-1","display_type":"0","field_type":"0","length":"255","size":"12","data_type":"text","mandatory":"1","default_field":"1","index_show":"1","drop":"0","new":"0","sequence":"","add_disabled":"0","who_can_edit":"\"\"","show_comments":""}]';
            
            $this->CustomTable->create();
            if($this->CustomTable->save($this->request->data,false)){
                
                $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.id' => $this->CustomTable->id)));                
                
                $defaultfield = 'name';
                $data = array($this->request->data,$table_name,$friendlyName,$defaultfield);
                $result = $this->curl('post','custom_forms','create_masters',$data);            
                $result = json_decode($result,true);

                if($result['error'] == 1 || $result == null){
                    echo __("Something went wrong. Please try again");
                }else{
                    $this->_clear_cake_cache();
                    Configure::write('debug',2);

                    $result = json_decode($result['response']['finalResult'],true);
                    $viewCode = json_decode($result['controller_model'],true);


                    chmod(APP . 'View', 0777);
                    $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name));        
                    $viewFolder = new Folder();
                    $viewFolder->create($folder);
                    chmod($folder, 0777);
                    
                    if($viewCode['controller']){

                        $controller_file_name = Inflector::pluralize(Inflector::Classify($table_name)) . 'Controller.php';
                        $folder = APP . 'Controller';
                        $file = $folder . DS . $controller_file_name;                        
                        $this->_write_to_file($folder,$file,$viewCode['controller']);
                    }

                    if($viewCode['model']){
                        $name = Inflector::Classify($table_name) . '.php';
                        $folder = APP . 'Model';
                        $file = $folder . DS . $name;
                        $this->_write_to_file($folder,$file,$viewCode['model']);
                    }
                    $viewCode = '';
                    
                    $viewCode = json_decode($result['viewFile'],true);

                    if($viewCode['index']){
                        $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name));                         
                        $file = $folder . DS . 'index.ctp';                        
                        $this->_write_to_file($folder,$file,$viewCode['index']);                        
                    }                

                    if($viewCode['view']){    
                        $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name));
                        $file = $folder . DS . 'view.ctp';                        
                        $this->_write_to_file($folder,$file,$viewCode['view']);
                    }

                    $addCode = json_decode($result['formFile'],true);

                    if($addCode['add']){
                        $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name));
                        $file = $folder . DS . 'add.ctp';                        
                        $this->_write_to_file($folder,$file,$addCode['add']);
                        
                    }

                    if($addCode['edit']){
                        $folder = APP . 'View' . DS . Inflector::pluralize(Inflector::classify($table_name));                        
                        $file = $folder . DS . 'edit.ctp';                        
                        $this->_write_to_file($folder,$file,$addCode['edit']);
                        
                    }
                }

                $sql = "CREATE TABLE `" . $customTable['CustomTable']['table_name'] . "` ( ";
                $sql.= "`id` varchar(36) NOT NULL,";
                $sql.= "`sr_no` int(11) NOT NULL AUTO_INCREMENT,";
                $sql.= "`name` varchar(255) NOT NULL,";
                $sql.= "            
                `custom_table_id` varchar(36) DEFAULT NULL,
                `publish` tinyint(1) DEFAULT '1' COMMENT '0=Un 1=Pub',
                `record_status` tinyint(1) DEFAULT '0' COMMENT '0=Un-locked, 1=Locked',
                `status_user_id` varchar(36) DEFAULT NULL,
                `approval_step_id` varchar(36) DEFAULT NULL,
                `created_by` varchar(36) NOT NULL,
                `created` datetime NOT NULL,
                `modified_by` varchar(36) NOT NULL,
                `approved_by` varchar(36) DEFAULT NULL,
                `prepared_by` varchar(36) DEFAULT NULL,
                `modified` datetime NOT NULL,
                `soft_delete` tinyint(1) NOT NULL DEFAULT '0',
                `branchid` varchar(36) DEFAULT NULL,
                `departmentid` varchar(36) DEFAULT NULL,
                `company_id` varchar(36) DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `sr_no` (`sr_no`)
                ) ENGINE=MyISAM AUTO_INCREMENT=1 DEFAULT CHARSET=utf8;
                ";                

                $this->_clear_cake_cache();
                Configure::write('debug',2);

                if($this->CustomTable->query($sql)){
                    $controllers = array();
                    $aCtrlClasses = App::objects('controller');
                    $skip = array('AppController', 'ApprovalsController', 'ApprovalCommentsController', 'CustomTablesController', 'FilesController', 'RecordsController', 'UserSessionsController');
                    foreach ($aCtrlClasses as $controller) {
                        if (!in_array($controller, $skip)) {
                            $controller = str_replace('Controller', '', $controller);
                            $name = $this->CustomTable->find('first', array('recursive' => 1, 'conditions' => array('CustomTable.table_name LIKE' => "%" . Inflector::underscore($controller)), 'fields' => array('CustomTable.id', 'CustomTable.name', 'CustomTable.table_version')));
                            if ($name) {
                                $controller = Inflector::classify($controller);
                                $linkedTos[$controller] = $name['CustomTable']['name'] . " ver " . $name['CustomTable']['table_version'];
                            } else {
                                $linkedTos[$controller] = $controller;
                            }
                        }
                    }
                    $controller_file_name = str_replace('Controller','', $controller_file_name);
                    $controller_file_name = str_replace('.php','', $controller_file_name);
                    $linkedTos[$controller_file_name] = $customTable['CustomTable']['name'] . " ver " . $customTable['CustomTable']['table_version'];

                    asort($linkedTos);                    
                    $this->_clear_cake_cache();
                    Configure::write('debug',0);
                }else{
                    echo __('SQL failed!');
                }
            }else{
                return false;
            }
            exit;
        }
    }    

    public function add_template_fields(){
        $fields = json_decode(base64_decode($this->data['fields']),true);
        $fields = json_decode($fields[0],true);
        $this->set('fields',$fields);
    }

    public function get_data($field_name = null, $custom_table_id = null)
    {
        $customTable = $this->CustomTable->find("first", [
            "conditions" => ["CustomTable.id" => $custom_table_id],
            "recursive" => -1,
        ]);
        
        $model = Inflector::classify($customTable["CustomTable"]["table_name"]);
        
        $this->loadModel($model);
        $belogs = $this->$model->belongsTo;
        $hasMany = $this->$model->hasMany;
        $customArray = $this->$model->customArray;
        

        foreach ($belogs as $b => $vals) {
            if ($vals["foreignKey"] == $field_name) {
            }
        }
        $field = Inflector::pluralize(Inflector::variable($field_name));
        foreach ($customArray as $key => $val) {
            if ($key == $field) {
                $result = $val;
            }
        }

        if ($result) {
            $this->set("result", $result);
        } else {
            $result = [
                0 => "Null/Empty",
                1 => "Not NULl or Empty",
            ];
            $this->set("result", $result);
        }

        $this->set("model", $model);
        $this->set("field_name", $field_name);
    }

    public function reload_document($id = null){
        
    }

    public function check_before_delete($id = null){
        $customTable = $this->CustomTable->find('first',array('conditions'=>array('CustomTable.id'=>$id)));
        $cmodelName = Inflector::Classify($customTable['CustomTable']['table_name']);
        $dataSource = ConnectionManager::getDataSource('default');
        $sources = $dataSource->listSources();
        foreach($sources as $model){
            try{
                $this->loadModel(Inflector::classify($model));
                $m = Inflector::classify($model);
                $s = $this->$m->belongsTo;
                $s2 = $this->$m->schema();
                foreach($s as $pname => $fields){
                    if($fields['className'] == $cmodelName){
                        $found[] = $model;
                    }
                }
            }catch (Exception $e){

            }            
        }
        return $found;
    }

    public function field_details($id = null){
        $table = $this->CustomTable->find('first',array('conditions'=>array('CustomTable.id'=>$id),'recursive'=>-1,'fields'=>array('CustomTable.id','CustomTable.name','CustomTable.table_name', 'CustomTable.fields')));
        $fields = json_decode($table['CustomTable']['fields'],true);

        
        $formAddId = Inflector::singularize(Inflector::Classify($table['CustomTable']['table_name'])).'AddForm';
        $formEditId = Inflector::singularize(Inflector::Classify($table['CustomTable']['table_name'])).'EditForm';
        

        foreach($fields as $field){
            $ids[$field['field_name']]['id'] = Inflector::classify($table['CustomTable']['table_name']).Inflector::classify($field['field_name']);
            $ids[$field['field_name']]['name'] = 'data["'.Inflector::classify($table['CustomTable']['table_name']).'"]["'.$field['field_name'].']';
        }        
        exit;

    }

    public function save_scripts(){        
        $customTable = $this->CustomTable->find('first',array('recursive'=>-1, 'conditions'=>array('CustomTable.id'=>$this->request->data['CustomTable']['id'])));
        if($customTable){
            $customTable['CustomTable']['add_form_script'] = $this->request->data['CustomTable']['add_form_script'];
            $customTable['CustomTable']['edit_form_script'] = $this->request->data['CustomTable']['edit_form_script'];
            $this->CustomTable->create();
            $this->CustomTable->save($customTable,false);
            
            $this->Session->setFlash(__('Scripts Saved'));
            $this->redirect(array('action' => 'view', $this->request->data['CustomTable']['id']));
        }
        exit;
    }

    public function reset_table_password($id = null){
        if($id){
            $customTable = $this->CustomTable->find('first',array('conditions'=>array(
                'CustomTable.created_by'=>$this->Session->read('User.id'),
                'CustomTable.id'=>$id
            ),'recursive'=>-1));
            if($customTable){
                $this->loadModel('User');
                $user = $this->User->find('first',array('recursive'=>-1,'fields'=>array('User.id','User.password'), 'conditions'=>array('User.id'=>$this->Session->read('User.id'))));
                if($user){                    
                    $pass = base64_encode($user['User']['password']);                    
                    $customTable['CustomTable']['password'] = base64_decode($pass);                    
                    $this->CustomTable->create();
                    if($this->CustomTable->save($customTable,false)){
                        $this->Session->setFlash(__('You login password is now password to unlock this table.'));
                        $this->redirect(array('action' => 'unlock', $customTable['CustomTable']['id']));
                    }
                }
            }else{
                $this->Session->setFlash(__('Invalid Credentials.'));
                $this->redirect(array('action' => 'unlock', $id));
            }
        }
    }

    public function loadbelongstos($id = null){
        $customTable = $this->CustomTable->find('first',array('recursive'=>-1,'conditions'=>array('CustomTable.id'=>$id),'fields'=>array('CustomTable.id','CustomTable.belongs_to')));
        if($customTable){
            $this->set('customTable',$customTable);
        }
    }

    public function loadbegonstotablefields($m = null){
        if($m != -1 && $m != null){
            $model = Inflector::Classify($m);
            $this->loadModel($model);
            $skip = array('file_key','versions','version_keys','last_saved','update_custom_table_document','file_type','add_records','date_created','document_type','mark_for_cr_update','temp_date_of_issue','temp_effective_from_date','cr_id','old_cr_id','parent_id','linked_documents','user_id','cover_page','page_orientation','pdf_footer_id','user_session_id','signature');

            $allfields = array_diff(array_keys($this->$model->schema()),$skip);
            // $allfields = array_keys($this->$model->schema());
            $this->set('allfields',$allfields);
            $this->set('belogsToModel',$model);
        }        
    }

    public function add_belongs_to_fields($model = null, $id = null, $f = null,$field = null) {
        $this->set('model',$model);
        $this->set('field',$field);
        $this->set('f',$f);
    }

    public function pdf_templates(){

    }

    public function link_processes($id = null){
        $this->loadModel('CustomTableProcess');
        if ($this->request->is('post')) {
            $processess = $this->request->data['str'];
            if($processess != null && $id != null){
                $this->CustomTableProcess->deleteAll(array('CustomTableProcess.custom_table_id'=>$id));
                foreach($processess as $process){
                    if($process != -1){
                        $data['CustomTableProcess']['custom_table_id'] = $id;
                        $data['CustomTableProcess']['process_id'] = $process;
                        $data['CustomTableProcess']['sequence'] = 1;
                        $this->CustomTableProcess->create();
                        $this->CustomTableProcess->save($data,false);
                    }                    
                }
                $this->redirect(array('action' => 'link_processes', $id, date('Ymdhis')));
            }else{
                echo __("error");
            }
        }


        $this->loadModel('Process');
        $processes = $this->Process->find('list');
        $this->set('processes',$processes);
        $this->set('id',$id);
        $linkedProcesses = $this->CustomTableProcess->find('all',array('order'=>array('CustomTableProcess.sequence'=>'ASC'), 'conditions'=>array('CustomTableProcess.custom_table_id'=>$id)));
        $this->set('linkedProcesses',$linkedProcesses);
        return true;
    }

    public function delete_link_processes($id = null, $process_id = null){
        if($id && $process_id){
            $this->loadModel('CustomTableProcess');
            $this->CustomTableProcess->deleteAll(array('CustomTableProcess.custom_table_id'=>$id,'CustomTableProcess.process_id'=>$process_id));
            $this->redirect(array('action' => 'link_processes', $id, date('Ymdhis')));
        }else{
            $this->redirect(array('action' => 'link_processes', $id, date('Ymdhis')));
        }
        
    }

    public function process_sequence($id = null){
        $this->loadModel('CustomTableProcess');
        $seq = 1;
        foreach(json_decode($this->request->params['named']['processes']) as $process_id){
            $process = $this->CustomTableProcess->find('first',array('conditions'=>array(
                'CustomTableProcess.custom_table_id'=>$this->request->params['named']['id'],
                'CustomTableProcess.process_id'=>$process_id,
            ),'recursive'=>-1));

            if($process){
                $this->CustomTableProcess->create();
                $process['CustomTableProcess']['sequence'] = $seq;
                $this->CustomTableProcess->create();
                $this->CustomTableProcess->save($process,false);
                $seq++;
            }            
        }   
        $this->redirect(array('action' => 'link_processes', $this->request->params['named']['id'], date('Ymdhis')));        
    }

    public function updateaccess($id = null){
        if ($this->request->is('post')) {
            if($this->Session->read('User.is_mr') == true){
                $customTable = $this->CustomTable->find('first',array('conditions'=>array('CustomTable.id'=>$id)));
                if($customTable){
                    if($this->request->data['CustomTable']['creators']){
                        $customTable['CustomTable']['creators'] = json_encode($this->request->data['CustomTable']['creators']);
                    }

                    if($this->request->data['CustomTable']['editors']){
                        $customTable['CustomTable']['editors'] = json_encode($this->request->data['CustomTable']['editors']);
                    }

                    if($this->request->data['CustomTable']['viewers']){
                       $customTable['CustomTable']['viewers'] = json_encode($this->request->data['CustomTable']['viewers']);
                    }

                    if($this->request->data['CustomTable']['approvers']){
                       $customTable['CustomTable']['approvers'] = json_encode($this->request->data['CustomTable']['approvers']);
                    }

                    $this->CustomTable->create();
                    $this->CustomTable->save($customTable,false);
                    
                    $this->Session->setFlash(__('Access Updated.'));
                    $this->redirect(array('action' => 'view', $id, date('Ymdhis')));
                }
            }else{
                $this->Session->setFlash(__('Invalid Access.'));
                $this->redirect(array('action' => 'view', $id, date('Ymdhis')));
            }
        }
    }

    /** Use the same record IDs as generated dropdowns, with readable option labels. */
    protected function _tab_visibility_fields($fields){
        $result = array();
        foreach((array)$fields as $field){
            if(empty($field['field_name']) || !in_array(isset($field['data_type']) ? $field['data_type'] : '', array('radio','dropdown-s'), true)) continue;
            $options = array();
            $linked = isset($field['linked_to']) ? trim($field['linked_to']) : '';
            if($linked !== '' && $linked !== '-1'){
                $modelName = Inflector::classify(Inflector::singularize($linked));
                if(preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $modelName)){
                    try{
                        $this->loadModel($modelName);
                        $model = $this->$modelName;
                        $conditions = array();
                        if($model->hasField('company_id')) $conditions[$modelName.'.company_id'] = $this->Session->read('User.company_id');
                        if($model->hasField('publish')) $conditions[$modelName.'.publish'] = 1;
                        if($model->hasField('soft_delete')) $conditions[$modelName.'.soft_delete'] = 0;
                        $records = $model->find('list', array('recursive'=>-1, 'conditions'=>$conditions));
                        foreach((array)$records as $value=>$label) $options[] = array('value'=>(string)$value, 'label'=>(string)$label);
                    }catch(Exception $e){
                        CakeLog::write('error', 'Tab visibility options for '.$modelName.': '.$e->getMessage());
                    }
                }
            }else{
                foreach(!empty($field['csvoptions']) ? array_filter(array_map('trim', explode(',', $field['csvoptions'])), 'strlen') : array() as $value){
                    $options[] = array('value'=>$value, 'label'=>$value);
                }
            }
            $result[] = array('name'=>$field['field_name'], 'label'=>Inflector::humanize(preg_replace('/_id$/', '', $field['field_name'])), 'options'=>$options);
        }
        return $result;
    }

    /** Keep logged-in identity separate from similarly named record fields. */
    protected function _availability_rule_fields($fields, $table = array()){
        $result = array(array('source'=>'page','name'=>'action','label'=>'Action','options'=>array(
            array('value'=>'add','label'=>'Add'),array('value'=>'edit','label'=>'Edit'))));
        foreach($this->_tab_visibility_fields($fields) as $field){
            $field['source'] = 'record';
            $field['label'] = 'Record: '.$field['label'];
            $result[] = $field;
        }
        foreach(array('id'=>array('User','Logged-in user'), 'department_id'=>array('Department','Logged-in user department'), 'designation_id'=>array('Designation','Logged-in user designation')) as $name=>$definition){
            $options = array();
            try{
                $modelName = $definition[0];
                $this->loadModel($modelName);
                if(isset($this->$modelName)){
                    $model = $this->$modelName;
                    $conditions = array();
                    if($model->hasField('company_id')) $conditions[$modelName.'.company_id'] = $this->Session->read('User.company_id');
                    if($model->hasField('publish')) $conditions[$modelName.'.publish'] = 1;
                    if($model->hasField('soft_delete')) $conditions[$modelName.'.soft_delete'] = 0;
                    foreach((array)$model->find('list',array('recursive'=>-1,'conditions'=>$conditions)) as $value=>$label) $options[] = array('value'=>(string)$value,'label'=>(string)$label);
                }
            }catch(Exception $e){ CakeLog::write('error','Availability rule options: '.$e->getMessage()); }
            $result[] = array('source'=>'actor','name'=>$name,'label'=>$definition[1],'options'=>$options);
        }
        $stepOptions = array();
        foreach($this->_availability_approval_steps($table) as $row){
            $step = $row['ApprovalStep'];
            $label = (!empty($step['process_step']) ? 'Step '.$step['process_step'].': ' : '').$step['title'];
            $stepOptions[] = array('value'=>(string)$step['id'],'label'=>$label);
        }
        $result[] = array('source'=>'workflow','name'=>'approval_step_id','label'=>'Approval process: Current step','options'=>$stepOptions);
        return $result;
    }

    protected function _clean_availability_setting($setting, $fields, $allowedOptions){
        App::uses('TabAccessPolicy','Lib');
        try{ return TabAccessPolicy::cleanSetting($setting,$fields,$allowedOptions); }
        catch(InvalidArgumentException $e){ throw new BadRequestException(__($e->getMessage())); }
    }

    protected function _tab_visibility_allowed_values($fields, $table = array()){
        $values = array();
        foreach($this->_availability_rule_fields($fields, $table) as $field){
            $key = $field['source'] === 'record' ? $field['name'] : '@'.$field['source'].'.'.$field['name'];
            $values[$key] = array();
            foreach($field['options'] as $option) $values[$key][] = $option['value'];
        }
        return $values;
    }

    protected function _availability_json($success, $message, $status = 200, $extra = array()){
        $this->autoRender = false;
        $this->response->type('json');
        $this->response->statusCode($status);
        $this->response->body(json_encode(array_merge(array('success'=>(bool)$success,'message'=>$message),$extra)));
        return $this->response;
    }

    /** The parent password authorizes only this company's parent and its module forms. */
    protected function _rule_module_tables($id){
        $companyId = $this->Session->read('User.company_id');
        $active = array('CustomTable.company_id' => $companyId, 'CustomTable.soft_delete' => 0);
        $ancestors = array();
        do {
            if (isset($ancestors[$id])) throw new NotFoundException(__('Parent module not found.'));
            $ancestors[$id] = true;
            $row = $this->CustomTable->find('first', array('recursive' => -1,
                'conditions' => $active + array('CustomTable.id' => $id)));
            if (empty($row['CustomTable'])) throw new NotFoundException(__('Module form not found.'));
            $main = $row['CustomTable'];
            $id = trim((string)$main['custom_table_id']);
        } while ($id !== '');

        $tables = array($main['id'] => $main);
        $queue = array($main);
        for ($index = 0; $index < count($queue); $index++) {
            $table = $queue[$index];
            $related = $this->CustomTable->find('all', array('recursive' => -1,
                'conditions' => $active + array('CustomTable.custom_table_id' => $table['id']),
                'order' => array('CustomTable.table_version' => 'ASC', 'CustomTable.name' => 'ASC')));
            if (empty($table['custom_table_id']) && !empty($table['qc_document_id'])) {
                $documents = $this->CustomTable->find('all', array('recursive' => 0,
                    'conditions' => $active + array(
                        'QcDocument.parent_document_id' => $table['qc_document_id'],
                        'CustomTable.table_type !=' => 2,
                        'OR' => array('TRIM(CustomTable.custom_table_id)' => '', 'CustomTable.custom_table_id' => null)
                    ),
                    'order' => array('QcDocument.title' => 'ASC', 'CustomTable.name' => 'ASC')));
                $related = array_merge($related, $documents);
            }
            foreach ($related as $row) {
                $child = $row['CustomTable'];
                if (isset($tables[$child['id']])) continue;
                $tables[$child['id']] = $child;
                $queue[] = $child;
            }
        }
        return array('root' => $main, 'tables' => $tables);
    }

    public function unlock_rule_module($id = null){
        if(!$this->request->is('post')) throw new MethodNotAllowedException(__('Use POST to unlock a module.'));
        $this->_require_super_user();
        $module = $this->_rule_module_tables($id);
        $main = $module['root'];
        $password = isset($this->request->data['CustomTable']['password']) ? $this->request->data['CustomTable']['password'] : '';
        if(!is_string($password)) throw new BadRequestException(__('Invalid password.'));
        if($password !== ''){
            $hash = Security::hash($password,'md5',true);
            if(empty($main['password']) || !hash_equals((string)$main['password'],(string)$hash)){
                return $this->_availability_json(false,__('Incorrect parent form password.'),403,array('password_required'=>true));
            }
            $expires = time()+1800;
        }else{
            if(!$this->_has_form_password_access($main['id'])){
                return $this->_availability_json(false,__('Enter the parent form password to unlock this module.'),403,array('password_required'=>true));
            }
            $grant = $this->Session->read('FormPassword.'.$main['id']);
            $expires = $grant['expires']; // A status check must not extend the unlock.
        }
        foreach($module['tables'] as $table){
            $this->Session->write('FormPassword.'.$table['id'],array('password_hash'=>isset($table['password'])?$table['password']:'',
                'expires'=>$expires,'module_id'=>$main['id'],'module_password_hash'=>$main['password']));
        }
        return $this->_availability_json(true,__('Module unlocked for this session.'),200,array(
            'module_id'=>$main['id'],'expires'=>$expires,'rebuild_url'=>Router::url(array('controller'=>'custom_tables','action'=>'rebuild_module',$main['id']))));
    }

    public function update_child_form_settings($id = null){
        if(!$this->request->is('post')) throw new MethodNotAllowedException(__('Use POST to save child form settings.'));
        if($this->Session->read('User.is_mr') != true && !$this->_is_super_user()) throw new ForbiddenException(__('Invalid access.'));
        $customTable = $this->CustomTable->find('first', array('recursive'=>-1, 'conditions'=>array('CustomTable.id'=>$id, 'CustomTable.company_id'=>$this->Session->read('User.company_id'))));
        if(empty($customTable['CustomTable']) || (!$this->_is_super_user() && $customTable['CustomTable']['created_by'] != $this->Session->read('User.id'))){
            throw new ForbiddenException(__('Invalid table access.'));
        }
        $submitted = isset($this->request->data['CustomTable']['child_form_settings']) ? json_decode($this->request->data['CustomTable']['child_form_settings'], true) : null;
        if(!is_array($submitted)) throw new BadRequestException(__('Invalid child form configuration.'));
        App::uses('TabAccessPolicy', 'Lib');
        $table = $customTable['CustomTable'];
        $fields = TabAccessPolicy::decode($table['fields']);
        $allowedVisibilityFields = $this->_tab_visibility_allowed_values($fields, $table);
        $children = $this->CustomTable->find('all', array('recursive'=>-1,
            'fields'=>array('CustomTable.table_name'), 'conditions'=>array('CustomTable.custom_table_id'=>$id)));
        $clean = array();
        foreach($children as $child){
            $name = $child['CustomTable']['table_name'];
            if(isset($submitted[$name]) && is_array($submitted[$name])) $clean[$name] = $this->_clean_availability_setting($submitted[$name], $fields, $allowedVisibilityFields);
        }
        $settings = TabAccessPolicy::decode(isset($table['tab_settings']) ? $table['tab_settings'] : array());
        if(!isset($settings['tabs'])) $settings = array('tabs'=>$settings);
        $settings['child_tables'] = $clean;
        $dataSource = $this->CustomTable->getDataSource();
        if($this->CustomTable->updateAll(array('CustomTable.tab_settings'=>$dataSource->value(json_encode($settings))), array('CustomTable.id'=>$id))){
            if($this->request->is('ajax')) return $this->_availability_json(true,__('Rules saved.'),200,array('settings'=>$settings));
            $this->Session->setFlash(__('Child form settings saved. Rebuild Module to apply the changes.'));
        }else{
            if($this->request->is('ajax')) return $this->_availability_json(false,__('Child form settings could not be saved.'),500);
            $this->Session->setFlash(__('Child form settings could not be saved.'), 'default', array('class'=>'alert alert-danger'));
        }
        $this->redirect(array('action'=>'view', $id, 'timestamp'=>date('ymdhis')));
    }

    public function update_tab_settings($id = null){
        if (!$this->request->is('post')) {
            $this->redirect(array('action' => 'view', $id, 'timestamp' => date('ymdhis')));
        }

        if ($this->Session->read('User.is_mr') != true && !$this->_is_super_user()) {
            $this->Session->setFlash(__('Invalid access.'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('action' => 'view', $id, 'timestamp' => date('ymdhis')));
        }

        $customTable = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'conditions' => array('CustomTable.id' => $id, 'CustomTable.company_id'=>$this->Session->read('User.company_id'))
        ));

        if (!$customTable || (!$this->_is_super_user() && $customTable['CustomTable']['created_by'] != $this->Session->read('User.id'))) {
            $this->Session->setFlash(__('Invalid table access.'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('action' => 'view', $id, 'timestamp' => date('ymdhis')));
        }

        $submittedSettings = isset($this->request->data['CustomTable']['tab_settings']) ? json_decode($this->request->data['CustomTable']['tab_settings'], true) : array();
        if (!is_array($submittedSettings)) {
            $this->Session->setFlash(__('Invalid tab configuration.'), 'default', array('class' => 'alert alert-danger'));
            $this->redirect(array('action' => 'view', $id, 'timestamp' => date('ymdhis')));
        }

        $submittedTabSettings = isset($submittedSettings['tabs']) && is_array($submittedSettings['tabs']) ? $submittedSettings['tabs'] : $submittedSettings;
        $submittedChildDocumentSettings = isset($submittedSettings['child_documents']) && is_array($submittedSettings['child_documents']) ? $submittedSettings['child_documents'] : array();

        $fields = json_decode($customTable['CustomTable']['fields'], true);
        if (!is_array($fields)) $fields = array();

        $allowedTabs = array();
        $allowedVisibilityFields = array();
        foreach ($fields as $field) {
            $tabName = isset($field['tab_name']) ? trim($field['tab_name']) : '';
            if ($tabName !== '' && $tabName !== '-1') $allowedTabs[$tabName] = true;


        }

        $allowedVisibilityFields = $this->_tab_visibility_allowed_values($fields, $customTable['CustomTable']);
        $cleanSettings = array();
        foreach ($submittedTabSettings as $tabName => $setting) {
            if (!isset($allowedTabs[$tabName]) || !is_array($setting)) continue;

            $cleanSettings[$tabName] = $this->_clean_availability_setting($setting, $fields, $allowedVisibilityFields);
        }

        $childDocumentForms = $this->CustomTable->find('all', array(
            'recursive' => 0,
            'fields' => array('CustomTable.id'),
            'conditions' => array('QcDocument.parent_document_id' => $customTable['CustomTable']['qc_document_id'], 'CustomTable.table_type !=' => 2,
                'OR' => array('TRIM(CustomTable.custom_table_id)' => '', 'CustomTable.custom_table_id' => null)),
        ));
        $allowedChildDocuments = array();
        foreach ($childDocumentForms as $childDocumentForm) $allowedChildDocuments[$childDocumentForm['CustomTable']['id']] = true;
        $cleanChildDocumentSettings = array();
        foreach ($submittedChildDocumentSettings as $childDocumentId => $setting) {
            if (!isset($allowedChildDocuments[$childDocumentId]) || !is_array($setting)) continue;
            $cleanChildDocumentSettings[$childDocumentId] = $this->_clean_availability_setting($setting, $fields, $allowedVisibilityFields);
        }

        App::uses('TabAccessPolicy', 'Lib');
        $existingSettings = TabAccessPolicy::decode(isset($customTable['CustomTable']['tab_settings']) ? $customTable['CustomTable']['tab_settings'] : array());

        // updateAll intentionally avoids a stale Cake schema cache after the
        // tab_settings column is introduced on an already-running MAMP site.
        $dataSource = $this->CustomTable->getDataSource();
        if ($this->CustomTable->updateAll(
            array('CustomTable.tab_settings' => $dataSource->value(json_encode(array('tabs' => $cleanSettings, 'child_documents' => $cleanChildDocumentSettings, 'child_tables' => isset($existingSettings['child_tables']) ? $existingSettings['child_tables'] : array())))),
            array('CustomTable.id' => $id)
        )) {
            if($this->request->is('ajax')) return $this->_availability_json(true,__('Rules saved.'),200,array('settings'=>array('tabs'=>$cleanSettings,'child_documents'=>$cleanChildDocumentSettings,'child_tables'=>isset($existingSettings['child_tables'])?$existingSettings['child_tables']:array())));
            $this->Session->setFlash(__('Tab configuration saved.'), 'default', array('class' => 'alert alert-success'));
        } else {
            if($this->request->is('ajax')) return $this->_availability_json(false,__('Tab configuration could not be saved.'),500);
            $this->Session->setFlash(__('Tab configuration could not be saved.'), 'default', array('class' => 'alert alert-danger'));
        }
        $this->redirect(array('action' => 'view', $id, 'timestamp' => date('ymdhis')));
    }


    public function updatedataentry($qc_document_id = null, $custom_table_id = null){
        if ($this->request->is('post')) {
            $qcDocument = $this->CustomTable->QcDocument->find('first',array('conditions'=>array('QcDocument.id'=>$qc_document_id),'recursive'=>-1,));
            if($qcDocument){
                $this->request->data['QcDocument']['add_records'] = 1;
                $qcDocument['QcDocument']['schedule_id'] = $this->request->data['QcDocument']['schedule_id'];
                $qcDocument['QcDocument']['add_records'] = $this->request->data['QcDocument']['add_records'];
                $qcDocument['QcDocument']['data_type'] = $this->request->data['QcDocument']['data_type'];
                $qcDocument['QcDocument']['data_update_type'] = $this->request->data['QcDocument']['data_update_type'];                
                $this->CustomTable->QcDocument->create();
                if($this->CustomTable->QcDocument->save($qcDocument,false)){
                    $this->Session->setFlash(__('Dataentry Details Updated.'));
                }else{
                    $this->Session->setFlash(__('Dataentry Details Updated failed'));
                }                
                $this->redirect(array('action' => 'view', $custom_table_id, date('Ymdhis')));
            }
        }
        $this->Session->setFlash(__('Incorrect access.'));
        $this->redirect(array('action' => 'view', $custom_table_id, date('Ymdhis')));
    }

    public function update_access($custom_table_id = null, $user_id = null){
        $this->autoRender = false;
        $this->response->type('json');
        if($this->Session->read('User.is_mr') == true){
            if ($this->request->is('post')) {
                $customTable = $this->CustomTable->find('first',array(
                    'fields'=>array('CustomTable.id','CustomTable.creators','CustomTable.viewers','CustomTable.editors','CustomTable.approvers','CustomTable.qc_document_id'),
                    'recursive'=>-1,
                    'conditions'=>array('CustomTable.id'=>$this->request->data['custom_table_id'])));

                if($customTable){
                    $userId = $this->request->data['user_id'];
                    $permission = $this->request->data['action'];
                    $enabled = (int)$this->request->data['typ'] === 1;
                    $fieldMap = array(
                        'create' => 'creators',
                        'view' => 'viewers',
                        'edit' => 'editors',
                        'approve' => 'approvers'
                    );
                    if(!isset($fieldMap[$permission])){
                        $this->response->statusCode(400);
                        $this->response->body(json_encode(array('success'=>false, 'message'=>__('Invalid permission.'))));
                        return $this->response;
                    }

                    $access = array();
                    foreach($fieldMap as $field){
                        $users = json_decode($customTable['CustomTable'][$field], true);
                        $access[$field] = is_array($users) ? array_values(array_unique(array_filter($users))) : array();
                    }

                    $field = $fieldMap[$permission];
                    if($enabled){
                        if(!in_array($userId, $access[$field], true)) $access[$field][] = $userId;
                    }else{
                        $access[$field] = $this->_removefromarray($access[$field], $userId);
                    }

                    // Add access includes edit and view. Removing Add revokes both
                    // dependent permissions. Edit always includes View; removing
                    // Edit also removes its View permission when Add is not active.
                    if($permission === 'create' && !$enabled){
                        $access['editors'] = $this->_removefromarray($access['editors'], $userId);
                        $access['viewers'] = $this->_removefromarray($access['viewers'], $userId);
                    }
                    if($permission === 'edit' && !$enabled && !in_array($userId, $access['creators'], true)){
                        $access['viewers'] = $this->_removefromarray($access['viewers'], $userId);
                    }
                    if(in_array($userId, $access['creators'], true)){
                        if(!in_array($userId, $access['editors'], true)) $access['editors'][] = $userId;
                        if(!in_array($userId, $access['viewers'], true)) $access['viewers'][] = $userId;
                    }
                    if(in_array($userId, $access['editors'], true) && !in_array($userId, $access['viewers'], true)){
                        $access['viewers'][] = $userId;
                    }

                    foreach($access as $accessField => $users){
                        $customTable['CustomTable'][$accessField] = json_encode(array_values(array_unique($users)));
                    }

                    $this->CustomTable->create();
                    $saved = $this->CustomTable->save($customTable,false);
                    if(!$saved){
                        $this->response->statusCode(500);
                        $this->response->body(json_encode(array('success'=>false, 'message'=>__('Access could not be updated.'))));
                        return $this->response;
                    }

                    // remove copy_acl_from
                    $this->loadModel('User');
                    $user = $this->User->find('first',array('recursive'=>-1,'conditions'=>array('User.id'=>$this->request->data['user_id'])));
                    if($user){
                        $user['User']['copy_acl_from'] = NULL;
                        $this->User->create();
                        $this->User->save($user,false);
                    }
                    // update qc document permission
                    // if add/ edit/ approver is added then also add VIEW permission to QC Document
                    if($enabled){
                        $this->_update_qc_document_view_permission($customTable['CustomTable']['qc_document_id'],$userId);
                    }

                    $this->response->body(json_encode(array(
                        'success'=>true,
                        'access'=>array(
                            'create'=>in_array($userId, $access['creators'], true),
                            'view'=>in_array($userId, $access['viewers'], true),
                            'edit'=>in_array($userId, $access['editors'], true),
                            'approve'=>in_array($userId, $access['approvers'], true)
                        )
                    )));
                    return $this->response;
                }
            }
        }
        $this->response->statusCode(403);
        $this->response->body(json_encode(array('success'=>false, 'message'=>__('Invalid access.'))));
        return $this->response;
    }

    public function _update_qc_document_view_permission($qc_document_id = null, $user_id = null){
        if($qc_document_id){
            $this->loadModel('QcDocument');
            $qcDocument = $this->QcDocument->find('first',array('recursive'=>-1,'conditions'=>array('QcDocument.id'=>$qc_document_id)));            
            if($qcDocument){
                $users = json_decode($qcDocument['QcDocument']['user_id'],true);
                if(!is_array($users)) $users = array();
                if(in_array($user_id, $users, true)){

                }else{
                    $users[] = $user_id;
                    $qcDocument['QcDocument']['user_id'] = json_encode(array_values(array_unique($users)));
                    $this->QcDocument->create();
                    $this->QcDocument->save($qcDocument,false);
                }
            }
        }
        return true;
    }

    public function _removefromarray($arr = null, $val = null){
        if(is_array($arr)){
            foreach($arr as $key => $v){
                if($v == $val){
                    unset($arr[$key]);
                }
            }
            return $arr;
        }

    }
    

    public function recreate_all_forms($autoupdate = null){
        $this->_require_super_user();
        $allForms = $this->CustomTable->find('list', array('recursive'=>-1, 'fields'=>array('CustomTable.id', 'CustomTable.id')));
        foreach($allForms as $formId){
            if(!$this->_has_form_password_access($formId)){
                throw new ForbiddenException(__('Unlock every affected form with its password before re-creating all forms.'));
            }
        }
        if($autoupdate == 1){
            $this->autoRender = false;
        }
        $controllers = array();
        $aCtrlClasses = App::objects('controller');
        $skip = array('AppController', 'ApprovalsController', 'ApprovalCommentsController', 'CustomTablesController', 'FilesController', 'RecordsController', 'UserSessionsController');
        foreach ($aCtrlClasses as $controller) {
            if (!in_array($controller, $skip)) {
                $controller = str_replace('Controller', '', $controller);
                $name = $this->CustomTable->find('first', array('recursive' => 1, 'conditions' => array('CustomTable.table_name LIKE' => "%" . Inflector::underscore($controller)), 'fields' => array('CustomTable.id', 'CustomTable.name', 'CustomTable.table_version')));
                if ($name) {
                    $controller = Inflector::classify($controller);
                    $linkedTos[$controller] = $name['CustomTable']['name'] . " ver " . $name['CustomTable']['table_version'];
                } else {
                    $linkedTos[$controller] = $controller;
                }
            }
        }
        
        $customTables = array();
        $customTables = $this->CustomTable->find('all',array('recursive'=>-1,
            'conditions'=>array(
                'OR'=>array(
                    'CustomTable.custom_table_id ='=>null,
                    'CustomTable.custom_table_id ='=>'',
                )                
            ),            
        ));
        
        if($customTables){
            foreach($customTables as $customTable){
                $tocreate = array();
                $tocreate['CustomTable']['password'] = $customTable['CustomTable']['password'];
                $tocreate['CustomTable']['name'] = $customTable['CustomTable']['name'];
                $tocreate['CustomTable']['table_name'] = $customTable['CustomTable']['table_name'];
                $tocreate['CustomTable']['table_version'] = $customTable['CustomTable']['table_version'];
                $tocreate['CustomTable']['re-password'] = $customTable['CustomTable']['re-password'];
                $tocreate['CustomTable']['fields'] = $customTable['CustomTable']['fields'];
                $tocreate['CustomTable']['description'] = $customTable['CustomTable']['description'];
                $tocreate['CustomTable']['qc_document_id'] = $customTable['CustomTable']['qc_document_id'];
                $tocreate['CustomTable']['count'] = $customTable['CustomTable']['count'];
                $tocreate['CustomTable']['id'] = $customTable['CustomTable']['id'];
                $tocreate['CustomTable']['custom_table_id'] = $customTable['CustomTable']['custom_table_id'];
                $tocreate['CustomTable']['process_id'] = $customTable['CustomTable']['process_id'];
                $tocreate['CustomTable']['table_type'] = $customTable['CustomTable']['table_type'];
                $tocreate['CustomTable']['pre_fields'] = $customTable['CustomTable']['pre_fields'];
                $tocreate['CustomTable']['has_many'] = $customTable['CustomTable']['has_many'];
                $tocreate['CustomTable']['branchid'] = $customTable['CustomTable']['branchid'];
                $tocreate['CustomTable']['departmentid'] = $customTable['CustomTable']['departmentid'];
                $fields = array();
                $fields = json_decode($customTable['CustomTable']['fields'],true);
                
                foreach($fields as $field){
                    $field['field_label'] = base64_decode($field['field_label']);
                    if($field['data_type'] == 'comments'){                        
                        $field['show_comments'] = base64_decode($field['show_comments']);
                        if($this->_isBase64Encoded($field['show_comments'])){
                            $field['show_comments'] = base64_decode($field['show_comments']);
                        }                        
                    }
                    $tocreate['CustomTableFields'][] = $field;
                }                
                $tocreate['linkedTos'] = json_encode($linkedTos);
                $tocreate['linkedTosWithDisplay'] = json_encode($this->_returnDetaultField($fields));
                $this->recreate($customTable['CustomTable']['id'],true,$tocreate);               
            }
        }
        
        $customTables = array();
        $customTables = $this->CustomTable->find('all',array('recursive'=>-1,
            'conditions'=>array(
                'OR'=>array(
                    'CustomTable.custom_table_id !='=>null,
                    'CustomTable.custom_table_id !='=>'',
                )                
            )
        ));
        
        if($customTables){
            foreach($customTables as $customTable){
                $tocreate = array();
                $fields = array();
                $tocreate['CustomTable']['password'] = $customTable['CustomTable']['password'];
                $tocreate['CustomTable']['name'] = $customTable['CustomTable']['name'];
                $tocreate['CustomTable']['table_name'] = $customTable['CustomTable']['table_name'];
                $tocreate['CustomTable']['table_version'] = $customTable['CustomTable']['table_version'];
                $tocreate['CustomTable']['re-password'] = $customTable['CustomTable']['re-password'];
                $tocreate['CustomTable']['fields'] = $customTable['CustomTable']['fields'];
                $tocreate['CustomTable']['form_layout'] = $customTable['CustomTable']['form_layout'];
                $tocreate['CustomTable']['description'] = $customTable['CustomTable']['description'];
                $tocreate['CustomTable']['qc_document_id'] = $customTable['CustomTable']['qc_document_id'];
                $tocreate['CustomTable']['count'] = $customTable['CustomTable']['count'];
                $tocreate['CustomTable']['id'] = $customTable['CustomTable']['id'];
                $tocreate['CustomTable']['custom_table_id'] = $customTable['CustomTable']['custom_table_id'];
                $tocreate['CustomTable']['process_id'] = $customTable['CustomTable']['process_id'];
                $tocreate['CustomTable']['table_type'] = $customTable['CustomTable']['table_type'];
                $tocreate['CustomTable']['pre_fields'] = $customTable['CustomTable']['pre_fields'];
                $tocreate['CustomTable']['has_many'] = $customTable['CustomTable']['has_many'];
                $tocreate['CustomTable']['branchid'] = $customTable['CustomTable']['branchid'];
                $tocreate['CustomTable']['departmentid'] = $customTable['CustomTable']['departmentid'];
                
                $fields = json_decode($customTable['CustomTable']['fields'],true);
                
                foreach($fields as $field){
                    $field['field_label'] = base64_decode($field['field_label']);
                    if($field['data_type'] == 'comments'){                        
                        $field['show_comments'] = base64_decode($field['show_comments']);
                        if($this->_isBase64Encoded($field['show_comments'])){
                            $field['show_comments'] = base64_decode($field['show_comments']);
                        }                        
                    }
                    $tocreate['CustomTableFields'][] = $field;                                
                }                
                $tocreate['linkedTos'] = json_encode($linkedTos);
                $tocreate['linkedTosWithDisplay'] = json_encode($this->_returnDetaultField($fields));
                // debug($tocreate);
                // debug($customTable);
                $this->recreate_child($customTable['CustomTable']['id'],true,$tocreate);
            }
        }

        // if($autoupdate == 1){
        //     return true;
        // }else{
        //     // exit;
        //     // $this->Session->setFlash(__('Re-created all the forms.'));
        //     // $this->redirect(array('action' => 'index'));
        // }        
    }

    public function custom_table_list($user_id = null){

        $limit = 25;
        $src = array();
        $this->set('hide',false);
        if ($this->request->is('post') || $this->request->is('put')) {
            if(trim($this->data['search'])){
                $src = array('OR'=> array(
                    'CustomTable.name LIKE' => '%'.$this->data['search'].'%',                    
                ));
                $limit = 100;
                $this->set('hide',true);
            }else{
                $limit = 25;
                $src = array();   
            }
        }

        if($user_id){
            $this->loadModel('User');
            $user = $this->User->find('first',array('recursive'=>-1,'conditions'=>array('User.id'=>$user_id)));
            $this->set('user',$user);
        }

        $this->paginate = array(
            'limit'=>$limit,
            'recursive'=>-1,
            'fields'=>array('CustomTable.id','CustomTable.name','CustomTable.creators','CustomTable.editors','CustomTable.viewers','CustomTable.approvers'),
            'conditions'=>$src
        );
        $customTables = $this->paginate();
        $this->set('customTables',$customTables);

    }
}
