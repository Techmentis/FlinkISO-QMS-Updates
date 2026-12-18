<?php
/**
* Application level Controller
*
* This file is application-wide controller file. You can put all
* application-wide controller-related methods here.
*
* PHP 5
*
* CakePHP(tm) : Rapid Development Framework (http://cakephp.org)
* Copyright (c) Cake Software Foundation, Inc. (http://cakefoundation.org)
*
* Licensed under The MIT License
* For full copyright and license information, please see the LICENSE.txt
* Redistributions of files must retain the above copyright notice.
*
* @copyright Copyright (c) Cake Software Foundation, Inc.
* (http://cakefoundation.org)
* @link http://cakephp.org CakePHP(tm) Project
* @package app.Controller
* @since CakePHP(tm) v 0.2.9
* @license http://www.opensource.org/licenses/mit-license.php MIT License
*/
App::uses('Controller', 'Controller');
App::uses('Folder', 'Utility');
App::uses('File', 'Utility');
App::uses('Xml', 'Utility');
App::uses('CakeText', 'Utility');
App::uses('Validation', 'Utility');
App::uses('Security', 'Utility');
App::uses('ConnectionManager', 'Model');
/** PDF generation is handled by ONLYOFFICE; pdftk is retained for final PDF security. **/
/**
* Application Controller
*
* Add your application-wide methods in the class below, your controllers
* will inherit them.
*
* @package app.Controller
* @link http://book.cakephp.org/2.0/en/controllers.html#the-app-controller
*/
App::import('Sanitize');
class AppController  extends Controller {
    public $components = array('RequestHandler', 'Session','Gzip.Gzip');
    public $helpers = array('Js', 'Session', 'Paginator', 'Form' => array('className' => 'TranslationForm'));
    public $user = null;
    public $userids = null;
    public $message_count = null;
    public $notification_count = null;
    public $branchIDYes = false;
    protected $_superUser = null;

    protected function _is_super_user(){
        if($this->_superUser !== null) return $this->_superUser;
        $this->_superUser = false;
        $userId = $this->Session->read('User.id');
        if($userId){
            $this->loadModel('User');
            if($this->User->hasField('is_super_user')){
                $this->_superUser = $this->User->find('count', array(
                    'recursive'=>-1,
                    'conditions'=>array('User.id'=>$userId, 'User.company_id'=>$this->Session->read('User.company_id'),
                        'User.is_super_user'=>1, 'User.publish'=>1, 'User.soft_delete'=>0, 'User.status'=>1)
                )) > 0;
            }
        }
        if($userId) $this->Session->write('User.is_super_user', $this->_superUser);
        return $this->_superUser;
    }

    protected function _require_super_user(){
        if(!$this->_is_super_user()){
            throw new ForbiddenException(__('Only Super Users can create or re-create application forms.'));
        }
    }

    protected function _has_form_password_access($tableId, $recreateSubmit = false){
        if(!$this->_is_super_user() || !$tableId) return false;
        $this->loadModel('CustomTable');
        $table = $this->CustomTable->find('first', array('recursive'=>-1,
            'fields'=>array('CustomTable.id', 'CustomTable.password'),
            'conditions'=>array('CustomTable.id'=>$tableId, 'CustomTable.company_id'=>$this->Session->read('User.company_id'))));
        $grant = $this->Session->read('FormPassword.'.$tableId);
        $validForOpenEditor = $recreateSubmit && !empty($grant['recreate_open']);
        $unexpired = !empty($grant['expires']) && $grant['expires'] > time();
        return !empty($table) && is_array($grant) && ($unexpired || $validForOpenEditor)
            && !empty($grant['password_hash']) && hash_equals((string)$table['CustomTable']['password'], (string)$grant['password_hash']);
    }

    private $submitAuthTables = array();
    private $authenticatedSubmissions = array();

    protected function _submit_auth_table($field, $value) {
        $companyId = $this->Session->read('User.company_id');
        if (!$companyId || !is_string($value) || $value === '') return array();
        if ($field === 'table_name' && !preg_match('/^(tbl|chd)_[a-z0-9_]+$/D', $value)) return array();

        $key = $companyId.':'.$field.':'.$value;
        if (array_key_exists($key, $this->submitAuthTables)) return $this->submitAuthTables[$key];
        $this->loadModel('CustomTable');
        if (!$this->CustomTable->hasField('submit_auth_required')) return array();
        $table = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'fields' => array('CustomTable.id', 'CustomTable.submit_auth_required'),
            'conditions' => array('CustomTable.'.$field => $value, 'CustomTable.company_id' => $companyId,
                'CustomTable.soft_delete' => 0)
        ));
        return $this->submitAuthTables[$key] = $table['CustomTable'] ?? array();
    }

    protected function _submit_auth_children($parentId) {
        if (!$parentId || !$this->Session->read('User.company_id')) return array();
        $this->loadModel('CustomTable');
        if (!$this->CustomTable->hasField('submit_auth_required')) return array();
        $rows = $this->CustomTable->find('all', array(
            'recursive' => -1,
            'fields' => array('CustomTable.id', 'CustomTable.table_name', 'CustomTable.fields'),
            'conditions' => array('CustomTable.custom_table_id' => $parentId,
                'CustomTable.company_id' => $this->Session->read('User.company_id'),
                'CustomTable.soft_delete' => 0, 'CustomTable.submit_auth_required' => 1),
        ));
        $children = array();
        foreach ($rows as $row) {
            $child = $row['CustomTable'];
            if (!preg_match('/^chd_[a-z0-9_]+$/D', $child['table_name'])) continue;
            $fields = array('id');
            foreach ((array)json_decode($child['fields'], true) as $field) {
                if (!empty($field['field_name']) && empty($field['session_value'])) $fields[] = $field['field_name'];
            }
            $children[Inflector::classify($child['table_name'])] = array('id' => $child['id'], 'fields' => $fields);
        }
        return $children;
    }

    protected function _has_submit_auth($table, $purpose) {
        if (empty($table['submit_auth_required'])) return true;
        $scope = $table['id'].':'.$purpose;
        if (!empty($this->authenticatedSubmissions[$scope])) return true;
        $token = $this->request->data['submit_auth_token'] ?? '';
        unset($this->request->data['submit_auth_token']);
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) return false;

        $key = 'FormSubmissionAuth.grants.'.hash('sha256', $token);
        $grant = $this->Session->read($key);
        if (!is_array($grant) || $grant['expires'] < time() || $grant['table_id'] !== $table['id']
            || $grant['purpose'] !== $purpose || $grant['user_id'] !== $this->Session->read('User.id')
            || $grant['company_id'] !== $this->Session->read('User.company_id')) return false;
        $this->Session->delete($key);
        return $this->authenticatedSubmissions[$scope] = true;
    }

    public function _check_login() {
        $this->_is_super_user();
        Configure::write("files", WWW_ROOT . 'files' . DS . $this->Session->read('User.company_id'));
        Configure::write("files_url", Router::url('/', true) . 'files/' . $this->Session->read('User.company_id'));
        Configure::write("path", WWW_ROOT . 'files' . DS . $this->Session->read('User.company_id') . DS . $this->request->controller);
        Configure::write("url", Router::url('/', true) . 'files/' . $this->Session->read('User.company_id') . '/' . $this->request->controller);
        Configure::write("common_path", 'files' . DS . $this->Session->read('User.company_id') . DS . $this->request->controller);
        $ignore = array('install_updates', 'register','activate', 'send_otp', 'generate_invoice', 'renew', 'invoices', 'check_invoice_date', 'login', 'logout', 'forgot_password', 'reset_password', 'save_doc','onlyofficechk','save_template','save_rec_doc','save_custom_docs','save_file','get_password_change_remind','opt_check','json','xml','return_user_list','next_step_status');

        if (empty($this->Session->read('User.id')) && !in_array($this->action, $ignore)) {
            if($this->request->is('ajax'))echo __("Session expired. Please login again.");
            if($this->request->action != 'dashboard') $this->Session->setFlash(__('Login to continue.'));
            $this->redirect(array('controller' => 'users', 'action' => 'login'));
        }else{
            $ignore = array('install_updates', 'register','activate', 'send_otp', 'generate_invoice', 'renew', 'invoices', 'check_invoice_date', 'login', 'logout', 'forgot_password', 'reset_password', 'save_doc','onlyofficechk','save_template','save_rec_doc','save_custom_docs','save_file','get_password_change_remind','opt_check','json','xml','return_user_list','next_step_status');
            if (empty($this->Session->read('User.id')) && !in_array($this->action, $ignore)) {
                try{
                    $this->loadModel('UserSession');
                    $this->UserSession->read(null,$this->Session->read('User.user_session_id'));
                    $this->UserSession->set('end_time',date('Y-m-d H:i:d'));
                    if($this->Session->read('User.id'))$this->UserSession->save();
                    $base = explode('/' , $this->request->base);
                    if($this->Session->read('User.dir_name') != $base[count($base)-1]){
                        $ignore = array('login', 'logout','onlyofficechk','clean_table_names');
                        if(!in_array($this->action,$ignore)){
                            $this->Session->write('User.id', NULL);
                            $this->Session->destroy('User');
                            $this->redirect(array('controller' => 'users', 'action' => 'logout'));
                        }
                    }
                }catch(Exception $e){

                }
            }
        }
        if($this->Session->read('User.user_session_id')){
            $this->loadModel('UserSession');
            $this->UserSession->read(null,$this->Session->read('User.user_session_id'));
            $this->UserSession->set('end_time',date('Y-m-d H:i:s'));
            $this->UserSession->save();
        }
    }

    public function beforeRender() {
        $this->_check_login();
        if($this->Session->read('User')){
            $this->_table_menu();
            $this->_check_lock();
            if($this->action == 'view')$this->_view();
            if($this->action == 'json')$this->_json();
            // $this->_get_approver_list();
            $this->_find_parent();
            if (in_array($this->action, array('add', 'edit', 'view'), true) && isset($this->{$this->modelClass})) {
                $submitAuth = $this->_submit_auth_table('table_name', $this->{$this->modelClass}->useTable);
                if (!empty($submitAuth['id']) && empty($submitAuth['submit_auth_required']) && $this->action !== 'view') {
                    $children = array_intersect_key($this->_submit_auth_children($submitAuth['id']),
                        (array)$this->{$this->modelClass}->hasMany);
                    $submitAuth['child_models'] = array();
                    foreach ($children as $model => $child) $submitAuth['child_models'][$model] = $child['fields'];
                }
                $this->set('recordSubmitAuth', $submitAuth);
            }
            if(in_array($this->action, array('add', 'edit'), true) && !empty($this->modelClass) && isset($this->{$this->modelClass})){
                $tableName = $this->{$this->modelClass}->useTable;
                if(is_string($tableName) && preg_match('/^(tbl|chd)_/', $tableName)){
                    $this->loadModel('CustomTable');
                    $table = $this->CustomTable->find('first', array(
                        'recursive' => -1,
                        'fields' => array('CustomTable.id', 'CustomTable.fields', 'CustomTable.tab_settings',
                            'CustomTable.custom_table_id', 'CustomTable.approval_process_id'),
                        'conditions' => array('CustomTable.table_name' => $tableName,
                            'CustomTable.company_id' => $this->Session->read('User.company_id'))
                    ));
                    if(!empty($table['CustomTable'])){
                        $config = $table['CustomTable'];
                        App::uses('TabAccessPolicy', 'Lib');
                        $settings = TabAccessPolicy::decode($config['tab_settings']);
                        $childRules = isset($settings['child_tables']) && is_array($settings['child_tables'])
                            ? $settings['child_tables'] : array();
                        $record = $this->action === 'edit' && isset($this->request->data[$this->modelClass])
                            ? $this->request->data[$this->modelClass] : array();
                        $actor = $this->_availability_actor($record, $config);
                        $this->set('liveChildTableRules', $childRules);
                        $this->set('availabilityWorkflowStep', $actor['approval_step_id']);
                        $requiredStepId = $this->action === 'add' ? $actor['approval_step_id'] : ($record['approval_step_id'] ?? '');
                        if ($requiredStepId !== '') {
                            $this->set('approvalStepRequiredFields',
                                $this->_approval_step_required_fields($config['fields'], $requiredStepId));
                        }
                        if($this->action === 'add'){
                            $this->set('restrictedAddFields', $this->_restricted_add_fields($config['fields']));
                            if (!empty($this->viewVars['loadLinkedTables']) && !empty($settings['child_documents'])) {
                                $this->_apply_add_child_document_rules($settings['child_documents'], $config['fields'], $actor);
                            }
                        }elseif(strpos((string)$config['fields'], 'approval:respondent') !== false){
                            $this->set('isCurrentApprovalRespondent', $this->_is_current_approval_respondent($this->modelClass, $record));
                        }
                    }
                }
            }
            $ignoreControllerSotList = array('custom_tables','standards','qc_document_categories','branches','departments','designations');
            if(!in_array($this->request->controller, $ignoreControllerSotList)){
                $this->_sort();
            }
        }

        if($this->action == 'json'){
            $callHeaders = getallheaders();

            if(isset($callHeaders)){
                $this->loadModel('User');
                if((isset($callHeaders['user']) && !empty($callHeaders['user'])) && (isset($callHeaders['password']) && !empty($callHeaders['password']))){
                    $this->User->virtualFields = array(
                    'emp_status' => 'select `employment_status` from `employees` where `employees`.`id` LIKE User.employee_id  LIMIT 1'
                    );

                    $user = $this->User->find('count',array(
                    'conditions'=>array(
                    'User.username'=>$callHeaders['user'],
                    'User.password'=>trim(Security::hash($callHeaders['password'], 'md5', true)),
                    'User.status'=>1,
                    'User.is_mr'=>1,
                    'User.emp_status'=>1
                    )
                    ));
                    if($user){

                    }else{
                        $this->response->statusCode(401);
                        $this->response->type('json');
                        $this->set('_serialize', ['error']);
                        $this->set('error', ['message' => __('Unauthorized')]);
                        $this->response->send();
                        exit;
                    }
                }else{
                    $this->response->statusCode(401);
                    $this->response->type('json');
                    $this->set('_serialize', ['error']);
                    $this->set('error', ['message' => __('Unauthorized')]);
                    $this->response->send();
                    exit;
                }
            }else{
                $this->response->statusCode(401);
                $this->response->type('json');
                $this->set('_serialize', ['error']);
                $this->set('error', ['message' => __('Unauthorized')]);
                $this->response->send();
                exit;
            }
        }

        if($this->action == 'xml'){
            $callHeaders = getallheaders();
            if(isset($callHeaders)){
                $this->loadModel('User');
                if((isset($callHeaders['user']) && !empty($callHeaders['user'])) && (isset($callHeaders['password']) && !empty($callHeaders['password']))){
                    $this->User->virtualFields = array(
                    'emp_status' => 'select `employment_status` from `employees` where `employees`.`id` LIKE User.employee_id  LIMIT 1'
                    );

                    $user = $this->User->find('count',array(
                    'conditions'=>array(
                    'User.username'=>$callHeaders['user'],
                    'User.password'=>trim(Security::hash($callHeaders['password'], 'md5', true)),
                    'User.status'=>1,
                    'User.is_mr'=>1,
                    'User.emp_status'=>1
                    )
                    ));
                    if($user){

                    }else{
                        $this->response->statusCode(401);
                        $this->response->type('json');
                        $this->set('_serialize', ['error']);
                        $this->set('error', ['message' => __('Unauthorized')]);
                        $this->response->send();
                        exit;
                    }
                }else{
                    $this->response->statusCode(401);
                    $this->response->type('json');
                    $this->set('_serialize', ['error']);
                    $this->set('error', ['message' => __('Unauthorized')]);
                    $this->response->send();
                    exit;
                }
            }else{
                $this->response->statusCode(401);
                $this->response->type('json');
                $this->set('_serialize', ['error']);
                $this->set('error', ['message' => __('Unauthorized')]);
                $this->response->send();
                exit;
            }
        }
        $skipcontrollers = array('branches','departments','designations','employees','users','standards','clauses','custom_tables','approval_processes');
        if(!in_array($this->request->controller,$skipcontrollers))$this->_fetch_approval_steps();
        if($this->action === 'index' && $this->request->controller !== 'custom_tables'){
            $this->_set_unpublished_toolbar_count();
        }
    }

    protected function _set_unpublished_toolbar_count(){
        $modelName = $this->modelClass;
        if(empty($modelName) || !isset($this->$modelName) || !$this->$modelName->hasField('publish')) return;

        // Reuse the list's permissions, parent scope and search filters. Only
        // replace the publication filter; pagination does not limit the count.
        $settings = $this->paginate;
        if(isset($settings[$modelName])) $settings = $settings[$modelName];
        if(!isset($settings['conditions'])) return;
        $options = array(
            'recursive' => isset($settings['recursive']) ? $settings['recursive'] : $this->$modelName->recursive,
            'conditions' => array(
                $this->_without_publication_conditions($settings['conditions'], $modelName),
                'OR' => array($modelName.'.publish' => 0, $modelName.'.publish IS NULL')
            )
        );
        foreach(array('joins', 'group', 'contain') as $option){
            if(isset($settings[$option])) $options[$option] = $settings[$option];
        }
        $this->set('toolbarUnpublishedCount', (int)$this->$modelName->find('count', $options));
    }

    protected function _without_publication_conditions($conditions, $modelName){
        if(!is_array($conditions)) return $conditions;
        $result = array();
        foreach($conditions as $key => $value){
            $expression = is_int($key) && is_string($value) ? $value : $key;
            if(is_string($expression) && preg_match('/^'.preg_quote($modelName, '/').'\\.publish(?:\\s|$)/i', trim($expression))) continue;
            if(is_array($value)){
                $value = $this->_without_publication_conditions($value, $modelName);
                if(empty($value)) continue;
            }
            $result[$key] = $value;
        }
        return $result;
    }

    public function _find_parent(){
        if($this->action == 'add'){
            $this->loadModel('CustomTable');
            $customTable = $this->CustomTable->find('first',array('fields'=>array('CustomTable.id','CustomTable.custom_table_id','CustomTable.qc_document_id'),'conditions'=>array('CustomTable.id'=>$this->request->params['named']['custom_table_id']),'recursive'=>-1));
            if($customTable['CustomTable']['custom_table_id']){
                $parentCustomTable = $this->CustomTable->find('first',array('fields'=>array('CustomTable.id','CustomTable.custom_table_id','CustomTable.qc_document_id','CustomTable.table_name'),'conditions'=>array('CustomTable.id'=>$customTable['CustomTable']['custom_table_id']),'recursive'=>-1));
            }else{
                $qcDoc = $this->CustomTable->QcDocument->find('first',array('recursive'=>-1, 'fields'=>array('QcDocument.title', 'QcDocument.id','QcDocument.parent_document_id'), 'conditions'=>array( 'QcDocument.id'=>$customTable['CustomTable']['qc_document_id'])));
                if($qcDoc){
                    $parentCustomTable = $this->CustomTable->find('first',array('fields'=>array('CustomTable.id','CustomTable.custom_table_id','CustomTable.qc_document_id','CustomTable.table_name'),'conditions'=>array('CustomTable.qc_document_id'=>$qcDoc['QcDocument']['parent_document_id']),'recursive'=>-1));
                }
            }
            if($parentCustomTable && $this->request->is('ajax') == false){
                $this->Session->setFlash(__('You can not add data directly to this table. Redirecting parent table.'));
                $this->redirect(array('controller' => $parentCustomTable['CustomTable']['table_name'], 'action' => 'index','custom_table_id'=>$parentCustomTable['CustomTable']['id'],'qc_document_id'=>$parentCustomTable['CustomTable']['qc_document_id']));
            }
        }
        if (!in_array($this->action, array('edit', 'view'), true) || !empty($this->viewVars['approvalParentPreview'])) {
            return;
        }

        $model = $this->modelClass;
        $record = $this->action === 'edit' ? ($this->request->data[$model] ?? array())
            : ($this->viewVars[Inflector::variable($model)][$model] ?? array());
        $parentId = $record['parent_id'] ?? null;
        $companyId = $this->Session->read('User.company_id');
        $tableId = $record['custom_table_id'] ?? ($this->request->params['named']['custom_table_id'] ?? null);
        if (!is_string($parentId) || !Validation::uuid($parentId) || !$tableId || !$companyId
            || ($record['company_id'] ?? null) !== $companyId) {
            return;
        }

        $this->loadModel('CustomTable');
        $scope = array('CustomTable.company_id' => $companyId, 'CustomTable.soft_delete' => 0);
        $table = $this->CustomTable->find('first', array('recursive' => -1,
            'fields' => array('CustomTable.id', 'CustomTable.custom_table_id', 'CustomTable.qc_document_id'),
            'conditions' => $scope + array('CustomTable.id' => $tableId, 'CustomTable.table_name' => $this->request->controller)));
        $table = $table['CustomTable'] ?? array();
        if (!$table) {
            return;
        }
        if (!empty($table['custom_table_id']) && $table['custom_table_id'] !== '-1') {
            $parentConditions = array('CustomTable.id' => $table['custom_table_id']);
        } else {
            $document = $this->CustomTable->QcDocument->find('first', array('recursive' => -1,
                'fields' => array('QcDocument.id', 'QcDocument.parent_document_id'),
                'conditions' => array('QcDocument.id' => $table['qc_document_id'],
                    'QcDocument.company_id' => $companyId, 'QcDocument.soft_delete' => 0)));
            $parentDocumentId = $document['QcDocument']['parent_document_id'] ?? '';
            if (!Validation::uuid($parentDocumentId)) {
                return;
            }
            $parentConditions = array('CustomTable.qc_document_id' => $parentDocumentId,
                'CustomTable.table_type !=' => 2,
                'OR' => array('CustomTable.custom_table_id' => '', 'CustomTable.custom_table_id IS NULL'));
        }

        $parents = $this->CustomTable->find('all', array('recursive' => -1,
            'fields' => array('CustomTable.id', 'CustomTable.table_name'),
            'conditions' => $scope + $parentConditions));
        foreach ($parents as $candidate) {
            $parentTable = $candidate['CustomTable'];
            $parentModel = Inflector::classify($parentTable['table_name']);
            $parent = ClassRegistry::init($parentModel);
            if (!$parent || $parent->useTable !== $parentTable['table_name']
                || !$parent->find('count', array('recursive' => -1, 'conditions' => array(
                    $parentModel . '.id' => $parentId, $parentModel . '.company_id' => $companyId,
                    $parentModel . '.custom_table_id' => $parentTable['id'], $parentModel . '.soft_delete' => 0)))) {
                continue;
            }
            $this->set('parent_table_name', $parentTable['table_name']);

            $named = $this->request->params['named'] ?? array();
            $childId = $this->request->params['pass'][0] ?? null;
            if (!empty($named['approval_id']) && is_string($childId) && $childId === ($record['id'] ?? null)) {
                $this->Session->write('ApprovalParentPreview.' . $parentModel . '.' . $parentId, array(
                    'childModel' => $model, 'childId' => $childId, 'childTableId' => $tableId,
                    'parentTableId' => $parentTable['id'], 'approval_id' => $named['approval_id'],
                    'approval_comment_id' => $named['approval_comment_id'] ?? null,
                ));
            }
            break;
        }
    }

    public function dir_size() {
        $folder = new Folder(WWW_ROOT . DS . 'files' . DS . $this->Session->read('User.company_id'));
        $size = ($folder->dirsize() / 1073741824);
        $dbsize = $this->_get_db_size();
        $this->set('dbsize',($dbsize[0][0]['Bytes']/100000000));
        $this->set('appsize', $size);
        $this->render('/Elements/dirsize');
    }

    public function _get_db_size(){
        $this->loadModel('UsageDetail');
        $dataSource = ConnectionManager::getDataSource('default');
        $dbname = $dataSource->config['database'];
        $sql = "
        SELECT
        table_schema AS $dbname,
        ROUND(SUM(data_length + index_length)) AS 'Bytes'
        FROM
        information_schema.tables
        WHERE
        table_schema = '".$dbname."'
        GROUP BY
        table_schema;

        ";
        $dbsize = $this->UsageDetail->query($sql);
        return $dbsize[0][0]['Bytes'];
    }

    /** Apply the authenticated user's saved preference; tolerate pre-migration installs. */
    protected function _applyUserLanguage() {
        $code = 'eng';
        $userId = $this->Session->read('User.id');
        $this->set('languagePreferenceAvailable', false);
        if ($userId) {
            try {
                $this->loadModel('Language');
                if ($this->Language->available()) {
                    $this->set('languagePreferenceAvailable', true);
                    $this->set('availableLanguages', $this->Language->find('all', array('recursive' => -1,
                        'conditions' => array('Language.enabled' => 1), 'order' => array('Language.name' => 'ASC'))));
                    if (!$this->Session->read('Languages.token')) $this->Session->write('Languages.token', bin2hex(openssl_random_pseudo_bytes(32)));
                    $this->set('languageToken', $this->Session->read('Languages.token'));
                    $this->loadModel('User');
                    $user = $this->User->find('first', array('recursive' => -1,
                        'fields' => array('User.language_id'), 'conditions' => array('User.id' => $userId)));
                    if (!empty($user['User']['language_id'])) {
                        $language = $this->Language->find('first', array('recursive' => -1,
                            'conditions' => array('Language.id' => $user['User']['language_id'], 'Language.enabled' => 1)));
                        if (!empty($language['Language']['code']) && preg_match('/^[a-z]{3}$/D', $language['Language']['code'])) {
                            $code = $language['Language']['code'];
                        }
                    }
                }
            } catch (Exception $e) { CakeLog::write('error', 'Language preference: ' . $e->getMessage()); }
        }
        $this->Session->write('Config.language', $code);
        Configure::write('Config.language', $code);
        App::uses('ApplicationL10n', 'Lib');
        // Older deployments may have a stale Cake class map or an incomplete update.
        $localeFile = APP . 'Lib' . DS . 'ApplicationL10n.php';
        if (!class_exists('ApplicationL10n') && is_readable($localeFile)) require_once $localeFile;
        if (class_exists('ApplicationL10n', false)) {
            ApplicationL10n::apply($code);
        } else {
            $this->Session->write('Config.language', 'eng');
            Configure::write('Config.language', 'eng');
            $this->set('languagePreferenceAvailable', false);
            CakeLog::write('error', 'ApplicationL10n is unavailable; using English. Deploy app/Lib/ApplicationL10n.php.');
        }
    }

    public function beforeFilter() {
        if ($this->request->controller === 'users' && $this->action === 'authorize_form_submission'
            && !$this->Session->read('User.id')) return;
        $this->_check_login();
        $this->_applyUserLanguage();
        $this->_guard_readonly_child_delete();
        if ($this->request->controller === 'users'
            && in_array($this->action, array('change_language', 'authorize_form_submission'), true)) return;
        $this->_loadAiConfiguration();
        if($this->Session->read('User')){
            Configure::write("files", WWW_ROOT . 'files' . DS . $this->Session->read('User.company_id'));
            Configure::write("files_url", Router::url('/', true) . 'files/' . $this->Session->read('User.company_id'));
            Configure::write("path", WWW_ROOT . 'files' . DS . $this->Session->read('User.company_id') . DS . $this->request->controller);
            Configure::write("url", Router::url('/', true) . 'files/' . $this->Session->read('User.company_id') . '/' . $this->request->controller);
            Configure::write("common_path", 'files' . DS . $this->Session->read('User.company_id') . DS . $this->request->controller);
            if(
            ($this->request->is('ajax') == true && $this->request->params['named']['allow_access_user'] != $this->Session->read('User.id')) ||
            $this->request->data['Access']['skip_access_check'] == 1 && $this->request->data['Access']['allow_access_user'] == $this->Session->read('User.id')){
                // this will allow user access without checking from access.
                // we need to add locks on child table restricting users to see only their records
                $this->set('allowAccess',array(
                'custom_table_id'=>$this->request->params['named']['custom_table_id'],
                'allow_access_user'=>$this->Session->read('User.id')
                ));
            }else{
                $skip = array('approval_comments','approvals','standards','processes');
                $ignore = array('install_updates', 'register','activate', 'send_otp', 'generate_invoice', 'renew', 'invoices', 'check_invoice_date','login', 'logout', 'forgot_password', 'reset_password', 'save_doc','access_denied','dashboard','dir_size','get_password_change_remind','last_updated_record','assigned_tasks','get_signatures','download_file','get_signature','save_signature','pull_signature_from_user_id','profile','upload','onlyofficechk', 'save_template',  'save_rec_doc','save_custom_docs','save_file', 'change_password','check_password_validation','check_duplicate','clean_table_names','jwtencode','get_directory_tree','updateaccess','opt_check','json','xml','return_user_list','org_chart','next_step_status','ping');
                if(!in_array($this->action,$ignore)){
                    // $this->Session->setFlash(__('Blocked Action: '. $this->request->action), 'default', array('class' => 'alert alert-danger'));
                    $this->_check_access();
                }
            }
            $skip_track_history = array('check_invoice_dateTue','check_duplicate','dir_size','advance_search','assigned_tasks','index','jwtencode','field_fetch','check_document','code_input_main');
            $isTemplatePreviewPoll = $this->request->controller === 'pdf_templates' &&
                $this->action === 'edit' && $this->request->is('get') && !empty($this->request->query['preview_status']);
            if (
            !$isTemplatePreviewPoll &&
            !in_array($this->action, $skip_track_history) &&
            Inflector::Classify($this->name) != 'App' &&
            Inflector::Classify($this->name) != 'CakeError' &&
            $this->request->params['controller'] != 'user_sessions' &&
            $this->request->params['controller'] != 'email_triggers' &&
            $this->request->params['controller'] != 'billing' &&
            $this->request->params['controller'] != 'graph_panels'
            )
            {
                if($this->Session->read('User') && isset($this->request->params) && ($this->request['controller'] != 'file_uploads' && $this->action != 'get_department_employee') && $this->action !='mlfuserlist'){
                    $this->_track_history();
                }
            }
        }
    }

    protected function _loadAiConfiguration() {
        $defaults = (array)Configure::read('AI');
        $defaults['ai_enabled'] = false;
        $companyId = (string)$this->Session->read('User.company_id');
        if ($companyId === '') {
            Configure::write('AI', $defaults);
            return $defaults;
        }
        try {
            $this->loadModel('AiSetting');
            $sources = $this->AiSetting->getDataSource()->listSources();
            if (!in_array($this->AiSetting->useTable, (array)$sources, true)) {
                Configure::write('AI', $defaults);
                return $defaults;
            }
            $setting = $this->AiSetting->find('first', array(
                'recursive' => -1,
                'conditions' => array('AiSetting.company_id' => $companyId)
            ));
            if (empty($setting['AiSetting'])) {
                Configure::write('AI', $defaults);
                return $defaults;
            }
            $row = $setting['AiSetting'];
            $provider = isset($row['ai_provider']) ? trim($row['ai_provider']) : '';
            $api = isset($row['ai_api']) ? trim($row['ai_api']) : '';
            $model = isset($row['ai_model']) ? trim($row['ai_model']) : '';
            $encryptedKey = isset($row['ai_api_key']) ? trim($row['ai_api_key']) : '';
            $apiKey = '';
            if ($encryptedKey !== '') {
                $decryptedKey = $this->_decryptAiSecret($encryptedKey);
                if ($decryptedKey !== false) $apiKey = $decryptedKey;
            }
            $providerReady = $provider === 'flinkiso_subscription'
                ? true
                : ($api !== '' && $model !== '' && !empty($row['ai_vision_model']) &&
                    !empty($row['pdf_to_ppm_path']) && !empty($row['libreoffice_path']) &&
                    ($provider !== 'openai_compatible' || $apiKey !== ''));
            $config = array_merge($defaults, array(
                'ai_enabled' => !empty($row['ai_enabled']) && $providerReady,
                'ai_provider' => $provider,
                'ai_api' => $api,
                'ai_api_key' => $apiKey,
                'ai_model' => $model,
                'ai_vision_model' => isset($row['ai_vision_model']) ? trim($row['ai_vision_model']) : '',
                'ai_timeout' => isset($row['ai_timeout']) ? (int)$row['ai_timeout'] : 360,
                'ai_vision_context' => isset($row['ai_vision_context']) ? (int)$row['ai_vision_context'] : 32768,
                'vision_pdf_max_pages' => isset($row['vision_pdf_max_pages']) ? (int)$row['vision_pdf_max_pages'] : 8,
                'vision_page_pixels' => isset($row['vision_page_pixels']) ? (int)$row['vision_page_pixels'] : 1200,
                'pdf_to_ppm_path' => isset($row['pdf_to_ppm_path']) ? trim($row['pdf_to_ppm_path']) : '/usr/bin/pdftoppm',
                'libreoffice_path' => isset($row['libreoffice_path']) ? trim($row['libreoffice_path']) : '/usr/bin/libreoffice'
            ));
            Configure::write('AI', $config);
            return $config;
        } catch (Exception $exception) {
            Configure::write('AI', $defaults);
            return $defaults;
        }
    }

    /**
     * Encrypt a stored AI provider credential without CakePHP's removed mcrypt
     * dependency. The version prefix permits future format migrations.
     */
    protected function _encryptAiSecret($plainText) {
        if ($plainText === '') return '';
        $cipher = 'aes-256-gcm';
        if (!function_exists('openssl_encrypt') || !in_array($cipher, openssl_get_cipher_methods(), true)) {
            throw new RuntimeException(__('OpenSSL AES-256-GCM is unavailable.'));
        }

        $key = hash('sha256', (string)Configure::read('Security.salt'), true);
        $ivLength = openssl_cipher_iv_length($cipher);
        $iv = random_bytes($ivLength);
        $tag = '';
        $cipherText = openssl_encrypt(
            $plainText,
            $cipher,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            'flinkiso-ai-setting-v1',
            16
        );
        if ($cipherText === false || strlen($tag) !== 16) {
            throw new RuntimeException(__('The AI credential could not be encrypted.'));
        }
        return 'v1:'.base64_encode($iv.$tag.$cipherText);
    }

    protected function _decryptAiSecret($storedValue) {
        if (strpos($storedValue, 'v1:') === 0) {
            $packed = base64_decode(substr($storedValue, 3), true);
            if ($packed === false || !function_exists('openssl_decrypt')) return false;

            $cipher = 'aes-256-gcm';
            $ivLength = openssl_cipher_iv_length($cipher);
            if (strlen($packed) <= $ivLength + 16) return false;
            $iv = substr($packed, 0, $ivLength);
            $tag = substr($packed, $ivLength, 16);
            $cipherText = substr($packed, $ivLength + 16);
            $key = hash('sha256', (string)Configure::read('Security.salt'), true);
            return openssl_decrypt(
                $cipherText,
                $cipher,
                $key,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                'flinkiso-ai-setting-v1'
            );
        }

        // Legacy CakePHP values can only be read on installations that still
        // provide mcrypt. Never call Security::decrypt when its constant is
        // unavailable, which is the PHP 7.2+ failure this migration fixes.
        if (!defined('MCRYPT_RIJNDAEL_128') || !function_exists('mcrypt_decrypt')) return false;
        $decoded = base64_decode($storedValue, true);
        if ($decoded === false) return false;
        return Security::decrypt($decoded, Configure::read('Security.salt'));
    }

    public function back() {
        $this->redirect($this->referer());
    }

    public function _access_redirect($n = null){
        $ignore = array('install_updates', 'register','activate', 'send_otp', 'generate_invoice', 'renew', 'invoices', 'check_invoice_date','login', 'logout', 'forgot_password', 'reset_password', 'save_doc','access_denied','dashboard','dir_size','get_password_change_remind','last_updated_record','assigned_tasks','get_signatures','download_file','get_signature', 'pull_signature_from_user_id', 'save_signature','profile','upload','onlyofficechk', 'save_template',  'save_rec_doc','save_custom_docs','save_file', 'change_password','check_password_validation','clean_table_names','jwtencode','get_directory_tree','updateaccess','opt_check','generate_dcn_number','next_step_status');
        if(!in_array($this->action,$ignore)
        && $this->request->controller != 'qc_documents'
        && $this->request->controller != 'custom_tables'
        && $this->request->controller != 'standards'
        && $this->request->controller != 'clauses'
        ){
            if($this->request->is('ajax') == false){
                if($this->request->controller == 'employees' && $this->action == 'view'){
                }else{
                    // if(!$this->request->params['named']['custom_table_id']){
                        $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
                        $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$this->action,'02',$n));
                    // }

                }
            } else{
                exit;
            }
        }
    }

    protected function _qc_document_json_member_sql($field, $value) {
        if($value === null || $value === '') return '0 = 1';

        $dataSource = ConnectionManager::getDataSource('default');
        $jsonNeedle = $dataSource->value('%"'.$value.'"%', 'string');
        $legacyValue = $dataSource->value($value, 'string');

        // Sharing values are JSON arrays. The equality fallback supports old
        // records that stored a single id before these fields became arrays.
        return "(COALESCE(".$field.", '') LIKE ".$jsonNeedle.' OR '.$field.' = '.$legacyValue.')';
    }

    protected function _qc_document_share_is_configured_sql($field) {
        return "COALESCE(".$field.", '') NOT IN ('', 'null', '[]')";
    }

    protected function _qc_document_access_virtual_field() {
        $userMatch = $this->_qc_document_json_member_sql('QcDocument.user_id', $this->Session->read('User.id'));
        $editorMatch = $this->_qc_document_json_member_sql('QcDocument.editors', $this->Session->read('User.id'));
        $shareDimensions = array(
        'QcDocument.branches' => $this->Session->read('User.branch_id'),
        'QcDocument.designations' => $this->Session->read('User.designation_id'),
        'QcDocument.departments' => $this->Session->read('User.department_id')
        );
        $configuredDimensions = array();
        $strictDimensionMatches = array();
        $anyDimensionMatches = array();
        foreach($shareDimensions as $field => $value){
            $configured = $this->_qc_document_share_is_configured_sql($field);
            $matches = $this->_qc_document_json_member_sql($field, $value);
            $configuredDimensions[] = '('.$configured.')';
            $strictDimensionMatches[] = '((NOT ('.$configured.')) OR '.$matches.')';
            $anyDimensionMatches[] = '(('.$configured.') AND '.$matches.')';
        }

        $directUserAccess = '(('.$userMatch.') OR ('.$editorMatch.'))';
        $strictShareAccess = '(('.implode(' OR ', $configuredDimensions).') AND ('.implode(' AND ', $strictDimensionMatches).'))';
        $anyShareAccess = '('.implode(' OR ', $anyDimensionMatches).')';

        return '
        CASE
        WHEN '.$directUserAccess.' THEN 1
        WHEN COALESCE(QcDocument.and_or_condition, 0) = 1 AND '.$strictShareAccess.' THEN 1
        WHEN COALESCE(QcDocument.and_or_condition, 0) = 0 AND '.$anyShareAccess.' THEN 1
        ELSE 0
        END';
    }

    protected function _custom_table_access_virtual_field() {
        $userId = $this->Session->read('User.id');
        $matches = array();
        foreach(array('creators', 'viewers', 'editors', 'approvers') as $accessField){
            $matches[] = $this->_qc_document_json_member_sql('CustomTable.'.$accessField, $userId);
        }

        return 'CASE WHEN ('.implode(' OR ', $matches).') THEN 1 ELSE 0 END';
    }

    public function _check_access() {
        if($this->request->controller === 'custom_tables' && $this->_is_super_user()) return;
        $this->_customtableacces();
        // if user is not admin
        if($this->Session->read('User.is_mr') == false){
            //check if its add/edit/view/ & custom table
            if(strpos($this->request->controller,"child") === false){
                if(isset($this->request->params['named']['qc_document_id'])){
                    $this->loadModel('QcDocument');
                    $qcDocumentId = $this->request->params['named']['qc_document_id'];
                    $existChek = $this->QcDocument->exists($qcDocumentId);
                    if($existChek){
                        $this->QcDocument->virtualFields = array(
                        'srct' => $this->_qc_document_access_virtual_field()
                        );
                        // $conditions = $this->_check_request();
                        if($this->Session->read('User.is_mr') == false){
                            $accessConditions = array(
                            // 'QcDocument.archived !='=>1,
                            // 'QcDocument.parent_document_id '=>-1,
                            'OR'=>array(
                            'QcDocument.srct >' => 0,
                            'QcDocument.prepared_by LIKE '=>"%".$this->Session->read('User.employee_id')."%",
                            'QcDocument.approved_by LIKE '=>"%".$this->Session->read('User.employee_id')."%",
                            )
                            );
                        }else{
                            $accessConditions = array(
                            'QcDocument.archived !='=>1,
                            'QcDocument.parent_document_id '=>-1,
                            );
                        }

                        $sharing = $this->QcDocument->find('count',array(
                        'conditions'=>array(
                        'QcDocument.id'=>$qcDocumentId,
                        $accessConditions
                        )
                        ));
                        if($sharing == 0){
                            $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
                            $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$this->action));
                        }
                    }
                }else{
                    //check if its qcDocument controller and if yes, check access with param 0
                    if($this->request->controller == 'qc_documents' && isset($this->request->params['pass'][0])){
                        $this->loadModel('QcDocument');
                        $existChek = $this->QcDocument->exists($this->request->params['pass'][0]);

                        if($existChek){
                            $this->QcDocument->virtualFields = array(
                            'srct' => $this->_qc_document_access_virtual_field()
                            );

                            // $conditions = $this->_check_request();
                            if($this->Session->read('User.is_mr') == false){
                                $accessConditions = array(
                                // 'QcDocument.archived !='=>1,
                                // 'QcDocument.parent_document_id '=>-1,
                                'OR'=>array(
                                'QcDocument.srct >' => 0,
                                'QcDocument.prepared_by LIKE '=>"%".$this->Session->read('User.employee_id')."%",
                                'QcDocument.approved_by LIKE '=>"%".$this->Session->read('User.employee_id')."%",
                                )
                                );
                            }else{
                                $accessConditions = array(
                                'QcDocument.archived !='=>1,
                                'QcDocument.parent_document_id '=>-1,
                                );
                            }

                            $sharing = $this->QcDocument->find('count',array(
                            'conditions'=>array(
                            'QcDocument.id'=>$this->request->params['pass'][0],
                            $accessConditions
                            )
                            ));
                            if($sharing == 0){
                                $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
                                $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$this->action));
                            }
                        }
                    }else{
                        $this->loadModel('User');
                        $access = json_decode($access['User']['user_access'],true);
                        $access = $access['user_access'];
                        if(isset($access) && in_array($this->request->controller,array_keys($access))){
                            if($access[$this->request->controller][$this->action] == 1){

                            }else{
                                $this->_access_redirect(2);
                            }
                        }else{
                            // if delete
                            // check if the user is creator // admin // hod
                            // if not access denied error
                            $model = $this->modelClass;
                            if($this->request->data[$model]['prepared_by'] && $this->action == 'delete'){
                                if($this->request->data[$model]['prepared_by'] == $this->Session->read('User.employee_id') || $this->Session->read('User.is_mr') == 1){

                                }else{
                                    $this->_access_redirect(3);
                                }
                            }else{
                                $this->_access_redirect(3);
                            }
                        }
                    }
                }
            }else{

            }
        }else{
            // if MR/ Admin
        }
    }

    public function _customtableacces(){
        if($this->Session->read('User.is_mr') == true || $this->_is_super_user()) return;

        if(isset($this->request->params['named']['custom_table_id']) && $this->request->params['named']['custom_table_id'] != -1){
            $this->loadModel('CustomTable');
            $customTable = $this->CustomTable->find('first',array(
            'recursive'=>-1,
            'fields'=>array(
            'CustomTable.id',
            'CustomTable.users',
            'CustomTable.creators',
            'CustomTable.editors',
            'CustomTable.viewers',
            'CustomTable.approvers',
            ),
            'conditions'=>array('CustomTable.id'=>$this->request->params['named']['custom_table_id'])));

            if($customTable){
                $userId = $this->Session->read('User.id');
                $accessLists = array();
                foreach(array('creators', 'editors', 'viewers', 'approvers') as $accessField){
                    $decoded = json_decode($customTable['CustomTable'][$accessField], true);
                    $accessLists[$accessField] = is_array($decoded) ? $decoded : array();
                }
                switch ($this->request->action) {
                    case 'add':
                    if(!in_array($userId, $accessLists['creators'])){
                        $this->_access_redirect();
                    }
                    break;
                    case 'edit':
                    if(!in_array($userId, $accessLists['editors'])){
                        $this->_access_redirect();
                    }
                    break;
                    case 'index':
                    if(!in_array($userId, $accessLists['viewers'])){
                        $this->_access_redirect();
                    }
                    break;
                    case 'view':
                    if(!in_array($userId, $accessLists['viewers'])){
                        $this->_access_redirect();
                    }
                    break;
                    case 'reports':
                    if(!in_array($userId, $accessLists['viewers'])){
                        $this->_access_redirect();
                    }
                    break;
                }
            }
        }

    }

    public function _index_search_conditions($modelName = null) {
        if (!$modelName) $modelName = $this->modelClass;

        $result = array('active' => false, 'conditions' => array());
        if (!isset($this->request->params['named']) || !is_array($this->request->params['named'])) {
            return $result;
        }

        $model = $modelName ? ($this->{$modelName} ?? null) : null;
        $schema = $model ? $model->schema() : null;
        if (!is_array($schema) || !$schema) {
            return $result;
        }

        $namedParams = $this->request->params['named'];
        $modelFields = array_keys($schema);
        $searchFields = array('name','title','document_number','clause','sub-clause','employee_number');
        $displayField = $model->displayField;
        if ($displayField && !in_array($displayField, $searchFields)) $searchFields[] = $displayField;

        $searchConditions = array();
        $filterConditions = array();
        $hasSearch = array_key_exists('search', $namedParams);
        if ($hasSearch && trim($namedParams['search']) !== '') {
            $search = strtolower(str_replace(' ', '', trim($namedParams['search'])));
            foreach ($searchFields as $field) {
                if (in_array($field, $modelFields)) {
                    $searchConditions[] = array(
                        'LOWER(REPLACE('.$modelName.'.'.$field.', " ", "")) LIKE' => '%'.$search.'%'
                    );
                }
            }
        }

        // These IDs carry form/navigation context, not user-selected row filters.
        // Regenerated forms can have a new custom_table_id while their records
        // retain the original ID.
        $ignoredParams = array('search','strict','published','sort','page','direction','limit','timestamp','qc_document_id','custom_table_id','process_id','soft_delete');
        if ($this->request->controller == 'custom_tables') {
            $ignoredParams[] = 'table_type';
        }
        foreach ($namedParams as $field => $value) {
            if (!in_array($field, $ignoredParams) && in_array($field, $modelFields) && $value !== '' && $value != -1) {
                $filterConditions[] = array($modelName.'.'.$field => $value);
            }
        }

        $result['active'] = $hasSearch || !empty($filterConditions);
        if (isset($namedParams['strict']) && $namedParams['strict'] == 1) {
            $orConditions = array_merge($searchConditions, $filterConditions);
            if (!empty($orConditions)) $result['conditions'][] = array('OR' => $orConditions);
        } else {
            if (!empty($searchConditions)) $result['conditions'][] = array('OR' => $searchConditions);
            $result['conditions'] = array_merge($result['conditions'], $filterConditions);
        }

        return $result;
    }

    public function _check_request() {
        $onlyBranch = null;
        $onlyOwn = null;
        $con1 = null;
        $con2 = null;
        $modelName = $this->modelClass;
        $deptCon = array();
        $pubCon = array();

        // check if user/employee is involved departmentwise
        // and if the user is HoD

        // ***************** NOTE STARTS **************//
        // There could be multiple department fields //
        // ***************** NOTE ENDS **************//


        if($_SESSION['User']['hod'] == 1 && $this->Session->read('User.is_mr' == 0)){
            foreach($this->$modelName->belongsTo as $key => $belongs){
                if($belongs['className'] == 'Department'){
                    $department_field = $belongs['foreignKey'];
                    $department_field_class = $key;
                }
            }
            if($department_field){
                $schema = $this->$modelName->schema();
                // for json run condition 1
                if($schema[$department_field]['type'] == 'text'){
                    $deptCon = array('or'=> array($modelName .'.'.$department_field.' LIKE ' => '%'. $this->Session->read('User.department_id').'%'));
                }else{
                    $deptCon = array('or'=> array($modelName .'.'.$department_field => $this->Session->read('User.department_id')));
                }
            }else{
                $deptCon = false;
            }
        }
        if($this->Session->read('User.is_mr') == 0 && $this->request->controller != 'qc_documents' && $this->request->controller != 'custom_tables' && $this->request->controller != 'standards'){ $onlyBranch = array('or'=>array($deptCon,$modelName.'.branchid'=>json_decode($this->Session->read('User.assigned_branches'),false)));
        }else{
            if($deptCon)$onlyBranch = $deptCon;
        }
        // Custom-table definitions have their own creator/viewer/editor/approver
        // permissions. Applying record ownership here makes a shared form vanish
        // from the forms index unless the viewer also created or modified it.
        if($this->Session->read('User.is_view_all') == 0 && $this->request->controller != 'custom_tables'){
            $onlyOwn = array(
            'OR'=>array(
            $modelName.'.prepared_by'=>$this->Session->read('User.employee_id'),
            $modelName.'.approved_by'=>$this->Session->read('User.employee_id'),
            $modelName.'.created_by'=>$this->Session->read('User.id'),
            $modelName.'.modified_by'=>$this->Session->read('User.id'),
            $deptCon,
            )
            );
        }
                $namedParams = $this->request->params['named'];
        $pubCon = array($modelName.'.publish' => 1);
        if (isset($namedParams['published']) && (string)$namedParams['published'] === '0') {
            $pubCon = array('OR' => array(
                $modelName.'.publish' => 0,
                $modelName.'.publish IS NULL'
            ));
        } elseif (isset($namedParams['published']) && $namedParams['published'] === '') {
            $pubCon = null;
        }

        // Keep publication and deletion constraints independent of search and
        // pagination parameters. An explicit trash view replaces the default.
        $softDelete = isset($namedParams['soft_delete']) && (string)$namedParams['soft_delete'] === '1' ? 1 : 0;
        $conditions = array($onlyBranch, $onlyOwn, $pubCon, array($modelName.'.soft_delete' => $softDelete));
        $indexSearch = $this->_index_search_conditions($modelName);
        $conditions = array_merge($conditions, $indexSearch['conditions']);
        return array_filter($conditions);

    }
    public function _get_count() {
    }

    public function _track_history($track = null) {
        $this->loadModel('History');
        $this->History->recursive = - 1;
        $this->History->create();
        $history = array();
        $model_name = Inflector::Classify($this->name);
        $history['History']['model_name'] = $model_name;
        $history['History']['controller_name'] = $this->request->params['controller'];
        $history['History']['action'] = $this->request->action;
        $history['History']['record_id'] = isset($this->request->params['pass'][0])? $this->request->params['pass'][0]: NULL;
        $history['History']['get_values'] = json_encode($this->request->params);
        if(isset($this->request->data['History'])){
            $history['History']['pre_post_values'] = $this->request->data['History']['pre_post_values'];
        }
        $history['History']['post_values'] = json_encode(array(
        $this->request->data
        ));
        $history['History']['branch_id'] = $this->Session->read('User.branch_id');
        $history['History']['department_id'] = $this->Session->read('User.department_id');
        $history['History']['branchid'] = $this->Session->read('User.branch_id');
        $history['History']['departmentid'] = $this->Session->read('User.department_id');
        $history['History']['publish'] = 1;
        $history['History']['soft_delete'] = 0;
        $history['History']['created_by'] = $this->Session->read('User.id');
        $history['History']['user_session_id'] = $this->Session->read('User.user_session_id');
        try{
            $this->History->save($history,false);
        }catch(Exception $e){

        }
        try{
            $this->History->save($history,false);
        }catch(Exception $e){
            //update usersession .. end time
            $this->History->UserSession->read(null,$this->Session->read('User.user_session_id'));
            $data['UserSession']['end_time'] = date('Y-m-d H:i:s');
            if($this->Session->read('User.id'))$this->History->UserSession->save($data['UserSession'], false);
        }
    }

    public function _show_approvals() {
        $approvar['show_panel'] = true;
        return $approvar;
    }

    protected function _approval_people(array $messages, array $extraIds = array()) {
        $ids = array_values(array_unique(array_filter(array_merge(
            array_column($messages, 'from'), array_column($messages, 'user_id'), $extraIds
        ), 'is_string')));
        $ids = array_values(array_filter($ids));
        $companyId = $this->Session->read('User.company_id');
        if (!$ids || !$companyId) return array();

        $this->loadModel('User');
        $this->loadModel('Employee');
        $users = $this->User->find('all', array(
            'recursive' => -1,
            'fields' => array('User.id', 'User.name', 'User.employee_id'),
            'conditions' => array('User.id' => $ids, 'User.company_id' => $companyId),
        ));
        $employeeIds = array_values(array_unique(array_filter(array_merge(
            $ids, array_column(array_column($users, 'User'), 'employee_id')
        ))));
        $employees = $this->Employee->find('all', array(
            'recursive' => -1,
            'fields' => array('Employee.id', 'Employee.name', 'Designation.name'),
            'conditions' => array('Employee.id' => $employeeIds, 'Employee.company_id' => $companyId),
            'joins' => array(array(
                'table' => $this->Employee->Designation->useTable,
                'alias' => 'Designation',
                'type' => 'LEFT',
                'conditions' => array('Designation.id = Employee.designation_id'),
            )),
        ));

        $people = array();
        foreach ($employees as $employee) {
            $person = $employee['Employee'];
            $people[$person['id']] = array(
                'name' => $person['name'],
                'designation' => $employee['Designation']['name'] ?? '',
            );
        }
        foreach ($users as $entry) {
            $user = $entry['User'];
            $people[$user['id']] = array(
                'name' => $user['name'],
                'designation' => $people[$user['employee_id']]['designation'] ?? '',
            );
        }
        return $people;
    }

    public function get_approvals() {
        if ($this->action == 'view' || $this->action == 'edit' || $this->action == 'recreate') {
            // $this->autoRender = false;
            $model = $this->modelClass;
            $record = $this->request->params['pass'][0];
            $this->loadModel('Approval');
            $adminCon = array();
            if($this->Session->read('User.is_mr') == false){
                $adminCon = array(
                'OR'=>array(
                'Approval.from'=>array($this->Session->read('User.id'),$this->Session->read('User.employee_id')),
                'Approval.user_id'=>array($this->Session->read('User.id'),$this->Session->read('User.employee_id'))
                )
                );
            }else{
                $adminCon = array();
            }

            $approvals = $this->Approval->find('all', array(
            'order'=>array('Approval.modified'=>'DESC', 'Approval.status'=>'DESC'),
            'conditions' => array('Approval.model_name' => $model, 'Approval.record' => $record)));
            if ($approvals) {
                $preparedBy = $this->request->data['PreparedBy']['id']
                    ?? $this->request->data[$model]['prepared_by'] ?? '';
                $this->set('approvalPeople', $this->_approval_people(array_column($approvals, 'Approval'), array($preparedBy)));
            }
            return $approvals;
        }
    }

    public function get_approval($id = null, $creator = null) {
        $this->loadModel('Approval');
        $approval = $this->Approval->find('first', array('conditions' => array('Approval.id' => $id)));
        $this->set('approval', $approval);
    }

    public function _get_approver_list($creator = null) {

    }

    public function _save_approvals($record_id = null) {
        $table = $this->_submit_auth_table('table_name', $this->{$this->modelClass}->useTable ?? null);
        if (!$this->_has_submit_auth($table, 'record')) {
            throw new ForbiddenException(__('Confirm your password before submitting this form.'));
        }
        $this->loadModel('Approval');
        // get approval cycle
        $model = $this->modelClass;
        if(!$record_id)$record_id = $this->request->data['Approval'][$model]['id'];
        $this->request->data['Approval'][$model]['record'] = $record_id;
        // generate some record details as well to add to approval for reference
        $model = $this->modelClass;
        $rec = $this->$model->find('first', array('recursive' => - 1, 'conditions' => array($model . '.id' => $this->request->data['Approval'][$model]['id']), 'fields' => array($model . '.id', $model . '.' . $this->$model->displayField)));
        $title = $rec[$model][$this->$model->displayField] . ' from ' . Inflector::humanize($this->request->controller) . ' section.';
        $cycle = $this->Approval->find('first', array('fields' => array('Approval.id', 'Approval.approval_cycle'), 'group' => array('Approval.approval_cycle'), 'order' => array('Approval.approval_cycle' => 'DESC'), 'conditions' => array('Approval.model_name' => $this->request->data[$this->modelClass]['model_name'], 'Approval.record' => $this->request->data[$this->modelClass]['id'])));

        if ($cycle) $cycle_count = count($cycle) + 1;
        else $cycle_count = 1;

        if ($this->request->data['Approval'][$model]['user_id']) {
            $approvalusers = $this->request->data['Approval'][$model]['user_id'];
        }

        if ($this->request->data['Approval'][$model]['user_id']) {
            $approvalusers = $this->request->data['Approval'][$model]['user_id'];
            foreach ($approvalusers as $approvaluser) {
                if ($approvaluser != - 1) {
                    $approvaldata['Approval']['title'] = $title;
                    $approvaldata['Approval']['controller_name'] = $this->request->controller;
                    $approvaldata['Approval']['model_name'] = $this->modelClass;
                    $approvaldata['Approval']['record'] = $record_id;
                    $approvaldata['Approval']['from'] = $this->request->data['Approval'][$model]['from'];
                    $approvaldata['Approval']['user_id'] = $approvaluser;
                    $approvaldata['Approval']['approval_status'] = 0;
                    $approvaldata['Approval']['approval_mode'] = $this->request->data['Approval'][$model]['approval_mode'];
                    $approvaldata['Approval']['approval_type'] = $this->request->data['Approval'][$model]['approval_type'];
                    $approvaldata['Approval']['comments'] = $this->request->data['Approval'][$model]['comments'];
                    $approvaldata['Approval']['approval_mode'] = $this->request->data['Approval'][$model]['approval_mode'];
                    $approvaldata['Approval']['approval_step_id'] = $this->request->data['Approval'][$model]['approval_step_id'];
                    $approvaldata['Approval']['approval_cycle'] = $cycle_count;

                    $this->Approval->create();
                    if($this->Approval->save($approvaldata,false)){
                        $this->Session->setFlash(__('Approval created.'));
                    }else{
                        $this->Session->setFlash(__('Approval could not be sent.'));
                    }
                    $this->_sent_approval_email(
                    $approvaldata['Approval']['user_id'],
                    0,
                    $approvaldata['Approval']['comments'],
                    $approvaldata['Approval']['model_name']
                    );
                    // lock record
                    $model = $approvaldata['Approval']['model_name'];
                    $this->loadModel($model);
                    $rec = $this->$model->find('first', array('conditions' => array($model . '.id' => $this->request->data['Approval'][$model]['record']), 'recursive' => - 1));
                    if ($rec) {
                        $rec[$model]['record_status'] = 1;
                        $rec[$model]['publish'] = 0;
                        // $rec[$this->modelClass]['record_status'] = 1;
                        $this->$model->create();
                        $this->$model->save($rec);
                    }
                }
            }
        }
    }

    public function _sent_approval_email($to = null,$message = null,$response = null,$model = null){
        $this->loadModel('User');
        $user = $this->User->find('first',array('conditions'=>array('OR'=>array('User.id'=>$to,'User.employee_id'=>$to))));
        if($user){
            if ($user['Employee']['office_email'] != '') {
                $email = $user['Employee']['office_email'];
            } else if ($user['Employee']['personal_email'] != '') {
                $email = $user['Employee']['personal_email'];
            }
        }
        if($message == 1)$subject = 'FlinkISO: Record Approved by '. $this->Session->read('User.name');
        else $subject = 'FlinkISO: Approval from '. $this->Session->read('User.name');
        if ($email) {
            try {
                App::uses('CakeEmail', 'Network/Email');
                $email = $email;
                $EmailConfig = new CakeEmail("fast");
                $EmailConfig->to($email);
                $EmailConfig->subject($subject);
                $EmailConfig->template('approvalRequest');
                $EmailConfig->viewVars(array(
                'message' => $message,
                'url' => $login_url,
                'response' => $response,
                'by' => $this->Session->read('User.name'),
                'mode' => Inflector::humanize($model),
                'to_name'=>$user['Employee']['name']
                ));
                $EmailConfig->emailFormat('html');
                $EmailConfig->send();
            }
            catch (Exception $e) {
                $this->Session->setFlash(__('The user has been saved but fail to send email. Please check smtp details.', true), 'smtp');
            }
        }
    }

    public function _get_approval_comnments($approval_id = null) {
        // shift this
        $this->loadModel('ApprovalComment');
        $approvalComments = $this->ApprovalComment->find('all', array('order' => array('ApprovalComment.sr_no' => 'DESC'), 'conditions' => array('ApprovalComment.approval_id' => $approval_id)));
        $this->set('approvalComments', $approvalComments);
    }

    public function _save_approval_comments() {
        if ($this->request->data['ApprovalComment']['user_id'] != - 1 && $this->request->data['ApprovalComment']['status'] != 1) {
            $approvaldata['ApprovalComment']['approval_id'] = $this->request->data['ApprovalComment']['approval_id'];
            $approvaldata['ApprovalComment']['controller_name'] = $this->request->data['ApprovalComment']['controller_name'];
            $approvaldata['ApprovalComment']['model_name'] = $this->request->data['ApprovalComment']['model_name'];
            $approvaldata['ApprovalComment']['record'] = $this->request->data['ApprovalComment']['record'];
            $approvaldata['ApprovalComment']['from'] = $this->request->data['ApprovalComment']['from'];
            $approvaldata['ApprovalComment']['user_id'] = $this->request->data['ApprovalComment']['user_id'];
            $approvaldata['ApprovalComment']['approval_status'] = 0;
            $approvaldata['ApprovalComment']['approval_mode'] = $this->request->data['ApprovalComment']['approval_mode'];
            $approvaldata['ApprovalComment']['approval_type'] = $this->request->data['ApprovalComment']['approval_type'];
            $approvaldata['ApprovalComment']['comments'] = $this->request->data['ApprovalComment']['comments'];
            $approvaldata['ApprovalComment']['approval_mode'] = $this->request->data['ApprovalComment']['approval_mode'];
            $approvaldata['ApprovalComment']['approval_cycle'] = $cycle_count;
            $approvaldata['ApprovalComment']['response_status'] = 0;
            $this->loadModel('ApprovalComment');
            $this->ApprovalComment->create();
            $this->ApprovalComment->save($approvaldata,false);
            if ($this->request->data['ApprovalComment']['status'] == 1) {
                // update approval record
                $app = $this->ApprovalComment->Approval->find('first', array('recursive' => - 1, 'conditions' => array('Approval.id' => $this->request->data['ApprovalComment']['approval_id'])));
                $app['Approval']['status'] = 1;
                $this->ApprovalComment->Approval->create();
                $this->ApprovalComment->Approval->save($app,false);
            }
            if ($this->request->data['ApprovalComment']['status'] == 2) {
                // update approval record
                $app = $this->ApprovalComment->Approval->find('first', array('recursive' => - 1, 'conditions' => array('Approval.id' => $this->request->data['ApprovalComment']['approval_id'])));
                $app['Approval']['status'] = 1;
                $this->ApprovalComment->Approval->create();
                $this->ApprovalComment->Approval->save($app,false);
            }
            if (1 < 0) {
                // lock record
                $model = $approvaldata['Approval']['model_name'];
                $this->loadModel($model);
                $rec = $this->$model->find('first', array('conditions' => array($model . '.id' => $this->request->data['ApprovalComment']['record']), 'recursive' => - 1));
                $rec[$model]['record_status'] = 1;
                $this->$model->create();
                $this->$model->save($rec,false);
            }

        } else if ($this->request->data['ApprovalComment']['user_id'] == - 1 && $this->request->data['ApprovalComment']['stauts'] == 1) {
            // this means record is approved
            $approvaldata['ApprovalComment']['approval_id'] = $this->request->data['ApprovalComment']['approval_id'];
            $approvaldata['ApprovalComment']['controller_name'] = $this->request->data['ApprovalComment']['controller_name'];
            $approvaldata['ApprovalComment']['model_name'] = $this->request->data['ApprovalComment']['model_name'];
            $approvaldata['ApprovalComment']['record'] = $this->request->data['ApprovalComment']['record'];
            $approvaldata['ApprovalComment']['from'] = $this->request->data['ApprovalComment']['from'];
            if ($this->request->data['ApprovalComment']['stauts'] == 1) {
                $approvaldata['ApprovalComment']['user_id'] = 'Approved';
                $approvaldata['ApprovalComment']['approval_status'] = $this->request->data['ApprovalComment']['stauts'];
            } else if ($this->request->data['ApprovalComment']['stauts'] == 2) {
                $approvaldata['ApprovalComment']['user_id'] = 'Not Approved';
                $approvaldata['ApprovalComment']['approval_status'] = $this->request->data['ApprovalComment']['stauts'];
            }
            $approvaldata['ApprovalComment']['approval_mode'] = $this->request->data['ApprovalComment']['approval_mode'];
            $approvaldata['ApprovalComment']['approval_type'] = $this->request->data['ApprovalComment']['approval_type'];
            $approvaldata['ApprovalComment']['comments'] = $this->request->data['ApprovalComment']['comments'];
            $approvaldata['ApprovalComment']['approval_mode'] = $this->request->data['ApprovalComment']['approval_mode'];
            $approvaldata['ApprovalComment']['approval_cycle'] = $cycle_count;
            $this->loadModel('ApprovalComment');
            $this->ApprovalComment->create();
            if ($this->ApprovalComment->save($approvaldata, false)) {
                // first updated approval record
                $appRec = $this->ApprovalComment->Approval->find('first', array('recursive' => - 1, 'conditions' => array('Approval.id' => $this->request->data['ApprovalComment']['approval_id']),));
                $appRec['Approval']['status'] = 1;
                $appRec['Approval']['approved_date_time'] = $appRec['Approval']['modified'] = date('Y-m-d H:i:s');
                $this->ApprovalComment->Approval->create();
                // later add
                if ($this->ApprovalComment->Approval->save($appRec, false)) {
                } else {
                    echo __("failed");
                    exit;
                }
                // if approved
                // check if all other approvals are approved or pending
                // if all other approvals are approved, mark record as PUBLISHED
                // else no nothing
                // check if all approved
                $this->ApprovalComment->Approval->virtualFields = array('all' => 'select count(*) from approvals where approvals.record LIKE "' . $this->request->data['ApprovalComment']['record'] . '" AND approvals.controller_name LIKE "' . $this->request->data['ApprovalComment']['controller_name'] . '"', 'approved' => 'select count(*) from approvals where approvals.record LIKE "' . $this->request->data['ApprovalComment']['record'] . '" AND approvals.controller_name LIKE "' . $this->request->data['ApprovalComment']['controller_name'] . '" AND approvals.status = 1',);
                $allApprovals = $this->ApprovalComment->Approval->find('first', array('recursive' => - 1, 'fields' => array('Approval.id', 'Approval.controller_name', 'Approval.record', 'Approval.status', 'Approval.all', 'Approval.approved',), 'conditions' => array('Approval.controller_name' => $this->request->data['ApprovalComment']['controller_name'], 'Approval.record' => $this->request->data['ApprovalComment']['record'],)));
                if ($allApprovals['Approval']['all'] == $allApprovals['Approval']['approved']) {
                    // this means record is approved by all
                    // publish the record
                    $model = $approvaldata['ApprovalComment']['model_name'];
                    $this->loadModel($model);
                    $rec = $this->$model->find('first', array('conditions' => array($model . '.id' => $this->request->data['ApprovalComment']['record']), 'recursive' => - 1));
                    $rec[$model]['publish'] = 1;
                    $rec[$model]['approval_step_id'] = null;
                    // $rec[$this->modelClass]['record_status'] = 1;
                    $this->$model->create();
                    $this->$model->save($rec,false);
                } else {
                }
            }
        }
    }

    public function _show_evidence() {
    }

    public function _get_branch_list() {
        $this->loadModel('Branch');
        $PublishedBranchList = $this->Branch->find('list', array('conditions' => array('Branch.soft_delete' => 0, 'Branch.publish' => 1), 'recursive' => - 1));
        $this->set(compact('PublishedBranchList'));
        return ($PublishedBranchList);
    }

    public function _get_department_list() {
        $this->loadModel('Department');
        $PublishedDepartmentList = $this->Department->find('list', array('conditions' => array('Department.soft_delete' => 0, 'Department.publish' => 1), 'recursive' => - 1));
        $this->set(compact('PublishedDepartmentList'));
        return ($PublishedDepartmentList);
    }

    public function _get_employee_list() {
        $this->loadModel('Employee');
        $PublishedEmployeeList = $this->Employee->find('list', array(
        'conditions' => array('Employee.soft_delete' => 0, 'Employee.publish' => 1), 'recursive' => - 1));
        $this->set(compact('PublishedEmployeeList'));
        return ($PublishedEmployeeList);
    }

    public function _get_designation_list() {
        $this->loadModel('Designation');
        $PublishedDesignationList = $this->Designation->find('list', array('conditions' => array('Designation.publish' => 1, 'Designation.soft_delete' => 0), 'recursive' => - 1));
        $this->set(compact('PublishedDesignationList'));
        return ($PublishedDesignationList);
    }

    public function _get_usernames() {
        $this->loadModel('User');
        $users = $this->User->find('all', array('conditions' => array('User.soft_delete' => 0, 'User.publish' => 1), 'fields' => array('User.id', 'User.name', 'User.username')));
        foreach ($users as $user) {
            $employeeUserNames[$user['User']['id']] = $user['User']['name'] . " (" . $user['User']['username'] . ")";
        }
        return ($employeeUserNames);
    }

    public function _get_user_list() {
        $this->loadModel('User');
        $users = $this->User->find('list', array('conditions' => array('User.soft_delete' => 0, 'User.publish' => 1)));
        $this->set('PublishedUserList', $users);
        return ($users);
    }

    public function _qc_document_header($id = null) {
        if(!$this->viewVars['document']){
            $this->loadModel('QcDocument');
            $document = $this->QcDocument->find('first', array(
            'recursive'=>0,
            'fields'=>array(
            'QcDocument.id',
            'QcDocument.name',
            'QcDocument.title',
            'QcDocument.file_key',
            'QcDocument.version',
            'QcDocument.file_status',
            'QcDocument.file_type',
            'QcDocument.schedule_id',
            'QcDocument.data_type',
            'QcDocument.data_update_type',
            'QcDocument.add_records',
            'QcDocument.qc_document_category_id',
            'QcDocument.clause_id',
            'QcDocument.standard_id',
            'QcDocument.document_number',
            'QcDocument.issue_number',
            'QcDocument.date_of_issue',
            'QcDocument.date_of_next_issue',
            'QcDocument.effective_from_date',
            'QcDocument.revision_number',
            'QcDocument.update_version',
            'QcDocument.revision_date',
            'QcDocument.document_type',
            'QcDocument.document_status',
            'QcDocument.issued_by',
            'QcDocument.issuing_authority_id',
            'QcDocument.archived',
            'QcDocument.parent_document_id',
            'QcDocument.parent_id',
            'QcDocument.branches',
            'QcDocument.departments',
            'QcDocument.designations',
            'QcDocument.user_id',
            'QcDocument.editors',
            'QcDocument.publish',
            'QcDocument.prepared_by',
            'QcDocument.approved_by',
            'PreparedBy.id',
            'PreparedBy.name',
            'ApprovedBy.id',
            'ApprovedBy.name',
            'IssuedBy.id',
            'IssuedBy.name',
            ),
            'conditions' => array('QcDocument.id' => $id)));
            $this->set('document', $document);
        }else{
            $document = $this->viewVars['document'];
        }
        return $document;
    }

    public function _process_header($id = null){
        $this->loadModel('Process');
        $process = $this->Process->find('first',array('conditions'=>array('Process.id'=>$id),'recursive'=>-1,'fields'=>array(
        'Process.id',
        'Process.name',
        'Process.file_name',
        'Process.file_type',
        'Process.file_key',
        'Process.version_keys',
        'Process.custom_table_id',
        'Process.standards',
        'Process.clauses',
        )));
        $this->set('process', $process);
        $standards = $this->Process->Standard->find('list',array('conditions'=>array('Standard.publish'=>1)));
        $this->set('standards', $standards);
        $clauses = $this->Process->Standard->Clause->find('list',array('conditions'=>array('Clause.publish'=>1)));
        $this->set('clauses', $clauses);
        $this->_get_department_list();
        $this->_get_branch_list();
        return $process;
    }

    public function _generate_onlyoffice_key($record_id = null) {
        $filekey = $record_id;
        $stat = date('ymdhis');
        $filekey = $filekey . $stat;
        if (strlen($filekey) > 20) $filekey = crc32($filekey);
        $filekey = preg_replace("[^0-9-.a-zA-Z_=]", "_", $filekey);
        $filekey = substr($filekey, 0, min(array(strlen($filekey), 20)));
        return $filekey;
    }

    public function jwtencode($payload = null) {
        $payload = json_decode(base64_decode($this->request->params['named']['payload']),true);
        $payload['iat'] = time();
        $payload['exp'] = time() + (60 * 60);
        $token = $this->generateJWT($payload);
        return $token;
    }

    public function generateJWT($payload = null){
        $signing_key = Configure::read('onlyofficesecret');
        $header = ["alg" => "SHA256", "typ" => "JWT" ];
        $header = ["alg" => "HS256", "typ" => "JWT"];
        $header = $this->base64_url_encode(json_encode($header));
        $payload = $this->base64_url_encode(json_encode($payload));
        $signature = $this->base64_url_encode(hash_hmac('SHA256', "$header.$payload", $signing_key, true));
        $jwt = $header;
        $jwt .= ".".$payload;
        $jwt .= ".".$signature;
        return $jwt;
    }

    public function base64_url_encode(String $text){
        return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($text));
    }

    public function _calculateHash($encPayload = null) {
        $key = $this->_base64UrlEncode(Configure::read('onlyofficesecret'));
        $has = hash_hmac("sha256", $encPayload, $key,false);
        return $has;
    }

    public function _base64UrlEncode($str) {
        return str_replace("/", "_", str_replace("+", "-", trim(base64_encode($str), "=")));
    }

    public function _base64UrlDecode($payload) {
        $b64 = str_replace("_", "/", str_replace("-", "+", $payload));
        switch (strlen($b64) % 4) {
            case 2:
            $b64 = $b64 . "==";
            break;
            case 3:
            $b64 = $b64 . "=";
            break;
        }
        return base64_decode($b64);
    }

    public function _isValidUuid($uuid = null) {
        if (!is_string($uuid) || (preg_match('/^[a-f\d]{8}(-[a-f\d]{4}){4}[a-f\d]{8}$/i', $uuid) !== 1)) {
            return false;
        }
        return true;
    }

    public function listFolderFiles($dir = null, $re = null, $x = null) {
        $skiparray = array('.', '..', '.htaccess', '.DS_Store');
        if ($re == 0) $str = '<ul id="myUL">';
        else $str.= '<ul class="nested">';
        $x++;
        foreach (new DirectoryIterator($dir) as $fileInfo) {
            if (!$fileInfo->isDot()) {
                if (!in_array($fileInfo->getFilename(), $skiparray)) {
                    if ($fileInfo->isDir()) {
                        if ($this->_isValidUuid($fileInfo->getFilename()) == true) {
                            $f = 'Folder';
                        } else {
                            $f = $fileInfo->getFilename();
                        }
                        $x++;
                        $folderenc = base64_encode(Router::url('/', true) . 'files/' . $this->Session->read('User.company_id') . '/' . strstr($dir, $this->request->controller) . '/' . $fileInfo->getFilename());
                        $str.= '<li id="fid_' . $x . '"><div class="caret"><i class="fa fa-folder-o"></i> <strong>' . $f.'</strong>';
                        $str.= '<a href="javascript:void(0)" onClick=selectfolder("' . $folderenc . '",' . $x . ');> <i class="fa fa-arrow-circle-up pull-right"></i></a>';
                        $str.= '<a href="javascript:void(0)" onClick=deletefolder("' . $folderenc . '",' . $x . ');> <i class="fa fa-remove text-danger pull-right"></i></a></div>';
                    } else {
                        $x++;
                        $file = Router::url('/', true) . 'files/' . $this->Session->read('User.company_id') . '/' . strstr($dir, $this->request->controller) . '/' . $fileInfo->getFilename();
                        $str.= '<li id="id_' . $x . '" class="nli"><div class="file"><a href="' . $file . '" target="_blank"><i class="fa fa-file-o"></i> ' . $fileInfo->getFilename() . '</a>';
                        $str.= '<a href="javascript:void(0)" onClick=deletefile("' . base64_encode($file) . '",' . $x . ');> <i class="fa fa-remove text-warning pull-right"></i></a></div>';
                    }
                    if ($fileInfo->isDir()) {
                        $str.= $this->listFolderFiles($fileInfo->getPathname(), 1, $x);
                        $x++;
                    }
                    $str.= '</li>';
                    $x++;
                }
            }
        }
        $str.= '</ul>';
        return $str;
    }

    public function get_directory_tree($id = null) {
        $x = 0;
        $path = Configure::read('path') . DS . $id . DS . 'addtional_documents';
        if (file_exists($path)) {
            $x++;
            $r = $this->listFolderFiles($path, 0, $x);
            $x++;
            return $r;
        }
    }

    public function upload_document($id = null) {
        $this->layout = 'ajax';
        if ($this->request->data['id'] && $this->request->data['file'] && $this->request->data['path']) {
            $path = ltrim(rtrim(str_replace(' ', '_', $this->request->data['path'])));
            $path = Configure::read('path') . DS . $this->request->data['id'] . DS . 'addtional_documents' . DS . $path;
            if (file_exists($path)) {
                echo __("path exits");
            } else {
                $folder = new Folder($path);
                if ($folder->create($path)) {
                    echo __("new Folder Created");
                } else {
                    echo __("folder creation failed");
                }
            }
            move_uploaded_file($this->request['data']['file']['tmp_name'], $path . DS . $this->request['data']['file']['name']);
        }
        $this->set('data', array('id' => $this->request->data['id']));
        $this->render('/Elements/fileuploads');
    }

    public function delete_uploaded_file($file = null) {
        $this->autoRender = false;
        $file = base64_decode($file);
        $file = str_replace(Configure::read('url'), Configure::read('path'), $file);
        unlink($file);
        return true;
    }

    public function delete_uploaded_folder($folder = null) {
        $this->autoRender = false;
        $folder = base64_decode($folder);
        $folder = str_replace(Configure::read('url'), Configure::read('path'), $folder);
        if (file_exists($folder)) {
            $path = new Folder($folder);
            $path->delete($folder);
        } else {
            echo __("Folder not found");
        }
    }

    public function _single_user_check($id = null){
        $this->loadModel('User');
        $user = $this->User->find('first',array('conditions'=>array('User.id'=>$id)));
        if(!empty($user) && $user['User']['sr_no'] == 1){
            return false;
        }
        $user = $this->User->find('count');
        if($user == 1){
            return false;
        }
        return true;
    }

    public function delete() {
        if($this->request->controller == 'processes'){
            $options = array('conditions' => array('Process.' . $this->Process->primaryKey => $id));
            $process = $this->Process->find('first', $options);
            if($this->Session->read('User.is_mr') == false && $process['Process']['created_by'] != $this->Session->read('User.id')){
                $this->Session->setFlash(__('You can not delete this process.'));
                $this->redirect(array('action' => 'index', 'process_id' => $this->request->params['named']['process_id'], 'custom_table_id' => $this->request->params['named']['custom_table_id']));
            }
        }
        if ($this->request->controller != 'custom_tables') {
            // block non admin users to delete
            $stopdelete = array('standards','clauses');
            if(in_array($this->request->controller, $stopdelete)){
                if($this->Session->read('User.is_mr') == 0){
                    $this->Session->setFlash(__('You do not have permission to delete ' . $this->request->controller));
                    $this->redirect(array('action' => 'index'));
                }
            }

            if ($this->request->is('post') || $this->request->is('put')) {
                if($this->request->controller == 'users'){
                    $singleUserCheck = $this->_single_user_check($this->request->data['User']['id']);
                    if($singleUserCheck == false){
                        $this->Session->setFlash(__('You can not delete this user'));
                        $this->redirect(array('controller'=>'users', 'action' => 'index'));
                    }else{
                        $this->loadModel('User');
                        $user = $this->User->read(null,$this->request->data['User']['id']);
                        // $this->User->set(array('soft_delete'=>1,'publish'=>0,'status'=>3));
                        $user['User']['soft_delete'] = 1;
                        $user['User']['publish'] = 0;
                        $user['User']['status'] = 3;
                        $this->User->save($user,false);
                        $this->Session->setFlash(__('User is deleted.'));
                        $this->redirect(array('controller'=>'users', 'action' => 'index'));
                    }
                }else{
                    $model = $this->modelClass;
                    $id = $this->request->data[$model]['id'];
                    $record = $this->$model->find('first',array('conditions'=>array($model.'.id'=>$id),'recursive'=>-1));
                    $this->_delete_approvals($id, $model);
                    $this->_recursive_delete($this->request->data[$model]['id'],$model);
                    $this->redirect(array('action' => 'index','custom_table_id'=>$record[$model]['custom_table_id'],'qc_document_id'=>$record[$model]['qc_document_id']));
                }
            } else {
                $model = $this->modelClass;
                $this->loadModel($model);
                $rec = $this->$model->find('first',array('conditions'=>array($model.'.id'=>$this->request->params['pass'][0]),'fields'=>array($model.'.id',$model.'.prepared_by')));
                $rec = $rec[$model]['prepared_by'];
                $this->set('rec', $rec);
                $this->set('model', $model);
                $this->render('/Elements/delete');
            }
        }
    }

    public function _recursive_delete($id = null, $model = null){
        $this->loadModel('File');
        // get additional files$files
        $files = array();
        $this->loadModel($model);
        $record = $this->$model->find('first',array('conditions'=>array($model.'.id'=>$id),'recursive'=>-1));
        if (!empty($record[$model]['custom_table_id'])) {
            $this->_dispatch_email_trigger_event('record.deleted', $record[$model], $record[$model], array(), $model);
        }
        // find other tables
        $this->loadModel('QcDocument');
        $docs = $this->QcDocument->find('all',array('conditions'=>array(
        'QcDocument.parent_document_id'=>$record[$model]['qc_document_id'],
        ),
        'fields'=>array(
        'QcDocument.id',
        'QcDocument.title',
        )
        ));

        if($docs){
            foreach($docs as $doc){
                if($doc['CustomTable']){
                    foreach($doc['CustomTable'] as $cTable){
                        $childModel = Inflector::classify($cTable['table_name']);
                        $this->loadModel($childModel);
                        $childRecords = $this->$childModel->find('all',array(
                        'recursive'=>-1,
                        'conditions'=>array($childModel.'.parent_id'=>$id)));
                        foreach($childRecords as $childRecord){
                            $this->_recursive_delete($childRecord[$childModel]['id'],$childModel);
                        }
                    }
                }
            }
        }

        if($record[$model]['additional_files']){
            $files[] = json_decode($record[$model]['additional_files'],true);
            $files[] = $record[$model]['file_id'];
        }
        else $files[] = $record[$model]['file_id'];
        foreach($files as $file){
            if($file){
                //check if file is linked with other records
                $filecheck = $this->$model->find('count',array('conditions'=>array($model.'.file_id' => $file, $model.'.id !=' =>$id)));
                if($filecheck == 0){
                    $this->set('file',$file);
                    $this->File->delete($file);
                    $path = Configure::read('files') . DS . 'files' . DS . $file;
                    $folderToDelete = new Folder($path);
                    $folderToDelete->delete();
                }
            }
        }
        if($this->$model->hasMany){
            foreach($this->$model->hasMany as $childModel => $info){

                $childModelName  = $info['className'];
                $this->loadModel($childModelName);
                $childRecs = $this->$childModelName->find('all', array('conditions'=>array($childModelName.'.parent_id'=>$id)));
                if($childRecs){
                    foreach($childRecs as $childRec){
                        if (!empty($childRec[$childModelName]['custom_table_id'])) {
                            $this->_dispatch_email_trigger_event('record.deleted', $childRec[$childModelName], $childRec[$childModelName], array(), $childModelName);
                        }
                        $childFilesToDelete = $this->File->delete(array('File.model'=>$childModelName,'File.record_id'=>$childRec[$childModelName]['id']));
                        $cfolder = Configure::read("files") . DS . $this->$childModelName->useTable . DS . $childRec[$childModelName]['id'];
                        $cdirToDelete = new Folder($cfolder);
                        $cdirToDelete->delete();
                        $this->$childModelName->delete($childRec[$childModelName]['id']);
                    }
                }
            }
        }
        $FilesToDelete = $this->File->delete(array('File.model'=>$model,'File.record_id'=>$id));
        $folder = Configure::read("files") . DS . $this->$model->useTable . DS . $id;
        $dirToDelete = new Folder($folder);
        $dirToDelete->delete();
        $this->$model->delete($id);
    }

    public function _delete_approvals($id = null, $model = null){
        $this->loadModel('Approval');
        $approvalRecords = $this->Approval->find('all',array('conditions'=>array('Approval.model_name'=>$model,'Approval.record'=>$id)));
        if($approvalRecords){
            foreach($approvalRecords as $approvalRecord){
                $this->Approval->ApprovalComment->deleteAll(array('ApprovalComment.approval_id'=>$approvalRecord['Approval']['id']));
            }
            $this->Approval->delete($approvalRecord['Approval']['id']);
        }else{
            return true;
        }
    }

    public function bulk_delete() {
        $model = $this->modelClass;
        if ($this->request->controller != 'custom_tables') {
            if ($this->request->is('post') || $this->request->is('put')) {
                if(!$this->request->data[$model]['password']){
                    $this->Session->setFlash(__('Enter Password To Continue'));
                    $this->loadModel($model);
                    $hasManies = $this->$model->hasMany;
                    $this->set('hasManies',$hasManies);
                    $this->render('/Elements/bulk_delete');
                }else{
                    // delete records after checking passwords
                    $this->loadModel('User');
                    $this->loadModel('File');
                    $user = $this->User->find('first', array('conditions' => array('User.status' => 1, 'User.soft_delete' => 0, 'User.publish' => 1, 'User.username' => $this->Session->read('User.username'))));
                    if($user){
                        if (trim($user['User']['password']) != trim(Security::hash($this->data[$model]['password'], 'md5', true))) {
                            // incorrect password
                            $this->Session->setFlash(__('Incorrect Password'));
                            $this->loadModel($model);
                            $hasManies = $this->$model->hasMany;
                            $this->set('hasManies',$hasManies);
                            $this->render('/Elements/bulk_delete');
                        }else{

                            $this->loadModel($model);
                            $records = json_decode($this->data[$model]['ids']);
                            foreach($records as $id){
                                if($id != '' && strlen($id) == 36){
                                    foreach($this->data[$model]['has_many'] as $hasMany){
                                        $foreignKey = $this->$model->hasMany[$hasMany]['foreignKey'];
                                        $this->loadModel($hasMany);
                                        $hasManyRecords = $this->$hasMany->find('list',array('recursive'=>-1,'conditions'=>array($hasMany.'.'.$foreignKey => $id)));
                                        foreach($hasManyRecords as $hasManyRecordid => $hasManyRecord){
                                            $this->$hasMany->delete($hasManyRecordid);
                                            // also need to delete files etc
                                            $childFilesToDelete = $this->File->delete(array('File.model'=>$hasMany,'File.record_id'=>$hasManyRecord));
                                            $cfolder = Configure::read("files") . DS . $this->$hasMany->useTable . DS . $hasManyRecordid;
                                            $cdirToDelete = new Folder($cfolder);
                                            $cdirToDelete->delete();
                                        }
                                    }
                                    // after deleteting everything, delete main record
                                    $singleUserCheck = $this->_single_user_check();
                                    if($singleUserCheck == false){
                                        $this->Session->setFlash(__('You can not delete this user'));
                                        $this->redirect(array('action' => 'index','custom_table_id'=>$record[$model]['custom_table_id'],'qc_document_id'=>$record[$model]['qc_document_id']));
                                    }
                                    $this->$model->delete($id);
                                    $FilesToDelete = $this->File->delete(array('File.model'=>$model,'File.record_id'=>$id));

                                    //files to delete
                                    $folder = Configure::read("path") . DS . $this->$model->useTable . DS. $id;
                                    $dirToDelete = new Folder($folder);
                                    $dirToDelete->delete();

                                }
                            }
                            $this->Session->setFlash(__('Records Deleted'));
                            $this->redirect(array(
                            'controller'=>$this->request->controller,
                            'action' => 'index',
                            'custom_table_id'=>$this->request->params['named']['custom_table_id'],
                            'qc_document_id'=>$this->request->params['named']['qc_document_id']));
                        }
                    }else{
                        $this->Session->setFlash(__('Unknown user'));
                        $this->render('/Elements/bulk_delete');
                    }
                }
            } else {
                $this->render('/Elements/bulk_delete');
            }
        }
    }

    public function download_pdf($id = null) {
        $path = WWW_ROOT .'files'. DS . 'pdf'. DS . $this->Session->read('User.id');
        $this->loadModel('QcDocument');
        $doc = $this->QcDocument->find('first', array('conditions' => array('QcDocument.id' => $id), 'recursive' => - 1));
        $file_type = $doc['QcDocument']['file_type'];
        $file_name = $doc['QcDocument']['title'];
        $document_number = $doc['QcDocument']['document_number'];
        $document_version = $doc['QcDocument']['revision_number'];
        $file = $document_number . '-' . $file_name . '-' . $document_version;
        $file = $this->_clean_table_names($file);
        $file = $file . '.' . $file_type;
        $pdffilename = 'returndoc.pdf';
        $url = Configure::read('url') . DS . $id . DS . $file;
        $url = str_replace('document_downloads','qc_documents',$url);
        $key = $this->_generate_onlyoffice_key($record_id . date('Ymdhis'));
        if($file_type == 'xls' || $file_type == 'xlsx'){
            $arraytopost = array(
            'fileType' => $file_type,
            'key' => $key,
            'outputtype' => 'pdf',
            'region' => 'en-US',
            'url' => $url,
            'async' => false,
            'spreadsheetLayout'=>array(
            'ignorePrintArea'=>true,
            'orientation'=>'portrait',
            'fitToWidth'=> 0,
            'fitToHeight'=> 0,
            'scale'=> 100,
            'headings'=> false,
            'gridLines'=> false,
            'pageSize'=> array(
            'width'=>'210mm',
            'height'=> '297mm'
            ),
            'margins'=>array(
            'left'=> '10mm',
            'right'=> '10mm',
            'top'=> '10mm',
            'bottom'=> '5mm'
            )
            )
            );
        }else{
            $arraytopost = array('fileType' => $file_type, 'key' => $key, 'outputtype' => 'pdf', 'region' => 'en-US', 'url' => $url, 'async' => false);
        }
        $curl = curl_init();
        curl_setopt_array($curl, array(CURLOPT_URL => Configure::read('OnlyofficeConversionApi')."/ConvertService.ashx", CURLOPT_RETURNTRANSFER => true, CURLOPT_ENCODING => "", CURLOPT_MAXREDIRS => 10, CURLOPT_TIMEOUT => 30, CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1, CURLOPT_CUSTOMREQUEST => "POST", CURLOPT_POSTFIELDS => json_encode($arraytopost), CURLOPT_HTTPHEADER => array("cache-control: no-cache", "content-type: application/json", "postman-token: 0ce594dd-2a09-651f-b56f-0d77b6bf222e"),));
        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);
        if ($err) {
            echo __("cURL Error #:") . $err;
        } else {
            $xmlString = $response;
            $xmlArray = Xml::toArray(Xml::build($xmlString));
            $file = $xmlArray['FileResult']['FileUrl'];
            $folder = new Folder();
            if ($folder->create($path)) {
            } else {
                echo __("Folder creation failed");
                exit;
            }
            $pdffile = $path . DS . $pdffilename;
            if (file_exists($pdffile)) {
                unlink($pdffile);
            }
            if (copy($file, $pdffile)) {
                return $pdffile;
            } else {
                return false;
            }
        }
    }

    public function save_custom_docs() {
        $this->autoRender = false;
        $file_id = $this->request->params['named']['file_id'];
        if (($body_stream = file_get_contents("php://input")) === FALSE) {
            echo __("Bad Request");
        }
        $data = json_decode($body_stream, TRUE);
        if ($data["status"] == 2) {
            $data = json_decode($body_stream, TRUE);
            $this->loadModel('File');
            $local = $this->File->find('first', array('recursive' => - 1, 'conditions' => array('File.id' => $file_id)));
            $path_for_save = WWW_ROOT . 'files' . DS . $local['File']['company_id'] . DS . $local['File']['controller'] . DS . $local['File']['user_id'] . DS . $local['File']['record_id'] . DS . $local['File']['qc_document_id'];
            $this->loadModel('QcDocument');
            $qcdoc = $this->QcDocument->find('first', array('recursive' => - 1, 'conditions' => array('QcDocument.id' => $local['qc_document_id'])));
            $file_for_save = $path_for_save . DS . $local['File']['name'] . '.' . $local['File']['file_type'];
            $testfolder = new Folder($path_for_save);
            $testfolder->create($path_for_save);
            chmod($path_for_save, 0777);
            chmod($file_for_save, 0777);
            $downloadUri = $data["url"];
            if (file_get_contents($downloadUri) === FALSE) {

            } else {
                $new_data = file_get_contents($downloadUri);
                if (file_put_contents($file_for_save, $new_data)) {

                } else {

                }
            }
            $key = $this->_generate_onlyoffice_key($record_id . date('Ymdhis'));
            $file = $local;
            $file['File']['pre_file_id'] = $file['File']['id'];
            unset($file['File']['id']);
            unset($file['File']['sr_no']);
            unset($file['File']['created']);
            unset($file['File']['modified']);
            $file['File']['data_received'] = json_encode($data);
            $file['File']['pre_file_key'] = $file['File']['file_key'];
            $file['File']['file_key'] = $data['key'];
            $file['File']['new_file_key'] = $key;
            $file['File']['file_status'] = 1;
            $file['File']['last_saved'] = date('Y-m-d H:i:s');
            $this->File->create();
            $this->File->save($file,false);
            // update record key
            if ($local['tmp'] != 'tmp') {
                $model = $local['File']['model'];
                $this->loadModel($model);
                $rec = $this->$model->find('first', array('conditions' => array($model . '.id' => $local['tmp']), 'recursive' => - 1));
                if ($rec) {
                    $rec[$model]['file_key'] = $key;
                    $this->$model->create();
                    $this->$model->save($rec[$model],false);
                }
            }
        }
        echo __("{\"error\":0}");
    }

    public function get_child_select($parent_id = null, $model = null, $field = null) {
        $this->autoRender = false;
        $parent_id = $this->request->params['named']['parent_id'];
        $model = $this->request->params['named']['model'];
        $field = $this->request->params['named']['field'];
        if ($parent_id) {
            $this->loadModel($model);
            $results = $this->$model->find('list', array('conditions' => array($model . '.' . $field => $parent_id)));
            if ($results) {
                $con_str.= '<option value=-1>Select</option>';
                foreach ($results as $key => $value) {
                    $con_str.= '<option value=' . $key . '>' . $value . '</option>';
                }
            }
        }
        return $con_str;
        exit;
    }

    public function get_field_list($table = null) {
        $this->autoRender = false;
        if ($this->request->params['named']['table'] != - 1) {
            $this->loadModel('CustomTable');
            $customTable = $this->CustomTable->find('first', array('conditions' => array('CustomTable.table_name' => $this->request->params['named']['table']), 'recursive' => - 1));
            $fields = json_decode($customTable['CustomTable']['fields'], true);
            if ($fields) {
                $con_str.= '<option value=-1>Select</option>';
                foreach ($fields as $field) {
                    $con_str.= '<option value=' . $field['field_name'] . '>' . $field['field_name'] . '</option>';
                }
            }
        }
        return $con_str;
        exit;
    }

    public function _pre_search(){
        $modelName = $this->modelClass;
        $skiparray = array('clauses');
        if(!in_array($this->request->controller,$skiparray)){
            if(!empty($customTable['CustomTable']['qc_document_id']) && !isset($this->request->params['named']['qc_document_id'])){
            }else{
                $document = $this->_qc_document_header($this->request->params['named']['qc_document_id']);
            }
            if(!empty($customTable['CustomTable']['process_id']) && !isset($this->request->params['named']['process_id'])){
            }else{
                $process = $this->_process_header($this->request->params['named']['process_id']);
            }
        }
    }

    public function quick_search(){
        $model = $this->modelClass;
        $field_condition = array();
        $this->_pre_search();
        $fields = array_keys($this->$model->schema());
        $x = 0;
        $search_keys = array('name','title','document_number','clause','sub-clause','employee_number');
        $src = $this->$model->displayField;
        unset($this->request->params['named']['timestamp']);
        $conditions = $field_condition = array();
        if($this->request->params['named']['search'] != null){
            // $srcs = explode(' ',$this->request->params['named']['search']);
            // foreach($srcs as $s){
            foreach ($search_keys as $keys) {
                if(in_array($keys, $fields)){
                    $field_condition['OR'][] = array('LOWER(REPLACE('.$model.'.'.$keys.', " ","")) LIKE' => '%'.strtolower(str_replace(' ','', $this->request->params['named']['search'])).'%');
                }
            }
            // }
        }
        unset($this->request->params['named']['search']);
        unset($this->request->params['named']['custom_table_id']);
        unset($this->request->params['named']['qc_document_id']);

        foreach($this->request->params['named'] as $newSrc => $newVal){
            if($newVal != -1 && $newVal != 'timestamp' && $newSrc != 'search' && $newSrc != 'strict' && $newSrc != 'sort' && $newSrc != 'page' && $newSrc != 'direction'){
                $field_condition[] = array($model.'.'.$newSrc => $newVal);
            }
        }

        if( isset($this->request->params['named']['strict']) && $this->request->params['named']['strict'] == 0){
            if(is_array($conditions) && is_array($field_condition)){
                $conditions = array_merge($conditions,$field_condition);
            }

        }else{
            if(is_array($conditions) && is_array($field_condition)){
                $conditions = array('OR'=>array_merge($conditions,$field_condition));
            }
        }

        if($model == 'QcDocument'){
            $this->QcDocument->virtualFields = array(
            'childDoc'=>'select count(*) from qc_documents where qc_documents.parent_document_id LIKE QcDocument.id'
            );
        }

        $this->paginate = array('limit'=>25, 'conditions' => $conditions);
        $this->$model->recursive = 0;
        $this->set(Inflector::variable(Inflector::tableize($model)), $this->paginate());
        $this->_commons();
        $this->render('index');
    }

    public function advance_search() {
        if ($this->request->is('post')) {
            $modal = $this->modelClass;
            $this->loadModel($modal);
            foreach ($this->request->data['order'][$modal] as $field_name => $value) {
                if ($value['value'] != - 1) {
                    if ($value['value'] == 0) $ord = 'ASC';
                    if ($value['value'] == 1) $ord = 'DESC';
                    $oderarray[$modal . '.' . $field_name] = $ord;
                }
            }
            foreach ($this->request->data['basic'][$modal] as $field_name => $details) {
                if ($field_name == 'file_types') $field_name = 'file_type';
                if ($field_name == 'tableTypes') $field_name = 'table_type';
                if ($details['value'] != '') {
                    switch ($details['oprator']) {
                        case '==':
                        $condition[] = array($modal . '.' . $field_name => $details['value']);
                        break;
                        case '!=':
                        $condition[] = array($modal . '.' . $field_name . ' !=' => $details['value']);
                        break;
                        case '>':
                        $condition[] = array($modal . '.' . $field_name . ' >' => $details['value']);
                        break;
                        case '<':
                        $condition[] = array($modal . '.' . $field_name . ' <' => $details['value']);
                        break;
                        case '%*':
                        $condition[] = array('LOWER('.$modal . '.' . $field_name . ') LIKE ' => '%' . $details['value']);
                        break;
                        case '*%':
                        $condition[] = array('LOWER('.$modal . '.' . $field_name . ') LIKE ' => $details['value'] . '%');
                        break;
                        case 'between':
                        $dates = explode('-', $details['value']);
                        $startdate = date('Y-m-d', strtotime($dates[0]));
                        $enddate = date('Y-m-d', strtotime($dates[1]));
                        $condition[] = array('DATE(' . $modal . '.' . $field_name . ') BETWEEN ? and ? ' => array($startdate, $enddate));
                        break;
                        case '%*%':
                        $condition[] = array('LOWER('.$modal . '.' . $field_name . ') LIKE ' => '%' . $details['value'] . '%');
                        break;
                        default:
                        # code...
                        break;
                    }
                }
            }
            foreach ($this->request->data['advance'][$modal] as $field_name => $details) {
                if ($field_name == 'file_types') $field_name = 'file_type';
                if ($field_name == 'tableTypes') $field_name = 'table_type';
                if ($details['value'] != '') {
                    switch ($details['oprator']) {
                        case '==':
                        $condition[] = array($modal . '.' . $field_name => $details['value']);
                        break;
                        case '!=':
                        $condition[] = array($modal . '.' . $field_name . ' !=' => $details['value']);
                        break;
                        case '>':
                        $condition[] = array($modal . '.' . $field_name . ' >' => $details['value']);
                        break;
                        case '<':
                        $condition[] = array($modal . '.' . $field_name . ' <' => $details['value']);
                        break;
                        case '%*':
                        $condition[] = array('LOWER('.$modal . '.' . $field_name . ') LIKE ' => '%' . $details['value']);
                        break;
                        case '*%':
                        $condition[] = array('LOWER('.$modal . '.' . $field_name . ') LIKE ' => $details['value'] . '%');
                        break;
                        case 'between':
                        break;
                        case '%*%':
                        $condition[] = array('LOWER('.$modal . '.' . $field_name . ') LIKE ' => '%' . $details['value'] . '%');
                        break;
                        default:
                        # code...
                        break;
                    }
                }
            }
            if ($condition == null) {
                $this->Session->setFlash(__('No records to display! Please select search criteria.'), 'default', array('class' => 'alert alert-danger'));
                $variable = Inflector::variable(Inflector::pluralize($this->modelClass));
                $this->set($variable, false);
            } else {
                $conditions = $this->_check_request();
                $this->paginate = array('order' => $oderarray, 'conditions' => array($condition, $conditions), 'maxLimit' => 500, 'limit' => 500);
                $variable = Inflector::variable(Inflector::pluralize($this->modelClass));
                $this->set($variable, $this->paginate());
            }
            $this->_commons($this->Session->read('User.id'));
            $this->request->data = $this->request->data;
            $this->_pre_search();
            $this->render('index');
        } else {
            $modal = $this->modelClass;
            $this->loadModel($modal);
            $fields = $this->$modal->schema();
            $belongs = $this->$modal->belongsTo;
            $fields_to_unset = array('id', 'sr_no', 'system_table_id', 'company_id', 'modified', 'modified_by', 'branchid', 'departmentid', 'soft_delete', 'record_status', 'status_user_id', 'division_id','master_list_of_format_id', 'login_status', 'password', 'user_access', 'copy_acl_from', 'password_token', 'user_session_id', 'divisionid', 'document_status', 'parent_id', 'work_instructions', 'record', 'file_key', 'version_key', 'file_dir', 'result', 'file_status', 'file_content','version','version_keys','versions','update_custom_table_document','file_type','data_type','add_records','update_version','cr_status','mark_for_cr_update','pdf_footer_id','signature','temp_date_of_issue','temp_effective_from_date','file_id','additional_files','custom_table_id');
            foreach($fields_to_unset as $f){
                unset($fields[$f]);
            }
            foreach ($belongs as $key => $value) {
                if (in_array($value['foreignKey'], array_keys($fields))) {
                    unset($fields[$value['foreignKey']]);
                }
            }
            foreach ($fields as $field_name => $field_type) {
                switch ($field_type['type']) {
                    case 'string':
                    $src[$field_name] = array('==' => 'Equal To', '!=' => 'Not Equal To', '%*' => 'Starts With', '*%' => 'Ends With', '%*%' => 'Contains Word');
                    break;
                    case 'date':
                    $src[$field_name] = array('==' => 'Equal To', '>' => 'Greater Than', '<' => 'Less Than', 'between' => 'Between');
                    break;
                    case 'datetime':
                    $src[$field_name] = array('==' => 'Equal To', '>' => 'Greater Than', '<' => 'Less Than', 'between' => 'Between');
                    break;
                    case 'integer':
                    if ($field_type['length'] != 1) {
                        $src[$field_name] = array('==' => 'Equal To', '!=' => 'Not Equal To', '>' => 'Greater Than', '<' => 'Less Than');
                    } else {
                        $src[$field_name] = array('==' => 'Equal To', '!=' => 'Not Equal To', '>' => 'Greater Than', '<' => 'Less Than');
                    }
                    break;
                    case 'text':
                    $src[$field_name] = array('%*%' => 'Contains Word');
                    break;
                    default:
                    # code...
                    break;
                }
            }
            foreach ($belongs as $bkey => $bvalue) {
                if (in_array($bvalue['foreignKey'], array_values($fields_to_unset))) {
                    unset($belongs[$bkey]);
                }
            }
            foreach ($belongs as $key => $value) {
                // check belongs model
                // load model and fect list
                // add to result
                $m = $value['className'];
                $this->loadModel($m);
                try{
                    $getrecs = $this->$m->find('list', array('conditions' => array($m . '.publish' => 1, $m . '.soft_delete' => 0)));
                    $belongsToModels[$key] = array('field_name' => $value['foreignKey'], 'records' => $getrecs);
                }catch(Exception $e){
                }
            }
            $customArray = $this->$modal->customArray;
            if($this->request->params['named']['custom_table_id']){
                $this->loadModel('CustomTable');
                $table = $this->CustomTable->find('first',array('fields'=>array('CustomTable.id','CustomTable.fields'), 'recursive'=>-1,'conditions'=>array('CustomTable.id'=>$this->request->params['named']['custom_table_id'])));
                $fields = json_decode($table['CustomTable']['fields'],true);
            }
            if($customArray){
                foreach ($customArray as $key => $value) {
                    foreach($fields as $field){
                        if($field['data_type'] == 'radio' && $field['field_name'] = Inflector::variable(Inflector::pluralize($key)) ){
                            $belongsToModels[Inflector::underscore($key)] = array('field_name' => Inflector::singularize(Inflector::underscore($key)), 'records' => $value);
                        }
                    }
                }
            }
            $this->set('src', $src);
            $this->set('belongsToModels', $belongsToModels);
            $this->set('modal', $modal);
            $this->render('/Elements/advance-search');
        }
    }

    public function _get_hasMany() {
        $model = $this->modelClass;
        $this->set('hasMany', $this->$model->hasMany);
    }

    public function reports() {
        $unset = array('id', 'sr_no', 'name', 'title', 'number', 'system_table_id', 'company_id', 'created', 'modified', 'publish', 'branchid', 'departmentid', 'soft_delete', 'record_status', 'status_user_id', 'division_id', 'master_list_of_format_id', 'list_of_kpi_ids', 'system_table', 'risk_assesment_id', 'state_id', 'login_status', 'password', 'user_access', 'assigned_branches', 'copy_acl_from', 'password_token', 'parent_id', 'work_instructions', 'record', 'file_key', 'version_key', 'file_dir', 'result', 'file_content');
        $modelName = $this->modelClass;
        $this->loadModel($modelName);
        $txt = array('string', 'text');
        $number = array('boolean', 'integer', 'float');
        $dates = array('date', 'datetime');
        foreach ($this->$modelName->schema() as $field_name => $details) {
            if (in_array($details['type'], $txt) && !in_array($field_name, $unset)) {
                $labelFields[$field_name] = $field_name;
            }
            if (in_array($details['type'], $number) && !in_array($field_name, $unset)) {
                $dataFields[$field_name] = $field_name;
            }
            if (in_array($details['type'], $dates) && !in_array($field_name, $unset)) {
                $datefields[$field_name] = $field_name;
            }
        }
        $belongs = $this->$modelName->belongsTo;
        foreach ($belongs as $className => $details) {
            if (!in_array($field_name, $unset)) {
                $labelFields[$details['foreignKey']] = $className;
            }
            if (in_array($details['type'], $number) && !in_array($field_name, $unset)) {
                $datefields[$field_name] = $field_name;
            }
        }
        foreach ($this->$modelName->customArray as $cArrayKey => $cArrayD) {
            $variables[] = Inflector::variable($cArrayKey);
            $variablePlurals[] = Inflector::pluralize(Inflector::variable($cArrayKey));
        }
        $x = 0;
        foreach ($dataFields as $dataField) {
            if($this->$modelName->customArray && $variables && $variablePlurals){
                if (in_array($dataField, array_keys($this->$modelName->customArray)) || in_array($dataField, $variables) || in_array($dataField, $variablePlurals)) {
                    if (in_array($dataField, array_keys($this->$modelName->customArray))) {
                        $values = $this->$modelName->customArray[$dataField];
                    }
                    if (in_array($dataField, $variables)) {
                        $values = $variables[$dataField];
                    }
                    if (in_array($dataField, $variablePlurals)) {
                        $values = $variablePlurals[$dataField];
                    }
                    foreach ($values as $vkey => $value) {
                        $pieChartsData[$dataField][$value] = $this->$modelName->find('count', array('conditions' => array($modelName . '.' . $dataField => $vkey)));
                    }
                }
            }
        }
        $this->set(array('labelFields' => $labelFields, 'datefields' => $datefields, 'dataFields' => $dataFields, 'resultTypes' => $resultTypes, 'ccount' => 1));
        $i = 0;
        if ($pieChartsData) {
            foreach ($pieChartsData as $pieChartDataKey => $pieChartDataValues) {
                $pieCharts[$pieChartDataKey]['labels'] = array_keys($pieChartDataValues);
                $pieCharts[$pieChartDataKey]['data'] = array_values($pieChartDataValues);
                foreach ($pieChartDataValues as $pieChartDataValue) {
                    $pieCharts[$pieChartDataKey]['borderColor'][] = $pieCharts[$pieChartDataKey]['backgroundColor'][] = "#" . str_pad(dechex(rand(0x000000, 0xFFFFFF)), 6, 0, STR_PAD_LEFT);
                }
                $i++;
                $x++;
            }
        }
        $this->set('pieCharts', $pieCharts);
        $employees = $this->_get_employee_list();
        $departments = $this->_get_department_list();
        $branches = $this->_get_branch_list();
        $i = 0;
        $result = $dresult = $bresult = array();
        foreach ($employees as $id => $name) {
            $cnt = $this->$modelName->find('count', array('conditions' => array($modelName . '.prepared_by' => $id)));
            if ($cnt) {
                $result['labels'][$i] = $name;
                $result['data'][$i] = $cnt;
                $result['borderColor'][$i] = $result['backgroundColor'][$i] = "#" . str_pad(dechex(rand(0x000000, 0xFFFFFF)), 6, 0, STR_PAD_LEFT);
                $i++;
            }
        }
        $this->set('employeeDataEntry', $result);
        $i = 0;
        foreach ($departments as $id => $name) {
            $cnt = $this->$modelName->find('count', array('conditions' => array($modelName . '.departmentid' => $id)));
            $dresult['labels'][$i] = $name;
            $dresult['data'][$i] = $cnt;
            $dresult['borderColor'][$i] = $dresult['backgroundColor'][$i] = "#" . str_pad(dechex(rand(0x000000, 0xFFFFFF)), 6, 0, STR_PAD_LEFT);
            $i++;
        }
        $this->set('departmentDataEntry', $dresult);
        $i = 0;
        foreach ($branches as $id => $name) {
            $cnt = $this->$modelName->find('count', array('conditions' => array($modelName . '.branchid' => $id)));
            $bresult['labels'][$i] = $name;
            $bresult['data'][$i] = $cnt;
            $bresult['borderColor'][$i] = $bresult['backgroundColor'][$i] = "#" . str_pad(dechex(rand(0x000000, 0xFFFFFF)), 6, 0, STR_PAD_LEFT);
            $i++;
        }
        $this->set('branchDataEntry', $bresult);
        $this->render('/Elements/reports');
    }

    public function employee_compliance($startDate = null, $endDate = null){

        if($this->request->params['named']['custom_table_id']){
            $this->loadModel('CustomTable');
            $this->CustomTable->virtualFields = array(
            'schedule' => 'select schedule_id from qc_documents where qc_documents.id LIKE CustomTable.qc_document_id LIMIT 1',
            'data_type' => 'select data_type from qc_documents where qc_documents.id LIKE CustomTable.qc_document_id LIMIT 1',
            'data_update_type' => 'select data_update_type from qc_documents where qc_documents.id LIKE CustomTable.qc_document_id LIMIT 1'
            );

            $customTable = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'conditions' => array('CustomTable.id' => $this->request->params['named']['custom_table_id'])
            ));

            $qcDocument = $this->CustomTable->QcDocument->find('first', array(
            'recursive' => -1,
            'conditions' => array('QcDocument.id' => $customTable['CustomTable']['qc_document_id'])
            ));

            $this->loadModel('Schedule');
            $schedules = $this->Schedule->find('list',array('recursive'=>-1,'fields'=>array('Schedule.id','Schedule.name')));
            $schedule = $this->Schedule->find('first',array('conditions'=>array('Schedule.id' => $customTable['CustomTable']['schedule']), 'recursive'=>-1,'fields'=>array('Schedule.id','Schedule.name')));
            $totalCreators = count(json_decode($customTable['CustomTable']['creators'],true));
            $modelName = Inflector::Classify($customTable['CustomTable']['table_name']);
            $this->loadModel($modelName);

            if ($this->request->is('post') || $this->request->is('put')) {
                if($this->request->data[$modelName]['date_range']){
                    $dates = explode(' - ',$this->request->data[$modelName]['date_range']);
                    $startDate = date('Y-m-d',strtotime($dates[0]));
                    $endDate = date('Y-m-d',strtotime($dates[1]));
                }
                if(!$startDate)$startDate = date('Y-m-1');
                if(!$endDate)$endDate = date('Y-m-d',strtotime('+1 month',strtotime($startDate)));

                if($customTable['CustomTable']['data_update_type'] == 0){
                    $expected = $this->$modelName->find('count',array(
                    'conditions'=>array($modelName.'.created BETWEEN ? AND ?'=>array($startDate,$endDate))
                    ));
                }else{
                    $actual = $this->$modelName->find('count',array(
                    'conditions'=>array($modelName.'.created BETWEEN ? AND ?'=>array($startDate,$endDate))
                    ));
                    $days = date_diff(date_create($endDate),date_create($startDate));
                    $days =  $days->days;
                    $expected = $totalCreators * $days;
                }

                $results = $this->_data_entry($schedule['Schedule']['name'], $modelName, $startDate, $endDate,json_decode($customTable['CustomTable']['creators']),$customTable['CustomTable']['data_update_type']);
                $this->set('results',$results[0]);
                $this->set('users',$results[1]);

                $this->set(array(
                'sDate'=>date('Y-m-d',strtotime($dates[0])),
                'eDate'=>date('Y-m-d',strtotime($dates[1])),
                )
                );

            }

        }else{

        }
        $this->_get_department_list();
        $this->_get_branch_list();
        $this->set('customTable',$customTable);
        $this->set('qcDocument',$qcDocument);
        $this->set('schedules',$schedules);
        $this->render('/Elements/employee_compliance');
    }

    public function _data_entry($schedule = null, $model = null, $startdate = null, $enddate = null,$creators = null,$update_type = null){
        // 0=>'Any user should update a single document for a defined schedule',
        // 1=>'Every user should update a saperate document for a defined schedule',
        // 2=>'Multiple users should update a single document for a defined schedule',

        $branchCon = $departmentCon = array();
        if($this->request->data[$model]['branch_id'] && $this->request->data[$model]['branch_id'] != -1){
            $branchCon = array('User.branch_id'=>$this->request->data[$model]['branch_id']);
        }

        if($this->request->data[$model]['department_id'] && $this->request->data[$model]['department_id'] != -1){
            $departmentCon = array('User.department_id'=>$this->request->data[$model]['department_id']);
        }

        $addcreators = $this->$model->find('list',array(
        'fields'=>array($model.'.created_by',$model.'.created_by'),
        'group'=>array($model.'.created_by')));

        $allusers = array_merge($creators,array_keys($addcreators));
        $this->loadModel('User');
        $users = $this->User->find('list',array('conditions'=>array(
        'or'=>array( $branchCon,$departmentCon),
        'User.id'=>$allusers)));


        $this->loadModel($model);
        // get all creators
        $this->$model->virtualFields = array(
        'username'=>'select users.username from users where users.id LIKE '.$model.'.created_by  LIMIT 1'
        );

        foreach($users as $userid => $username){
            if($schedule  == 'Daily' || $schedule == 'Weekly' || $schedule  == 'Monthly' || $schedule  == 'None'){
                $newstartdate = $startdate;
                while ($newstartdate <= $enddate) {
                    switch ($schedule) {
                        case 'Daily':
                        if($update_type != 0)$results[date('D d M Y',strtotime($newstartdate))][$username]['expected'] = 1;
                        else $results[date('D d M Y',strtotime($newstartdate))][$username]['expected'] = 0;

                        $results[date('D d M Y',strtotime($newstartdate))][$username]['actual'] = $this->$model->find('count',array(
                        'conditions'=>array( $model.'.created_by'=>$userid, 'DATE('.$model.'.created)'=>$newstartdate)
                        ));
                        $newstartdate = date('Y-m-d',strtotime('+1 day',strtotime($newstartdate)));
                        break;
                        case 'Weekly':

                        if($update_type != 0)$results[date('W',strtotime($newstartdate))][$username]['expected'] = 1;
                        else $results[date('W',strtotime($newstartdate))][$username]['expected'] = 0;

                        $results[date('W',strtotime($newstartdate))][$username]['actual'] = $this->$model->find('count',array(
                        'conditions'=>array(
                        $model.'.created_by'=>$userid,
                        'WEEK('.$model.'.created) '=> date('W',strtotime($newstartdate)),
                        'YEAR('.$model.'.created) '=> date('Y',strtotime($newstartdate)),
                        )
                        ));
                        $newstartdate = date('Y-m-d',strtotime('+1 week',strtotime($newstartdate)));
                        break;
                        case 'Monthly':
                        if($update_type != 0)$results[date('m',strtotime($newstartdate))][$username]['expected'] = 1;
                        else $results[date('m',strtotime($newstartdate))][$username]['expected'] = 0;

                        $results[date('m',strtotime($newstartdate))][$username]['actual'] = $this->$model->find('count',array(
                        'conditions'=>array(
                        $model.'.created_by'=>$userid,
                        'MONTH('.$model.'.created) '=> date('m',strtotime($newstartdate)),
                        'YEAR('.$model.'.created) '=> date('Y',strtotime($newstartdate)),
                        )
                        ));
                        $newstartdate = date('Y-m-d',strtotime('+1 month',strtotime($newstartdate)));
                        break;

                        case 'None':
                        if($update_type != 0)$results[date('D d M Y',strtotime($newstartdate))][$username]['expected'] = 1;
                        else $results[date('D d M Y',strtotime($newstartdate))][$username]['expected'] = 0;

                        $results[date('D d M Y',strtotime($newstartdate))][$username]['actual'] = $this->$model->find('count',array(
                        'conditions'=>array(
                        $model.'.created_by'=>$userid,
                        'DATE('.$model.'.created)'=> $newstartdate
                        )
                        ));
                        $newstartdate = date('Y-m-d',strtotime('+1 day',strtotime($newstartdate)));
                        break;

                        default:
                        $newstartdate = date('Y-m-d',strtotime('+1 month',strtotime($newstartdate)));
                        break;
                    }
                }
            }else{
                if($schedule  == 'Quarterly'){
                    $newstartdate = date('Y-01-01',strtotime($startdate));
                    // $newenddate = date('Y-12-01',strtotime($startdate));

                    if($update_type != 0)$results[date('Y ',strtotime($newstartdate)).'QTR-1'][$username]['expected'] = 1;
                    else $results[date('Y ',strtotime($newstartdate)).'QTR-1'][$username]['expected'] = 0;

                    $results[date('Y ',strtotime($newstartdate)).'QTR-1'][$username]['actual'] = $this->$model->find('count',array(
                    'conditions'=>array(
                    $model.'.created_by'=>$userid,
                    'MONTH('.$model.'.created) BETWEEN ? AND ?'=> array(1,3),
                    'YEAR('.$model.'.created) '=> date('Y',strtotime($newstartdate)),
                    )
                    ));

                    if($update_type != 0)$results[date('Y ',strtotime($newstartdate)).'QTR-2'][$username]['expected'] = 1;
                    else $results[date('Y ',strtotime($newstartdate)). 'QTR-2'][$username]['expected'] = 0;

                    $results[date('Y ',strtotime($newstartdate)).'QTR-2'][$username]['actual'] = $this->$model->find('count',array(
                    'conditions'=>array(
                    $model.'.created_by'=>$userid,
                    'MONTH('.$model.'.created) BETWEEN ? AND ?'=> array(4,6),
                    'YEAR('.$model.'.created) '=> date('Y',strtotime($newstartdate)),
                    )
                    ));

                    if($update_type != 0)$results[date('Y ',strtotime($newstartdate)).'QTR-3'][$username]['expected'] = 1;
                    else $results[date('Y ',strtotime($newstartdate)).'QTR-3'][$username]['expected'] = 0;

                    $results[date('Y ',strtotime($newstartdate)).'QTR-3'][$username]['actual'] = $this->$model->find('count',array(
                    'conditions'=>array(
                    $model.'.created_by'=>$userid,
                    'MONTH('.$model.'.created) BETWEEN ? AND ?'=> array(7,9),
                    'YEAR('.$model.'.created) '=> date('Y',strtotime($newstartdate)),
                    )
                    ));

                    if($update_type != 0)$results[date('Y ',strtotime($newstartdate)).'QTR-4'][$username]['expected'] = 1;
                    else $results[date('Y ',strtotime($newstartdate)).'QTR-4'][$username]['expected'] = 0;

                    $results[date('Y ',strtotime($newstartdate)).'QTR-4'][$username]['actual'] = $this->$model->find('count',array(
                    'conditions'=>array(
                    $model.'.created_by'=>$userid,
                    'MONTH('.$model.'.created) BETWEEN ? AND ?'=> array(10,12),
                    'YEAR('.$model.'.created) '=> date('Y',strtotime($newstartdate)),
                    )
                    ));
                }

                if($schedule  == 'Half-Yearly'){
                    $newstartdate = date('Y-01-01',strtotime($startdate));

                    if($update_type != 0)$results[date('Y ',strtotime($newstartdate)).'Jan-June'][$username]['expected'] = 1;
                    else $results[date('Y ',strtotime($newstartdate)).'Jan-June'][$username]['expected'] = 0;

                    $results[date('Y ',strtotime($newstartdate)).'Jan-June'][$username]['actual'] = $this->$model->find('count',array(
                    'conditions'=>array(
                    $model.'.created_by'=>$userid,
                    'MONTH('.$model.'.created) BETWEEN ? AND ?'=> array(1,6),
                    'YEAR('.$model.'.created) '=> date('Y',strtotime($newstartdate)),
                    )
                    ));

                    if($update_type != 0)$results[date('Y ',strtotime($newstartdate)).'July-Dec'][$username]['expected'] = 1;
                    else $results[date('Y ',strtotime($newstartdate)).'July-Dec'][$username]['expected'] = 0;

                    $results[date('Y ',strtotime($newstartdate)).'July-Dec'][$username]['actual'] = $this->$model->find('count',array(
                    'conditions'=>array(
                    $model.'.created_by'=>$userid,
                    'MONTH('.$model.'.created) BETWEEN ? AND ?'=> array(7,12),
                    'YEAR('.$model.'.created) '=> date('Y',strtotime($newstartdate)),
                    )
                    ));
                }

                if($schedule  == 'Yearly'){
                    $newstartdate = date('Y-01-01',strtotime($startdate));

                    if($update_type != 0)$results[date('Y',strtotime($newstartdate))][$username]['expected'] = 1;
                    else $results[date('Y',strtotime($newstartdate))][$username]['expected'] = 0;

                    $results[date('Y',strtotime($startdate))][$username]['actual'] = $this->$model->find('count',array(
                    'conditions'=>array(
                    $model.'.created_by'=>$userid,
                    'YEAR('.$model.'.created) '=> date('Y',strtotime($newstartdate)),
                    )
                    ));
                }
            }
        }
        return array($results,$users);
    }

    public function _get_fields($custom_table_id = null) {
        $this->loadModel('CustomTable');
        $fieldTypes = $this->CustomTable->customArray['fieldTypes'];
        $displayTypes = $this->CustomTable->customArray['displayTypes'];
        $table = $this->CustomTable->find('first', array('recursive' => - 1, 'conditions' => array('CustomTable.id' => $custom_table_id)));
        $modelName = Inflector::classify($table['CustomTable']['table_name']);
        if($table['CustomTable']['has_many']){
            $hasMany = array();
            foreach (json_decode($table['CustomTable']['has_many'], true) as $hm) {
                $hasMany[$hm['table_name']] = $hm['friendly_name'];
            }
        }else{
            $hasMany = $this->$modelName->hasMany;
            foreach($hasMany as $key => $value){
                $hasMany[$key] = $value['className'];
            }
        }
        $belongsTo = array();
        if($table['CustomTable']['belongs_to']){
            foreach (json_decode($table['CustomTable']['belongs_to'], true) as $key => $value) {
                $belongsTo[$value] = $key;
            }
        }
        foreach (json_decode($table['CustomTable']['fields'], true) as $fields) {
            if ($fields['linked_to'] != - 1) {
                $linkedFields[Inflector::Classify($fields['field_name']) ] = $fields['field_name'];
            }
            if (in_array($fields['field_type'], array(2, 3, 4))) {
                $numberFields[$fields['field_name']] = $fields['field_name'];
            }
            if (in_array($fields['field_type'], array(4, 5, 6))) {
                $dateFields[$fields['field_name']] = $fields['field_name'];
            }
        }
        return array($linkedFields, $numberFields, $dateFields, $belongsTo, $hasMany);
    }

    public function generate_charts() {
        $allFields = $this->_get_fields($this->request->params['named']['custom_table_id']);
        if ($this->request->params['pass'][0]) $ccount = $this->request->params['pass'][0];
        else $ccount = 1;
        if ($this->request->is('post')) {
            $modelName = $this->modelClass;
            $this->loadModel($modelName);
            $txt = array('string', 'text');
            $number = array('boolean', 'integer', 'float');
            $dates = array('date', 'datetime');
            if (in_array($details['type'], $txt) && !in_array($field_name, $unset)) {
                $labelFields[$field_name] = $field_name;
            }
            if (in_array($details['type'], $number) && !in_array($field_name, $unset)) {
                $dataFields[$field_name] = $field_name;
            }
            if (in_array($details['type'], $dates) && !in_array($field_name, $unset)) {
                $datefields[$field_name] = $field_name;
            }
            $find = $this->request->data['Reports'];
            $find = array_shift($find);
            $belongs = $this->$modelName->belongsTo;
            if ($find['lables'] && isset($find['result_type'])) {
                // first get label master
                foreach ($belongs as $className => $details) {
                    if ($find['lables'] == $className) { // ??
                        $lists = $this->$modelName->$className->find('list');
                        foreach ($lists as $key => $name) {
                            if($find['result_type'] == 0){
                                $result[$name] = $this->$modelName->find(
                                'count', array('conditions' => array($modelName . '.' . $details['foreignKey'] => $key)));
                            }
                            if($find['result_type'] == 1){
                                $this->$modelName->virtualFields = array('sumvalue'=>'SUM('.$modelName.'.'.$find['data_field'].')');
                                $rec = $this->$modelName->find(
                                'first',
                                array(
                                'fields'=>array($modelName.'.sumvalue',$modelName.'.sumvalue'),
                                'recursive'=>-1,
                                'limit'=>1,
                                'conditions' => array($modelName . '.' . $details['foreignKey'] => $key)
                                ));
                                if($rec[$modelName]['sumvalue'])$result[$name] = $rec[$modelName]['sumvalue'];
                                else $result[$name] = 0;
                            }
                            if($find['result_type'] == 2){
                                $this->$modelName->virtualFields = array('sumvalue'=>'AVG('.$modelName.'.'.$find['data_field'].')');
                                $rec = $this->$modelName->find(
                                'first',
                                array(
                                'fields'=>array($modelName.'.sumvalue',$modelName.'.sumvalue'),
                                'recursive'=>-1,
                                'limit'=>1,
                                'conditions' => array($modelName . '.' . $details['foreignKey'] => $key)
                                ));
                                if($rec[$modelName]['sumvalue'])$result[$name] = $rec[$modelName]['sumvalue'];
                                else $result[$name] = 0;
                            }
                        }
                    }
                }
            }
        }

        $i = 0;
        foreach ($result as $key => $r) {
            $formChart['labels'][$i] = $key;
            $formChart['data'][$i] = $r;
            $formChart['borderColor'][$i] = $formChart['backgroundColor'][$i] = "#" . str_pad(dechex(rand(0x000000, 0xFFFFFF)), 6, 0, STR_PAD_LEFT);
            $i++;
        }
        $i = 0;
        $resultTypes = array('count', 'sum', 'avg');
        $chartTypes = array('line', 'bar', 'pie', 'doughnut');
        $this->set(array('labelFields' => $allFields[0], 'datefields' => $allFields[1], 'dataFields' => $allFields[2], 'belongsTo' => $allFields[3], 'hasMany' => $allFields[4], 'resultTypes' => $resultTypes, 'ccount' => $ccount));
        $this->set(array('resultTypes' => $resultTypes, 'chartTypes' => $chartTypes));
        $this->set('formChart', $formChart);
        $this->render('/Elements/generate_charts');
    }

    public function _getDisplayField($model = null){
        echo $model;
        exit;
    }

    public function get_default($model = null){
        $this->autoRender = false;
        $this->loadModel($model);
        return $this->$model->displayField;
    }

    public function _table_menu(){
        $this->loadModel('CustomTable');
        $standards = $this->CustomTable->QcDocument->Standard->find('list',array('conditions'=>array('Standard.publish'=>1)));
        $documentTypes = $this->CustomTable->QcDocument->customArray['documentTypes'];
        foreach($standards as $key => $value){
            foreach($documentTypes as $dkey => $documentType){
                $this->CustomTable->virtualFields = array(
                'srct' => $this->_qc_document_access_virtual_field(),
                'user_access' => $this->_custom_table_access_virtual_field()
                );
                $accessConditions = array();
                // if($this->Session->read('User.is_mr') == false){
                //     $accessConditions = array(
                //         'QcDocument.archived !='=>1,
                //         'QcDocument.parent_document_id '=>-1,
                //         'OR'=>array(
                //             'QcDocument.srct >' => 0,
                //             'QcDocument.prepared_by LIKE '=>"%".$this->Session->read('User.employee_id')."%",
                //             'QcDocument.approved_by LIKE '=>"%".$this->Session->read('User.employee_id')."%",
                //         )
                //     );
                // }else{
                //     $accessConditions = array(
                //         'QcDocument.archived !='=>1,
                //         'QcDocument.parent_document_id '=>-1,
                //     );
                // }

                $result = $this->CustomTable->find('all',array(
                'recursive'=>0,
                'fields'=>array('CustomTable.id','CustomTable.name','CustomTable.table_name','CustomTable.table_version','CustomTable.qc_document_id','CustomTable.process_id','CustomTable.srct','CustomTable.user_access'),
                'conditions'=>array(
                'QcDocument.standard_id'=>$key,
                'CustomTable.publish' => 1,
                'QcDocument.document_type'=>$dkey,
                'QcDocument.parent_document_id'=> -1,
                'CustomTable.table_locked' => 0,
                'CustomTable.table_name NOT LIKE' => '%_child_%',
                'OR' => array(
                'CustomTable.user_access >' => 0,
                'QcDocument.departments LIKE ' => '%' . $this->Session->read('User.department_id') . '%',
                'QcDocument.branches LIKE ' => '%' . $this->Session->read('User.branch_id') . '%',
                'QcDocument.user_id LIKE ' => '%' . $this->Session->read('User.id') . '%',
                'QcDocument.editors LIKE ' => '%' . $this->Session->read('User.id') . '%'
                ),
                $accessConditions
                )));
                if($result)$menus["$value"][$documentType] = $result;
            }
        }
        $this->set('menus',$menus);
    }

    public function clean_table_names($tableName = null){
        $tableName = $this->_clean_table_names($tableName);
        return $tableName;
    }

    /**
    * Clean a database field identifier without applying the legacy 25
    * character table-name limit. MySQL identifiers may be up to 64 chars.
    */
    public function _clean_field_names($fieldName = null){
        if(!$fieldName) return $fieldName;
        $fieldName = ltrim(rtrim($fieldName));
        $fieldName = preg_replace('/[\x00-\x1F\x7F]/u', '', $fieldName);
        $fieldName = preg_replace('/[[:^print:]]/', '', $fieldName);
        $fieldName = str_replace(array('/', '-', '&'), '_', $fieldName);
        $fieldName = ltrim(rtrim(strtolower($fieldName)));
        $fieldName = preg_replace('/[^a-z0-9_]+/', '_', $fieldName);
        $fieldName = preg_replace('/_+/', '_', $fieldName);
        $fieldName = preg_replace('/^[^a-z0-9]+/', '', $fieldName);
        return substr(rtrim($fieldName, '_'), 0, 64);
    }

    public function _clean_table_names($tableName = null){
        if($tableName){
            $tableName = ltrim(rtrim($tableName));
            $tableName = preg_replace('/[\x00-\x1F\x7F]/u', '', $tableName);
            $tableName = preg_replace('/[[:^print:]]/', '', $tableName);
            $tableName = str_replace('/', '_', $tableName);
            $tableName = str_replace('-', '_', $tableName);
            $tableName = str_replace('&', '_', $tableName);
            $tableName = ltrim(rtrim(strtolower($tableName)));
            $tableName = preg_replace('/[\@\.\;\()~!@#$%^&*_+" "-]+/', '_', $tableName);
            $tableName = preg_replace('/ */', '', $tableName);
            $tableName = preg_replace('/\\s+/', '_', $tableName);
            $tableName = preg_replace('/-*-/', '_', $tableName);
            $tableName = preg_replace('/_*_/', '_', $tableName);
            $tableName = substr($tableName, 0, 25);
            $tableName = preg_replace('/^([^a-zA-Z0-9])*/', '', $tableName);
            $tableName = rtrim($tableName,"_");
            return $tableName;
        }
    }

    public function save_doc() {
        $this->autoRender = false;
        $local = $this->request->params['named'];
        if (($body_stream = file_get_contents("php://input")) === FALSE) {
            echo __("Bad Request");
        }
        $data = json_decode($body_stream, TRUE);
        if ($data["status"] == 2) {
            $data = json_decode($body_stream, TRUE);
            if($local['tmp']){
                $record_id = $local['record_id'] = 'tmp'. DS . $local['record_id'];
            }else{
                $record_id = $local['record_id'] = $local['record_id'];
            }
            $path_for_save = WWW_ROOT . 'files' . DS . $local['company_id'] . DS . $local['controller'] . DS . $local['record_id'];
            if($local['controller'] == 'qc_documents'){
                if($this->request->params['named']['tmp']){
                    $file_type = $local['filetype'];
                    $file_name = 'blank';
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
                        if (file_put_contents($file_for_save, $new_data,LOCK_EX)) {
                            $qcdoc = $this->QcDocument->find('first', array('recursive' => - 1, 'conditions' => array('QcDocument.id' => $this->request->params['named']['record_id'])));
                            $key = $this->_generate_onlyoffice_key($record_id . date('Ymdhis'));
                            $updates = json_decode($qcdoc['QcDocument']['version_keys'],true);
                            if(is_array($updates)){
                                $last_modified = date('Y-m-d H:i:s');
                                $updates[] = array('version_key'=>$key,'modified'=>$last_modified,'by'=>$local['user']);
                            }else{
                                $last_modified = date('Y-m-d H:i:s');
                                $updates[] = array('version_key'=>$key,'modified'=>$last_modified,'by'=>$local['user']);
                            }
                            $qcdoc['QcDocument']['version_keys'] = json_encode($data['history']);
                            $qcdoc['QcDocument']['file_key'] = $key;
                            $qcdoc['QcDocument']['data_received'] = 'added from save_doc';
                            $qcdoc['QcDocument']['file_status'] = 1;
                            $qcdoc['QcDocument']['last_saved'] = $last_modified;
                            $qcdoc['QcDocument']['version'] = 1;
                            $this->QcDocument->create();
                            $this->QcDocument->save($qcdoc['QcDocument'],false);
                            $json = [
                                "created" => date("Y-m-d H:i:s"),
                                'uid'=>$data['history']['changes'][0]['user']['id'],
                                'name'=>$data['history']['changes'][0]['user']['name'],
                            ];
                            // write the encoded file information to the createdInfo.json file
                            $version = 1;
                            $history_file_for_save = $path_for_save . DS .$fileName.'-hist' . DS . $version;
                            $historyFolder = new Folder($history_file_for_save);
                            $historyFolder->create($history_file_for_save);
                            chmod($history_file_for_save, 0777);
                            file_put_contents($history_file_for_save . DS . "createdInfo.json", json_encode($json, JSON_PRETTY_PRINT));
                        } else {
                        }
                    }
                }else{
                    $this->loadModel('QcDocument');
                    $qcdoc = $this->QcDocument->find('first', array('recursive' => - 1, 'conditions' => array('QcDocument.id' => $this->request->params['named']['record_id'])));
                    $file_type = $qcdoc['QcDocument']['file_type'];
                    $file_name = $qcdoc['QcDocument']['title'];
                    $document_number = $qcdoc['QcDocument']['document_number'];
                    $document_version = $qcdoc['QcDocument']['revision_number'];
                    // save previous file version
                    $fileName = $document_number . '-' . $file_name . '-' . $document_version;
                    $fileName = $this->_clean_table_names($fileName);
                    $fileName = $fileName . '.' . $file_type;
                    $file_for_save = $path_for_save . DS . $fileName;
                    $testfolder = new Folder($path_for_save);
                    $testfolder->create($path_for_save);
                    $version = $qcdoc['QcDocument']['version'];
                    $history_file_for_save = $path_for_save . DS .$fileName.'-hist' . DS . $version;
                    $historyFolder = new Folder($history_file_for_save);
                    $historyFolder->create($history_file_for_save);
                    chmod($path_for_save, 0777);
                    chmod($file_for_save, 0777);
                    chmod($history_file_for_save, 0777);
                    $downloadUri = $data["url"];
                    // update_version if(version to be updated of not);
                    // if($qcdoc['QcDocument']['update_version'] == 1){
                    $preFileName = 'prev' . '.'.$file_type;
                    $url = $preFile_for_save = $history_file_for_save . DS . $preFileName;
                    $url = str_replace('\/','/',$url);
                    // adding diff.zip file
                    if(isset($data["changesurl"])){
                        try{
                            $changesData = file_get_contents($data["changesurl"]);
                            file_put_contents($history_file_for_save. DS . "diff.zip", $changesData, LOCK_EX);
                        }catch(Exception $e){

                        }
                    }

                    // adding prev.ext file
                    $fromFile = new File($file_for_save);
                    $fromFile->copy($preFile_for_save,true);
                    $newHistory = array(
                    'key'=>$data['key'],
                    'version'=>$version,
                    'changes'=> $data['history']['changes'],
                    'serverVersion'=>$data['history']['serverVersion'],
                    'created'=>$data['history']['changes'][0]['created'],
                    'user'=>array(
                    'id'=>$data['history']['changes'][0]['user']['id'],
                    'name'=>$data['history']['changes'][0]['user']['name'],
                    'url'=>$url
                    ),
                    );
                    file_put_contents($history_file_for_save . DS . "changes.json", json_encode($newHistory), LOCK_EX);
                    // adding key.txt file
                    file_put_contents($history_file_for_save . DS . "key.txt", $data['key'], LOCK_EX);
                    $downloadUri = $data["url"];
                    $historyData = $data["changesurl"];
                    $versions = json_decode($qcdoc['QcDocument']['versions'],true);
                    $versions[] = $newHistory;
                    if (file_get_contents($downloadUri) === FALSE) {

                    } else {
                        $new_data = file_get_contents($downloadUri);
                        if (file_put_contents($file_for_save, $new_data,LOCK_EX)) {
                            $key = $this->_generate_onlyoffice_key($record_id . date('Ymdhis'));
                            if(is_array($updates)){
                                $last_modified = date('Y-m-d H:i:s');
                            }else{
                                $last_modified = date('Y-m-d H:i:s');
                            }
                            $qcdoc['QcDocument']['version_keys'] = json_encode($data['history']);
                            $qcdoc['QcDocument']['file_key'] = $key;
                            $qcdoc['QcDocument']['file_status'] = 1;
                            $qcdoc['QcDocument']['last_saved'] = $last_modified;
                            $qcdoc['QcDocument']['version'] = $version + 1;
                            $qcdoc['QcDocument']['versions'] = json_encode($versions);
                            $this->QcDocument->create();
                            if($this->QcDocument->save($qcdoc['QcDocument'],false)){

                            }else{

                            }
                            // update process document
                            $this->loadModel('Process');
                            $process = $this->Process->find('first',array('recursive'=>-1, 'conditions'=>array('Process.qc_document_id'=>$record_id)));
                            if($process){
                                $this->requestAction(array('controller'=>'processes','action'=>'update_process',$process['Process']['id']));
                            }
                            // also update custom table document.
                            $this->loadModel('CustomTable');
                            $customTables = $this->CustomTable->find('list',array('conditions'=>array('CustomTable.qc_document_id'=>$qcdoc['QcDocument']['id'])));
                            if($customTables){
                                foreach($customTables as $custom_table_id => $name){
                                    $qcpfile = WWW_ROOT . 'files' . DS . $local['company_id'] . DS . 'qc_documents' . DS . $qcdoc['QcDocument']['id'] . DS . $fileName;
                                    $tofile = WWW_ROOT . 'files' . DS . $local['company_id'] . DS . 'custom_tables' . DS . $custom_table_id . DS . $fileName;
                                    if (copy($qcpfile, $tofile)) {
                                    } else {

                                    }
                                }
                            }
                        } else {
                        }
                    }
                }
            }else if($local['controller'] == 'processes'){
                $this->loadModel('Process');
                $process = $this->Process->find('first', array('recursive' => - 1, 'conditions' => array('Process.id' => $this->request->params['named']['record_id'])));
                $file_type = $process['Process']['file_type'];
                $file_name = $process['Process']['file_name'];
                $fileName = $file_name;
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
                        $process['Process']['file_key'] = $key;
                        $process['Process']['file_status'] = 1;
                        $process['Process']['last_saved'] = date('Y-m-d H:i:s');
                        $process['Process']['version_keys'] = $process['Process']['version_keys'] . ', ' . $key;
                        $this->Process->create();
                        $this->Process->save($process['Process'],false);
                    } else {
                    }
                }
            }
        }
        echo __("{\"error\":0}");
    }

    public function save_file() {
        $this->autoRender = false;
        $local = $this->request->params['named'];
        if (($body_stream = file_get_contents("php://input")) === FALSE) {
            echo __("Bad Request");
        }
        $data = json_decode($body_stream, TRUE);
        if ($data["status"] == 2) {
            $data = json_decode($body_stream, TRUE);
            $record_id = $this->request->params['named']['record_id'];
            $path_for_save = WWW_ROOT . 'files' . DS . $local['company_id'] . DS . 'files' . DS . $local['record_id'];
            $this->loadModel('File');
            $qcdoc = $this->File->find('first', array('recursive' => - 1, 'conditions' => array('File.id' => $this->request->params['named']['record_id'])));
            $file_type = $qcdoc['QcDocument']['file_type'];
            $file_name = $qcdoc['QcDocument']['title'];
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
                    $updates = json_decode($qcdoc['QcDocument']['version_keys'],true);
                    if(is_array($updates)){
                        $last_modified = date('Y-m-d H:i:s');
                        $updates[] = array('version_key'=>$key,'modified'=>$last_modified,'by'=>$local['user']);
                    }else{
                        $last_modified = date('Y-m-d H:i:s');
                        $updates[] = array('version_key'=>$key,'modified'=>$last_modified,'by'=>$local['user']);
                    }
                    $qcdoc['QcDocument']['version_keys'] = json_encode($data["history"]);
                    $qcdoc['File']['file_key'] = $key;
                    $qcdoc['File']['file_status'] = 1;
                    $qcdoc['File']['last_saved'] = $last_modified;
                    $this->File->create();
                    $this->File->save($qcdoc['file'],false);
                } else {
                }
            }
        }
        echo __("{\"error\":0}");
    }

    public function curl($type = null, $api_controller = null, $path = null,$data = null,$linkedTosWithDisplay = null){
        $this->_require_super_user();
        if(empty($type))$type = $this->request->params['named']['type'];
        if(isset($this->request->data['linkedTosWithDisplay'])) $linkedTosWithDisplay = json_decode($this->request->data['linkedTosWithDisplay']);
        else $linkedTosWithDisplay = isset($this->request->params['named']['linkedTosWithDisplay']) ? json_decode($this->request->params['named']['linkedTosWithDisplay']) : null;
        if(empty($api_controller))$api_controller = $this->request->params['named']['api_controller'];
        if($type == 'post'){
            if(empty($data)){
                if(isset($this->request->data['payload'])) $data = $this->request->data['payload'];
                else if(isset($this->request->params['named']['payload'])) $data = $this->request->params['named']['payload'];
                else $data = isset($this->request->params['named']['data']) ? $this->request->params['named']['data'] : null;
            }
            $controllers = array();
            $aCtrlClasses = App::objects('controller');
            $skip = array('AppController', 'ApprovalsController', 'ApprovalCommentsController', 'CustomTablesController', 'FilesController', 'RecordsController', 'UserSessionsController');
            foreach ($aCtrlClasses as $controller) {
                if (!in_array($controller, $skip)) {
                    $controller = str_replace('Controller', '', $controller);
                    $name = $this->CustomTable->find('first', array('recursive' => 1, 'conditions' => array('CustomTable.table_name LIKE' => "%" . Inflector::underscore($controller)), 'fields' => array('CustomTable.id', 'CustomTable.name', 'CustomTable.table_version')));
                    // Controller names are plural; custom form metadata and the API use
                    // singular CakePHP model names (QcDocument, User, Employee, ...).
                    $modelName = Inflector::classify(Inflector::singularize($controller));
                    if ($name) {
                        $linkedTos[$modelName] = $name['CustomTable']['name'] . " ver " . $name['CustomTable']['table_version'];
                    } else {
                        $linkedTos[$modelName] = $modelName;
                    }
                }
            }
            if(!empty($this->request->params['named']['path']))$path = $this->request->params['named']['path'];
            $str = 'company_id:'.$this->Session->read('User.company_id');
            $path = Configure::read('ApiPath').$api_controller."/".$path."/".$this->Session->read('User.company_id')."/api:false/". $str;
            $response = $this->_curl_post($path,$linkedTos,$data,$linkedTosWithDisplay);
            return $response;
        }
        if($type == 'get'){
            $str = 'company_id:'.$this->Session->read('User.company_id');
            if(!empty($this->request->params['named']['type']))$str1 = '/type:'.$this->request->params['named']['type'];
            $path = Configure::read('ApiPath').$api_controller."/".$path."/".$this->Session->read('User.company_id')."/api:true/". $str.$str1;
            $response = $this->_curl_get($path);
            return $response;
        }
    }

    public function _curl_post($path = null, $linkedTos = null, $data = null,$linkedTosWithDisplay = null){
        $response = array();
        $postdata = array(
        'linkedTos'=>$linkedTos,
        'data'=>$data,
        'linkedTosWithDisplay'=>$linkedTosWithDisplay
        );
        $curl = curl_init();
        curl_setopt_array($curl, array(
        CURLOPT_URL => $path,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => "",
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_SSL_VERIFYPEER => 0,
        CURLOPT_CUSTOMREQUEST => "POST",
        CURLOPT_POSTFIELDS => "------WebKitFormBoundary7MA4YWxkTrZu0gW\r\nContent-Disposition: form-data; name=\"data\"\r\n\r\n".json_encode($postdata)."\r\n------WebKitFormBoundary7MA4YWxkTrZu0gW--",
        CURLOPT_HTTPHEADER => array(
        "authorization: Basic YWJjOjEyMw==",
        "cache-control: no-cache",
        "content-type: multipart/form-data; boundary=----WebKitFormBoundary7MA4YWxkTrZu0gW",
        "postman-token:".base64_encode($this->Session->read('User.company_id')),
        ),
        ));
        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);
        if($err){
            echo __("Error");
        }
        if($response){
            return $response;
        }
    }

    public function _curl_get($path = null){
        $response = array();
        $curl = curl_init();
        $auth = base64_encode('user:'.$this->Session->read('User.company_id'));
        $head ='Authorization: Basic '. $auth;
        curl_setopt_array($curl, array(
        CURLOPT_URL => $path,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => "",
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_SSL_VERIFYPEER => 0,
        CURLOPT_CUSTOMREQUEST => "GET",
        CURLOPT_HTTPHEADER => array(
        ),
        ));
        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);
        if($err){
        }
        if($response){
            return $response;
        }
    }

    public function _file_clean_up(){
        $this->loadModel('File');
        $files = $this->File->find('all',array('conditions'=>array('File.record_id'=>'tmp'), 'fields'=>array('File.id','File.name','File.file_type'),'recursive'=>-1));
        foreach($files as $file){
            $check_files = Configure::read('files') . DS . 'files' . DS . $file['File']['id'] . DS . $file['File']['name'] .'.'.$file['File']['file_type'];
            if(!file_exists($check_files)){
                $this->File->delete($file['File']['id']);
            }
        }
        // remove empty folders
        $file_folder = New Folder(Configure::read('files') . DS . 'files');
        $folders = $file_folder->read();
        foreach($folders[0] as $check_folder){
            $folder_to_check = New Folder(Configure::read('files') . DS . 'files' . DS . $check_folder);
            $check_files = $folder_to_check->read();
            if(count($check_files[1]) == 0){
                //delete folder and also dete file table record
                $this->File->delete($check_folder);
                $folder_to_check->delete();
            }else{
                $file = $this->File->find('count',array('conditions'=>array('File.id'=>$check_folder)));
                if($file == 0){
                    $folder_to_check->delete();
                }
            }
        }
    }

    public function _prepare_update(){
        $this->_file_clean_up();

        $this->cacheAction = false;
        $modelName = $this->modelClass;
        $this->$modelName->CustomTable->virtualFields = array(
        'document_schedule'=>'select schedule_id from qc_documents where qc_documents.id LIKE CustomTable.qc_document_id  LIMIT 1',
        'process_schedule'=>'select schedule_id from processes where processes.id LIKE CustomTable.process_id  LIMIT 1'
        );
        $customTable = $this->$modelName->CustomTable->find('first',array('conditions'=>array('CustomTable.id'=>$this->request->params['named']['custom_table_id']),'recursive'=>-1));
        $lastval = $this->fetch_last_record($modelName, $this->$modelName->displayField, 'DESC',null);
        $this->set('lastval',$lastval);


        if($customTable['CustomTable']['document_schedule'])$schedule_id = $customTable['CustomTable']['document_schedule'];
        if($customTable['CustomTable']['process_schedule'])$schedule_id = $customTable['CustomTable']['process_schedule'];
        $this->loadModel('Schedule');
        $schedule = $this->Schedule->find('first',array('conditions'=>array('Schedule.id'=>$schedule_id),'recursive'=>-1,'fields'=>array('Schedule.id','Schedule.name')));
        if($customTable){
            if($customTable['CustomTable']['publish'] != 1){
                $this->Session->setFlash(__('This table is not yet available for adding data'));
                $this->redirect(array('action' => 'index','custom_table_id'=>$this->request->params['named']['custom_table_id'],'qc_document_id'=>$this->request->params['named']['qc_document_id'],'process_id'=>$this->request->params['process_id']));
            }
            $this->set('customTable',$customTable);
        }else{
            $this->Session->setFlash(__('Unknown table'));
            $this->redirect(array('action' => 'index','custom_table_id'=>$this->request->params['named']['custom_table_id'],'qc_document_id'=>$this->request->params['named']['qc_document_id'],'process_id'=>$this->request->params['process_id']));
        }
        $modelName = $this->modelClass;
        if(!empty($this->request->params['named']['qc_document_id'])){ // treat as qc
            $this->loadModel('QcDocument');
            $qc_document = $this->QcDocument->find('first',array('conditions'=>array('QcDocument.id'=>$this->request->params['named']['qc_document_id'])));
            $file_type = $qc_document['QcDocument']['file_type'];
            $file_name = $file_name_without_ext = $this->_clean_table_names($qc_document['QcDocument']['title']);
            $document_number = $qc_document['QcDocument']['document_number'];
            $document_version = $qc_document['QcDocument']['revision_number'];
            $file_name = $document_number.'-'.$file_name.'-'.$document_version;
            $file_name = $this->_clean_table_names($file_name);
            $file_name = $file_name .'.'.$file_type;
            $file_name_without_ext = $document_number.'-'.$file_name_without_ext.'-'.$document_version;
            $file_name_without_ext = $this->_clean_table_names($file_name_without_ext);
        }

        if(!empty($this->request->params['named']['process_id'])){ // treat as qc
            $this->loadModel('Process');
            $process = $this->Process->find('first',array('conditions'=>array('Process.id'=>$this->request->params['named']['process_id'])));
            $file_type = $process['Process']['file_type'];
            $file_name_without_ext = $process['Process']['name'];
            $file_name = $process['Process']['name'].'.'.$file_type;
        }
        switch ($schedule['Schedule']['name']) {
            case 'Daily':
            $previous_record_date = date('Y-m-d');
            break;
            case 'Weekly':
            $previous_record_date = date('Y-m-d',strtotime('-1 week'));
            break;
            case 'Monthly':
            $previous_record_date = date('Y-m-d',strtotime('-1 month'));
            break;
            case 'Quarterly':
            $previous_record_date = date('Y-m-d',strtotime('-15 days'));
            break;
            case 'Yearly':
            $previous_record_date = date('Y-m-d',strtotime('-1 year'));
            break;
            case 'Half-Yearly':
            $previous_record_date = date('Y-m-d',strtotime('-6 months'));
            break;
            case 'None':
            $previous_record_date = null;
            break;
        }
        if(!empty($customTable['CustomTable']['qc_document_id']) && !isset($this->request->params['named']['qc_document_id'])){
            $this->Session->setFlash(__('Select form first'));
            $this->redirect(array('controller'=>'custom_tables', 'action' => 'index'));
        }else{
            $document = $this->_qc_document_header($this->request->params['named']['qc_document_id']);
        }
        if(!empty($customTable['CustomTable']['process_id']) && !isset($this->request->params['named']['process_id'])){
            $this->Session->setFlash(__('Select form first'));
            $this->redirect(array('controller'=>'custom_tables', 'action' => 'index'));
        }else{
            $process = $this->_process_header($this->request->params['named']['process_id']);
        }
        if(!empty($this->request->params['named']['custom_table_id'])){ // treat as custom forms
            try{
                // check if its a child qc document
                $this->$modelName->CustomTable->virtualFields = array(
                'parent_qc_id'=>'select count(*) from `qc_documents` where `qc_documents`.`id` LIKE CustomTable.qc_document_id'
                );
                $customTable = $this->$modelName->CustomTable->find('first',array('conditions'=>array('CustomTable.id'=>$this->request->params['named']['custom_table_id']),'recursive'=>-1));
            }catch(Exception $e){
            }
            // check if file exists
            // if record schedule is daily and user is adding new record on a same day/ or schedule is monthly and user is adding record again in a same month, load existing file for update
            // find lass added file if schedule is not null
            $this->loadModel('File');
            if($customTable['CustomTable']['parent_qc_id'] == 0){
                if($previous_record_date != null){
                    // if data_update_type == 2, remove created by field
                    if($qc_document['QcDocument']['data_update_type'] ==2 ){
                        $existing_file = $this->File->find('first',array('conditions'=>array(
                        'File.model'=>$this->modelClass,
                        'File.controller' => $this->request->controller,
                        'DATE(File.created)'=> date('Y-m-d',strtotime($previous_record_date))
                        )));
                    }else{
                        $existing_file = $this->File->find('first',array('conditions'=>array(
                        'File.created_by'=>$this->Session->read('User.id'),
                        'File.model'=>$this->modelClass,
                        'File.controller' => $this->request->controller,
                        'DATE(File.created)'=> date('Y-m-d',strtotime($previous_record_date))
                        )));
                    }
                }else{
                    $existing_file = null;
                }
            }else{
                if(isset($this->request->params['named']['parent_record_id']) && ($this->request->params['named']['parent_record_id'] != -1 || $this->request->params['named']['parent_record_id'] != null) ){
                    $findRec = $this->$modelName->find('first',array('recursive'=>-1,'conditions'=>array($modelName.'.parent_id' => $this->request->params['named']['parent_record_id'])));
                    if($findRec[$modelName]['file_id']){
                        $existing_file = $this->File->find('first',array('conditions'=>array('File.id'=>$findRec[$modelName]['file_id'])));
                    }
                }
            }
            if($existing_file){
                return $existing_file;
            }else{
                // delete tmp files
                $files_to_delete = $this->File->find('all',array('conditions'=>array(
                'File.record_id'=>'tmp',
                'File.user_id'=>$this->Session->read('User.id'),
                'File.custom_table_id'=>$customTable['CustomTable']['id']),
                'recursive'=>-1,
                ));

                foreach($files_to_delete as $file_to_delete){
                    unlink(Configure::read('files') . DS . 'files' . $file_to_delete['File']['id'] . 'DS '. $file_to_delete['File']['name'].'.'.$file_to_delete['File']['file_type']);
                    $this->File->delete($file_to_delete['File']['id']);
                }
                if(!empty($this->request->params['named']['qc_document_id'])){
                    $fromFile = Configure::read('files') . DS . 'custom_tables' . DS . $customTable['CustomTable']['id'] . DS . $file_name;
                }
                if(!empty($this->request->params['named']['process_id'])){
                    $fromFile = Configure::read('files') . DS . 'processes' . DS . $this->request->params['named']['process_id'] . DS . $file_name;
                }
                // copy file only if data_type is document or both. Skip copying file of data_type = 1
                if($document['QcDocument']['data_type'] != 1) { // data type is document or both then open for editing.
                    if(file_exists($fromFile)){
                        $data['File']['name'] = $file_name_without_ext;
                        $data['File']['file_type'] = $file_type;
                        $data['File']['file_key'] = $this->_generate_onlyoffice_key($this->request->params['named']['custom_table_id'].date('Ymdhis'));
                        $data['File']['qc_document_id'] = $qc_document['QcDocument']['id'];
                        $data['File']['process_id'] = $process['Process']['id'];
                        $data['File']['custom_table_id'] = $this->request->params['named']['custom_table_id'];
                        $data['File']['model'] = $this->modelClass;
                        $data['File']['controller'] = $this->request->controller;
                        $data['File']['prepared_by'] = $data['File']['modified_by'] = $this->Session->read('User.employee_id');
                        $data['File']['created'] = date('Y-m-d h:i:s');
                        $data['File']['created_by'] = $data['File']['user_id'] = $this->Session->read('User.id');
                        $data['File']['record_id'] = 'tmp';
                        $data['File']['file_status'] = 0;
                        $data['File']['data_received'] = 'added from prepare_update';
                        $this->File->create();
                        if($this->File->save($data, false)){
                            $toFile = Configure::read('files') . DS . 'files' . DS . $this->File->id . DS . $file_name;

                            if(file_exists($toFile))unlink($toFile);

                            $folder = new Folder();
                            $dir = new Folder(Configure::read('files') . DS . 'files' . DS . $this->File->id, true, 0777);

                            if (copy($fromFile, $toFile)) {
                                $data['File']['id'] = $this->File->id;

                                // also delete last unused files
                                // same controller - model - user - last_saved == null
                                // record = tmp
                                $filesToDelete = $this->File->find('all',array('conditions'=>array(
                                'File.controller'=>$this->request->controller,
                                'File.model'=>$this->modelClass,
                                'File.record_id'=>'tmp',
                                'File.user_id'=>$this->Session->read('User.id'),
                                'File.last_saved'=>NULL,
                                'File.id !=' => $this->File->id
                                ),'recursive'=>-1));

                                foreach($filesToDelete as $fileToDelete){
                                    $this->File->delete(array($fileToDelete['File']['id']));
                                    // delete dir
                                    $dirToDelete = new Folder(Configure::read('files') . DS . 'files' . DS . $fileToDelete['File']['id']);
                                    $dirToDelete->delete();

                                }

                                return $data;
                            }else{

                                $this->File->delete(array($this->File->id));
                                $this->Session->setFlash(__('Failed to copy file'));
                                $this->redirect(array('action' => 'index','table_type'=>$this->request->params['named']['table_type']));$this->redirect(array('action' => 'index'));
                            }
                        }
                    }else{
                        // $this->Session->setFlash(__('Unable to copy file.'));
                        // $this->redirect(array('action' => 'index','table_type'=>$this->request->params['named']['table_type']));
                    }
                }else{
                    // open same file in view mode
                    $data['File']['id'] = $customTable['CustomTable']['id'];
                    $data['File']['name'] = $file_name_without_ext;
                    $data['File']['file_type'] = $file_type;
                    $data['File']['file_key'] = $this->_generate_onlyoffice_key($this->request->params['named']['custom_table_id'].date('Ymdhis'));
                    $data['File']['qc_document_id'] = $qc_document['QcDocument']['id'];
                    $data['File']['process_id'] = $process['Process']['id'];
                    $data['File']['custom_table_id'] = $this->request->params['named']['custom_table_id'];
                    $data['File']['model'] = $this->modelClass;
                    $data['File']['controller'] = $this->request->controller;
                    $data['File']['prepared_by'] = $data['File']['modified_by'] = $this->Session->read('User.employee_id');
                    $data['File']['created'] = date('Y-m-d h:i:s');
                    $data['File']['created_by'] = $data['File']['user_id'] = $this->Session->read('User.id');
                    $data['File']['record_id'] = 'tmp';
                    $data['File']['file_status'] = 0;
                    $data['File']['data_received'] = 'added from prepare_update';
                    return $data;
                }
            }
        }
        if(!empty($customTable['CustomTable']['qc_document_id']) && !isset($this->request->params['named']['qc_document_id'])){
            $this->Session->setFlash(__('Select form first'));
            $this->redirect(array('controller'=>'custom_tables', 'action' => 'index'));
        }else{
            $document = $this->_qc_document_header($this->request->params['named']['qc_document_id']);
        }

        if(!empty($customTable['CustomTable']['process_id']) && !isset($this->request->params['named']['process_id'])){
            $this->Session->setFlash(__('Select form first'));
            $this->redirect(array('controller'=>'custom_tables', 'action' => 'index'));
        }else{
            $process = $this->_process_header($this->request->params['named']['process_id']);
        }
    }

    public function _json(){
        $this->loadModel('CustomTable');
        $load = array();
        $linkedTables = $this->CustomTable->find('all',array(
        'recursive'=>0,
        'fields'=>array(
        'CustomTable.id',
        'CustomTable.name',
        'CustomTable.table_name',
        'CustomTable.field_name',
        'CustomTable.field_value',
        'QcDocument.id',
        'QcDocument.parent_document_id',
        'QcDocument.title',
        ),
        'conditions'=>array(
        'CustomTable.table_type !=' => 2,
        'CustomTable.soft_delete' => 0,
        'CustomTable.company_id' => $this->Session->read('User.company_id'),
        'OR' => array('TRIM(CustomTable.custom_table_id)' => '', 'CustomTable.custom_table_id' => null),
        'QcDocument.parent_document_id' => $this->request->params['named']['qc_document_id'],
        )));
        $t = 0;
        foreach($linkedTables as $linkedTable){
            if($this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass][$linkedTable['CustomTable']['field_name']] == $linkedTable['CustomTable']['field_value']){
                $load[$t]['custom_table_id'] = $linkedTable['CustomTable']['id'];
                $load[$t]['qc_document_id'] = $linkedTable['QcDocument']['id'];
                $load[$t]['name'] = $linkedTable['QcDocument']['title'];
                $load[$t]['table_name'] = $linkedTable['CustomTable']['table_name'];
                $load[$t]['action'] = 'add';
            }else{
                $load[$t]['custom_table_id'] = $linkedTable['CustomTable']['id'];
                $load[$t]['qc_document_id'] = $linkedTable['QcDocument']['id'];
                $load[$t]['name'] = $linkedTable['QcDocument']['title'];
                $load[$t]['table_name'] = $linkedTable['CustomTable']['table_name'];
                $load[$t]['action'] = 'index';
            }
            $t++;
        }
        $this->set('loadLinkedTables',$load);
    }
    private function _can_view_dashboard_approval($record, $modelName = null, $named = null) {
        $userId = $this->Session->read('User.id');
        $companyId = $this->Session->read('User.company_id');
        $access = $this->request->data['Access'] ?? array();
        $named = $named ?? ($this->request->params['named'] ?? array());
        $approvalId = $named['approval_id'] ?? null;
        $commentId = $named['approval_comment_id'] ?? null;
        if (!$this->request->is('post') || !$userId || !$companyId || empty($record['id'])
            || ($record['company_id'] ?? null) !== $companyId
            || !in_array($access['skip_access_check'] ?? null, array(1, '1'), true)
            || ($access['allow_access_user'] ?? null) !== $userId
            || !is_string($approvalId) || $approvalId === ''
            || ($commentId !== null && (!is_string($commentId) || $commentId === ''))) {
            return false;
        }

        $recipients = array_values(array_unique(array_filter(array($userId, $this->Session->read('User.employee_id')))));
        $conditions = array(
            'Approval.id' => $approvalId,
            'Approval.company_id' => $companyId,
            'Approval.model_name' => $modelName ?? $this->modelClass,
            'Approval.record' => $record['id'],
            'Approval.soft_delete' => 0,
        );
        if ($commentId === null) {
            $conditions['Approval.user_id'] = $recipients;
            $conditions['AND'] = array(
                array('OR' => array('Approval.approval_status' => 0, 'Approval.approval_status IS NULL')),
                array('OR' => array('Approval.status' => 0, 'Approval.status IS NULL')),
            );
        }
        $this->loadModel('Approval');
        if (!$this->Approval->find('count', array('recursive' => -1, 'conditions' => $conditions))) {
            return false;
        }
        if ($commentId === null) {
            return true;
        }

        $this->loadModel('ApprovalComment');
        return $this->ApprovalComment->find('count', array('recursive' => -1, 'conditions' => array(
            'ApprovalComment.id' => $commentId,
            'ApprovalComment.approval_id' => $approvalId,
            'ApprovalComment.company_id' => $companyId,
            'ApprovalComment.user_id' => $recipients,
            'ApprovalComment.soft_delete' => 0,
            'ApprovalComment.response IS NULL',
            'OR' => array('ApprovalComment.response_status' => 0, 'ApprovalComment.response_status IS NULL'),
        ))) > 0;
    }

    private function _can_view_approval_parent($record) {
        $access = $this->request->data['Access'] ?? array();
        $userId = $this->Session->read('User.id');
        $companyId = $this->Session->read('User.company_id');
        if ($this->action !== 'view' || !$this->request->is('post') || !$this->request->is('ajax')
            || !$userId || !$companyId || empty($record['id']) || (int)($record['soft_delete'] ?? 0) !== 0
            || ($record['company_id'] ?? null) !== $companyId
            || !in_array($access['skip_access_check'] ?? null, array(1, '1'), true)
            || ($access['allow_access_user'] ?? null) !== $userId) {
            return false;
        }

        $context = $this->Session->read('ApprovalParentPreview.' . $this->modelClass . '.' . $record['id']);
        if (!$context || ($record['custom_table_id'] ?? null) !== $context['parentTableId']) {
            return false;
        }
        $childModel = $context['childModel'];
        if (!$this->_can_view_dashboard_approval(array('id' => $context['childId'], 'company_id' => $companyId),
            $childModel, $context)) {
            return false;
        }

        $child = ClassRegistry::init($childModel);
        return $child && $child->find('count', array('recursive' => -1, 'conditions' => array(
            $childModel . '.id' => $context['childId'],
            $childModel . '.company_id' => $companyId,
            $childModel . '.custom_table_id' => $context['childTableId'],
            $childModel . '.parent_id' => $record['id'],
            $childModel . '.soft_delete' => 0,
        ))) > 0;
    }

    public function _view(){
        if($this->Session->read('User.is_mr') == false && $this->Session->read('User.is_view_all') == false){
            if(
            $this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass]['prepared_by'] != $this->Session->read('User.employee_id') ||
            $this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass]['modified_by'] != $this->Session->read('User.employee_id') ||
            $this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass]['approved_by'] != $this->Session->read('User.employee_id') ||
            $this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass]['created_by'] != $this->Session->read('User.id')
            ){
                if($this->request->controller != 'qc_documents' && isset($this->request->params['named']['custom_table_id'])){

                    if(isset($this->request->params['named']['custom_table_id'])){
                        $this->_customtableacces();
                    }else{
                        $this->Session->setFlash(__('You are not authorized to view this section :00'), 'default', array('class' => 'alert alert-danger'));
                        $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$this->action));
                    }
                }
            }
        }else if($this->Session->read('User.is_mr') == false && $this->Session->read('User.is_view_all') == true){
            $record = $this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass];
            $assignedBranches = (array)json_decode((string)$this->Session->read('User.assigned_branches'), true);
            if ($record['branchid'] != $this->Session->read('User.branch_id')
                && !in_array($record['branchid'], $assignedBranches)
                && !$this->_can_view_dashboard_approval($record)) {
                if ($this->_can_view_approval_parent($record)) {
                    $this->set(array('approvalParentPreview' => true, 'linkedTables' => array(),
                        'loadLinkedTables' => array(), 'approval' => array(), 'approvals' => array(),
                        'approvalComments' => array()));
                    return;
                }
                // allow user to edit profile
                if(
                ($this->request->controller == 'employees' && $this->request->params['pass'][0] == $this->Session->read('User.employee_id')) ||
                $this->request->controller == 'qc_documents'
                ){

                }else{
                    $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
                    $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$this->action,'01'));
                }
            }
        }
        // check if this document has linked documents with table
        $this->loadModel('CustomTable');
        $linkedTables = $this->CustomTable->find('all',array(
        'recursive'=>0,
        'fields'=>array(
        'CustomTable.id',
        'CustomTable.name',
        'CustomTable.table_name',
        'CustomTable.field_name',
        'CustomTable.field_value',
        'QcDocument.id',
        'QcDocument.parent_document_id',
        'QcDocument.title',
        ),
        'conditions'=>array(
        'CustomTable.table_type !=' => 2,
        'CustomTable.soft_delete' => 0,
        'CustomTable.company_id' => $this->Session->read('User.company_id'),
        'OR' => array('TRIM(CustomTable.custom_table_id)' => '', 'CustomTable.custom_table_id' => null),
        'QcDocument.parent_document_id' => $this->request->params['named']['qc_document_id'],
        )));
        $t = 0;
        foreach($linkedTables as $linkedTable){
            if($this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass][$linkedTable['CustomTable']['field_name']] == $linkedTable['CustomTable']['field_value']){
                $load[$t]['custom_table_id'] = $linkedTable['CustomTable']['id'];
                $load[$t]['qc_document_id'] = $linkedTable['QcDocument']['id'];
                $load[$t]['name'] = $linkedTable['QcDocument']['title'];
                $load[$t]['table_name'] = $linkedTable['CustomTable']['table_name'];
                $load[$t]['action'] = 'add';
            }else{
                $load[$t]['custom_table_id'] = $linkedTable['CustomTable']['id'];
                $load[$t]['qc_document_id'] = $linkedTable['QcDocument']['id'];
                $load[$t]['name'] = $linkedTable['QcDocument']['title'];
                $load[$t]['table_name'] = $linkedTable['CustomTable']['table_name'];
                $load[$t]['action'] = 'index';
            }
            $t++;
        }
        $this->set('loadLinkedTables',$load);
    }

    public function _update_belongTos($data = null){
        try{
            foreach($data['belongsTos'] as $bModel => $belongsToData){
                $modelName = $this->modelClass;
                foreach($this->$modelName->belongsTo as $mname => $details){
                    if($details['className'] == $bModel){
                        //Field from main form
                        $fieldFromMainForm = $data[$modelName][$details['foreignKey']];
                        if($details['foreignKey'] != 'qc_document_id'){
                            $this->loadModel($bModel);
                            $bModelRecord = $this->$bModel->find('first',array('recursive'=>-1,'conditions'=>array($bModel.'.id'=>$fieldFromMainForm)));
                            if(is_array($belongsToData) && is_array($bModelRecord[$bModel])){
                                $dataarray[$bModel] = array_merge($bModelRecord[$bModel],$belongsToData);
                                $this->$bModel->create();
                                $this->$bModel->save($dataarray[$bModel],false);
                            }
                        }
                    }
                }
            }
        }catch(Exception $e){

        }
    }

    private function _is_assigned_approval_user($modelName, $recordId, $stepId = null){
        if(empty($recordId)) return false;
        $this->loadModel('Approval');
        $conditions = array(
        'Approval.model_name' => $modelName,
        'Approval.record' => $recordId,
        'Approval.user_id' => array($this->Session->read('User.id'), $this->Session->read('User.employee_id')),
        'OR' => array(
        array('Approval.approval_status' => 0),
        array('Approval.approval_status' => null)
        )
        );
        if(!empty($stepId)) $conditions['Approval.approval_step_id'] = $stepId;

        $approvalId = !empty($this->request->params['named']['approval_id']) ? $this->request->params['named']['approval_id'] : null;
        if(empty($approvalId) && !empty($this->request->data['ApprovalComment']['approval_id'])) $approvalId = $this->request->data['ApprovalComment']['approval_id'];
        if(empty($approvalId) && !empty($this->request->data['Approval'][$modelName]['approval_id'])) $approvalId = $this->request->data['Approval'][$modelName]['approval_id'];
        if(empty($approvalId) && !empty($this->request->data['Approval'][$modelName][$modelName]['approval_id'])) $approvalId = $this->request->data['Approval'][$modelName][$modelName]['approval_id'];
        if(!empty($approvalId)) $conditions['Approval.id'] = $approvalId;

        return $this->Approval->find('count', array('recursive' => -1, 'conditions' => $conditions)) > 0;
    }

    private function _is_current_approval_respondent($modelName, $record){
        $userId = $this->Session->read('User.id');
        $companyId = $this->Session->read('User.company_id');
        if(!$userId || !$companyId || empty($record['id']) || empty($record['approval_step_id'])) return false;

        $this->loadModel('Approval');
        $conditions = array(
            'Approval.model_name' => $modelName,
            'Approval.record' => $record['id'],
            'Approval.company_id' => $companyId,
            'Approval.soft_delete' => 0
        );
        $latest = $this->Approval->find('first', array(
            'recursive' => -1,
            'fields' => array('Approval.approval_cycle'),
            'conditions' => $conditions,
            'order' => array('Approval.approval_cycle' => 'DESC')
        ));
        if(empty($latest['Approval'])) return false;

        $conditions += array(
            'Approval.approval_cycle' => $latest['Approval']['approval_cycle'],
            'Approval.approval_step_id' => $record['approval_step_id'],
            'Approval.user_id' => $userId,
            'Approval.approval_mode' => 1,
            'OR' => array('Approval.approval_status' => 0, 'Approval.approval_status IS NULL')
        );
        return $this->Approval->find('count', array('recursive' => -1, 'conditions' => $conditions)) > 0;
    }

    private function _custom_field_editors($field){
        $editors = isset($field['who_can_edit']) ? $field['who_can_edit'] : array();
        for($decodePass = 0; $decodePass < 3 && is_string($editors); $decodePass++){
            $decodedEditors = json_decode($editors, true);
            if(json_last_error() !== JSON_ERROR_NONE) break;
            $editors = $decodedEditors;
        }
        if(!is_array($editors)) return array();
        return array_values(array_filter($editors, function($editor){ return $editor !== '' && $editor !== 0 && $editor !== '0'; }));
    }

    private function _custom_field_editor_group($field, $scope){
        $groupIds = $field['who_can_edit_'.$scope] ?? array();
        for($decodePass = 0; $decodePass < 3 && is_string($groupIds); $decodePass++){
            $decodedGroupIds = json_decode($groupIds, true);
            if(json_last_error() !== JSON_ERROR_NONE) break;
            $groupIds = $decodedGroupIds;
        }
        if(!is_array($groupIds)) return array();
        return array_values(array_filter($groupIds, function($groupId){
            return $groupId !== '' && $groupId !== 0 && $groupId !== '0' && $groupId !== -1 && $groupId !== '-1';
        }));
    }

    private function _current_user_can_edit_custom_field($field, $record, $isRespondent = false){
        $editors = $this->_custom_field_editors($field);
        $designations = $this->_custom_field_editor_group($field, 'designations');
        $departments = $this->_custom_field_editor_group($field, 'departments');
        if(empty($editors) && empty($designations) && empty($departments)) return true;
        $userId = $this->Session->read('User.id');
        $employeeId = $this->Session->read('User.employee_id');
        $departmentId = $this->Session->read('User.department_id');
        if (!empty($departmentId) && in_array($departmentId, $departments, true)) return true;
        $designationId = $this->Session->read('User.designation_id');
        if(!empty($designationId) && in_array($designationId, $designations)) return true;
        $roleFlags = array('role:publisher'=>'is_publisher', 'role:admin'=>'is_mr', 'role:hod'=>'is_hod');
        foreach($editors as $editor){
            if(!is_string($editor)) continue;
            if($editor === 'approval:respondent'){
                if($isRespondent) return true;
                continue;
            }
            if(isset($roleFlags[$editor]) && (int)$this->Session->read('User.'.$roleFlags[$editor]) === 1) return true;
            if($editor === 'role:super_admin' && $this->_is_super_user()) return true;
            if(strpos($editor, 'role:') === 0) continue;
            if($editor === 'created_by' && !empty($record['created_by']) && $record['created_by'] == $userId) return true;
            if($editor === 'prepared_by' && !empty($record['prepared_by']) && in_array($record['prepared_by'], array($employeeId, $userId))) return true;
            if($editor === 'approved_by' && !empty($record['approved_by']) && in_array($record['approved_by'], array($employeeId, $userId))) return true;
            if(!empty($record[$editor]) && in_array($record[$editor], array($employeeId, $userId))) return true;
        }
        return false;
    }

    private function _restricted_add_fields($fields){
        if(is_string($fields)) $fields = json_decode($fields, true);
        $record = array(
            'created_by' => $this->Session->read('User.id'),
            'prepared_by' => $this->Session->read('User.employee_id')
        );
        foreach((array)$fields as $field){
            if(empty($field['field_name']) || empty($field['session_value']) || empty($field['linked_to'])) continue;
            $linkedModel = Inflector::classify(Inflector::singularize(trim($field['linked_to'])));
            if($linkedModel === 'Employee' || $linkedModel === 'User'){
                $record[$field['field_name']] = $this->Session->read($linkedModel === 'Employee' ? 'User.employee_id' : 'User.id');
            }
        }
        $restricted = array();
        foreach((array)$fields as $field){
            if(!empty($field['field_name']) && !$this->_current_user_can_edit_custom_field($field, $record)){
                $restricted[$field['field_name']] = $field;
            }
        }
        return $restricted;
    }

    private function _enforce_child_custom_field_editor_rules($modelName, &$submittedData, $existingData){
        if(empty($existingData) || empty($this->$modelName->useTable)) return;
        $this->loadModel('CustomTable');
        $customTable = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'fields' => array('CustomTable.fields'),
            'conditions' => array('CustomTable.table_name' => $this->$modelName->useTable,
                'CustomTable.company_id' => $this->Session->read('User.company_id'))
        ));
        $fields = !empty($customTable['CustomTable']['fields']) ? json_decode($customTable['CustomTable']['fields'], true) : array();
        if(!is_array($fields)) return;
        $isRespondent = strpos($customTable['CustomTable']['fields'], 'approval:respondent') !== false
            && $this->_is_current_approval_respondent($modelName, $existingData);
        foreach($this->_physical_date_range_fields($fields) as $field){
            if(empty($field['field_name']) || $this->_current_user_can_edit_custom_field($field, $existingData, $isRespondent)) continue;
            $fieldName = $field['field_name'];
            if(array_key_exists($fieldName, $existingData)) $submittedData[$fieldName] = $existingData[$fieldName];
            else unset($submittedData[$fieldName]);
        }
    }

    private function _child_row_has_user_data($row, $customTableId = null){
        $ignored = array_flip(array(
        'id', 'custom_table_id', 'parent_id', 'qc_document_id', 'process_id',
        'file_id', 'file_key', 'additional_files', 'created', 'created_by',
        'modified', 'modified_by', 'prepared_by', 'approved_by', 'branchid',
        'departmentid', 'company_id', 'publish', 'record_status',
        'status_user_id', 'approval_step_id', 'soft_delete'
        ));
        $sessionFields = array();
        if(!empty($customTableId)){
            $this->loadModel('CustomTable');
            $customTable = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'fields' => array('CustomTable.fields'),
            'conditions' => array('CustomTable.id' => $customTableId)
            ));
            $fields = !empty($customTable['CustomTable']['fields']) ? json_decode($customTable['CustomTable']['fields'], true) : array();
            foreach((array)$fields as $field){
                if(!empty($field['session_value']) && !empty($field['field_name'])) $sessionFields[$field['field_name']] = true;
            }
        }
        foreach((array)$row as $field => $value){
            if(isset($ignored[$field]) || isset($sessionFields[$field])) continue;
            if(is_array($value)){
                if(array_key_exists('tmp_name', $value)){
                    if(!empty($value['tmp_name'])) return true;
                    continue;
                }
                foreach($value as $item){
                    if($item !== '' && $item !== null) return true;
                }
            }elseif($value !== '' && $value !== null){
                return true; // Numeric/string zero is a valid radio or checkbox value.
            }
        }
        return false;
    }

    private function _insert_generated_child_record($modelName, $data){
        if(empty($this->$modelName) || !is_array($data)) return false;
        $model = $this->$modelName;
        $dataSource = $model->getDataSource();
        $tableName = $dataSource->fullTableName($model);
        $columnRows = $model->query('SHOW COLUMNS FROM '.$tableName);
        $columns = array();
        foreach((array)$columnRows as $columnRow){
            foreach((array)$columnRow as $columnDetails){
                if(is_array($columnDetails) && !empty($columnDetails['Field'])) $columns[$columnDetails['Field']] = $columnDetails;
            }
        }
        if(empty($columns)){
            CakeLog::write('error', 'Generated child fallback '.$modelName.' could not extract database columns. Database: '.$dataSource->lastError());
            return false;
        }

        // Keep the live table synchronized with the saved child-field JSON. This
        // also repairs older rebuilds that left removed/default fields behind.
        $customTableId = !empty($data['custom_table_id']) ? $data['custom_table_id'] : null;
        if($customTableId){
            $this->loadModel('CustomTable');
            $customTable = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'fields' => array('CustomTable.fields'),
            'conditions' => array('CustomTable.id' => $customTableId)
            ));
            $configuredFields = !empty($customTable['CustomTable']['fields']) ? json_decode($customTable['CustomTable']['fields'], true) : array();
            $configuredColumns = array();
            foreach((array)$configuredFields as $configuredField){
                if(!empty($configuredField['field_name'])) $configuredColumns[$configuredField['field_name']] = true;
            }
            $reservedColumns = array_flip(array(
            'id','sr_no','qc_document_id','process_id','custom_table_id','file_id','file_key','parent_id',
            'additional_files','publish','record_status','status_user_id','approval_step_id','created_by',
            'created','modified_by','approved_by','prepared_by','modified','soft_delete','branchid',
            'departmentid','company_id'
            ));
            foreach(array_keys($columns) as $columnName){
                if(isset($reservedColumns[$columnName]) || isset($configuredColumns[$columnName])) continue;
                $model->query('ALTER TABLE '.$tableName.' DROP `'.$columnName.'`');
                unset($columns[$columnName]);
            }
        }

        $insertData = array_intersect_key($data, $columns);
        if(isset($columns[$model->primaryKey]) && empty($insertData[$model->primaryKey])){
            $insertData[$model->primaryKey] = CakeText::uuid();
        }
        if(empty($insertData)) return false;

        $fields = array_keys($insertData);
        $values = array_values($insertData);
        $saved = $dataSource->create($model, $fields, $values);
        if(!$saved) CakeLog::write('error', 'Generated child fallback '.$modelName.' insert failed. Insert fields='.implode(',', $fields).'. Database: '.$dataSource->lastError());
        if($saved && !empty($insertData[$model->primaryKey])) $model->id = $insertData[$model->primaryKey];
        return $saved;
    }

    private function _enforce_approval_step_field_rules($modelName, $existingRecord = array()){
        if(empty($this->$modelName->useTable) || empty($this->request->data[$modelName])) return;

        $this->loadModel('CustomTable');
        $customTable = $this->CustomTable->find('first', array(
            'recursive' => -1,
            'fields' => array('CustomTable.fields'),
            'conditions' => array('CustomTable.table_name' => $this->$modelName->useTable,
                'CustomTable.company_id' => $this->Session->read('User.company_id'))
        ));
        if(empty($customTable['CustomTable']['fields'])) return;

        $stepId = '';
        if(!empty($existingRecord[$modelName]['approval_step_id'])) $stepId = $existingRecord[$modelName]['approval_step_id'];
        elseif(!empty($this->request->data[$modelName]['approval_step_id'])) $stepId = $this->request->data[$modelName]['approval_step_id'];
        elseif(!empty($this->request->data['Approval'][$modelName]['approval_step_id'])) $stepId = $this->request->data['Approval'][$modelName]['approval_step_id'];

        $fields = json_decode($customTable['CustomTable']['fields'], true);
        if(!is_array($fields)) return;
        $protectedFields = array();
        $fields = $this->_physical_date_range_fields($fields);
        $senderLockCanEdit = null;
        $isRespondent = $this->action === 'edit' && !empty($existingRecord[$modelName])
            && strpos($customTable['CustomTable']['fields'], 'approval:respondent') !== false
            && $this->_is_current_approval_respondent($modelName, $existingRecord[$modelName]);
        foreach($fields as $field){
            if(empty($field['field_name'])) continue;
            $protectField = false;
            if($this->action == 'edit' && !empty($existingRecord[$modelName]) && !$this->_current_user_can_edit_custom_field($field, $existingRecord[$modelName], $isRespondent)) $protectField = true;
            if(!empty($stepId) && !empty($field['approval_step_rules'])){
                $rules = $field['approval_step_rules'];
                for($decodePass = 0; $decodePass < 3 && is_string($rules); $decodePass++){
                    $decodedRules = json_decode($rules, true);
                    if(json_last_error() !== JSON_ERROR_NONE) break;
                    $rules = $decodedRules;
                }
                if(is_array($rules) && isset($rules[$stepId]) && in_array($rules[$stepId], array('readonly', 'hidden'), true)) $protectField = true;
            }
            if($this->action == 'edit' && !empty($field['lock_for_sender'])){
                if($senderLockCanEdit === null){
                    $recordId = !empty($existingRecord[$modelName]['id']) ? $existingRecord[$modelName]['id'] : null;
                    $senderLockCanEdit = $this->_is_assigned_approval_user($modelName, $recordId, $stepId);
                }
                if(!$senderLockCanEdit) $protectField = true;
            }
            if(!$protectField) continue;

            $fieldName = $field['field_name'];
            $protectedFields[$fieldName] = true;
            if(isset($existingRecord[$modelName]) && array_key_exists($fieldName, $existingRecord[$modelName])){
                $this->request->data[$modelName][$fieldName] = $existingRecord[$modelName][$fieldName];
            }else{
                // On add, a configured session value was populated server-side and is
                // trusted even when the visible control is locked or hidden.
                $sessionKeys = array('Employee'=>'employee_id', 'User'=>'id', 'Branch'=>'branch_id', 'Department'=>'department_id', 'Designation'=>'designation_id');
                $linkedModel = !empty($field['linked_to']) ? Inflector::classify(Inflector::singularize(trim($field['linked_to']))) : '';
                $sessionValue = ($this->action == 'add' && !empty($field['session_value']) && !empty($sessionKeys[$linkedModel])) ? $this->Session->read('User.'.$sessionKeys[$linkedModel]) : null;
                if($sessionValue !== null && $sessionValue !== '') $this->request->data[$modelName][$fieldName] = $sessionValue;
                else unset($this->request->data[$modelName][$fieldName]);
            }
        }
        return $protectedFields;
    }

    private function _apply_session_field_defaults($modelName){
        if($this->action != 'add' || empty($this->request->data[$modelName])) return;
        $customTableId = !empty($this->request->params['named']['custom_table_id']) ? $this->request->params['named']['custom_table_id'] : null;
        if(empty($customTableId) && !empty($this->request->data[$modelName]['custom_table_id'])) $customTableId = $this->request->data[$modelName]['custom_table_id'];
        if(empty($customTableId)) return;

        $this->loadModel('CustomTable');
        $customTable = $this->CustomTable->find('first', array(
        'recursive' => -1,
        'fields' => array('CustomTable.fields'),
        'conditions' => array('CustomTable.id' => $customTableId)
        ));
        $fields = !empty($customTable['CustomTable']['fields']) ? json_decode($customTable['CustomTable']['fields'], true) : array();
        if(!is_array($fields)) return;

        $sessionKeys = array(
        'Employee' => 'employee_id',
        'User' => 'id',
        'Branch' => 'branch_id',
        'Department' => 'department_id',
        'Designation' => 'designation_id'
        );
        foreach($fields as $field){
            if(empty($field['session_value']) || empty($field['field_name']) || empty($field['linked_to'])) continue;
            $linkedModel = Inflector::classify(Inflector::singularize(trim($field['linked_to'])));
            if(empty($sessionKeys[$linkedModel])) continue;
            $sessionValue = $this->Session->read('User.'.$sessionKeys[$linkedModel]);
            if($sessionValue !== null && $sessionValue !== '') $this->request->data[$modelName][$field['field_name']] = $sessionValue;
        }

        // Child forms are submitted as hasMany row arrays inside the main form.
        // Apply the same trusted defaults server-side so the value is retained even
        // when a browser widget does not submit its visually selected option.
        foreach((array)$this->$modelName->hasMany as $childModel => $association){
            if(empty($this->request->data[$childModel]) || !is_array($this->request->data[$childModel])) continue;
            foreach($this->request->data[$childModel] as $rowIndex => $childRow){
                if(!is_array($childRow) || empty($childRow['custom_table_id'])) continue;
                $childTable = $this->CustomTable->find('first', array(
                'recursive' => -1,
                'fields' => array('CustomTable.fields'),
                'conditions' => array('CustomTable.id' => $childRow['custom_table_id'])
                ));
                $childFields = !empty($childTable['CustomTable']['fields']) ? json_decode($childTable['CustomTable']['fields'], true) : array();
                if(!is_array($childFields)) continue;
                foreach($childFields as $childField){
                    if(empty($childField['session_value']) || empty($childField['field_name']) || empty($childField['linked_to'])) continue;
                    $linkedModel = Inflector::classify(Inflector::singularize(trim($childField['linked_to'])));
                    if(empty($sessionKeys[$linkedModel])) continue;
                    $sessionValue = $this->Session->read('User.'.$sessionKeys[$linkedModel]);
                    if($sessionValue !== null && $sessionValue !== '') $this->request->data[$childModel][$rowIndex][$childField['field_name']] = $sessionValue;
                }
            }
        }
    }

    /** Resolve the same assigned/default workflow for configuration and rule enforcement. */
    protected function _availability_approval_steps($table){
        if(empty($table)) return array();
        $this->loadModel('ApprovalProcess');
        $this->loadModel('ApprovalStep');
        if(!isset($this->ApprovalProcess, $this->ApprovalStep)) return array();
        $companyId = $this->Session->read('User.company_id');
        if(!empty($table['custom_table_id'])){
            $this->loadModel('CustomTable');
            $parent = $this->CustomTable->find('first',array('recursive'=>-1,
                'fields'=>array('CustomTable.id','CustomTable.approval_process_id'),
                'conditions'=>array('CustomTable.id'=>$table['custom_table_id'],'CustomTable.company_id'=>$companyId)));
            if(empty($parent['CustomTable'])) return array();
            $table = $parent['CustomTable'];
        }
        // Legacy assigned processes have NULL publish but are used by the approval engine.
        $conditions = array('ApprovalProcess.company_id'=>$companyId,'ApprovalProcess.soft_delete'=>0,
            'OR'=>array('ApprovalProcess.publish'=>1,'ApprovalProcess.publish IS NULL'));
        $processId = trim((string)($table['approval_process_id'] ?? ''));
        if(!in_array($processId, array('', '0', '-1'), true)){
            $conditions['ApprovalProcess.id'] = $processId;
            $process = $this->ApprovalProcess->find('first',array('recursive'=>-1,'fields'=>array('ApprovalProcess.id'),'conditions'=>$conditions));
        }else{
            $process = array();
            if(!empty($table['id'])) $process = $this->ApprovalProcess->find('first',array('recursive'=>-1,
                'fields'=>array('ApprovalProcess.id'),'conditions'=>array_merge($conditions,array('ApprovalProcess.applicable_to LIKE'=>'%'.$table['id'].'%'))));
            if(empty($process)) $process = $this->ApprovalProcess->find('first',array('recursive'=>-1,
                'fields'=>array('ApprovalProcess.id'),'conditions'=>array_merge($conditions,array('ApprovalProcess.sr_no'=>1))));
        }
        if(empty($process['ApprovalProcess']['id'])) return array();
        return $this->ApprovalStep->find('all',array('recursive'=>-1,
            'fields'=>array('ApprovalStep.id','ApprovalStep.title','ApprovalStep.process_step'),
            'conditions'=>array('ApprovalStep.approval_process_id'=>$process['ApprovalProcess']['id'],
                'ApprovalStep.company_id'=>$companyId,'ApprovalStep.publish'=>1,'ApprovalStep.soft_delete'=>0),
            'order'=>array('ApprovalStep.process_step'=>'ASC')));
    }

    protected function _availability_actor($record = array(), $table = array()){
        $actor = array('id'=>$this->Session->read('User.id'), 'department_id'=>$this->Session->read('User.department_id'), 'designation_id'=>$this->Session->read('User.designation_id'));
        // Use the saved step; never a posted next-step selector or hidden field.
        $actor['approval_step_id'] = !empty($record['approval_step_id']) ? $record['approval_step_id'] : '';
        if($actor['approval_step_id'] === ''){
            $steps = $this->_availability_approval_steps($table);
            if(!empty($steps[0]['ApprovalStep']['id'])) $actor['approval_step_id'] = $steps[0]['ApprovalStep']['id'];
        }
        return $actor;
    }

    /** Independent child Add/Edit endpoints must honour the saved parent configuration. */
    protected function _guard_configured_child_write($modelName, $table, $existingRecord){
        if(empty($table['custom_table_id']) || !isset($table['table_type']) || (int)$table['table_type'] !== 2) return;
        $parent = $this->CustomTable->find('first', array('recursive'=>-1,
            'fields'=>array('CustomTable.id','CustomTable.fields','CustomTable.tab_settings','CustomTable.table_name','CustomTable.approval_process_id','CustomTable.custom_table_id'),
            'conditions'=>array('CustomTable.id'=>$table['custom_table_id'], 'CustomTable.company_id'=>$this->Session->read('User.company_id'))));
        if(empty($parent['CustomTable'])) return;
        $parent = $parent['CustomTable'];
        $settings = TabAccessPolicy::decode(isset($parent['tab_settings']) ? $parent['tab_settings'] : array());
        $tabs = isset($settings['tabs']) ? $settings['tabs'] : $settings;
        $relevant = isset($settings['child_tables'][$table['table_name']]) ? array($settings['child_tables'][$table['table_name']]) : array();
        foreach(TabAccessPolicy::decode($parent['fields']) as $field){
            if(empty($field['tab_name']) || !isset($field['display_type']) || (int)$field['display_type'] !== 10) continue;
            if(in_array($table['table_name'], TabAccessPolicy::decode(isset($field['child_tables']) ? $field['child_tables'] : array()), true)
                && isset($tabs[trim($field['tab_name'])])) $relevant[] = $tabs[trim($field['tab_name'])];
        }
        if(!$relevant) return;
        $old = isset($existingRecord[$modelName]) ? $existingRecord[$modelName] : array();
        $posted = $this->request->data[$modelName];
        $parentId = isset($old['parent_id']) ? $old['parent_id'] : (isset($posted['parent_id']) ? $posted['parent_id'] : null);
        if(!$parentId || (isset($old['parent_id'], $posted['parent_id']) && $old['parent_id'] !== $posted['parent_id'])) throw new ForbiddenException(__('Cannot verify child form availability.'));
        $parentModel = Inflector::classify($parent['table_name']);
        $this->loadModel($parentModel);
        $record = $this->$parentModel->find('first',array('recursive'=>-1,'conditions'=>array($parentModel.'.id'=>$parentId, $parentModel.'.company_id'=>$this->Session->read('User.company_id'))));
        if(empty($record[$parentModel])) throw new ForbiddenException(__('Cannot verify child form availability.'));
        // Standalone child forms edit an existing parent record, even for a new child row.
        $locked = TabAccessPolicy::protectedChildTables($parent['fields'],$settings,'edit',$record[$parentModel],$this->_availability_actor($record[$parentModel], $parent));
        if(in_array($table['table_name'],$locked,true)) throw new ForbiddenException(__('This child form is hidden or read-only.'));
    }

    /** Protect data even when a client bypasses the disabled tab controls. */
    private function _physical_date_range_fields($fields) {
        $physical = array();
        foreach ((array)$fields as $field) {
            if (($field['data_type'] ?? '') !== 'date-range' || empty($field['field_name'])) {
                $physical[] = $field;
                continue;
            }
            foreach (array('_start', '_end') as $suffix) {
                $endpoint = $field;
                $endpoint['field_name'] .= $suffix;
                $endpoint['display_type'] = 0;
                $endpoint['mandatory'] = 0;
                $physical[] = $endpoint;
            }
        }
        return $physical;
    }

    private function _check_date_ranges($fields, $settings, $action, &$submitted, $existing, $actor, $protected = array()) {
        $candidate = array_merge($existing, $submitted);
        $tabs = TabAccessPolicy::decode($settings);
        $tabs = isset($tabs['tabs']) ? TabAccessPolicy::decode($tabs['tabs']) : $tabs;
        foreach ($fields as $field) {
            $name = $field['field_name'] ?? '';
            if (($field['data_type'] ?? '') !== 'date-range' || $name === '') continue;
            $tab = $tabs[$field['tab_name'] ?? ''] ?? array();
            $startKey = $name . '_start';
            $endKey = $name . '_end';
            if (!empty($field[$action.'_disabled']) || (isset($protected[$startKey]) || isset($protected[$endKey]))
                || !TabAccessPolicy::isVisible($tab, $action, $candidate, $fields, $actor)
                || TabAccessPolicy::isReadonly($tab, $action, $candidate, $fields, $actor)) {
                foreach (array($startKey, $endKey) as $key) {
                    if (array_key_exists($key, $existing)) $submitted[$key] = $existing[$key];
                    else unset($submitted[$key]);
                }
                continue;
            }
            $dates = array();
            foreach (array($startKey, $endKey) as $key) {
                $value = $candidate[$key] ?? '';
                if (!is_string($value)) return false;
                $date = trim($value);
                if ($date !== '') {
                    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                    if (!$parsed || $parsed->format('Y-m-d') !== $date) return false;
                }
                $dates[] = $date;
                if (array_key_exists($key, $submitted)) $submitted[$key] = $date === '' ? null : $date;
            }
            list($start, $end) = $dates;
            $mandatory = !empty($field['mandatory']);
            $allowOpen = !empty($field['date_range_allow_open']);
            if ($start === '' && $end === '') {
                if ($mandatory) return false;
            } elseif ($start === '' || $end === '') {
                if ($mandatory || !$allowOpen) return false;
            } elseif ($start > $end) {
                return false;
            }
        }
        return true;
    }

    private function _check_inline_child_date_ranges($modelName, $existingParent) {
        foreach (array_keys((array)$this->$modelName->hasMany) as $childModel) {
            if (empty($this->request->data[$childModel]) || !is_array($this->request->data[$childModel])) continue;
            $this->loadModel($childModel);
            if (strpos((string)$this->$childModel->useTable, 'chd_') !== 0) continue;
            $company = $this->Session->read('User.company_id');
            $this->loadModel('CustomTable');
            $child = $this->CustomTable->find('first', array('recursive' => -1, 'conditions' => array(
                'CustomTable.table_name' => $this->$childModel->useTable, 'CustomTable.company_id' => $company
            )));
            $table = $child['CustomTable'] ?? array();
            if (strpos((string)($table['fields'] ?? ''), '"date-range"') === false) continue;
            $fields = TabAccessPolicy::decode($table['fields']);
            foreach ($this->request->data[$childModel] as &$row) {
                if (!is_array($row) || (empty($row['id']) && !$this->_child_row_has_user_data($row, $table['id']))) continue;
                $existing = array();
                if (!empty($row['id']) && !empty($existingParent['id'])) {
                    $record = $this->$childModel->find('first', array('recursive' => -1, 'conditions' => array(
                        $childModel.'.id' => $row['id'], $childModel.'.parent_id' => $existingParent['id'],
                        $childModel.'.company_id' => $company
                    )));
                    $existing = $record[$childModel] ?? array();
                }
                if (!empty($row['id']) && !$existing) return false;
                if ($existing) $this->_enforce_child_custom_field_editor_rules($childModel, $row, $existing);
                $protected = $existing ? array() : $this->_restricted_add_fields($this->_physical_date_range_fields($fields));
                if (!$this->_check_date_ranges($fields, $table['tab_settings'] ?? array(), $existing ? 'edit' : 'add', $row,
                    $existing, $this->_availability_actor($existing, $table), $protected)) return false;
            }
            unset($row);
        }
        return true;
    }

    private function _is_annexure_add($modelName) {
        return $this->action === 'add' && $modelName === 'TblAnnexureIChangeControlV1';
    }

    protected function _enforce_readonly_tabs($modelName, $existingRecord = array(), &$dateRangeConfig = null){
        if(!in_array($this->action, array('add', 'edit'), true) || empty($this->request->data[$modelName])) return;
        App::uses('TabAccessPolicy', 'Lib');
        $this->loadModel('CustomTable');
        // Resolve configuration by the actual model, never a client-supplied table ID.
        $customTable = $this->CustomTable->find('first', array('recursive' => -1,
            'fields' => array('CustomTable.id', 'CustomTable.fields', 'CustomTable.tab_settings', 'CustomTable.table_type', 'CustomTable.custom_table_id', 'CustomTable.table_name', 'CustomTable.approval_process_id'),
            'conditions' => array('CustomTable.table_name' => $this->$modelName->useTable,
                'CustomTable.company_id' => $this->Session->read('User.company_id'))));
        if(empty($customTable['CustomTable'])) return;
        $table = $customTable['CustomTable'];
        $this->_guard_configured_child_write($modelName, $table, $existingRecord);
        $logicalFields = TabAccessPolicy::decode($table['fields'] ?? array());
        $fields = $this->_physical_date_range_fields($logicalFields);
        $settings = $table['tab_settings'] ?? array();
        $before = isset($existingRecord[$modelName]) ? $existingRecord[$modelName] : array();
        $actor = $this->_availability_actor($before, $table);
        $dateRangeConfig = array($logicalFields, $settings, $actor);
        // A locked condition field cannot be forged to unlock its own tab.
        // Editable condition fields can change access immediately, as in the browser.
        if($before){
            $conditionFields = array();
            $collectConditions = function($node) use (&$collectConditions, &$conditionFields){
                if(!is_array($node)) return;
                if(isset($node['source'], $node['field']) && $node['source'] === 'record') $conditionFields[$node['field']] = true;
                foreach($node as $value) if(is_array($value)) $collectConditions($value);
            };
            $collectConditions(TabAccessPolicy::decode($settings));
            foreach(TabAccessPolicy::protectedFields($fields, $settings, $this->action, $before, $actor) as $name=>$field){
                if(!isset($conditionFields[$name])) continue;
                if(array_key_exists($name,$before)) $this->request->data[$modelName][$name] = $before[$name];
                else unset($this->request->data[$modelName][$name]);
            }
        }
        $restrictedAddFields = $this->action === 'add' ? $this->_restricted_add_fields($fields) : array();
        foreach($restrictedAddFields as $fieldName => $field){
            unset($this->request->data[$modelName][$fieldName]);
        }
        $candidate = array_merge($before, $this->request->data[$modelName]);
        $protected = TabAccessPolicy::protectedFields($fields, $settings, $this->action, $candidate, $actor);
        $protected += $restrictedAddFields;
        foreach($protected as $fieldName => $field){
            if(isset($existingRecord[$modelName]) && array_key_exists($fieldName, $existingRecord[$modelName])){
                $this->request->data[$modelName][$fieldName] = $existingRecord[$modelName][$fieldName];
            }else{
                // Add defaults are populated server-side after this filter. Never accept a locked value from POST.
                unset($this->request->data[$modelName][$fieldName]);
            }
        }
        if($protected) unset($this->request->data['Files']); // Rebuilt from permitted upload fields by _add().
        foreach((array)$this->$modelName->belongsTo as $association){
            if(!empty($association['foreignKey']) && isset($protected[$association['foreignKey']]) && !empty($association['className'])){
                unset($this->request->data['belongsTos'][$association['className']]);
            }
        }
        $context = isset($existingRecord[$modelName]) ? $existingRecord[$modelName] : array();
        $context = array_merge($context, $this->request->data[$modelName]);
        $protectedChildren = TabAccessPolicy::protectedChildTables($fields, $settings, $this->action, $context, $actor);
        $required = TabAccessPolicy::requiredFields($fields, $settings, $this->action, $context, $actor,
            $this->_is_annexure_add($modelName));
        $required = array_diff_key($required, $protected);
        if(!$protectedChildren) return $required;
        foreach((array)$this->$modelName->hasMany as $childModel => $association){
            if(!isset($this->request->data[$childModel])) continue;
            $this->loadModel($childModel);
            if(in_array($this->$childModel->useTable, $protectedChildren, true)) unset($this->request->data[$childModel]);
        }
        return $required;
    }

    private function _enforce_new_child_role_fields($modelName){
        $roles = array('role:publisher', 'role:admin', 'role:super_admin', 'role:hod', 'approval:respondent');
        foreach((array)$this->$modelName->hasMany as $childModel => $association){
            if(empty($this->request->data[$childModel]) || !is_array($this->request->data[$childModel])) continue;
            $this->loadModel($childModel);
            if(empty($this->$childModel->useTable) || strpos($this->$childModel->useTable, 'chd_') !== 0) continue;
            $this->loadModel('CustomTable');
            $table = $this->CustomTable->find('first', array(
                'recursive' => -1,
                'fields' => array('CustomTable.fields'),
                'conditions' => array('CustomTable.table_name' => $this->$childModel->useTable,
                    'CustomTable.company_id' => $this->Session->read('User.company_id'))
            ));
            if(empty($table['CustomTable']['fields'])) continue;
            $restricted = $this->_restricted_add_fields($table['CustomTable']['fields']);
            foreach($restricted as $fieldName => $field){
                if(!array_intersect($roles, $this->_custom_field_editors($field))
                    && !$this->_custom_field_editor_group($field, 'departments')) continue;
                foreach($this->request->data[$childModel] as $index => $row){
                    if(is_array($row) && empty($row['id'])) unset($this->request->data[$childModel][$index][$fieldName]);
                }
            }
        }
    }

    /** Child rows can also be deleted through their own generated controller. */
    protected function _guard_readonly_child_delete(){
        if($this->action !== 'delete' || empty($this->modelClass) || !isset($this->{$this->modelClass})) return;
        $model = $this->{$this->modelClass};
        if ($model->useTable === 'chd_annexure_i_change_control_child_1_v1s') {
            $recordId = $this->request->params['pass'][0] ?? null;
            $userId = $this->Session->read('User.id');
            $companyId = $this->Session->read('User.company_id');
            $owned = $recordId && $userId && $companyId && $model->find('count', array(
                'recursive' => -1,
                'conditions' => array(
                    $model->alias . '.id' => $recordId,
                    $model->alias . '.created_by' => $userId,
                    $model->alias . '.company_id' => $companyId,
                ),
            ));
            if (!$owned) {
                throw new ForbiddenException(__('Only the creator can delete this department assessment.'));
            }
        }
        App::uses('TabAccessPolicy', 'Lib');
        $this->loadModel('CustomTable');
        $child = $this->CustomTable->find('first', array('recursive' => -1,
            'fields' => array('CustomTable.id', 'CustomTable.table_name', 'CustomTable.table_type', 'CustomTable.custom_table_id'),
            'conditions' => array('CustomTable.table_name' => $this->{$this->modelClass}->useTable,
                'CustomTable.company_id' => $this->Session->read('User.company_id'))));
        if(empty($child['CustomTable']['custom_table_id']) || (int)$child['CustomTable']['table_type'] !== 2) return;
        $parent = $this->CustomTable->find('first', array('recursive' => -1,
            'fields' => array('CustomTable.id', 'CustomTable.fields', 'CustomTable.tab_settings', 'CustomTable.table_name', 'CustomTable.approval_process_id', 'CustomTable.custom_table_id'),
            'conditions' => array('CustomTable.id' => $child['CustomTable']['custom_table_id'],
                'CustomTable.company_id' => $this->Session->read('User.company_id'))));
        if(empty($parent['CustomTable'])) return;
        $table = $parent['CustomTable'];
        $settings = TabAccessPolicy::decode(isset($table['tab_settings']) ? $table['tab_settings'] : array());
        $childName = $child['CustomTable']['table_name'];
        $setting = isset($settings['child_tables'][$childName]) ? $settings['child_tables'][$childName] : array();
        $rules = array($setting);
        $tabs = isset($settings['tabs']) ? TabAccessPolicy::decode($settings['tabs']) : $settings;
        foreach(TabAccessPolicy::decode($table['fields']) as $field){
            if(!isset($field['display_type']) || (int)$field['display_type'] !== 10 || empty($field['tab_name'])) continue;
            if(in_array($childName, TabAccessPolicy::decode(isset($field['child_tables']) ? $field['child_tables'] : array()), true)){
                $rules[] = isset($tabs[trim($field['tab_name'])]) ? $tabs[trim($field['tab_name'])] : array();
            }
        }
        $needsContext = false;
        foreach($rules as $rule){
            if(!empty($rule['rules'])) $needsContext = true;
            $mode = isset($rule['action_visibility']) ? $rule['action_visibility'] : 'always';
            if(!TabAccessPolicy::isReadonly($rule, 'edit') && !in_array($mode, array('hide_edit','hide_both'), true)
                && !empty($rule['visibility_field']) && !empty($rule['visible_when'])) $needsContext = true;
        }
        $context = array();
        if($needsContext){
            $recordId = !empty($this->request->params['pass'][0]) ? $this->request->params['pass'][0] : null;
            if(!$recordId) throw new ForbiddenException(__('Cannot verify child form availability.'));
            $row = $this->{$this->modelClass}->find('first', array('recursive'=>-1, 'conditions'=>array($this->modelClass.'.id'=>$recordId)));
            $parentId = isset($row[$this->modelClass]['parent_id']) ? $row[$this->modelClass]['parent_id'] : null;
            if(!$parentId || empty($table['table_name'])) throw new ForbiddenException(__('Cannot verify child form availability.'));
            $parentModel = Inflector::classify($table['table_name']);
            $this->loadModel($parentModel);
            $record = $this->$parentModel->find('first', array('recursive'=>-1,
                'conditions'=>array($parentModel.'.id'=>$parentId, $parentModel.'.company_id'=>$this->Session->read('User.company_id'))));
            if(empty($record[$parentModel])) throw new ForbiddenException(__('Cannot verify child form availability.'));
            $context = $record[$parentModel];
        }
        $protected = TabAccessPolicy::protectedChildTables($table['fields'], $settings, 'edit', $context, $this->_availability_actor($context, $table));
        if(in_array($child['CustomTable']['table_name'], $protected, true)){
            throw new ForbiddenException(__('Rows in a hidden or read-only form cannot be deleted.'));
        }
    }

    protected function _custom_record_save_redirect(){
        $named = isset($this->request->params['named']) ? $this->request->params['named'] : array();
        // Editing/approving a record does not necessarily grant table-list access.
        if(!empty($named['custom_table_id']) && $named['custom_table_id'] != -1
            && !$this->Session->read('User.is_mr') && !$this->_is_super_user()){
            $this->loadModel('CustomTable');
            $table = $this->CustomTable->find('first', array(
                'recursive' => -1,
                'fields' => array('CustomTable.id', 'CustomTable.viewers'),
                'conditions' => array('CustomTable.id' => $named['custom_table_id'])
            ));
            $viewers = !empty($table['CustomTable']['viewers']) ? json_decode($table['CustomTable']['viewers'], true) : array();
            if(!is_array($viewers) || !in_array($this->Session->read('User.id'), $viewers)){
                return array('controller' => 'users', 'action' => 'dashboard');
            }
        }
        $target = array('action' => 'index');
        foreach(array('custom_table_id', 'qc_document_id', 'process_id') as $key){
            if(isset($named[$key])) $target[$key] = $named[$key];
        }
        return $target;
    }

    private function _apply_add_child_document_rules($settings, $fields, $actor) {
        $record = $this->request->data[$this->modelClass] ?? array();
        $visibleTables = array();
        foreach ($this->viewVars['loadLinkedTables'] as $table) {
            $setting = $settings[$table['custom_table_id']] ?? array();
            if (!TabAccessPolicy::isVisible($setting, 'add', $record, $fields, $actor)) continue;
            $table['tab_readonly'] = TabAccessPolicy::isReadonly($setting, 'add', $record, $fields, $actor);
            $visibleTables[] = $table;
        }
        $this->set('loadLinkedTables', $visibleTables);
    }

    private function _approval_step_required_fields($fields, $stepId) {
        $required = array();
        foreach ($this->_physical_date_range_fields(TabAccessPolicy::decode($fields)) as $field) {
            $name = $field['field_name'] ?? '';
            if ($name === '' || empty($field['approval_step_required'])
                || !in_array((int)($field['display_type'] ?? -1), array(0, 1, 2, 3, 4, 6), true)) continue;
            $steps = TabAccessPolicy::decode($field['approval_step_required']);
            if (!in_array($steps[$stepId] ?? null, array(1, '1', true), true)) continue;
            $required[$name] = base64_decode($field['field_label'] ?? '', true) ?: Inflector::humanize($name);
        }
        return $required;
    }

    private function _missing_custom_field_labels($fields, $record) {
        $missing = array();
        foreach ($fields as $name => $field) {
            $type = (int)$field['display_type'];
            $value = $record[$name] ?? null;
            if (in_array($type, array(2, 4, 6), true) && is_string($value)) {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) $value = $decoded;
            }
            if ($type === 6 && is_array($value)) {
                $value = empty($value['error']) ? ($value['name'] ?? '') : '';
            }
            $values = is_array($value) ? $value : array($value);
            $filled = array_filter($values, function ($item) use ($type) {
                if (!is_scalar($item) || trim((string)$item) === '') return false;
                return !in_array($type, array(3, 4), true) || (string)$item !== '-1';
            });
            if (!$filled) {
                $label = base64_decode($field['field_label'] ?? '', true);
                $missing[] = h($label ?: Inflector::humanize($name));
            }
        }
        return $missing;
    }

    private function _missing_annexure_child_fields($modelName) {
        $submitted = array_intersect_key($this->request->data, (array)$this->$modelName->hasMany);
        if (!$submitted) return array();

        $this->loadModel('CustomTable');
        $tables = $this->CustomTable->find('all', array(
            'recursive' => -1,
            'fields' => array('CustomTable.id', 'CustomTable.name', 'CustomTable.table_name',
                'CustomTable.fields', 'CustomTable.tab_settings', 'CustomTable.approval_process_id'),
            'conditions' => array('CustomTable.company_id' => $this->Session->read('User.company_id'),
                'CustomTable.custom_table_id' => $this->request->params['named']['custom_table_id'] ?? null),
        ));
        $missing = array();
        foreach ((array)$tables as $child) {
            $table = $child['CustomTable'];
            $alias = Inflector::classify($table['table_name']);
            if (empty($submitted[$alias]) || !is_array($submitted[$alias])) continue;

            $fields = TabAccessPolicy::decode($table['fields']);
            $protected = $this->_restricted_add_fields($fields);
            $actor = $this->_availability_actor(array(), $table);
            $number = 0;
            foreach ($submitted[$alias] as $row) {
                if (!is_array($row) || !$this->_child_row_has_user_data($row, $table['id'])) continue;
                $number++;
                $required = TabAccessPolicy::requiredFields($fields, $table['tab_settings'], 'add', $row, $actor, true);
                foreach (array_diff_key($required, $protected) as $fieldName => $field) {
                    $value = $row[$fieldName] ?? null;
                    if (($field['display_type'] ?? null) == 6 && is_array($value) && empty($value['tmp_name'])) {
                        unset($row[$fieldName]);
                    }
                }
                foreach ($this->_missing_custom_field_labels(array_diff_key($required, $protected), $row) as $label) {
                    $missing[] = __('%s (row %s) — %s', h($table['name']), $number, $label);
                }
            }
        }
        return $missing;
    }

    private function _custom_form_error($modelName, $message) {
        if ($this->_is_annexure_add($modelName)) {
            // Generated add views iterate child data as saved rows and load each row by ID.
            foreach (array_keys((array)$this->$modelName->hasMany) as $alias) {
                if (!isset($this->request->data[$alias])) continue;
                $this->request->data[$alias] = array_filter((array)$this->request->data[$alias], function ($row) {
                    return is_array($row) && !empty($row['id']);
                });
            }
        }
        $this->Session->setFlash($message, 'default', array('class'=>'alert alert-danger'));
        return false;
    }

    private function _approval_record_save_redirect($modelName, $record) {
        $named = $this->request->params['named'] ?? array();
        if ($this->action !== 'edit' || empty($named['approval_id'])) return null;
        if (!is_string($named['approval_id']) || empty($record['id'])
            || ($this->request->params['pass'][0] ?? null) !== $record['id']
            || ($record['company_id'] ?? null) !== $this->Session->read('User.company_id')) {
            return false;
        }

        $this->loadModel('Approval');
        $approvalExists = $this->Approval->find('count', array('recursive' => -1, 'conditions' => array(
            'Approval.id' => $named['approval_id'], 'Approval.model_name' => $modelName,
            'Approval.record' => $record['id'], 'Approval.company_id' => $record['company_id'],
            'Approval.approval_mode' => 1, 'Approval.soft_delete' => 0,
        )));
        if (!$approvalExists) return false;

        return array('action' => 'view', $record['id']) + array_intersect_key($named,
            array_flip(array('approval_id', 'approval_comment_id', 'qc_document_id', 'custom_table_id', 'process_id', 'parent_record_id')));
    }

    public function _add(){
        $modelName = $this->modelClass;
        $this->loadModel($modelName);
        $table = $this->_submit_auth_table('table_name', $this->$modelName->useTable);
        if (!empty($table['id']) && empty($table['submit_auth_required'])) {
            $children = array_intersect_key($this->_submit_auth_children($table['id']), (array)$this->$modelName->hasMany);
            foreach ($children as $childModel => $child) {
                foreach ((array)($this->request->data[$childModel] ?? array()) as $key => $row) {
                    if (is_int($key) && is_array($row)
                        && (!empty($row['id']) || $this->_child_row_has_user_data($row, $child['id']))) {
                        $table['submit_auth_required'] = 1;
                        break 2;
                    }
                }
            }
        }
        if (!$this->_has_submit_auth($table, 'record')) {
            return $this->_custom_form_error($modelName, __('Confirm your password before submitting this form.'));
        }
        $existingRecord = array();
        if($this->action === 'edit' && !empty($this->request->data[$modelName]['id'])){
            $existingRecord = $this->$modelName->find('first', array('recursive' => -1,
                'conditions' => array($modelName.'.id' => $this->request->data[$modelName]['id'])));
        }
        $approvalRecordRedirect = $this->_approval_record_save_redirect($modelName, $existingRecord[$modelName] ?? array());
        $dateRangeConfig = null;
        $requiredTabFields = (array)$this->_enforce_readonly_tabs($modelName, $existingRecord, $dateRangeConfig);
        $this->_enforce_new_child_role_fields($modelName);
        $this->_apply_session_field_defaults($modelName);
        foreach($this->request->data[$modelName] as $key => $value){
            if(is_array($value)){
                if($this->request->data[$modelName][$key]['name']){
                    $this->request->data[$modelName][$key] = json_encode($value);
                    $this->request->data['Files'][] = $value;
                }else{
                    $this->request->data[$modelName][$key] = json_encode($value);
                }
            }
        }

        if($this->request->data[$modelName]['additional_files'])$additionalFiles = json_decode($this->request->data[$modelName]['additional_files'],true);
        if($this->request->params['named']['parent_record_id']){
            $this->request->data[$modelName]['parent_id'] = $this->request->params['named']['parent_record_id'];
        }
        // $this->request->data['Approval'][$modelName]['publish'] = $this->request->data['Approval'][$modelName]['publish'];
        if($this->action == 'add'){
            $this->request->data[$modelName]['prepared_by'] = $this->Session->read('User.employee_id');
            $this->request->data[$modelName]['approval_step_id'] = $this->request->data['Approval'][$modelName]['approval_step_id'];
        }

        if($this->action == 'edit'){
            // get exisiting record
            $this->request->data[$modelName]['prepared_by'] = $existingRecord[$modelName]['prepared_by'];
        }

        $protectedFields = (array)$this->_enforce_approval_step_field_rules($modelName, $existingRecord);
        if ($dateRangeConfig) {
            list($fields, $settings, $actor) = $dateRangeConfig;
            if (!$this->_check_date_ranges($fields, $settings, $this->action, $this->request->data[$modelName],
                $existingRecord[$modelName] ?? array(), $actor, $protectedFields)) {
                return $this->_custom_form_error($modelName,
                    __('Enter valid dates for each Date Range and ensure the end is on or after the start.'));
            }
        }
        $record = array_merge($existingRecord[$modelName] ?? array(), $this->request->data[$modelName] ?? array());
        $missing = $this->_missing_custom_field_labels(array_diff_key($requiredTabFields, $protectedFields), $record);
        if ($this->_is_annexure_add($modelName)) {
            $missing = array_merge($missing, $this->_missing_annexure_child_fields($modelName));
        }
        if ($missing) {
            return $this->_custom_form_error($modelName, __('Complete the required fields: %s', implode(', ', $missing)));
        }

        if (!$this->_check_inline_child_date_ranges($modelName, $existingRecord[$modelName] ?? array())) {
            return $this->_custom_form_error($modelName,
                __('Enter valid dates for each child Date Range and ensure the end is on or after the start.'));
        }

        if ($this->$modelName->save($this->request->data,false)) {
            $new_record_id = $this->$modelName->id;
            $this->_update_belongTos($this->request->data);
            $this->loadModel('File');
            $file = $this->File->find('first',array('conditions'=>array('File.id'=>$this->request->data[$modelName]['file_id'])));
            if($file){
                $file['File']['record_id'] = $new_record_id;
                $file['File']['file_status'] = 0;
                $file['File']['data_received'] = 'added from _add';
                $file['File']['last_modified'] = date('Y-m-d H:i:s');
                $this->File->create();
                try{
                    $this->File->save($file,false);
                }catch (Exception $e){

                }
            }
            // add/update additional files
            if($additionalFiles){
                if(count($additionalFiles)){
                    foreach($additionalFiles as $additionalFile){
                        if($additionalFile != '' && strlen($additionalFiles[0]) == 36){
                            $file = $this->File->find('first',array('conditions'=>array('File.id'=>$additionalFile)));
                            if($file && $file['File']['record_id'] == 'tmp'){
                                $file['File']['record_id'] = $new_record_id;
                                $file['File']['file_status'] = 0;
                                $file['File']['data_received'] = 'added from _add';
                                $file['File']['last_modified'] = date('Y-m-d H:i:s');
                                $this->File->create();
                                try{
                                    $this->File->save($file,false);
                                }catch (Exception $e){

                                }
                            }
                        }
                    }
                }
            }
            if(isset ($this->request->data['Files']))$this->_upload_custom_files($this->request->data['Files'],$this->$modelName->id,$this->request->params['named']['custom_table_id']);

            // get hasMany
            $hasManies = $this->$modelName->hasMany;
            $childSaveFailures = array();
            foreach($hasManies as $model => $fields){

                if($this->request->data[$model]){
                    $this->loadModel($model);
                    // Generated child tables can be altered during Rebuild Module while
                    // Cake still has their previous column list cached. A stale/empty
                    // schema makes Model::save() return false before issuing any SQL.
                    $childDataSource = $this->$model->getDataSource();
                    $previousCacheSources = $childDataSource->cacheSources;
                    $childDataSource->cacheSources = false;
                    $this->$model->schema(true);
                    $childDataSource->cacheSources = $previousCacheSources;
                    unset($this->request->data[$model]['count']);
                    unset($this->request->data[$model]['file_id']);
                    unset($this->request->data[$model]['file_key']);
                    foreach($this->request->data[$model] as $cdata_old){
                        $submittedChildCustomTableId = !empty($cdata_old['custom_table_id']) ? $cdata_old['custom_table_id'] : null;
                        if(empty($cdata_old['id']) && !$this->_child_row_has_user_data($cdata_old, $submittedChildCustomTableId)) continue;
                        $cdata = array();
                        $file = null;
                        foreach($cdata_old as $key => $value){
                            if(is_array($value)){
                                $cdata[$key] = json_encode($value);
                                if(!empty($value['tmp_name'])){
                                    $file = $value;
                                }
                            }else{
                                $cdata[$key] = $value;
                            }
                        }
                        $this->$model->create();
                        $cdata['parent_id'] = $this->$modelName->id;
                        $existingChildRecord = array();
                        if(!empty($cdata['id'])){
                            $existingChild = $this->$model->find('first',array('recursive'=>-1,'conditions'=>array($model.'.id'=>$cdata['id'])));
                            if(!empty($existingChild[$model])) $existingChildRecord = $existingChild[$model];
                        }
                        if(!empty($existingChildRecord)){
                            $this->_enforce_child_custom_field_editor_rules($model, $cdata, $existingChildRecord);
                            $cdata['created'] = !empty($existingChildRecord['created']) ? $existingChildRecord['created'] : date('Y-m-d H:i:s');
                            $cdata['prepared_by'] = !empty($existingChildRecord['prepared_by']) ? $existingChildRecord['prepared_by'] : $this->Session->read('User.employee_id');
                            $cdata['created_by'] = !empty($existingChildRecord['created_by']) ? $existingChildRecord['created_by'] : $this->Session->read('User.id');
                        }else{
                            $cdata['created'] = date('Y-m-d H:i:s');
                            $cdata['prepared_by'] = $this->Session->read('User.employee_id');
                            $cdata['created_by'] = $this->Session->read('User.id');
                        }
                        $cdata['modified'] = date('Y-m-d H:i:s');
                        $cdata['modified_by'] = $this->Session->read('User.id');
                        $cdata['branchid'] = $this->Session->read('User.branch_id');
                        $cdata['departmentid'] = $this->Session->read('User.department_id');
                        $cdata['company_id'] = $this->Session->read('User.company_id');
                        $cdata['qc_document_id'] = $this->request->data[$modelName]['qc_document_id'];
                        try{
                            $childSaved = $this->$model->save($cdata,false);
                            if(!$childSaved && empty($this->$model->validationErrors) && !$this->$model->getDataSource()->lastError()){
                                // Some rebuilt generated models can have a stale behavior/callback
                                // state that cancels save before SQL without reporting an error.
                                // Required audit values are populated above, so retrying without
                                // callbacks is equivalent to the intended generated-model save.
                                $this->$model->create();
                                $childSaved = $this->$model->save($cdata, array(
                                'validate' => false,
                                'callbacks' => false
                                ));
                            }
                            if(!$childSaved && empty($cdata['id']) && empty($this->$model->validationErrors) && !$this->$model->getDataSource()->lastError()){
                                $childSaved = $this->_insert_generated_child_record($model, $cdata);
                            }
                            if(!$childSaved){
                                $childSaveFailures[] = $model;
                                $lastError = $this->$model->getDataSource()->lastError();
                                CakeLog::write('error', 'Child record save failed for '.$model.'. Fields: '.implode(',', array_keys($cdata)).'. Errors: '.json_encode($this->$model->validationErrors).'. Database: '.$lastError);
                                continue;
                            }
                            if (!empty($file['tmp_name']) && !empty($file['name'])) {
                                $childCustomTableId = !empty($cdata['custom_table_id']) ? $cdata['custom_table_id'] : $this->$model->field('custom_table_id', array($model . '.id' => $this->$model->id));
                                $path = WWW_ROOT . 'files' . DS . $this->Session->read('User.company_id') . DS . 'record_files' . DS . $childCustomTableId . DS . $this->$model->id;
                                $recordfilesfolder = new Folder($path);
                                $recordfilesfolder->create($path,0777);
                                move_uploaded_file($file['tmp_name'], $path . DS . $file['name']);
                            }
                            $savedChild = $this->$model->find('first', array('recursive' => -1, 'conditions' => array($model.'.id' => $this->$model->id)));
                            if (!empty($savedChild[$model]['custom_table_id'])) {
                                App::uses('EmailTriggerRule', 'Lib');
                                $childEvent = empty($existingChildRecord) ? 'record.created' : 'record.updated';
                                $childChanges = EmailTriggerRule::changedFields($existingChildRecord, $savedChild[$model]);
                                if (!EmailTriggerRule::isApprovalOnlyChange($childChanges)) {
                                    $this->_dispatch_email_trigger_event($childEvent, $savedChild[$model], $existingChildRecord, $childChanges, $model);
                                    if ($childEvent === 'record.updated' && !empty($childChanges)) $this->_dispatch_email_trigger_event('field.changed', $savedChild[$model], $existingChildRecord, $childChanges, $model);
                                }
                            }
                        }catch(Exception $e) {
                            $childSaveFailures[] = $model;
                            CakeLog::write('error', 'Child record save exception for '.$model.': '.$e->getMessage());
                        }
                    }
                }
            }

            if ($approvalRecordRedirect === null && $this->_show_approvals()) $this->_save_approvals($this->$modelName->id);
            if(!empty($childSaveFailures)){
                $this->Session->setFlash(__('The main record was saved, but one or more child rows could not be saved. Please correct the child form and try again.'), 'default', array('class' => 'alert alert-danger'));
            }else{
                $this->Session->setFlash(__('Record has been saved'));
            }
            try{
                // trigger email here
                $this->_trigger_email(isset($existingRecord) ? $existingRecord : array());
            }catch(Exception $e){
                CakeLog::write('error', 'Email trigger dispatch failed after record save: '.$e->getMessage());
            }
            if ($approvalRecordRedirect) {
                if ($childSaveFailures) $approvalRecordRedirect['action'] = 'edit';
                return $this->redirect($approvalRecordRedirect);
            }

            // if parent record id is available, redirect to parent record view page
            $this->loadModel('QcDocument');
            $this->loadModel('CustomTable');
            if(isset($this->request->params['named']['parent_record_id']) && $this->request->params['named']['parent_record_id']){
                $this_document = $this->QcDocument->find('first',array(
                'fields'=>array(
                'QcDocument.id',
                'QcDocument.title',
                'QcDocument.parent_document_id',
                ),
                'recursive'=>-1,
                'conditions'=>array('QcDocument.id'=>$this->request->params['named']['qc_document_id'])));
                if($this_document){
                    $parent_document = $this->QcDocument->find('first',array(
                    'conditions'=>array('QcDocument.id'=>$this_document['QcDocument']['parent_document_id'])));
                }
                if($parent_document){
                    foreach($parent_document['CustomTable'] as $cTable){
                        $this->CustomTable->virtualFields = array(
                        'rec'=>'select count(*) from `'.$cTable['table_name'].'` where id LIKE "'.$this->request->params['named']['parent_record_id'].'" ');
                        $parent_rec = $this->CustomTable->find('first',array(
                        'conditions'=>array('CustomTable.qc_document_id'=>$parent_document['QcDocument']['id'],'CustomTable.rec >'=>0),'recursive'=>-1));
                        if($parent_rec){
                            $this->redirect(array(
                            'controller'=>$parent_rec['CustomTable']['table_name'],
                            'action' => 'view',
                            $this->request->params['named']['parent_record_id'],
                            'custom_table_id'=>$parent_rec['CustomTable']['custom_table_id'],
                            'qc_document_id'=>$parent_document['QcDocument']['id'],
                            'process_id'=>$this->request->params['named']['process_id']));
                        }
                    }
                }
            }
            $this->redirect($this->_custom_record_save_redirect());
        } else {
            return $this->_custom_form_error($modelName, __('Record could not be saved. Please, try again.'));
        }
    }

    public function _upload_custom_files($files = null, $id = null,$custom_table_id = null){
        if($custom_table_id == null && $custom_table_id != -1){
            $this->Session->setFlash(__('Unable to save file.'));
            return false;
        }else{
            $path = WWW_ROOT . 'files' . DS . $this->Session->read('User.company_id') . DS . 'record_files' . DS . $custom_table_id . DS . $id ;
            $recordfilesfolder = new Folder($path_for_save);
            $recordfilesfolder->create($path);
            chmod($path, 0777);
            foreach($files as $file){
                $result = move_uploaded_file($file['tmp_name'], $path . DS . $file['name']);
                if($result == false){
                    $this->Session->setFlash(__('Unable to upload file.'));
                }
            }
            return true;
        }

    }

    public function reloaddocument_copy(){
        $additionalFiles = json_decode(base64_decode($this->request->params['pass'][3]),true);
        if($additionalFiles){
            if(count($additionalFiles)){
                $this->loadModel('File');
                foreach($additionalFiles as $additionalFile){
                    if($additionalFile != '' && strlen($additionalFiles[0]) == 36){
                        $file = $this->File->find('first',array( 'recursive'=>-1, 'conditions'=>array('File.id'=> $additionalFile)));
                        if($file){
                            $this->set('fileEdit',$file);
                            $this->set('is_qc',false);
                            $this->render('/Elements/load_extra_document');
                        }
                    }
                }
            }else{
            }
        }else{
        }
    }

    public function reloadfile($file_id = null){
        if($file_id){
            $this->loadModel('File');
            $file = $this->File->find('first',array('conditions'=>array('File.record_id'=>$file_id)));
            $this->set('fileEdit',$file);
            $this->set('is_qc',false);
        }
        $this->render('/Elements/load_extra_document');
    }

    public function reloadrecordfile($file_id = null){
        if($file_id){
            $this->loadModel('File');
            $file = $this->File->find('first',array('conditions'=>array('File.id'=>$file_id)));
            $this->set('fileEdit',$file);
            $this->set('is_qc',false);
            $this->set('controller',$file['File']['controller']);
        }
        $this->render('/Elements/load_extra_document');
    }

    public function _trigger_email($existingRecord = null){
        $modelName = $this->modelClass;
        $recordId = !empty($this->$modelName->id) ? $this->$modelName->id : (!empty($this->request->data[$modelName]['id']) ? $this->request->data[$modelName]['id'] : null);
        if (!$recordId) return false;

        $after = $this->$modelName->find('first', array(
        'recursive' => -1,
        'conditions' => array($modelName.'.id' => $recordId)
        ));
        if (empty($after[$modelName])) return false;
        $before = !empty($existingRecord[$modelName]) ? $existingRecord[$modelName] : array();

        App::uses('EmailTriggerRule', 'Lib');
        $changes = EmailTriggerRule::changedFields($before, $after[$modelName]);
        if ($this->action === 'edit' && EmailTriggerRule::isApprovalOnlyChange($changes)) return false;

        $eventName = $this->action === 'add' ? 'record.created' : 'record.updated';
        $this->_dispatch_email_trigger_event($eventName, $after[$modelName], $before, $changes);
        if ($this->action === 'edit' && !empty($changes)) {
            $this->_dispatch_email_trigger_event('field.changed', $after[$modelName], $before, $changes);
        }
        return true;
    }

    /**
    * Evaluate and enqueue Custom Form email rules. Approval controllers do not
    * call this method; approval email delivery remains completely independent.
    */
    public function _dispatch_email_trigger_event($eventName, $record, $before = array(), $changes = array(), $eventModelName = null){
        try {
            return $this->_dispatch_email_trigger_event_internal($eventName, $record, $before, $changes, $eventModelName);
        } catch (Exception $exception) {
            CakeLog::write('error', 'Email trigger event '.$eventName.' could not be queued: '.$exception->getMessage());
            return false;
        }
    }

    protected function _dispatch_email_trigger_event_internal($eventName, $record, $before = array(), $changes = array(), $eventModelName = null){
        $eventModelName = $eventModelName ? $eventModelName : $this->modelClass;
        $customTableId = !empty($record['custom_table_id']) ? $record['custom_table_id'] : (!empty($this->request->params['named']['custom_table_id']) ? $this->request->params['named']['custom_table_id'] : null);
        if (!$customTableId || empty($record['id'])) return false;

        $this->loadModel('CustomTrigger');
        $triggers = $this->CustomTrigger->find('all', array(
        'recursive' => -1,
        'conditions' => array(
        'CustomTrigger.custom_table_id' => $customTableId,
        'CustomTrigger.soft_delete' => 0
        )
        ));
        if (empty($triggers)) return true;

        $this->loadModel('CustomTable');
        $customTable = $this->CustomTable->find('first', array(
        'recursive' => -1,
        'conditions' => array('CustomTable.id' => $customTableId)
        ));
        App::uses('EmailTriggerRule', 'Lib');
        $eventId = CakeText::uuid();
        $this->loadModel($eventModelName);
        $displayField = !empty($this->{$eventModelName}->displayField) ? $this->{$eventModelName}->displayField : 'id';
        $context = array(
        'event_id' => $eventId,
        'event_name' => $eventName,
        'model_name' => $eventModelName,
        'module_name' => !empty($customTable['CustomTable']['name']) ? $customTable['CustomTable']['name'] : Inflector::humanize($eventModelName),
        'record_id' => $record['id'],
        'display_value' => isset($record[$displayField]) ? $record[$displayField] : $record['id'],
        'record' => $record,
        'before' => $before,
        'changes' => $changes,
        'actor_id' => $this->Session->read('User.id'),
        'actor_employee_id' => $this->Session->read('User.employee_id'),
        'actor_name' => $this->Session->read('User.name'),
        'source' => $this->request->is('ajax') ? 'ajax' : 'ui'
        );

        foreach ($triggers as $row) {
            $trigger = $row['CustomTrigger'];
            if (!EmailTriggerRule::matches($trigger, $eventName, $before, $record)) continue;
            $recipients = $this->_resolve_email_trigger_recipients($trigger, $record, $customTable);
            if (empty($recipients)) {
                CakeLog::write('notice', 'Email trigger '.$trigger['id'].' matched '.$eventName.' but resolved no recipients.');
                continue;
            }
            $subject = html_entity_decode(strip_tags(EmailTriggerRule::render($trigger['name'], $context)), ENT_QUOTES, 'UTF-8');
            $message = EmailTriggerRule::render($trigger['message'], $context);
            $this->_enqueue_trigger_emails($trigger, $recipients, $subject, $message, $context);
        }
        return true;
    }

    protected function _resolve_email_trigger_recipients($trigger, $record, $customTable = array()){
        App::uses('Validation', 'Utility');
        $this->loadModel('Employee');
        $this->loadModel('User');
        $emails = array();
        $addEmployees = function ($ids) use (&$emails) {
            $ids = array_values(array_unique(array_filter((array)$ids)));
            if (empty($ids)) return;
            $employees = $this->Employee->find('list', array(
            'recursive' => -1,
            'fields' => array('Employee.id', 'Employee.office_email'),
            'conditions' => array('Employee.id' => $ids, 'Employee.publish' => 1, 'Employee.soft_delete' => 0)
            ));
            foreach ((array)$employees as $email) if (Validation::email($email)) $emails[strtolower($email)] = $email;
        };
        $decodeIds = function ($value) {
            if (is_array($value)) return $value;
            $decoded = json_decode((string)$value, true);
            return is_array($decoded) ? $decoded : ($value && $value !== '-1' ? array($value) : array());
        };

        if (!empty($trigger['notify_user']) && $trigger['notify_user'] !== '-1' && isset($record[$trigger['notify_user']])) {
            $personIds = $decodeIds($record[$trigger['notify_user']]);
            $addEmployees($personIds);
            $userEmployees = $this->User->find('list', array(
            'recursive' => -1,
            'fields' => array('User.id', 'User.employee_id'),
            'conditions' => array('User.id' => $personIds, 'User.status' => 1, 'User.publish' => 1, 'User.soft_delete' => 0)
            ));
            $addEmployees(array_values((array)$userEmployees));
        }
        if (!empty($trigger['notify_users'])) $addEmployees($decodeIds($trigger['notify_users']));

        if (!empty($trigger['notify_admins'])) {
            $admins = $this->User->find('list', array(
            'recursive' => -1,
            'fields' => array('User.id', 'User.employee_id'),
            'conditions' => array('User.is_mr' => 1, 'User.status' => 1, 'User.publish' => 1, 'User.soft_delete' => 0)
            ));
            $addEmployees(array_values((array)$admins));
        }

        $fields = !empty($customTable['CustomTable']['fields']) ? json_decode($customTable['CustomTable']['fields'], true) : array();
        $groupIds = array('Departments' => array(), 'Branches' => array(), 'Designations' => array());
        foreach ((array)$fields as $field) {
            if (empty($field['field_name']) || empty($field['linked_to']) || !isset($record[$field['field_name']])) continue;
            if (isset($groupIds[$field['linked_to']])) $groupIds[$field['linked_to']] = array_merge($groupIds[$field['linked_to']], $decodeIds($record[$field['field_name']]));
        }
        $hodDepartmentIds = !empty($trigger['hod_departments']) ? $decodeIds($trigger['hod_departments']) : array();
        if (!empty($trigger['notify_hods'])) $hodDepartmentIds = array_merge($hodDepartmentIds, $groupIds['Departments']);

        $conditions = array('Employee.publish' => 1, 'Employee.soft_delete' => 0);
        $or = array();
        if (!empty($trigger['notify_departments']) && !empty($groupIds['Departments'])) $or[] = array('Employee.department_id' => array_unique($groupIds['Departments']));
        if (!empty($trigger['notify_branches']) && !empty($groupIds['Branches'])) $or[] = array('Employee.branch_id' => array_unique($groupIds['Branches']));
        if (!empty($trigger['notify_designations']) && !empty($groupIds['Designations'])) $or[] = array('Employee.designation_id' => array_unique($groupIds['Designations']));
        if (!empty($hodDepartmentIds)) $or[] = array('Employee.is_hod' => 1, 'Employee.department_id' => array_unique($hodDepartmentIds));
        if (!empty($or)) {
            $conditions['OR'] = $or;
            $groupEmails = $this->Employee->find('list', array('recursive' => -1, 'fields' => array('Employee.id', 'Employee.office_email'), 'conditions' => $conditions));
            foreach ((array)$groupEmails as $email) if (Validation::email($email)) $emails[strtolower($email)] = $email;
        }

        if (!empty($trigger['exclude_actor'])) {
            $actor = $this->Employee->find('first', array('recursive' => -1, 'fields' => array('Employee.office_email'), 'conditions' => array('Employee.id' => $this->Session->read('User.employee_id'))));
            if (!empty($actor['Employee']['office_email'])) unset($emails[strtolower($actor['Employee']['office_email'])]);
        }
        return array_values($emails);
    }

    protected function _enqueue_trigger_emails($trigger, $recipients, $subject, $message, $context){
        $this->loadModel('EmailTriggerOutbox');
        $delay = !empty($trigger['delay_minutes']) ? max(0, (int)$trigger['delay_minutes']) : 0;
        $cooldown = !empty($trigger['cooldown_minutes']) ? max(0, (int)$trigger['cooldown_minutes']) : 0;
        $availableAt = date('Y-m-d H:i:s', time() + ($delay * 60));
        $payloadKeys = array('event_id', 'event_name', 'model_name', 'module_name', 'record_id', 'display_value', 'actor_id', 'actor_employee_id', 'actor_name', 'source');
        $deliveryPayload = array_intersect_key($context, array_flip($payloadKeys));
        foreach ($recipients as $recipient) {
            if ($cooldown > 0) {
                $recent = $this->EmailTriggerOutbox->find('count', array('conditions' => array(
                'EmailTriggerOutbox.custom_trigger_id' => $trigger['id'],
                'EmailTriggerOutbox.record_id' => $context['record_id'],
                'EmailTriggerOutbox.recipient_email' => $recipient,
                'EmailTriggerOutbox.status !=' => 'failed',
                'EmailTriggerOutbox.created >=' => date('Y-m-d H:i:s', time() - ($cooldown * 60))
                )));
                if ($recent) continue;
            }
            $idempotencyKey = hash('sha256', $context['event_id'].'|'.$trigger['id'].'|'.strtolower($recipient));
            $row = array('EmailTriggerOutbox' => array(
            'id' => CakeText::uuid(),
            'custom_trigger_id' => $trigger['id'],
            'event_id' => $context['event_id'],
            'event_name' => $context['event_name'],
            'model_name' => $context['model_name'],
            'record_id' => $context['record_id'],
            'recipient_email' => $recipient,
            'subject' => $subject,
            'message' => $message,
            'payload' => json_encode($deliveryPayload),
            'idempotency_key' => $idempotencyKey,
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $availableAt
            ));
            $this->EmailTriggerOutbox->create();
            if (!$this->EmailTriggerOutbox->save($row, false)) CakeLog::write('error', 'Unable to enqueue email trigger '.$trigger['id'].' for '.$recipient.'.');
        }
    }

    /** @deprecated Retained temporarily for rollback/reference during migration. */
    public function _legacy_trigger_email($existingRecord = null){
        $modelName = $this->modelClass;
        unset($existingRecord[$modelName]['sr_no']);
        unset($existingRecord[$modelName]['created']);
        unset($existingRecord[$modelName]['modified']);
        unset($existingRecord[$modelName]['company_id']);
        unset($existingRecord[$modelName]['branchid']);
        unset($existingRecord[$modelName]['departmentid']);
        unset($existingRecord[$modelName]['status_user_id']);
        unset($existingRecord[$modelName]['record_status']);
        unset($existingRecord[$modelName]['file_key']);
        unset($existingRecord[$modelName]['file_id']);
        $this->loadModel('CustomTrigger');
        if($this->action == 'add')$action = 0;
        if($this->action == 'edit')$action = 1;
        // check for field changes
        // this idealy only should execute for edit
        if($this->action == 'edit'){
            $triggers = $this->CustomTrigger->find('all',array('recursive'=>-1, 'conditions'=>array(
            'CustomTrigger.custom_table_id'=>$this->request->params['named']['custom_table_id'],
            )));

            if($triggers){
                // check for each field change and if there is a change, trigger email as per conditions
                foreach($triggers as $trigger){



                    if(
                    $this->request->data[$modelName][$trigger['CustomTrigger']['field_name']] != $existingRecord[$modelName][$trigger['CustomTrigger']['field_name']] &&
                    $trigger['CustomTrigger']['changed_field_value'] == $this->request->data[$modelName][$trigger['CustomTrigger']['field_name']]
                    ){
                        $tos = $this->_get_tos($trigger);
                        if($tos){
                            $subject = $trigger['CustomTrigger']['name'];
                            $message = $trigger['CustomTrigger']['message'];
                            $this->_send_trigger_email($tos,$subject,$message);

                            $subject = $message = '';
                            $trigger = array();
                            // action based trigger
                            $trigger = $this->CustomTrigger->find('first',array('recursive'=>-1, 'conditions'=>array(
                            'CustomTrigger.custom_table_id'=>$this->request->params['named']['custom_table_id'],
                            'CustomTrigger.action'=>$action,
                            )));
                            if($trigger){
                                $tos = $this->_get_tos($trigger);
                                if($tos){
                                    $subject = $trigger['CustomTrigger']['name'];
                                    $message = $trigger['CustomTrigger']['message'];
                                    $this->_send_trigger_email($tos,$subject,$message);
                                }
                            }

                        }
                    }else{
                        if($trigger['CustomTrigger']['notify_departments'] == true){
                            if($existingRecord[$modelName]['custom_table_id']){
                                $customTable = $this->$modelName->CustomTable->find('first',array(
                                'conditions'=>array('CustomTable.id'=>$existingRecord[$modelName]['custom_table_id']),
                                'recursive'=>-1,
                                'fields'=>array('CustomTable.id','CustomTable.fields')));

                                if($customTable){
                                    $fields = json_decode($customTable['CustomTable']['fields'],true);
                                    foreach($fields as $field){
                                        if($field['linked_to'] == 'Departments' && $field['display_type'] == 4){
                                            $departments = json_decode($existingRecord[$modelName][$field['field_name']],true);
                                        }elseif($field['linked_to'] == 'Departments' && $field['display_type'] == 3){
                                            $departments[] = $existingRecord[$modelName][$field['field_name']];
                                        }
                                        $this->_get_emails_by_bdd(0,$departments);


                                        if($field['linked_to'] == 'Branches' && $field['display_type'] == 4){
                                            $branches = json_decode($existingRecord[$modelName][$field['field_name']],true);
                                        }elseif($field['linked_to'] == 'Departments' && $field['display_type'] == 3){
                                            $branches[] = $existingRecord[$modelName][$field['field_name']];
                                        }
                                        $this->_get_emails_by_bdd(1,$branches);

                                        if($field['linked_to'] == 'Designations' && $field['display_type'] == 4){
                                            $desiganations = json_decode($existingRecord[$modelName][$field['field_name']],true);
                                        }elseif($field['linked_to'] == 'Departments' && $field['display_type'] == 3){
                                            $desiganations[] = $existingRecord[$modelName][$field['field_name']];
                                        }

                                        $this->_get_emails_by_bdd(2,$desiganations);
                                    }

                                    $tos = $this->_get_tos($trigger);
                                    if($tos){
                                        $subject = $trigger['CustomTrigger']['name'];
                                        $message = $trigger['CustomTrigger']['message'];
                                        $this->_send_trigger_email(array_keys($tos),$subject,$message);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    public function _get_emails_by_bdd($type = null, $values = null){
        $this->loadModel('Employee');
        if($type == 0){
            $employees = $this->Employee->find('all',array('recursive'=>-1,'fields'=>array('Employee.id','Employee.name','Employee.office_email'),
            'conditions'=>array('Employee.department_id'=>$values)));
        }

        if($type == 1){
            $employees = $this->Employee->find('all',array('recursive'=>-1,'fields'=>array('Employee.id','Employee.name','Employee.office_email'),
            'conditions'=>array('Employee.branch_id'=>$values)));
        }

        if($type == 2){
            $employees = $this->Employee->find('all',array('recursive'=>-1,'fields'=>array('Employee.id','Employee.name','Employee.office_email'),
            'conditions'=>array('Employee.designation_id'=>$values)));
        }

        foreach($employees as $employee){
            if($employee)$tos[$employee['Employee']['office_email']] = $employee['Employee']['office_email'];
        }

        return $tos;
    }

    public function _get_tos($trigger = null){
        $this->loadModel('Employee');
        $modelName = $this->modelClass;
        foreach($this->$modelName->belongsTo as $belongs){
            if($belongs['className'] == 'Department')$department_field = $belongs['foreignKey'];
        }
        if($trigger['CustomTrigger']['notify_user'] != -1){
            $employee = $this->Employee->find('first',array('recursive'=>-1,'fields'=>array('Employee.id','Employee.office_email'),
            'conditions'=>array('Employee.id'=>$this->request->data[$modelName][$trigger['CustomTrigger']['notify_user']])));
            if($employee)$tos[$employee['Employee']['office_email']] = $employee['Employee']['office_email'];
        }
        if($trigger['CustomTrigger']['notify_admins'] == true){
            $this->Employee->User->virtualFields = array(
            'office_email'=>'select `employees`.`office_email` from `employees` where `employees`.`id` LIKE User.employee_id  LIMIT 1'
            );
            $users = $this->Employee->User->find('all',array(
            'conditions'=>array('User.is_mr'=>1),
            'fields'=>array('User.id','User.employee_id','User.office_email'),
            'recursive'=>-1,
            ));
            if($users){
                foreach($users as $user){
                    $tos[$user['User']['office_email']] = $user['User']['office_email'];
                }
            }
        }
        $employee = array();
        if($trigger['CustomTrigger']['notify_users']){
            $notify_users = json_decode($trigger['CustomTrigger']['notify_users'],true);
            if($notify_users){
                $employees = $this->Employee->find('list',array('fields'=>array('Employee.id','Employee.office_email'), 'conditions'=>array('Employee.is_hod'=>1, 'Employee.id'=>$notify_users)));
                foreach($employees as $employee){
                    $tos[$employee['Employee']['office_email']] = $employee['Employee']['office_email'];
                }
            }
        }
        $employee = array();
        if($trigger['CustomTrigger']['notify_hods'] == true && $department_field){
            // get HoDs for these departments
            // get added daprtments
            $departments = json_decode($this->request->data[$modelName][$department_field],true);
            if($departments){
                foreach($departments as $department){
                    $hod = $this->Employee->find('first',array('fields'=>array('Employee.id','Employee.office_email'), 'conditions'=>array('Employee.is_hod'=>1, 'Employee.department_id'=>$department)));
                    if($hod){
                        $tos[$hod['Employee']['office_email']] = $hod['Employee']['office_email'];
                    }
                }
            }
        }
        if($trigger['CustomTrigger']['hod_departments']){
            // get HoDs for these departments
            $notify_hods = $this->Employee->find('list',array('fields'=>array('Employee.id','Employee.office_email'), 'conditions'=>array('Employee.is_hod'=>1, 'Employee.department_id'=>json_decode($trigger['CustomTrigger']['hod_departments'],true))));
            foreach($notify_hods as $employee){
                $tos[$employee['Employee']['office_email']] = $employee['Employee']['office_email'];
            }
        }
        return $tos;
    }

    public function _send_trigger_email($tos = null,$subject = null, $message = null){
        try{
            App::uses('CakeEmail', 'Network/Email');
            $EmailConfig = new CakeEmail("fast");
            $EmailConfig->to($tos);
            $EmailConfig->subject($subject);
            $EmailConfig->template('emailTrigger');
            $EmailConfig->viewVars(array(
            'record' => $this->request->data[$this->modelClass]['name'].''.$this->request->data[$this->modelClass]['title'],
            'employee' => $this->Session->read('User.name'),
            'date_time' => date('Y-m-d h:i:s'),
            'h2tag'=>' Email from Email Triggers',
            'msg_content'=>$message));
            $EmailConfig->emailFormat('html');
            $EmailConfig->send();
        } catch(Exception $e) {
            CakeLog::write('debug',json_encode($e));
        }
    }

    public function _fetch_file($id = null){
        $document = $this->_qc_document_header($this->request->params['named']['qc_document_id']);
        if($this->action == 'edit'){
            if(!empty($customTable['CustomTable']['qc_document_id']) && !isset($this->request->params['named']['qc_document_id'])){
                $this->Session->setFlash(__('Select form first'));
                $this->redirect(array('controller'=>'custom_tables', 'action' => 'index'));
            }else{
                $document = $this->_qc_document_header($this->request->params['named']['qc_document_id']);
            }
            if(!empty($customTable['CustomTable']['process_id']) && !isset($this->request->params['named']['process_id'])){
                $this->Session->setFlash(__('Select form first'));
                $this->redirect(array('controller'=>'custom_tables', 'action' => 'index'));
            }else{
                $process = $this->_process_header($this->request->params['named']['process_id']);
            }
        }
        $customTable = $this->request->params['named']['custom_table_id'];
        $modelName = $this->modelClass;
        $customTable = $this->$modelName->CustomTable->find('first',array('conditions'=>array('CustomTable.id'=>$this->request->params['named']['custom_table_id']),'recursive'=>-1));
        $this->set('customTable',$customTable);
        // 0 = document
        // 1 = data
        // 2 = both
        if($document['QcDocument']['data_type'] && $document['QcDocument']['data_type'] == 1){
            // load table file
            $file_type = $document['QcDocument']['file_type'];
            $file_name = $file_name_without_ext = $this->_clean_table_names($document['QcDocument']['title']);
            $document_number = $document['QcDocument']['document_number'];
            $document_version = $document['QcDocument']['revision_number'];
            $file_name = $document_number.'-'.$file_name.'-'.$document_version;
            $file_name = $this->_clean_table_names($file_name);
            $file_name = $file_name .'.'.$file_type;
            $file_name_without_ext = $document_number.'-'.$file_name_without_ext.'-'.$document_version;
            $file_name_without_ext = $this->_clean_table_names($file_name_without_ext);
            $file['File']['id'] = $customTable['CustomTable']['id'];
            $file['File']['name'] = $file_name_without_ext;
            $file['File']['file_type'] = $file_type;
            $file['File']['file_key'] = $this->_generate_onlyoffice_key($this->request->params['named']['custom_table_id'].date('Ymdhis'));
            $file['File']['qc_document_id'] = $document['QcDocument']['id'];
            $file['File']['process_id'] = $process['Process']['id'];
            $file['File']['custom_table_id'] = $this->request->params['named']['custom_table_id'];
            $file['File']['model'] = $this->modelClass;
            $file['File']['controller'] = $this->request->controller;
            $file['File']['prepared_by'] = $file['File']['modified_by'] = $this->Session->read('User.employee_id');
            $file['File']['created'] = date('Y-m-d h:i:s');
            $file['File']['created_by'] = $file['File']['user_id'] = $this->Session->read('User.id');
            if($id)$file['File']['record_id'] = $id;
            else $file['File']['record_id'] = 'tmp';
            $file['File']['file_status'] = 0;
            $file['File']['data_received'] = 'added from prepare_update';
            return $file;
        }else{
            try{
                if($document['QcDocument']['data_update_type'] == 2){
                    if(isset($this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass]) && !empty($this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass]['file_id'])){
                        $this->loadModel('File');
                        $file = $this->File->find('first',array('recursive'=>-1, 'conditions'=>array(
                        'File.id'=>$this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass]['file_id'],
                        'File.controller'=>$this->request->controller
                        )));
                        if($file){
                            $file['File']['pre_file_key'] = $file['File']['file_key'];
                            $file['File']['file_status'] = 0;
                            $file['File']['data_received'] = 'added from fetch_file: mostly edit';
                            $this->File->create();
                            $this->File->save($file,false);
                            return $file;
                        }else{
                            return false;
                        }
                    }elseif(isset($this->request->data[$this->modelClass]['file_id']) &&  !empty($this->request->data[$this->modelClass]['file_id'])){
                        $this->loadModel('File');
                        $file = $this->File->find('first',array('recursive'=>-1, 'conditions'=>array(
                        'File.id'=>$this->request->data[$this->modelClass]['file_id'],
                        'File.controller'=>$this->request->controller
                        )));
                        if($file){
                            $file['File']['pre_file_key'] = $file['File']['file_key'];
                            $file['File']['file_status'] = 0;
                            $file['File']['data_received'] = 'added from fetch_file: mostly edit';
                            $this->File->create();
                            $this->File->save($file,false);
                            return $file;
                        }
                    }
                    exit;
                }else{
                    $this->loadModel('File');
                    $file = $this->File->find('first',array('recursive'=>-1, 'conditions'=>array('File.record_id'=>$id,'File.controller'=>$this->request->controller)));
                    if($file){
                        $file['File']['pre_file_key'] = $file['File']['file_key'];
                        $file['File']['file_key'] = $this->_generate_onlyoffice_key($file['File']['id'].date('Ymdhis'));
                        $file['File']['file_status'] = 0;
                        $file['File']['data_received'] = 'added from fetch_file: mostly edit';
                        $this->File->create();
                        $this->File->save($file,false);
                        return $file;
                    }else{
                        return false;
                    }
                }
            }catch(Exception $e){
                return false;
            }
        }
    }

    public function _clear_cake_cache(){
        Cache::clear();
        clearCache();
        exec('rm '. APP . 'tmp' . DS . 'cache' . DS . 'persistent/*');
        exec('rm '. APP . 'tmp' . DS . 'cache' . DS . 'models/*');
        exec('rm '. APP . 'tmp' . DS . 'cache' . DS . 'views/*');
    }

    public function add_date_new($date = null){
        $this->autoRender = false;
        App::uses('CustomFieldDateDefault', 'Lib');
        return CustomFieldDateDefault::calculate($this->request->data('fromDate'), (array)$this->request->data('linkedTos'));
    }

    public function _check_lock($id = null){
        if($this->action == 'edit' || $this->action == 'view'){
            $this->loadModel('RecordLock');
            $rec = $this->RecordLock->find('first',array(
            'conditions'=>array('RecordLock.lock_table_id'=>$this->modelClass)));
            if($rec){
                $table = Inflector::classify($rec['Table']['table_name']);
                foreach(json_decode($rec['Table']['fields'],true) as $field){
                    if($field['linked_to'] != -1 && Inflector::classify($field['linked_to']) == $this->modelClass){
                        $chk_field = $field['field_name'];
                    }else{
                        $chk_field = 'id';
                    }
                }
                try{$this->loadModel($table);}catch (Exception $e){}
                try{
                    $condition = array($table.'.'.$rec['RecordLock']['table_field'] => $rec['RecordLock']['csvoption'],
                    $table.'.'.$chk_field => $this->request->params['pass'][0]);
                    $record = $this->$table->find('count',array(
                    'conditions'=>$condition));
                }catch (Exception $e){}
                if($record > 0){
                    if($this->action == 'edit'){
                        $this->redirect(array('action' => 'view',$this->request->params['pass'][0]));
                    }else{
                        $this->set('lock_message',$rec['RecordLock']['message']);
                    }
                }
            }
        }
    }

    public function load_document_version(){
        $this->set('thisKey',$this->request->data['key']);
        $this->render('/Elements/load_document_version');
    }

    public function generate_pdf(){
        if ($this->request->is('post') || $this->request->is('put')) {

        }else{
            $this->render('/Elements/sign_pdf');
        }
    }

    public function onlyofficechk(){
        $this->autoRender = false;
        $this->loadModel('UserSession');
        $session = $this->UserSession->find('first',array('recursive'=>-1,'fields'=>array('UserSession.id','UserSession.user_id','UserSession.start_time','UserSession.end_time'), 'conditions' => array(
        'UserSession.user_id'=>$this->data['user_id'],
        'UserSession.id'=>$this->data['user_session_id'])));
        if($session){
            return json_encode($session);
        }else{
            return json_encode($session);
        }
        exit;
    }

    public function check_document(){
        $this->layout = 'ajax';
        $is_qc = false;
        $field = str_replace('data['.$this->modelClass.'][','', $this->request->params['pass'][1]);
        $field = str_replace(']','',$field);
        if($this->request->params['named']['custom_table_id']){
            $this->loadModel('CustomTable');
            $customTable = $this->CustomTable->find('first',array('conditions'=>array('CustomTable.id'=>$this->request->params['named']['custom_table_id']),'recursive'=>-1,'fields'=>array('CustomTable.id','CustomTable.fields')));
            $fields = json_decode($customTable['CustomTable']['fields'],true);
            foreach($fields as $fs){
                if($fs['field_name'] == $field){
                    $showdocs = $fs['showdocs'];
                    $showdocs_mode = $fs['showdocs_mode'];
                    $showdocs_copy = $fs['showdocs_copy'];
                    $this->set('fs',$fs);
                    // try and get the record details
                    $recordModel = Inflector::Classify($fs['linked_to']);
                    $this->loadModel($recordModel);
                    $thisRecord  = $this->$recordModel->find('first',array('conditions'=>array($recordModel.'.id'=>$this->request->params['pass'][0]),'recursive'=>-1));
                    if($thisRecord){
                        $this->set('thisRecord',$thisRecord);
                        $this->set('thisModel',$recordModel);
                    }
                }
            }
        }
        $modelName = $this->modelClass;
        // check for additional files
        $record = $this->$modelName->find('first',array(
        'conditions'=>array($modelName.'.id'=>$this->request->params['named']['record_id']),
        'recursive'=>-1,
        'fields'=>array($modelName.'.id',$modelName.'.additional_files')));
        $additionalFiles = json_decode($record[$modelName]['additional_files'],true);
        $belongs = $this->$modelName->belongsTo;
        $this->loadModel('File');
        $ref = trim(str_replace(Router::url('/', true) .$this->request->controller,'-', $this->referer()));
        $ref = explode('/',$ref);
        if($ref[1] == 'add')$action = 'add';
        if($ref[1] == 'edit')$action = 'edit';
        foreach($belongs as $table => $data ){
            if($data['foreignKey'] == $field){
                $newModel = $data['className'];
                $this->loadModel($newModel);
                if($newModel != 'QcDocument'){
                    if($this->request->params['named']['showdocs'] == 1){
                        $fileloaded = false;
                        if(
                        ($this->request->params['named']['showdocs_mode'] == 0) ||
                        ($this->request->params['named']['showdocs_mode'] == 0 && $this->request->params['named']['showdocs_copy'] == 1)){
                            //just load original file in view mode
                            $file = $this->File->find('first',array('recursive'=>-1, 'conditions'=>array('File.model'=>$newModel,'File.record_id'=>$this->request->params['pass'][0])));
                            $this->set('is_qc',false);
                            $this->set('fileEdit',$file);
                            $fileloaded = true;
                        }
                        if($this->request->params['named']['showdocs_mode'] == 1 && $this->request->params['named']['showdocs_copy'] == 0){
                            // load original file in edit mode
                            $file = $this->File->find('first',array('recursive'=>-1, 'conditions'=>array('File.model'=>$newModel,'File.record_id'=>$this->request->params['pass'][0])));
                            $this->set('is_qc',false);
                            $this->set('fileEdit',$file);
                            $fileloaded = true;
                        }
                        if($fileloaded == false){
                            if($action == 'add'){
                                if($this->request->params['named']['showdocs_mode'] == 1 && $this->request->params['named']['showdocs_copy'] == 1){
                                    //just load original file in view mode
                                    $file = $this->File->find('first',array('recursive'=>-1, 'conditions'=>array('File.model'=>$newModel,'File.record_id'=>$this->request->params['pass'][0])));
                                    if($file){
                                        $newFile = $file;
                                        unset($newFile['File']['id']);
                                        unset($newFile['File']['sr_no']);
                                        $newFile['File']['model'] = $modelName;
                                        $newFile['File']['controller'] = $this->request->controller;
                                        $newFile['File']['created_by'] = $newFile['File']['modified_by'] = $this->Session->read('User.id');
                                        $newFile['File']['prepared_by'] = $newFile['File']['approved_by'] = $this->Session->read('User.employee_id');
                                        $newFile['File']['file_key'] = $this->_generate_onlyoffice_key($file['File']['id'].date('Ymdhis'));
                                        $newFile['File']['version_keys'] = NULL;
                                        $newFile['File']['data_received'] = 'additional files';
                                        // delete any existing files by this user which are tmp+additional files
                                        $filesToDelete = $this->File->find('all',array('conditions'=>array(
                                        'File.data_received'=>'additional files',
                                        'File.created_by'=>$this->Session->read('User.id')
                                        ),'recursive'=>-1));
                                        $path = Configure::read('files') . DS . 'files';
                                        foreach($filesToDelete as $fileToDelete){
                                            $toDelete = new Folder($path . DS . $fileToDelete['File']['id']);
                                            $toDelete->delete();
                                            $this->File->delete($fileToDelete['File']['id']);
                                        }
                                        // now add new file
                                        $this->File->create();
                                        if($this->File->save($newFile,false)){
                                            $newFile['File']['id'] = $this->File->id;
                                            $doc  = $path . DS  . $file['File']['id'] . DS . $file['File']['name'].'.'.$file['File']['file_type'];
                                            $docsave = $path . DS . $newFile['File']['id'] . DS . $file['File']['name'].'.'.$file['File']['file_type'];
                                            if(!file_exists($docsave)){
                                                $newFolder = new Folder();
                                                $newFolder->create(WWW_ROOT . DS . 'files' . DS . $this->Session->read('User.company_id') . DS . 'files' . DS . $this->File->id,0777);
                                                copy($doc,$docsave);
                                            }
                                        }
                                        $this->set('is_qc',false);
                                        $this->set('fileEdit',$newFile);
                                    }
                                }
                            }else{
                                foreach($additionalFiles as $additionalFile){
                                    $file = $this->File->find('first',array('conditions'=>array('File.id'=>$additionalFile),'recursive'=>-1));
                                    $this->set('is_qc',false);
                                    $this->set('fileEdit',$file);
                                }
                            }
                        }
                    }
                    // for qc documents
                }else{
                    $is_qc = true;
                    $this->loadModel('QcDocument');
                    $qcfile = $this->QcDocument->find('first',array('recursive'=>-1,
                    'conditions'=>array(
                    'QcDocument.id'=>$this->request->params['pass'][0],
                    'OR'=>array(
                    'QcDocument.prepared_by'=> $this->Session->read('User.employee_id'),
                    'QcDocument.approved_by'=> $this->Session->read('User.employee_id'),
                    'QcDocument.issued_by'=> $this->Session->read('User.employee_id'),
                    'QcDocument.branches LIKE' => '%'.$this->Session->read('User.branch_id').'%',
                    'QcDocument.departments LIKE' => '%'.$this->Session->read('User.department_id').'%',
                    'QcDocument.user_id LIKE' => '%'.$this->Session->read('User.id').'%',
                    )
                    )
                    ));
                    // check if file already exists
                    if($qcfile && $showdocs_copy != 0){
                        if($showdocs_copy == 1){
                            $this->loadModel('File');
                            $file = $this->File->find('first',array('conditions'=>array(
                            'File.record_id'=>$this->request->params['named']['record_id'],
                            'File.qc_document_id'=>$qcfile['QcDocument']['id']
                            ),'recursive'=>-1,'order'=>array('File.sr_no'=>'ASC')));
                            // add new file to files table
                            // copy qc file to new files id folder
                            if($file){
                                $file['File']['modified_by'] = $this->Session->read('User.employee_id');
                                $file['File']['modified'] = date('Y-m-d h:i:s');
                                $file['File']['file_status'] = 0;
                                $file['File']['data_received'] = 'Already found '. $this->request->params['named']['record_id'];
                                $this->File->create();
                                if($this->File->save($file,false)){
                                }
                            }else{
                                if(empty($this->request->params['named']['record_id']))$this->request->params['named']['record_id'] = 'tmp';
                                $file_type = $qcfile['QcDocument']['file_type'];
                                $file_name = $file_name_without_ext = $this->_clean_table_names($qcfile['QcDocument']['title']);
                                $document_number = $qcfile['QcDocument']['document_number'];
                                $document_version = $qcfile['QcDocument']['revision_number'];
                                $file_name = $document_number.'-'.$file_name.'-'.$document_version;
                                $file_name = $this->_clean_table_names($file_name);
                                $file_name_without_ext = $document_number.'-'.$file_name_without_ext.'-'.$document_version;
                                $file_name_without_ext = $this->_clean_table_names($file_name_without_ext);
                                $file['File']['name'] = $file_name;
                                $file['File']['file_type'] = $qcfile['QcDocument']['file_type'];
                                $file['File']['file_key'] = $this->_generate_onlyoffice_key($qcfile['QcDocument']['file_type'].date('Ymdhis'));
                                $file['File']['qc_document_id'] = $qcfile['QcDocument']['id'];
                                $file['File']['process_id'] = $process['Process']['id'];
                                $file['File']['custom_table_id'] = $this->request->params['named']['custom_table_id'];
                                $file['File']['model'] = 'QcDocument';
                                $file['File']['controller'] = 'qc_documents';
                                $file['File']['prepared_by'] = $file['File']['modified_by'] = $this->Session->read('User.employee_id');
                                $file['File']['created'] = date('Y-m-d h:i:s');
                                $file['File']['created_by'] = $file['File']['user_id'] = $this->Session->read('User.id');
                                $file['File']['record_id'] = $this->request->params['named']['record_id'];
                                $file['File']['file_status'] = 0;
                                $file['File']['data_received'] = 'added from copy file 2';
                                $this->File->create();
                                if($this->File->save($file,false)){
                                    $doc  = WWW_ROOT . DS . 'files' . DS . $this->Session->read('User.company_id') . DS . 'qc_documents' . DS . $qcfile['QcDocument']['id'] . DS . $file['File']['name'].'.'.$file['File']['file_type'];
                                    $docsave = WWW_ROOT . DS . 'files' . DS . $this->Session->read('User.company_id') . DS . 'files' . DS . $this->File->id . DS . $file['File']['name'].'.'.$file['File']['file_type'];
                                    if(!file_exists($docsave)){
                                        $newFolder = new Folder();
                                        $newFolder->create(WWW_ROOT . DS . 'files' . DS . $this->Session->read('User.company_id') . DS . 'files' . DS . $this->File->id,0777);
                                        copy($doc,$docsave);
                                    }
                                }
                                $file['File']['id'] = $this->File->id;
                            }
                            $this->set('is_qc',false);
                            $this->set('fileEdit',$file);
                        }else{
                            if($qcfile){
                                $filepath = WWW_ROOT . DS . 'files' . DS . $this->Session->read('User.company_id') . DS . 'qc_documents' . DS . $file['File']['id'];
                                $filename = $filepath . DS . $file['File']['name'].'.'.$file['File']['file_type'];
                                if(file_exists($filename)){
                                    $this->set('is_qc',$is_qc);
                                    $this->set('fileEdit',$qcfile);
                                }else{
                                    // return false;
                                }
                            }
                        }
                    }
                }
            }
        }
        $this->view = '/Elements/load_extra_document';
        return $this->viewVars;
    }

    public function delete_document(){
        if($this->request->controller != 'qc_documents'){
            $this->view = '/Elements/delete_document';
            if ($this->request->is('post')) {
                $this->loadModel('User');
                $user = $this->User->find('first', array('conditions' => array('User.status' => 1, 'User.soft_delete' => 0, 'User.publish' => 1, 'User.username' => $this->Session->read('User.username'))));
                if ($user) {
                    if (trim($user['User']['password']) != trim(Security::hash($this->request->data[Inflector::classify($this->request->controller)]['password'], 'md5', true))) {
                        $this->Session->setFlash(__('Incorrect password', true), 'default', array('class' => 'alert-danger'));
                    } else {
                        $getid = explode('/',base64_decode($this->request->data[Inflector::classify($this->request->controller)]['url']));
                        $id = $getid[count($getid)-2];
                        $name = $getid[count($getid)-1];
                        $this->loadModel('File');
                        $this->File->delete($id,false);
                        unlink(Configure::read("files") . DS . 'files' . DS . $id . DS . $name);
                        $this->Session->setFlash(__('File Deleted', true), 'default', array('class' => 'alert-success'));
                        $this->redirect($this->request->data[Inflector::classify($this->request->controller)]['ref']);
                    }
                }
            } else {
                $this->set('ref', $this->referer());
            }
        }
    }

    public function _returnDetaultField($allFields = null){
        $linkedTosWithDisplay = array();
        if (!is_array($allFields)) return $linkedTosWithDisplay;
        foreach($allFields as $field){
            if(isset($field['linked_to']) && $field['linked_to'] != -1){
                $model = Inflector::classify(Inflector::singularize($field['linked_to']));
                try{
                    $this->loadModel($model);
                    $linkedTosWithDisplay[Inflector::classify($field['field_name'])] = $this->$model->displayField;
                }catch (Exception $e){
                }
            }
        }
        return $linkedTosWithDisplay;
    }

    public function checkunique($value = null,$field_name = null){
        $this->autoRender = false;
        $model = $this->modelClass;
        $rec = $this->$model->find('count',array('conditions'=>array($model.'.'.$field_name => base64_decode($value))));
        if($rec == 0){
            return false;
        }else{
            return true;
        }

    }

    /**
     * Browser-side duplicate validation for the application masters.
     * The controller/field whitelist prevents this endpoint from becoming an
     * arbitrary database-field lookup, and the record id makes edits safe.
     */
    public function check_duplicate(){
        $this->autoRender = false;
        $this->response->type('json');

        $allowedFields = array(
            'branches' => array('name'),
            'departments' => array('name'),
            'designations' => array('name'),
            'employees' => array('employee_number', 'office_email'),
            'users' => array('username', 'employee_id')
        );
        $controller = $this->request->params['controller'];
        $field = isset($this->request->data['field']) ? $this->request->data['field'] : '';
        $value = isset($this->request->data['value']) ? trim($this->request->data['value']) : '';
        $recordId = isset($this->request->data['id']) ? trim($this->request->data['id']) : '';

        if(!$this->request->is('post') || empty($this->Session->read('User.id')) ||
            !isset($allowedFields[$controller]) || !in_array($field, $allowedFields[$controller], true)){
            $this->response->statusCode(400);
            $this->response->body(json_encode(false));
            return $this->response;
        }

        // Empty optional values are left to the normal required-field rules.
        if($value === ''){
            $this->response->body(json_encode(true));
            return $this->response;
        }

        $model = $this->modelClass;
        $dataSource = $this->$model->getDataSource();
        $qualifiedField = $dataSource->name($model.'.'.$field);
        $conditions = array(
            'LOWER(TRIM('.$qualifiedField.')) = '.$dataSource->value(strtolower($value), 'string')
        );
        if($recordId !== '') $conditions[$model.'.'.$this->$model->primaryKey.' !='] = $recordId;

        $duplicate = $this->$model->find('count', array(
            'recursive' => -1,
            'conditions' => $conditions
        ));
        $this->response->body(json_encode($duplicate === 0));
        return $this->response;
    }

    public function code_input_main($id = null){
        $table = $this->CustomTable->find('first',array('fields'=>array('CustomTable.id','CustomTable.add_form_script','CustomTable.edit_form_script','CustomTable.table_name'),'recursive'=>-1, 'conditions'=>array('CustomTable.id'=>$id)));
        if($table){
            $this->set('table',$table);
        }
        $this->view = '/Elements/code_input_main';

    }

    public function return_value_for_dropdown($model = null, $field = null,$id = null){
        $this->autoRender = false;
        try{
            $model = Inflector::classify($model);
            $this->loadModel($model);
            $rec = $this->$model->find('first',array('conditions'=>array($model.'.id' => $id),'fields'=>array($model.'.id',$model.'.'.$field)));
            if($rec){
                return $rec[$model][$field];
            }else{
                return false;
            }
        }catch (Exception $e){
            return false;
        }
        exit;
    }

    public function return_options_for_dropdown($parent = null, $child = null,$id = null){
        try{
            $parent = Inflector::Classify($parent);
            $child = Inflector::Classify($child);
            $this->autoRender = false;
            $this->loadModel($child);
            $belongs = $this->$child->belongsTo;
            if(in_array($parent,array_keys($belongs))){
                $key = $belongs[$parent]['foreignKey'];
            }
            if($key){
                $rec = $this->$child->find('list',array('conditions'=>array($child.'.'.$key => $id)));
                if($rec){
                    $con_str.= '<option value=-1>Select</option>';
                    foreach ($rec as $key => $value) {
                        $con_str.= '<option value=' . $key . '>' . $value . '</option>';
                    }
                    return $con_str;
                }else{
                    return false;
                }
            }else{
                return false;
            }
        }catch (Exception $e){
            return false;
        }
        exit;
    }

    public function fetch_last_record($model = null, $field = null, $order = null, $id = null){
        try{
            $this->loadModel($model);
            $rec = $this->$model->find('first',array('fields'=>array($model.'.'.$field,$model.'.created') ,'order'=>array($model.'.created' => $order),'recursive'=>-1));
            if($rec){
                return $rec[$model][$field];
            }else{
                return 0;
            }
        }catch (Exception $e){
            return false;
        }
    }

    public function _fetch_record($model = null, $key = null, $field = null, $order = null, $id = null){
        $parent = Inflector::Classify($model);
        try{
            $this->loadModel($model);
            if($order == 'first')$order = ' DESC';
            if($order == 'last')$order = ' ASC';
            if(empty($field))$field = $this->$model->displayField;

            $rec = $this->$model->find('first',array('conditions'=>array($model.'.'.$key => $id),'recursive'=>-1));
            if($rec){
                return $rec[$model][$field];
            }else{
                return false;
            }
        }catch (Exception $e){
            return false;
        }
        exit;
    }
    public function fetch_record($model = null, $key = null, $field = null, $order = null, $id = null){

        $this->autoRender = false;
        $parent = Inflector::Classify($model);
        try{
            $this->loadModel($model);
            if($order == 'first')$order = ' DESC';
            if($order == 'last')$order = ' ASC';
            if(empty($field))$field = $this->$model->displayField;

            $rec = $this->$model->find('first',array('conditions'=>array($model.'.'.$key => $id),'recursive'=>-1));
            if($rec){
                return $rec[$model][$field];
            }else{
                return false;
            }
        }catch (Exception $e){
            return false;
        }
        exit;
    }

    public function field_fetch($model = null, $fieldTobeChanged = null, $label = false, $readonly = null){
        $selectedModelName = $model;
        $currModel = $this->modelClass;
        try{
            $rec = $this->$currModel->$selectedModelName->find('first',array(
            'conditions'=>array($model.'.id'=>$this->request->params['named']['id']),
            'fields'=>array($model.'.id',$model.'.'.$this->request->params['pass'][1]),
            'recursive'=>-1));
            if($rec){
                $this->set('record_value',$rec[$model][$this->request->params['pass'][1]]);
            }
        }catch(Exception $e){
        }

        $this->set('selectedModelName',$selectedModelName);
        $thisModel = $this->modelClass;
        $selectedModel = $this->$thisModel->belongsTo[$model];
        $model = $selectedModel['className'];
        $this->loadModel($model);
        $fields = $this->$model->schema();
        $fieldOnForm = $selectedModel['foreignKey'];
        $fieldDetails = $fields[$fieldTobeChanged];
        $tableName = $this->$model->useTable;
        // check if model exists in custome table
        $this->loadModel('CustomTable');
        $table = Inflector::underscore($selectedModel['className']);
        $this->loadModel('CustomTable');
        $customTable = $this->CustomTable->find('first',array('recursive'=>-1, 'fields'=>array('CustomTable.id','CustomTable.name','CustomTable.fields'), 'conditions'=>array('CustomTable.table_name LIKE '=> $tableName)));
        if($customTable){
            $customTableFields = json_decode($customTable['CustomTable']['fields'],true);
            if($fieldDetails['type'] == 'boolean'){
                // if field is publish
                if($fieldTobeChanged == 'publish'){
                    $this->set('type','checkbox');
                }else{
                }
                // try and get values from model
            }
            if($fieldDetails['type'] == 'integer' && $fieldDetails['length'] == null ){
                if($customTable){
                    foreach($customTableFields as $customTableField){
                        if($customTableField['field_name'] == $fieldTobeChanged){
                            $values = explode(',',$customTableField['csvoptions']);
                            $this->set('values',$values);
                        }
                    }
                }
            }
            if($fieldDetails['type'] == 'string' && $fieldDetails['length'] == 36 ){
                foreach($customTableFields as $customTableField){
                    if($customTableField['field_name'] == $fieldTobeChanged){
                        $newModel = Inflector::classify($customTableField['linked_to']);
                        $this->loadModel($newModel);
                        $options = $this->$newModel->find('list');
                        $this->set('values',$options);
                    }else{
                    }
                }
            }
        }else{
            $field_details = json_decode(base64_decode($this->request->params['named']['field_details']),true);
            $findModel = base64_decode($field_details['field_label']);
            $newModel = $this->$thisModel->belongsTo[$findModel]['className'];
            $this->loadModel($newModel);
            $fieldSchema = $this->$newModel->schema();
            $field_details = $fieldSchema[$fieldTobeChanged];
            if($fieldDetails['type'] == 'boolean'){
                // if field is publish
                if($fieldTobeChanged == 'publish'){
                    $this->set('type','checkbox');
                }else{
                }
                // try and get values from model
            }
            if($field_details['type'] == 'integer' && ($field_details['length'] == null || $field_details['length'] == 1 || $field_details['length'] == 11)){
                //check in $customArray in Model
                $fieldDetails['length'] = 1;
                $customArray = $this->$newModel->customArray;
                if($customArray[Inflector::pluralize(Inflector::variable($fieldTobeChanged))]){
                    $values = $customArray[Inflector::pluralize(Inflector::variable($fieldTobeChanged))];
                    $this->set('values',$values);
                }
            }
            if($field_details['type'] == 'string' && $field_details['length'] == 36){
                foreach($this->$newModel->belongsTo as $m => $d){
                    if($d['foreignKey'] == $fieldTobeChanged){
                        $newClass = $d['className'];
                        $this->loadModel($newClass);
                        $options = $this->$newClass->find('list');
                        $this->set('values',$options);
                    }
                }
            }
        }
        $this->set('model',$model);
        $this->set('label',$label);
        $this->set('fieldTobeChanged',$fieldTobeChanged);
        $this->set('fieldDetails',$fieldDetails);
        $this->set('schema',$this->$model->schema());
        $this->render('/Elements/field_fetch');
    }

    /**
     * Final FlinkISO PDF pipeline:
     *   1. ONLYOFFICE converts the source document to PDF.
     *   2. ONLYOFFICE applies the QMS status watermark during conversion.
     *   3. pdftk applies the final open/owner password and permission flags.
     *
     * This pipeline has no legacy HTML-to-PDF engine dependency.
     */
    public function _generate_onlyoffice_pdf($url = null,$filetype = null,$outputtype = null, $password = null, $title = null,$record_id = null,$cover = null,$attach_cover = null){
        $path = rtrim(Configure::read('OnlyofficeConversionApi'), '/') . '/ConvertService.ashx';
        $key = $this->_generate_onlyoffice_key($record_id . date('YmdHis'));
        $polling = !empty($this->request->data['DocumentDownload']['conversion_request'])
            && $this->request->controller === 'document_downloads'
            && $this->request->action === 'download'
            && isset($this->request->params['named']['type']) && in_array($this->request->params['named']['type'], array('qc','rec'), true);
        if($polling) {
            $requestId = $this->request->data['DocumentDownload']['conversion_request'];
            if(!is_string($requestId) || !preg_match('/^[a-zA-Z0-9_-]{16,80}$/D', $requestId)) throw new RuntimeException('Invalid PDF conversion request.');
            $jobPath = 'OnlyofficePdfJobs.'.hash('sha256', $requestId.'|'.$record_id.'|'.$url.'|'.$outputtype.'|'.(int)$cover);
            $job = $this->Session->read($jobPath);
            if(!$job) {
                $job = array('key'=>'pdf_'.bin2hex(random_bytes(10)), 'started'=>time());
                $this->Session->write($jobPath, $job);
            }
            $key = $job['key'];
            $securityHash = hash('sha256', json_encode(array($password, $this->request->data['DocumentDownload'])));
            if(!empty($job['output']) && isset($job['security_hash']) && $job['security_hash'] === $securityHash
                && is_file($job['output']) && filesize($job['output']) > 0) return $job['output'];
            if(time() - $job['started'] > 240) throw new RuntimeException('PDF conversion did not finish within four minutes. Retry the download.');
        }

        $arr = array(
            'async' => $polling,
            'url' => $url,
            'outputtype' => $outputtype,
            'filetype' => $filetype,
            'title' => $title,
            'key' => $key,
        );

        // ONLYOFFICE applies the QMS status watermark during PDF conversion.
        if(strtolower((string)$outputtype) === 'pdf' && $cover == false){
            $watermarkText = $this->_onlyoffice_pdf_watermark_text($record_id);
            if($watermarkText !== ''){
                $arr['watermark'] = array(
                    'align' => 1,
                    'fill' => array(),
                    'height' => 80,
                    'margins' => array(5,5,5,5),
                    'paragraphs' => array(
                        array(
                            'align' => 2,
                            'fill' => array(),
                            'linespacing' => 1,
                            'runs' => array(
                                array(
                                    'bold' => true,
                                    'italic' => false,
                                    'fill' => array(170,170,170),
                                    'font-family' => 'Arial',
                                    'font-size' => 42,
                                    'strikeout' => false,
                                    'text' => $watermarkText,
                                    'underline' => false,
                                )
                            )
                        )
                    ),
                    'rotate' => -45,
                    'transparent' => 0.70,
                    'type' => 'rect',
                    'stroke-width' => 0,
                    'stroke' => array(),
                    'width' => 160,
                );
            }
        }

        // Sign the final payload, including the watermark options.
        $arr['token'] = $this->generateJWT($arr);
        $response = $this->_onlyoffice_conversion_request($path, $arr, $polling ? 15 : 60);
        if(!empty($response['error'])){
            throw new RuntimeException('ONLYOFFICE conversion failed. Error code: ' . $response['error']);
        }
        if($polling && empty($response['endConvert'])) throw new RuntimeException('PDF conversion is in progress.', 202);
        if(empty($response['fileUrl'])){
            throw new RuntimeException('ONLYOFFICE conversion did not return a file URL.');
        }

        $new_data = @file_get_contents($response['fileUrl']);
        if($new_data === false){
            throw new RuntimeException('Unable to download the converted PDF from ONLYOFFICE.');
        }

        $savepath = WWW_ROOT . 'files' . DS . 'pdf' . DS .
            $this->Session->read('User.id') . DS . $record_id;

        if(!file_exists($savepath)){
            $folder = new Folder();
            if(!$folder->create($savepath, 0777)){
                throw new RuntimeException('PDF folder creation failed.');
            }
        }

        if($cover == false){
            $file_for_save = $savepath . DS . '-remove-pdf-' .
                $title . '-' . date('His') . '.' . $outputtype;

            if(file_put_contents($file_for_save, $new_data, LOCK_EX) === false){
                throw new RuntimeException('Unable to save the ONLYOFFICE generated PDF.');
            }

            // Password comes from the existing DocumentDownload form when present.
            if(empty($password) && !empty($this->request->data['DocumentDownload']['password'])){
                $password = $this->request->data['DocumentDownload']['password'];
            }

            $secured = $this->add_password($file_for_save, $password, $record_id);
            if($polling) {
                $job['output'] = $secured;
                $job['security_hash'] = $securityHash;
                $this->Session->write($jobPath, $job);
            }
            return $secured;
        }

        // Compatibility path for callers that separately generate a cover.
        $file_for_save = $savepath . DS . 'cover-pdf.' . $outputtype;
        if(file_put_contents($file_for_save, $new_data, LOCK_EX) === false){
            throw new RuntimeException('Unable to save the ONLYOFFICE generated cover PDF.');
        }

        $template = $savepath . DS . 'template.html';
        if(file_exists($template)) @unlink($template);

        return $file_for_save;
    }

    protected function _onlyoffice_pdf_watermark_text($record_id = null){
        if(empty($record_id)) return '';

        $this->loadModel('QcDocument');
        $qcDocument = $this->QcDocument->find('first', array(
            'conditions' => array('QcDocument.id' => $record_id),
            'fields' => array('QcDocument.id','QcDocument.document_status'),
            'recursive' => -1
        ));

        // Custom-table PDF generation passes the record id, not the related
        // QcDocument id. The download controller has already loaded that
        // document into viewVars, so use it when the direct lookup is empty.
        if(empty($qcDocument['QcDocument']) && !empty($this->viewVars['qcDocument']['QcDocument'])){
            $qcDocument = $this->viewVars['qcDocument'];
        }

        if(empty($qcDocument['QcDocument'])) return '';

        $status = $qcDocument['QcDocument']['document_status'];
        if(isset($this->QcDocument->customArray['documentStatuses'][$status])){
            return strtoupper(trim($this->QcDocument->customArray['documentStatuses'][$status]));
        }

        return strtoupper(trim((string)$status));
    }

    /**
     * Final PDF security stage.
     *
     * ONLYOFFICE has already created the complete PDF and watermark.
     * pdftk is used here only to apply the open password, owner password
     * and the existing FlinkISO permission selections.
     */
    public function add_password($pdf = null, $password = null, $record_id = null){
        if(empty($pdf) || !file_exists($pdf)){
            return false;
        }

        $allow = '';

        if(!empty($this->request->data['DocumentDownload'])){
            $dd = $this->request->data['DocumentDownload'];

            if(!empty($dd['printing']))             $allow .= 'printing ';
            if(!empty($dd['degraded_printing']))   $allow .= 'DegradedPrinting ';
            if(!empty($dd['modify_contents']))     $allow .= 'ModifyContents ';
            if(!empty($dd['copy_contents']))       $allow .= 'CopyContents ';
            if(!empty($dd['screen_readers']))      $allow .= 'ScreenReaders ';
            if(!empty($dd['assembly']))            $allow .= 'Assembly ';
            if(!empty($dd['fill_in']))             $allow .= 'FillIn ';
            if(!empty($dd['modify_annotations']))  $allow .= 'ModifyAnnotations ';

            if(empty($password) && !empty($dd['password'])){
                $password = $dd['password'];
            }
        }

        $allowcommand = trim($allow) !== '' ? ' allow ' . trim($allow) : '';

        $output = str_replace('-remove-pdf-', '', $pdf);
        if(isset($this->request->params['named']['id']) &&
            !empty($this->request->params['named']['id']) &&
            !empty($record_id)){
            $output = str_replace($record_id, $this->request->params['named']['id'], $output);
        }

        $outputDirectory = dirname($output);
        if(!is_dir($outputDirectory) && !mkdir($outputDirectory, 0777, true) && !is_dir($outputDirectory)) {
            throw new RuntimeException('Unable to create the PDF download folder.');
        }

        // Existing core.php installations may deliberately include a trailing
        // space in PDFTkPath. Normalize it here so both forms are supported.
        $pdftk = trim((string)Configure::read('PDFTkPath'));
        if(empty($pdftk)){
            throw new RuntimeException(__('PDFTkPath is not configured.'));
        }
        if(!is_executable($pdftk)){
            throw new RuntimeException(__('pdftk executable not found or not executable: ') . $pdftk);
        }

        $command = escapeshellarg($pdftk) . ' ' . escapeshellarg($pdf) . ' output ' . escapeshellarg($output);

        if(!empty($password)){
            $ownerpass = $password . '-owner';
            $command .= ' user_pw ' . escapeshellarg($password);
            $command .= ' owner_pw ' . escapeshellarg($ownerpass);
        }

        if($allowcommand !== ''){
            // pdftk permission keywords are controlled values created above.
            $command .= $allowcommand;
        }

        $stderr = array();
        $returnCode = 0;
        exec($command . ' 2>&1', $stderr, $returnCode);

        if($returnCode !== 0 || !file_exists($output)){
            throw new RuntimeException(
                __('pdftk failed to apply PDF security: ') . implode("\n", $stderr)
            );
        }

        if(realpath($pdf) !== realpath($output) && file_exists($pdf)){
            @unlink($pdf);
        }

        return $output;
    }

    /**
     * Kept only so existing callers do not fatal.
     * Signature stamping is intentionally not part of this pipeline.
     * It is intentionally not part of this test pipeline.
     */
    public function _sign_to_pdf($sign = null,$record_id = null,$font_face = null, $font_size = null){
        return false;
    }

    public function _fetch_signature($employee_id = null){
        if (empty($employee_id)) return '';
        $this->loadModel('Employee');
        $conditions = array(
        'Employee.id' => $employee_id,
        'Employee.publish' => 1,
        'Employee.soft_delete' => 0,
        );
        $companyId = $this->Session->read('User.company_id');
        if (!empty($companyId)) $conditions['Employee.company_id'] = $companyId;
        $employee = $this->Employee->find('first', array(
        'recursive' => -1,
        'fields' => array('Employee.id', 'Employee.signature'),
        'conditions' => $conditions,
        ));
        if (empty($employee['Employee']['id'])) return 'Signature not available';

        $imagePath = WWW_ROOT . 'img' . DS . $companyId . DS . 'signature' . DS . $employee['Employee']['id'] . DS . 'sign.png';
        if (file_exists($imagePath)) {
            $imageUrl = Router::url('/', true) . 'img/' . rawurlencode($companyId) . '/signature/' . rawurlencode($employee['Employee']['id']) . '/sign.png';
            return '<img src="' . htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8') . '" width="100"><br />';
        }
        if (!empty($employee['Employee']['signature'])) {
            return '<img src="' . htmlspecialchars($employee['Employee']['signature'], ENT_QUOTES, 'UTF-8') . '" width="100"><br />';
        }
        return 'Signature not available';
    }

    public function load_process($custom_table_id = null){
        $this->loadModel('CustomTableProcess');
        $processes = $this->CustomTableProcess->find('all',array(
        'fields'=>array('Process.id','Process.name','CustomTableProcess.sequence'),
        'order'=>array('CustomTableProcess.sequence'=>'ASC'),
        'conditions'=>array('CustomTableProcess.custom_table_id'=>$custom_table_id)));
        $this->set('processes',$processes);
        $this->render('/Elements/load_process');
    }

    public function _write_to_file($folder = null, $file = null, $content = null){
        if(!$content) return;
        if(!is_dir($folder)){
            throw new InternalErrorException(__('Generated-file directory does not exist: ') . $folder);
        }
        if(!is_writable($folder)){
            throw new InternalErrorException(__('PHP cannot write to the generated-file directory. Check its ownership and permissions: ') . $folder);
        }
        if(file_exists($file) && (!is_file($file) || !is_writable($file))){
            throw new InternalErrorException(__('PHP cannot update the generated file. Check its ownership and permissions: ') . $file);
        }
        // Stage the entire replacement before publishing it; never truncate the live file on failure.
        $temporary = @tempnam($folder, '.flinkiso-generated-');
        if($temporary === false){
            throw new InternalErrorException(__('Cannot create a temporary generated file in: ') . $folder);
        }
        try{
            $written = @file_put_contents($temporary, $content, LOCK_EX);
            if($written === false || $written !== strlen($content)){
                throw new InternalErrorException(__('Cannot write the complete generated file. Check free disk space and filesystem permissions: ') . $file);
            }
            $mode = file_exists($file) ? (fileperms($file) & 0777) : 0644;
            if(!@chmod($temporary, $mode) || !@rename($temporary, $file)){
                throw new InternalErrorException(__('Cannot publish the generated file. Check directory ownership and permissions: ') . $file);
            }
        }finally{
            if(is_file($temporary)) @unlink($temporary);
        }
    }

    public function addsignature($employee_id = null, $fieldid = null){
        $this->layout = 'ajax';
        if ($this->request->is('post') || $this->request->is('put')) {
            if($this->request->data['AddSignature']['user_password']){
                $this->loadModel('User');
                $user = $this->User->find('first', array(
                'fields'=>array(
                'User.id',
                'User.password',
                'User.employee_id',
                'Employee.id',
                'Employee.signature',
                ),
                'conditions' => array('User.status' => 1, 'User.soft_delete' => 0, 'User.publish' => 1, 'User.employee_id' => $this->request->data['AddSignature']['employee_id'])));

                if($user){
                    if (trim($user['User']['password']) != trim(Security::hash($this->request->data['AddSignature']['user_password'], 'md5', true))) {
                        $response = 'Wrong password';
                    }else{
                        $img = WWW_ROOT. DS. 'img'. DS . $this->Session->read('User.company_id'). DS .'signature'. DS. $user['Employee']['id']. DS. 'sign.png';
                        if(file_exists($img)){
                            $response = 'Proceed';
                        }else if($user['Employee']['signature']){
                            $response = 'Proceed';
                        }else{
                            $response = 'Signature not available';
                        }
                    }
                }else{
                    $response = 'Wrong user';
                }
            }else{
                $response = 'invalid';
            }
            echo trim($response);
            exit;
        }else{
            if($employee_id){
                $this->loadModel('Employee');
                $employee = $this->Employee->find(
                'first',array(
                'conditions'=>array('Employee.id'=>$employee_id),
                'recursive'=>-1,
                'fields'=>array('Employee.id','Employee.name','Employee.signature'))
                );

                if($employee){
                    $this->set('employee',$employee);
                }
            }
            $this->set(array('fieldid'=>$fieldid,'employee_id'=>$employee_id));
            $this->render('/Elements/addsignature');
        }

    }

    public function checkpass(){
        $this->autoRender = false;
        if($this->request->data['AddSignature']['user_password']){
            $this->loadModel('User');
            $user = $this->User->find('first', array('conditions' => array('User.status' => 1, 'User.soft_delete' => 0, 'User.publish' => 1, 'User.username' => $this->Session->read('User.username'))));

            if($user){
                if (trim($user['User']['password']) != trim(Security::hash($this->request->data['AddSignature']['user_password'], 'md5', true))) {
                    $response = 'Wrong password';
                }else{
                    $response = 'Proceed';
                }
            }else{
                $response = 'Wrong user';
            }
        }else{
            $response = 'wrong data';
        }
        return trim($response);
    }

    public function _custom_table_short_info($custom_table_id = null){
        $this->loadModel('CustomTable');
        $customTable = $this->CustomTable->find('first',
        array(
        'recursive'=>-1,
        'fields'=>array('CustomTable.id','CustomTable.table_name','CustomTable.name'),
        'conditions'=>array('CustomTable.id'=>$custom_table_id)));
        if($customTable){
            return $customTable;
        }else{
            return false;
        }
        exit;
    }
    public function field_render_json($field = null,$record = null, $model = null, $custom_table_id = null){
        $this->loadModel('CustomTable');
        $customTable = $this->CustomTable->find('first',array(
        'recursive'=>-1,
        'fields'=>array('CustomTable.id','CustomTable.fields'),
        'conditions'=>array('CustomTable.id'=>$custom_table_id)
        ));

        if($customTable){
            $fields = json_decode($customTable['CustomTable']['fields'],true);
            foreach($fields as $fld){
                if($fld['linked_to_field_name'] == $field){
                    $this->loadModel($model);
                    $recordresult = $this->$model->find('first',array(
                    'recursive'=>-1,
                    'fields'=>array($model.'.id',$model.'.'.$field),
                    'conditions'=>array($model.'.id'=>$record)
                    ));
                    return $this->field_render($fld,$recordresult,$model);
                }
            }
        }

    }
    public function field_render($field = null,$record = null, $model = null){
        $text = array();
        switch ($field['display_type']) {
            case 0: // text/ phone/ email/ textarea/ date / datetime / number / float
            switch ($field['data_type']){
                case "text":
                $text['label'] = base64_decode($field['field_label']);
                $text['value'] = $record[$model][$field['field_name']];
                $text['name'] = $field['field_name'];
                break;

                case "phone":
                $text['label'] = base64_decode($field['field_label']);
                $text['value'] = $record[$model][$field['field_name']];
                $text['name'] = $field['field_name'];
                break;

                case "email":
                $text['label'] = base64_decode($field['field_label']);
                $text['value'] = $record[$model][$field['field_name']];
                $text['name'] = $field['field_name'];
                break;

                case "textarea":
                $text['label'] = base64_decode($field['field_label']);
                $text['value'] = $record[$model][$field['field_name']];
                $text['name'] = $field['field_name'];
                break;

                case "date":
                $text['label'] = base64_decode($field['field_label']);
                $text['value'] = date(Configure::read('dateFormat'),strtotime($record[$model][$field['field_name']]));
                $text['name'] = $field['field_name'];
                break;

                case "datetime":
                $text['label'] = base64_decode($field['field_label']);
                $text['value'] = date(Configure::read('dateTimeFormat'),strtotime($record[$model][$field['field_name']]));
                $text['name'] = $field['field_name'];
                break;

                case "number":
                $text['label'] = base64_decode($field['field_label']);
                $text['value'] = $record[$model][$field['field_name']];
                $text['name'] = $field['field_name'];
                break;

                case "float":
                $text['label'] = base64_decode($field['field_label']);
                $text['value'] = $record[$model][$field['field_name']];
                $text['name'] = $field['field_name'];
                break;
            }

            break;

            case 1: // radio
            $csvoptions = explode(',',$field['csvoptions']);
            $text['label'] = base64_decode($field['field_label']);
            $text['value'] = $csvoptions[$record[$model][$field['field_name']]];
            $text['name'] = $field['field_name'];
            break;

            case 2: // checkox/ radio !! ISSUE
            $csvoptions = explode(',',$field['csvoptions']);
            $text['label'] = base64_decode($field['field_label']);
            $text['value'] = $csvoptions[$record[$model][$field['field_name']]];
            $text['name'] = $field['field_name'];
            break;

            case 3: // dropdown-s
            $belongsTo = $this->$model->belongsTo;
            $signature = '';
            foreach($belongsTo as $modelname => $fieldDetails){
                if($fieldDetails['foreignKey'] == $field['field_name']){
                    $this->loadModel($modelname);
                    $displayField = $this->$modelname->displayField;
                    if($field['add_signature'] == 1){
                        $signature = $this->_fetch_signature($record[$model][$field['field_name']]);
                    }
                    $text['label'] = base64_decode($field['field_label']);
                    $text['value'] = $signature . "" .$record[$modelname][$displayField];
                    $text['name'] = $field['field_name'];
                }
            }
            break;

            case 4: // dropdown-m
            if(!empty($record[$model][$field['field_name']])){
                $values = json_decode($record[$model][$field['field_name']],true);
                foreach ($values as $value){
                    $result .= $this->_fetch_record(Inflector::Classify($field['linked_to']), 'id', null, null, $value) .', ';
                }

            }
            $text['label'] = base64_decode($field['field_label']);
            $text['value'] = $result;
            $text['name'] = $field['field_name'];
            break;

            case 5:
            $text['label'] = base64_decode($field['field_label']);
            $text['value'] = $record[$model][$field['field_name']];
            $text['name'] = $field['field_name'];
            break;

            case 6: // file
            $f = '$record["'.$model.'"]["'.$field['field_name'].'"]';
            $file = json_decode($record[$model][$field['field_name']],true);
            $file = $file['name'] .'<br /><small>Available for download from the application.</small>';
            $text['label'] = base64_decode($field['field_label']);
            $text['value'] = $file;
            $text['name'] = $field['field_name'];
            break;

            case 7: // comments
            $text['label'] = base64_decode($field['field_label']);
            $text['value'] = $record[$model][$field['field_name']];
            $text['name'] = $field['field_name'];
            break;

            case 9: // belongs2
            if(isset($field['csvoptions'])){
                $csvoptions = explode(',',$field['csvoptions']);
                $text['label'] = base64_decode($field['field_label']);
                $text['value'] = $csvoptions[$record[$model][$field['field_name']]];
                $text['name'] = $field['field_name'];
            }else{
                if($this->$model->customArray[Inflector::pluralize(Inflector::variable($field['linked_to_field_name']))]){
                    $text['label'] = base64_decode($field['field_label']);
                    $text['value'] = $this->$model->customArray[Inflector::pluralize(Inflector::variable($field['linked_to_field_name']))][$record[$model][$field['linked_to_field_name']]];
                    $text['name'] = $field['linked_to_field_name'];
                }else{
                    $text['label'] = base64_decode($field['field_label']);
                    $text['name'] = $field['linked_to_field_name'];
                    // $belongsTo = $this->$model->belongsTo;
                    $text['value'] = $record[$field['linked_model']][$field['linked_to_field_name']];
                }

                break;
            }
        }
        return $text;
        exit;
    }

    public function _sort(){
        $model = Inflector::Classify($this->request->controller);
        try{
            $this->loadModel($model);
        }catch (Exception $e){
            return false;
        }

        $belongsTos = $this->$model->belongsTo;
        $skiparray = array('SystemTable','Company','BranchIds','DepartmentIds','CustomTable','CreatedBy','ModifiedBy','QcDocument');
        foreach($belongsTos as $name => $belongsTo){
            if(!in_array($name, $skiparray)){
                $display[$name] = $belongsTo['foreignKey'];
            }
        }
        $this->set('sortingFields',$display);
    }

    public function return_user_list(){
        $userId = $this->Session->read('User.id');
        $companyId = $this->Session->read('User.company_id');
        if (!$userId || !$companyId) {
            throw new ForbiddenException();
        }

        $this->loadModel('User');
        $users = $this->User->find('list', array(
            'recursive' => -1,
            'fields' => array('User.id', 'User.name'),
            'conditions' => array(
                'User.company_id' => $companyId,
                'User.status' => 1,
                'User.publish' => 1,
                'User.soft_delete' => 0,
                'User.id !=' => $userId
            ),
            'order' => array('User.name' => 'ASC')
        ));
        $this->response->type('json');
        $this->response->body(json_encode((object)$users));
        return $this->response;
    }

    public function _html_cleanup($html = null){
        $output = preg_replace('/(<[^>]+) style=".*?"/i', '$1', $html);
        $output = preg_replace('/cellspacing=".*?"/i', ' cellspacing="1"', $output);
        $output = preg_replace('/cellpadding=".*?"/i', ' cellpadding="3"', $output);
        $output = preg_replace('/border=".*?"/i', ' border="1"', $output);
        $output = str_replace('<span>', '', $output);
        $output = str_replace('</span>', '', $output);
        $output = str_replace('<td width="', '<td alt="', $output);
        $style = '<style>table{width:100%;}</style>';
        $output = str_replace('</head>',$style.'</head>',$output);
        $output = str_replace('&quot;','"',$output);
        return $output;
    }

    public function return_ue_name($id = null){
        $this->loadModel('User');
        if($id){
            $user = $this->User->find('first',array(
            'recursive'=>-1,
            'fields'=>array('User.name'),
            'conditions'=>array('User.id'=>$id)
            ));

            if($user){
                return $user['User']['name'];
            }else{
                return 'User not found';
            }
        }
        return 'User not found';
    }

    public function _get_pre_user($employee_id = null){
        $this->loadModel('User');
        $user = $this->User->find('first',array(
        'recursive'=>-1,
        'fields'=>array('User.id','User.employee_id'),
        'conditions'=>array('User.employee_id'=>$employee_id)
        ));

        if($user){
            return $user['User']['id'];
        }else{
            return null;
        }
    }


    public function fetch_last_value($field = null,$lp = null){
        $this->autoRender = false;
        $model = $this->modelClass;
        $this->loadModel($model);
        $record = $this->$model->find('first',array('fields'=>array($model.'.'.$field),'order'=>array($model.'.'.$field => 'DESC')));
        if($record){
            $lastvalue = $record[$model][$field];
            if($lp){
                $lastvalue = ltrim($lastvalue,'0');
            }
            $lastvalue = $lastvalue + 1;
        }else{
            $lastvalue = 0;
        }

        if($lp){
            $lastvalue = str_pad($lastvalue,$lp,0, STR_PAD_LEFT);
        }
        return $lastvalue;
    }

    public function _fetch_approval_steps($custom_table_id = null){
        $this->loadModel('ApprovalProcess');

        if($this->request->params['named']['custom_table_id']){
            $approvalProcess = $this->ApprovalProcess->find('first',array(
            'conditions'=>array(
            // 'OR'=>array(
            // 	'CustomTable.custom_table_id'=> null,
            // 	'CustomTable.custom_table_id'=> '',
            // 	'CustomTable.custom_table_id'=> 'NULL',
            // ),
            'ApprovalProcess.applicable_to LIKE '=>'%'.$this->request->params['named']['custom_table_id'].'%')
            )
            );
            if(empty($approvalProcess)){
                $approvalProcess = $this->ApprovalProcess->find('first',array('conditions'=>array('ApprovalProcess.sr_no'=>1)));
            }
        }else if($this->request->controller == 'qc_documents'){
            $approvalProcess = $this->ApprovalProcess->find('first',array('conditions'=>array('ApprovalProcess.applicable_to LIKE '=> '%'.'qc_documents' .'%')));
        }
        if($approvalProcess){
            $this->set('approvalProcess',$approvalProcess);
            $currentStep = $this->_current_step($approvalProcess);
            $this->set('currentStep',$currentStep[0]);
            $this->set('approversList',$currentStep[1]);
            $modelClass = $this->modelClass;

            $fields = $this->$modelClass->schema();
            $targetTable = $this->$modelClass->useTable;

            // A route such as document_downloads/add can carry a custom_table_id
            // even though its model is DocumentDownload. Never alter that helper
            // table when the approval process belongs to the selected custom table.
            if(!empty($this->request->params['named']['custom_table_id'])){
                $this->loadModel('CustomTable');
                $approvalCustomTable = $this->CustomTable->find('first', array(
                    'recursive' => -1,
                    'fields' => array('CustomTable.table_name'),
                    'conditions' => array('CustomTable.id' => $this->request->params['named']['custom_table_id'])
                ));
                if(!empty($approvalCustomTable['CustomTable']['table_name']) &&
                    $targetTable !== $approvalCustomTable['CustomTable']['table_name']){
                    return $approvalProcess;
                }
            }

            if(!array_key_exists('approval_step_id', $fields)){
                // status_user_id is optional in older and generated schemas.
                $afterClause = array_key_exists('status_user_id', $fields) ? ' AFTER `status_user_id`' : '';
                $safeTable = str_replace('`', '``', $targetTable);
                $updatesql = 'ALTER TABLE `'.$safeTable.'` ADD `approval_step_id` VARCHAR(36) NULL DEFAULT NULL'.$afterClause.';';
                $this->$modelClass->query($updatesql);

            }

            return $approvalProcess;
        }

    }

    public function _current_step($approvalProcess = null){
        $this->loadModel('ApprovalStep');
        if($this->action == 'add'){
            $currentStep = $this->ApprovalStep->find('first',array('conditions'=>array('ApprovalStep.id'=>$approvalProcess['ApprovalStep'][0]['id'])));
            $this->set('currentStep',$currentStep);
            $approversList = $this->_get_approver_lists($this->Session->read('User.id'),$currentStep['ApprovalStep']);
            $this->set('approversList',$approversList);
        }else{
            $model = $this->modelClass;
            if($this->request->data[$model]['approval_step_id']){
                $currentStep = $this->ApprovalStep->find('first',array('conditions'=>array('ApprovalStep.id'=>$this->request->data[$model]['approval_step_id'])));
                $approversList = $this->_get_approver_lists($this->Session->read('User.id'),$currentStep['ApprovalStep']);
                $this->set('approversList',$approversList);
            }else if($this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass]['approval_step_id']){
                $currentStep = $this->ApprovalStep->find('first',array('conditions'=>array('ApprovalStep.id'=>$this->viewVars[Inflector::variable($this->modelClass)][$this->modelClass]['approval_step_id'])));
                $approversList = $this->_get_approver_lists($this->Session->read('User.id'),$currentStep['ApprovalStep']);
                $this->set('approversList',$approversList);
            }

            if(!$currentStep){
                $currentStep = $this->ApprovalStep->find('first',array('conditions'=>array('ApprovalStep.id'=>$approvalProcess['ApprovalStep'][0]['id'])));
                $this->set('currentStep',$currentStep);
                $approversList = $this->_get_approver_lists($this->Session->read('User.id'),$currentStep['ApprovalStep']);
                $this->set('approversList',$approversList);
            }
        }
        if(!$approversList){
            $skiparray = array('qc_documents','custom_tables');

            // if(!in_array($this->request->controller, $skiparray)){
            $actionarray = array('add','edit','view');
            if(in_array($this->action, $actionarray) ) {
                // $this->Session->setFlash(__('Contact your admin. This process step does not have any approvers. Please add approvers first before you proceed.'));
                // $this->redirect(array('controller'=>'approval_processes', 'action' => 'view', $currentStep['ApprovalStep']['approval_process_id'],'timestamp'=>date('Ymdhis')));
            }

            // }
        }else{

        }
        $this->set('approvalUserLabel', $this->_approval_step_selector_label(
        !empty($currentStep['ApprovalStep']) ? $currentStep['ApprovalStep'] : array()
        ));

        return array($currentStep,$approversList);

    }

    public function _approval_step_selector_label($approvalStep = null) {
        if(empty($approvalStep) || !is_array($approvalStep)) return 'Select user';

        if(!empty($approvalStep['send_to_reviwers'])) return 'Select reviewer for approval';
        if(!empty($approvalStep['send_to_publishers'])) return 'Select publisher for approval';
        if(!empty($approvalStep['send_to_department_hod'])) return 'Select HOD for approval';
        if(!empty($approvalStep['send_to_approvers'])) return 'Select approver for approval';
        if(!empty($approvalStep['send_to_admins'])) return 'Select administrator for approval';

        if(!empty($approvalStep['send_to_designation']) && $approvalStep['send_to_designation'] != -1){
            $selectedDesignations = json_decode($approvalStep['send_to_designation'], true);
            if(!is_array($selectedDesignations)) $selectedDesignations = array($approvalStep['send_to_designation']);
            $designationIds = array();
            array_walk_recursive($selectedDesignations, function($designationId) use (&$designationIds) {
                if($designationId !== null && $designationId !== '' && (string)$designationId !== '-1') $designationIds[] = $designationId;
            });
            $designationIds = array_values(array_unique($designationIds));

            if(!empty($designationIds)){
                $this->loadModel('Designation');
                $designationList = $this->Designation->find('list', array(
                'recursive' => -1,
                'fields' => array('Designation.id', 'Designation.name'),
                'conditions' => array('Designation.id' => $designationIds)
                ));
                $designationNames = array();
                foreach($designationIds as $designationId){
                    if(!empty($designationList[$designationId])) $designationNames[] = $designationList[$designationId];
                }
                if(!empty($designationNames)) return 'Select '.implode(' / ', $designationNames).' for approval';
            }
        }

        return 'Select user';
    }

    public function _get_approver_lists($creator = null,$approvalSteps = null) {
        $ucon = null;
        if($approvalSteps['send_to_reviwers'] == 1){ // reviewer
            $ucon = array(
            'User.is_view_all'=>1,
            );
        }else if($approvalSteps['send_to_publishers'] == 1){ // publishers
            $ucon = array(
            'User.is_publisher'=>1,
            );
        }else if($approvalSteps['send_to_department_hod'] == 1){ // hods
            $ucon = array(
            'User.is_hod'=>1,
            );
        }else if($approvalSteps['send_to_approvers'] == 1){ // hods
            $ucon = array(
            'User.is_approver'=>1,
            );
        }else if($approvalSteps['send_to_admins'] == 1){
            $ucon = array('User.is_mr'=>1); // admin
        }else if(!empty($approvalSteps['send_to_designation']) && $approvalSteps['send_to_designation'] != -1){
            $selectedDesignations = json_decode($approvalSteps['send_to_designation'], true);
            if(!is_array($selectedDesignations)) $selectedDesignations = array($approvalSteps['send_to_designation']);
            $flattenedDesignations = array();
            array_walk_recursive($selectedDesignations, function($designation) use (&$flattenedDesignations) {
                $flattenedDesignations[] = $designation;
            });
            $selectedDesignations = array_values(array_unique(array_filter($flattenedDesignations, function($designation){
                return $designation !== null && $designation !== '' && (string)$designation !== '-1';
            })));
            if(empty($selectedDesignations)) return array();
            $this->loadModel('Employee');
            $designationEmployees = $this->Employee->find('list',array(
            'recursive'=>-1,
            'fields'=>array('Employee.id','Employee.name'),
            'conditions'=>array(
            'Employee.designation_id'=>$selectedDesignations,
            'Employee.publish'=>1,
            'Employee.soft_delete'=>0
            )
            ));
            if(empty($designationEmployees)) return array();
            $ucon = array('User.employee_id'=>array_keys($designationEmployees));
        }else if(!empty($approvalSteps['send_to_users']) && $approvalSteps['send_to_users'] != -1){ // explicitly selected users
            $selectedUsers = json_decode($approvalSteps['send_to_users'],true);
            if(!is_array($selectedUsers)) $selectedUsers = array_filter(array($approvalSteps['send_to_users']));
            $ucon = array('User.id'=>$selectedUsers);
        }

        if(empty($ucon)) return array();

        if($approvalSteps['ignore_department'] == 1){
            $deptCon = array('User.department_id'=>$this->Session->read('User.department_id'));
        }else{
            $deptCon = array();
        }

        if($approvalSteps['ignore_branch'] == 1){
            $bCon = array('User.branch_id'=>$this->Session->read('User.branch_id'));
        }else{
            $bCon = array();
        }



        $this->loadModel('User');
        $this->User->virtualFields = array(
        'is_hod' => 'select `is_hod` from employees where employees.id LIKE User.employee_id LIMIT 1'
        );
        $conditions = array($ucon, $deptCon, $bCon, 'User.publish'=>1, 'User.soft_delete'=>0);
        if ($creator !== null && $creator !== '') $conditions['User.id !='] = $creator;
        $approversList = $this->User->find('list', array(
            'fields'=>array('User.id','User.name'),
            'conditions'=>$conditions
        ));
        return $approversList;
    }

    public function _isBase64Encoded($str) {
        if (!is_string($str)) {
            return false;
        }
        $decoded = base64_decode($str, true);
        if ($decoded === false) {
            return false;
        }
        return base64_encode($decoded) === $str;
    }

    public function generate_dcn_number($model = null){
        $this->autoRender = false;
        $this->loadModel($model);
        $rec = $this->$model->find('first',array('fields'=>array($model.'.sr_no',$model.'.change_control_no'), 'recursive'=>-1,'order'=>array($model.'.sr_no'=>'DESC')));
        $dcnno = explode('-',$rec[$model]['change_control_no']);
        $count = $dcnno[2];
        $count = $count + 1;
        $cnt = str_pad($count, 6, 0, STR_PAD_LEFT);
        $dcnno = 'DCN-' . date('y').'-'.$cnt;
        return $dcnno;
        exit;
    }

    public function pull_signature_from_user_id($user_id = null){
        $this->loadModel('User');
        $user = $this->User->find('first', array(
        'fields'=>array(
        'User.id',
        'User.password',
        'User.employee_id',
        'Employee.id',
        'Employee.signature',
        'Employee.name',
        ),
        'conditions' => array('User.status' => 1, 'User.soft_delete' => 0, 'User.publish' => 1, 'User.id' => $user_id)));
        $img = WWW_ROOT. DS. 'img'. DS . $this->Session->read('User.company_id'). DS .'signature'. DS. $user['Employee']['id']. DS. 'sign.png';
        if(file_exists($img)){
            $response = "<img src='".$img."' width=100><br />";
        }else if($user['Employee']['signature']){
            $response = "<img src='".$user['Employee']['signature']."' width=100><br />";
        }else{
            $response = 'Signature not available';
        }
        return $response;
   }    

    protected function _onlyoffice_conversion_request($path, $payload, $timeout) {
        $opts = array('http' => array(
            'method' => 'POST',
            'timeout' => $timeout,
            'ignore_errors' => true,
            'header' => "Content-type: application/json\r\nAccept: application/json\r\n",
            'content' => json_encode($payload)
        ));

        $context = stream_context_create($opts);
        $response_data = @file_get_contents($path, false, $context);
        if($response_data === false){
            throw new RuntimeException('ONLYOFFICE conversion service could not be reached.');
        }

        $response = json_decode($response_data, true);
        if(!is_array($response)){
            throw new RuntimeException('Invalid response received from ONLYOFFICE conversion service.');
        }
        return $response;
    }
}
