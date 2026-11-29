<?php
App::uses('AppController', 'Controller');
App::uses('CakeEmail', 'Network/Email');
/**
 * Users Controller
 *
 * @property User $User
 * @property PaginatorComponent $Paginator
 */
class UsersController extends AppController {
    /**
     * Components
     *
     * @var array
     */
    // public $components = array('Paginator');
    public $components = array('Ctrl');
    public function authorize_form_submission() {
        $this->request->onlyAllow('post');
        $this->autoRender = false;
        $this->response->type('json');
        $this->response->disableCache();

        $password = $this->request->data['password'] ?? null;
        unset($this->request->data['password']);
        $userId = $this->Session->read('User.id');
        $companyId = $this->Session->read('User.company_id');
        if (!$userId || !$companyId) {
            return $this->_form_submission_auth_response(401, __('Sign in again to submit this form.'));
        }
        $purpose = $this->request->data['purpose'] ?? '';
        $table = $this->_submit_auth_table('id', $this->request->data['table_id'] ?? '');
        if (!$this->request->is('ajax') || empty($table['submit_auth_required'])
            || !in_array($purpose, array('record', 'response'), true)) {
            return $this->_form_submission_auth_response(400, __('Reload the form and try again.'));
        }
        if (!is_string($password) || $password === '' || strlen($password) > 4096) {
            return $this->_form_submission_auth_response(400, __('Enter your login password.'));
        }

        $now = time();
        $attemptKey = 'FormSubmissionAuth.attempts.'.$userId;
        $attempts = (array)$this->Session->read($attemptKey);
        $attempts = array_values(array_filter($attempts, function ($time) use ($now) { return $time > $now - 60; }));
        if (count($attempts) >= 5) {
            return $this->_form_submission_auth_response(429, __('Too many attempts. Try again in a minute.'));
        }
        $user = $this->User->find('first', array(
            'recursive' => -1, 'fields' => array('User.password'),
            'conditions' => array('User.id' => $userId, 'User.company_id' => $companyId,
                'User.publish' => 1, 'User.soft_delete' => 0, 'User.status' => 1)
        ));
        if (empty($user['User']['password'])
            || !hash_equals(trim($user['User']['password']), trim(Security::hash($password, 'md5', true)))) {
            $attempts[] = $now;
            $this->Session->write($attemptKey, $attempts);
            return $this->_form_submission_auth_response(403, __('Incorrect password. Try again.'));
        }

        $this->Session->delete($attemptKey);
        $token = bin2hex(random_bytes(32));
        $grants = (array)$this->Session->read('FormSubmissionAuth.grants');
        $grants = array_filter($grants, function ($grant) use ($now) { return $grant['expires'] >= $now; });
        $grants = array_slice($grants, -19, null, true);
        $grants[hash('sha256', $token)] = array('expires' => $now + 120, 'table_id' => $table['id'],
            'purpose' => $purpose, 'user_id' => $userId, 'company_id' => $companyId);
        $this->Session->write('FormSubmissionAuth.grants', $grants);
        return $this->_form_submission_auth_response(200, '', $token);
    }

    private function _form_submission_auth_response($status, $message, $token = null) {
        $this->response->statusCode($status);
        $this->response->body(json_encode(array('message' => $message, 'token' => $token)));
        return $this->response;
    }

    public function change_language() {
        $this->request->onlyAllow('post');
        $userId = $this->Session->read('User.id');
        if (!$userId) throw new ForbiddenException(__('Login to continue.'));
        $token = isset($this->request->data['token']) ? $this->request->data['token'] : '';
        $expected = $this->Session->read('Languages.token');
        if (!is_string($token) || !is_string($expected) || !hash_equals($expected, $token)) throw new ForbiddenException(__('Reload the page and try again.'));
        $this->loadModel('Language');
        if (!$this->Language->available()) throw new RuntimeException(__('Run the language database update first.'));
        $id = isset($this->request->data['User']['language_id']) ? $this->request->data['User']['language_id'] : '';
        $language = is_scalar($id) ? $this->Language->find('first', array('recursive' => -1,
            'conditions' => array('Language.id' => $id, 'Language.enabled' => 1))) : array();
        if (!$language) throw new BadRequestException(__('Select an available language.'));
        if (!$this->User->updateAll(array('User.language_id' => $this->User->getDataSource()->value((string)$language['Language']['id'], 'string')), array('User.id' => $userId))) {
            throw new RuntimeException(__('Could not save language.'));
        }
        $this->Session->write('User.language_id', $language['Language']['id']);
        $this->Session->write('Config.language', $language['Language']['code']);
        Configure::write('Config.language', $language['Language']['code']);
        $returnTo = isset($this->request->data['return_to']) ? $this->request->data['return_to'] : '';
        // Only allow local application paths; never redirect to another host.
        if (is_string($returnTo) && substr($returnTo, 0, 1) === '/' && substr($returnTo, 0, 2) !== '//' &&
            strpos($returnTo, '\\') === false && !preg_match('/[\x00-\x20]/', $returnTo) &&
            strpos($returnTo, $this->request->base . '/') === 0 &&
            strpos($returnTo, '/users/change_language') === false) {
            // here() includes the installation base; Router adds it when redirecting.
            return $this->redirect(substr($returnTo, strlen($this->request->base)));
        }
        return $this->redirect(array('controller' => 'users', 'action' => 'dashboard'));
    }

    public function _commons() {
        $departments = $this->User->Department->find('list', array('conditions' => array('Department.publish' => 1, 'Department.soft_delete' => 0)));
        $branches = $this->User->Branch->find('list', array('conditions' => array('Branch.publish' => 1, 'Branch.soft_delete' => 0)));
        $systemTables = $this->User->SystemTable->find('list', array('conditions' => array('SystemTable.publish' => 1, 'SystemTable.soft_delete' => 0)));
        $companies = $this->User->Company->find('list', array('conditions' => array('Company.publish' => 1, 'Company.soft_delete' => 0)));
        $statusUserIds = $this->User->StatusUserId->find('list', array('conditions' => array('StatusUserId.publish' => 1, 'StatusUserId.soft_delete' => 0)));
        $createdBies = $this->User->CreatedBy->find('list', array('conditions' => array('CreatedBy.publish' => 1, 'CreatedBy.soft_delete' => 0)));
        $modifiedBies = $this->User->ModifiedBy->find('list', array('conditions' => array('ModifiedBy.publish' => 1, 'ModifiedBy.soft_delete' => 0)));
        $this->set(compact('employees', 'departments', 'branches', 'systemTables', 'companies', 'statusUserIds', 'createdBies', 'modifiedBies'));
        $count = $this->User->find('count');
        $published = $this->User->find('count', array('conditions' => array('User.publish' => 1)));
        $unpublished = $this->User->find('count', array('conditions' => array('User.publish' => 0)));
        $this->set(compact('count', 'published', 'unpublished'));
        $employees = $preparedBies = $approvedBies = $this->User->Employee->find('list', array('conditions' => array('Employee.publish' => 1, 'Employee.soft_delete' => 0)));
        $this->set(compact('employees', 'preparedBies', 'approvedBies'));
        $this->_get_branch_list();
    }
    public function _get_system_table_id() {
        $this->loadModel('SystemTable');
        $this->SystemTable->recursive = - 1;
        $systemTableId = $this->SystemTable->find('first', array('conditions' => array('SystemTable.system_name' => $this->request->params['controller'])));
        return $systemTableId['SystemTable']['id'];
    }
    /**
     * index method
     *
     * @return void
     */
    public function index() {
        $conditions = $this->_check_request();
        $this->paginate = array('order' => array('User.sr_no' => 'DESC'), 'conditions' => array($conditions));
        $this->User->recursive = 0;
        $this->set('users', $this->paginate());
        $this->_get_count();
        $this->_get_user_list();
        $this->_commons();
    }
    /**
     * view method
     *
     * @throws NotFoundException
     * @param string $id
     * @return void
     */
    public function view($id = null) {
        if (!$this->User->exists($id)) {
            throw new NotFoundException(__('Invalid user'));
        }
        $options = array('conditions' => array('User.' . $this->User->primaryKey => $id));
        $this->set('user', $this->User->find('first', $options));

        $branches = $this->User->Branch->find('list', array('conditions' => array('Branch.publish' => 1, 'Branch.soft_delete' => 0)));
        $this->set('branches',$branches);
        
    }
    /**
     * add method
     *
     * @return void
     */
    public function add() {

        if ($this->request->is('ajax')) { 
            $this->autoRender = false;
            if($this->Session->read('User.is_mr') == true){
            $employee  = $this->User->Employee->find('first',array('conditions'=>array('Employee.id'=>$this->data['id']),'recursive'=>-1));
            if($employee){

                $user['User']['employee_id'] = $employee['Employee']['id'];
                $user['User']['name'] = $employee['Employee']['name'];
                $user['User']['username'] = $user['User']['email'] = trim($employee['Employee']['office_email']);
                $user['User']['password'] = Security::hash(trim($employee['Employee']['office_email']), 'md5', true);
                $user['User']['branch_id'] = $employee['Employee']['branch_id'];
                $user['User']['department_id'] = $employee['Employee']['department_id'];
                $user['User']['assigned_branches'] = json_encode(array($employee['Employee']['branch_id']));
                $user['User']['is_mr'] = 0;

                if($employee['Employee']['is_approver'] == 1)$user['User']['is_approver'] = 1;
                else $user['User']['is_approver'] = 0;

                if($employee['Employee']['is_hod'] == 1){
                    $user['User']['is_view_all'] = 1;
                    $user['User']['is_hod'] = 1;
                }else{
                    $user['User']['is_view_all'] = 0;    
                    $user['User']['is_hod'] = 0;
                }
                

                $user['User']['is_mt'] = 0;
                $user['User']['status'] = 1;
                $user['User']['publish'] = $employee['Employee']['publish'];
                $user['User']['language_id'] = 1;
                $user['User']['allow_multiple_login'] = 0;
                $user['User']['limit_login_attempt'] = 1;
                $user['User']['benchmark'] = 0;
                $user['User']['agree'] = 0;
                $user['User']['branchid'] = $this->Session->read('User.branch_id');
                $user['User']['departmentid'] = $this->Session->read('User.branch_id');
                $user['User']['prepared_by'] = $this->Session->read('User.department_id');
                $user['User']['created_by'] = $this->Session->read('User.id');
                $user['User']['system_table_id'] = '5297b2e7-0a9c-46e3-96a6-2d8f0a000005';
                
                $this->loadModel('User');
                $this->User->create();
                if($this->User->save($user,false)){
                    
                    if ($employee['Employee']['office_email'] != '') {
                        $email = $employee['Employee']['office_email'];
                    } else if ($employee['Employee']['personal_email'] != '') {
                        $email = $employee['Employee']['personal_email'];
                    }
                    if ($email) {
                        try {
                            
                            $EmailConfig = new CakeEmail("fast");
                            $EmailConfig->to($email);
                            $EmailConfig->subject('FlinkISO: Login Details');
                            $EmailConfig->template('loginDetail');
                            $EmailConfig->viewVars(array(
                                'username' => $user['User']['username'],
                                'password' => $user['User']['username'],
                                'url' => Router::url('/', true).'users/login',
                            ));
                            $EmailConfig->emailFormat('html');
                            $EmailConfig->send();
                        }
                        catch (Exception $e) {
                            $this->Session->setFlash(__('The user has been saved but fail to send email. Please check smtp details.', true), 'smtp');
                            $this->redirect(array(
                                'action' => 'index'
                            ));
                            
                        }
                        
                    }
                }else{
                    debug($this->User->validationErrors);
                    echo __("failed");
                    exit;
                }

                return true;
            }
        }else{

        }
        return true;
        
        }else{
            $this->Session->setFlash(__('Select employee first.'));
            $this->redirect(array('controller'=>'employees', 'action' => 'index'));
        }
    }

    public function check_username($username = null)
    {
        $this->layout   = 'ajax';
        $resultUsername = $this->User->find('count', array(
            'recursive' => -1,
            'conditions' => array(
                'User.username' => $username
            )
        ));
        if ($resultUsername != 0)
            $this->set('username_response', 'Username already exists. Please enter a different username');
        else
            return false;
    }
    /**
     * edit method
     *
     * @throws NotFoundException
     * @param string $id
     * @return void
     */
    
    public function edit($id = null) {
        if (!$this->User->exists($id)) {
            throw new NotFoundException(__('Invalid user'));
        }
        
        if ($this->request->is('post') || $this->request->is('put')) {
            $this->request->data['User']['system_table_id'] = $this->_get_system_table_id();
            $this->request->data['User']['assigned_branches'] = json_encode($this->request->data['User']['assigned_branches']);
            if ($this->User->save($this->request->data)) {
                if ($this->_show_approvals()) $this->_save_approvals();
                // if ($this->_show_evidence() == true)
                $this->redirect(array('action' => 'view', $id));
                // else $this->redirect(array('action' => 'index'));
                
            } else {
                $this->Session->setFlash(__('The user could not be saved. Please, try again.'));
            }
        } else {
            $options = array('conditions' => array('User.' . $this->User->primaryKey => $id));
            $this->request->data = $this->User->find('first', $options);

            if($this->Session->read('User.is_mr') == 1){
                // get all the documents
                $this->loadModel('QcDocument');
                $qcDocuments = $this->QcDocument->find('all',array(
                    'recursive'=>-1,
                    'conditions'=>array('QcDocument.parent_document_id'=>array(NULL,-1,'')),
                    'fields'=>array('QcDocument.id','QcDocument.title','QcDocument.name','QcDocument.standard_id','QcDocument.user_id','QcDocument.branches','QcDocument.departments','QcDocument.designations','QcDocument.editors')
                ));            
                $this->set('qcDocuments',$qcDocuments);

                $this->loadModel('CustomTable');
                $customTables = $this->CustomTable->find('all',array(
                    'recursive'=>-1,
                    'conditions'=>array('CustomTable.custom_table_id'=> ''),
                    'fields'=>array('CustomTable.id','CustomTable.name','CustomTable.creators','CustomTable.editors','CustomTable.viewers','CustomTable.approvers')
                ));            
                $this->set('customTables',$customTables);
            }
            
        }        
        $this->_commons();
    }

    public function reset_access($id = null) {
        $this->autoRender = false;
        $accessValue = isset($this->request->data['str']) ? base64_decode($this->request->data['str'], true) : '';
        $accessParts = explode(',', (string)$accessValue);
        if(isset($accessParts[1]) && $accessParts[1] === 'is_super_user'){
            $this->response->type('json');
            if(!$this->Session->read('User.is_mr')){
                throw new ForbiddenException(__('Only administrators can change Super User access.'));
            }
            if(!$this->request->is('post') || !$this->request->is('ajax') || count($accessParts) !== 3 ||
                !in_array($accessParts[2], array('0', '1'), true)){
                throw new BadRequestException(__('Invalid Super User access request.'));
            }
            $user = $this->User->find('first', array('recursive'=>-1,
                'fields'=>array('User.id'),
                'conditions'=>array('User.id'=>$accessParts[0], 'User.company_id'=>$this->Session->read('User.company_id'))));
            if(!$user) throw new NotFoundException(__('Invalid user'));
            $this->User->create();
            $saved = $this->User->save(array('User'=>array('id'=>$user['User']['id'], 'is_super_user'=>(int)$accessParts[2])),
                array('validate'=>false, 'fieldList'=>array('is_super_user')));
            if(!$saved) throw new InternalErrorException(__('Super User access could not be saved.'));
            $this->response->body(json_encode((int)$accessParts[2]));
            return $this->response;
        }
        if($this->Session->read('User.is_mr') == true){
            if ($this->request->is('ajax')) {
                $str = base64_decode($this->request->data['str']);
                $values = explode(',',$str);                    
                $user = $this->User->find('first',array('recursive'=>-1,'conditions'=>array('User.id'=>$values[0])));
                
                if($user){
                    // if HOD

                    if($values[1] == 'is_hod'){
                        $this->loadModel('Employee');
                        $employee = $this->Employee->find('first',array('recursive'=>-1,'conditions'=>array('Employee.id'=>$user['User']['employee_id'])));
                        if($employee){
                            $employee['Employee']['is_hod'] = $values[2];
                            $this->Employee->create();
                            $this->Employee->save($employee,false);
                            // return $values[2];
                        }                        
                    }                    
                    if($values[1] == 'is_mr'){                
                        $user['User']['is_mr'] = $values[2];
                        $user['User']['is_view_all'] = $values[2];
                        $user['User']['is_approver'] = $values[2];
                        $user['User']['is_publisher'] = $values[2];
                        $user['User']['is_creator'] = $values[2];
                    }
                    
                    if($values[1] == 'is_view_all'){                
                        $user['User']['is_view_all'] = $values[2];
                    }
                    if($values[1] == 'is_approver'){                
                        $user['User']['is_approver'] = $values[2];
                    }
                    if($values[1] == 'status'){                
                        $user['User']['status'] = $values[2];
                    }
                    if($values[1] == 'is_publisher'){
                        $user['User']['is_publisher'] = $values[2];
                    }
                    if($values[1] == 'is_creator'){
                        $user['User']['is_creator'] = $values[2];
                    }
                    
                    if($values[1] == 'is_hod'){
                        $user['User']['is_hod'] = $values[2];
                    }
                                        
                    $this->User->create();
                    if($this->User->save($user,false)){
                        if($values[1] == 'is_mr'){                
                            return $user['User']['is_mr'];
                        }
                        if($values[1] == 'is_view_all'){                
                            return $user['User']['is_view_all'];
                        }
                        if($values[1] == 'is_approver'){                
                            return $user['User']['is_approver'];
                        }
                        if($values[1] == 'status'){                
                            return $user['User']['status'];
                        }
                        if($values[1] == 'is_publisher'){                
                            return $user['User']['is_publisher'];
                        }
                        if($values[1] == 'is_creator'){                
                            return $user['User']['is_creator'];
                        }
                        if($values[1] == 'is_hod'){                
                            return $user['User']['is_hod'];
                        }
                    }else{
                        return 10;
                    }
                }
                
                
            }else{
                
            } 
        }       
    }
    public function change_password() {
        if ($this->request->is('post')) {

            $userData = $this->User->find('first', array('conditions' => array('id' => $this->Session->read('User.id')), 'recursive' => - 1));
            if ($userData['User']['password'] == Security::hash($this->request->data['User']['current_password'], 'md5', true)) {
                $newData = array();
                $newData['User']['id'] = $userData['User']['id'];
                $newData['User']['password'] = Security::hash($this->request->data['User']['new_password'], 'md5', true);                
                $old_pwd = $userData['User']['password'];
                
                $companyData = $this->User->Company->find('first', array(
                    'fields'=>array('Company.id','Company.activate_password_setting'),
                    'conditions' => array('id' => $this->Session->read('User.company_id')), 'recursive' => - 1));

                if($companyData['Company']['activate_password_setting']){
                    $result = $this->requestAction(array('plugin' => 'password_setting_manager', 'controller' => 'password_settings', 'action' => 'check_password_validation', 
                        $this->request->data['User']['new_password'], 
                        $userData['User']['password'], 
                        $userData['User']['username']
                    ));
                    if (!$result['valid']) {
                        $this->Session->setFlash(__($result['message']), 'default', array('class' => 'alert-danger'));
                        $this->redirect(array('action' => 'change_password'));
                    }
                }                
                
                if (isset($old_pwd) && is_array($old_pwd) && count($old_pwd) > 0) {
                    if (!in_array($newData['User']['password'], $old_pwd)) {
                        array_unshift($old_pwd, $newData['User']['password']);
                        $pwd_repeat_cnt = $this->requestAction(array('plugin' => 'password_setting_manager', 'controller' => 'password_settings', 'action' => 'get_password_repeat_len'));
                        if (count($old_pwd) > $pwd_repeat_cnt) {
                            $splited_arr = array_chunk($old_pwd, $pwd_repeat_cnt);
                            $old_pwd = $splited_arr[0];
                        }
                        $newData['User']['current_password'] = json_encode($old_pwd);
                    }
                } else {
                    $newData['User']['current_password'] = json_encode(array($newData['User']['password']));
                }
                
                $newData['User']['pwd_last_modified'] = date('Y-m-d H:i:s');
                if ($this->User->save($newData, false)) {
                    $this->Session->setFlash(__('Your password has been change'));
                    $this->redirect(array('action' => 'logout'));
                }
            } else {
                $this->Session->setFlash(__('Your current password does not match with the password you have entered. please try again.'), 'default', array('class' => 'alert-danger'));
                $this->redirect(array('action' => 'change_password'));
            }
        }

        $this->loadModel('PasswordSetting');
        $this->loadModel('Company');
        $this->PasswordSetting->recursive = - 1;
        $this->Company->recursive = - 1;
        $password_setting = $this->PasswordSetting->find('first');
        $companies = $this->Company->find('first');
        $password_setting['PasswordSetting']['activate_password_setting'] = $companies['Company']['activate_password_setting'];
        $opt_code = $companies['Company']['two_way_authentication'];
        $this->set('password_setting', $password_setting['PasswordSetting']);
        $this->set('opt_code', $opt_code);
    }
    /**
     /**
     * Bake Following Methods ONLY for USERS model - By TGS
     *
     */
     public function reset_password($params = null, $user = null) {
        $this->layout ='login';
        if ($this->request->is('post') || $this->request->is('put')) {
            if($this->request->data['User']['username'] && $this->request->data['User']['temppassword'] && $this->request->data['User']['otp']){
                
                $user = $this->User->find('first',array('recursive'=>-1,'conditions'=>array(
                    'User.username'=>$this->request->data['User']['username'],
                    'User.password_token'=>$this->request->data['User']['otp'],
                    'User.email_token_expires >'=> strtotime(date('Y-m-d H:i:s')),
                )));

                if($user){
                    $user['User']['password'] = Security::hash($this->request->data['User']['temppassword'], 'md5', true); 
                    $user['User']['pwd_last_modified'] = date('Y-m-d H:i:s');
                    $this->User->create();
                    $this->User->save($user,false);
                    $this->Session->setFlash(__('Your password has been change'));
                    $this->redirect(array('action' => 'login'));
                }else{
                    $this->Session->setFlash(__('Incorrect details or User does not exist or OTP expired.'));
                    $this->redirect(array('action' => 'reset_password'));
                }                
            }else{
                $this->Session->setFlash(__('Incorrect details'));
                $this->redirect(array('action' => 'reset_password'));
            }
            exit;
        }
        $this->loadModel('PasswordSetting');
        $this->loadModel('Company');
        $this->PasswordSetting->recursive = - 1;
        $this->Company->recursive = - 1;
        $password_setting = $this->PasswordSetting->find('first');
        $companies = $this->Company->find('first',array('fields'=>array('Company.id','Company.two_way_authentication','Company.activate_password_setting')));        
        $password_setting['PasswordSetting']['activate_password_setting'] = $companies['Company']['activate_password_setting'];
        $opt_code = $companies['Company']['two_way_authentication'];
        $this->set('password_setting', $password_setting['PasswordSetting']);
        $this->set('opt_code', $opt_code);
    }

    function _crypto_rand_secure($min, $max)
    {
        $range = $max - $min;
            if ($range < 1) return $min; // not so random...
            $log = ceil(log($range, 2));
            $bytes = (int) ($log / 8) + 1; // length in bytes
            $bits = (int) $log + 1; // length in bits
            $filter = (int) (1 << $bits) - 1; // set all lower bits to 1
            do {
                $rnd = hexdec(bin2hex(openssl_random_pseudo_bytes($bytes)));
                $rnd = $rnd & $filter; // discard irrelevant bits
            } while ($rnd > $range);
            return $min + $rnd;
        }

        
        public function _getToken($length)
        {
            $token = "";
            $codeAlphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
            $codeAlphabet.= "abcdefghijklmnopqrstuvwxyz";
            $codeAlphabet.= "0123456789";
            $max = strlen($codeAlphabet); // edited

            for ($i=0; $i < $length; $i++) {
                $token .= $codeAlphabet[$this->_crypto_rand_secure(0, $max-1)];
            }

            return $token;
        }
        

        public function send_otp(){
            $this->autoRender = false;
            $user = $this->User->find('first',array('conditions'=>array('User.username'=>$this->request->data['email'])));
            if(!$user){
                return json_encode('User does not exist');
            }else{
                $to = $user['Employee']['office_email'];
                $otp = $this->_getToken(10);
                $user['User']['password_token'] = $otp;
                $user['User']['email_token_expires'] = date('Y-m-d H:i:s',strtotime('+1 hour'));
                $this->User->create();
                $this->User->save($user,false);

                App::uses('CakeEmail', 'Network/Email');
                
                $EmailConfig = new CakeEmail("fast");
                
                $EmailConfig->to($to);
                $EmailConfig->subject('FlinkISO: Password reset OTP');
                $EmailConfig->template('password_reset_request');
                $EmailConfig->viewVars(array(                
                    'otp' => $otp,
                ));
                $EmailConfig->emailFormat('html');
                if($EmailConfig->send()){
                    return json_encode('Yes');        
                }else{
                    return json_encode('no');
                }
            }
        }
        
        public function login() {  
            if($this->User->find('count') == 0 && $this->action !='register'){
                $this->Session->setFlash(__('Register your application before you begin'), 'default', array('class' => 'alert alert-danger'));
                $this->redirect(array('controller' => 'users', 'action' => 'register'));
            }            
            if ($this->request->is('ajax') == true) {
                $str = "Your session has expired, please login to continue";
                $this->Session->setFlash(__($str, true), 'default', array('class' => 'alert-danger'));
                $this->layout = 'ajax';
            } else {
                $this->layout = 'login';            
            }

            if ($this->Session->read('User.id')) {
                $this->redirect(array('controller' => 'users', 'action' => 'dashboard'));
            }

            if ($this->request->is('post')) {

                $this->loadModel('Company');
                $user = $this->User->find('first', array(
                    'fields'=>array(
                        'User.id',
                        'User.employee_id',
                        'User.name',
                        'User.username',
                        'User.password',
                        'User.is_mr',
                        'User.is_super_user',
                        'User.is_mt',
                        'User.is_hod',
                        'User.is_approver',
                        'User.is_view_all',
                        'User.is_creator',
                        'User.is_publisher',
                        'User.department_id',
                        'User.branch_id',
                        'User.status',
                        'User.soft_delete',
                        'User.publish',
                        'User.assigned_branches',
                        'User.last_activity',
                        'User.last_login',
                        'User.login_status',
                        'User.agree',
                        'User.division_id',
                        'User.company_id',
                        'Employee.id',
                        'Employee.name',
                        'Employee.personal_email',
                        'Employee.office_email',
                        'Employee.is_hod',
                        'Employee.designation_id',
                        'Employee.department_id',
                        'Employee.branch_id',
                        'Branch.id',
                        'Branch.name',
                        'Department.id',
                        'Department.name',
                        'Company.id',
                        'Company.name',
                        'Company.is_smtp',
                    ),
                    'conditions' => array('User.status' => 1, 'User.soft_delete' => 0, 'User.publish' => 1, 'User.username' => $this->data['User']['username'])));
                if ($user) {
                    
                    if(!$user['User']['assigned_branches']){
                        $user['User']['assigned_branches'] = json_encode(array($user['Employee']['branch_id']));
                    }                

                    $allUsers = $this->User->find('all', array(
                        'fields'=>array(
                            'User.id',
                            'User.login_status',
                            'User.last_activity'
                        ),
                        'conditions' => array('User.login_status' => 1, 'User.id <>' => $user['User']['id'])));
                    $currentTime = date('Y-m-d H:i:s');
                    foreach ($allUsers as $user) {
                        $lastActTime = date('Y-m-d H:i:s', strtotime('+10 mins', strtotime($user['User']['last_activity'])));
                        if ($lastActTime < $currentTime) {
                            $this->User->read(null, $user['User']['id']);
                            $data['User']['last_activity'] = date('Y-m-d H:i:s');
                            $data['User']['login_status'] = 0;
                            $this->User->save($data, false);
                        }
                    }
                    $companyId = $user['User']['company_id'];
                    $companyData = $this->Company->find('first', array(
                        'fields'=>array(
                            'Company.id',
                            'Company.name',
                            'Company.allow_multiple_login',
                            'Company.limit_login_attempt',
                            'Company.flinkiso_start_date',
                            'Company.flinkiso_end_date',
                            'Company.two_way_authentication',                            
                            'Company.dir_name',
                            'Company.timezone',
                            'Company.version',                            
                        ),
                        'conditions' => array('Company.id' => $companyId), 'recursive' => - 1));
                    
                    $currentTime = date('Y-m-d H:i:s');
                    if ($companyData && $companyData['Company']['allow_multiple_login'] == 0 && $user['User']['login_status'] == 1) {
                        $this->Session->setFlash(__('Already Logged in. Please wait while your earlier session expires.', true), 'default', array('class' => 'alert-danger'));
                        $this->redirect(array('controller' => 'users', 'action' => 'login'));
                    }
                    if (trim($user['User']['password']) != trim(Security::hash($this->data['User']['password'], 'md5', true))) {
                        
                        if ($this->Session->read('Login.username') == $this->data['User']['username'] && $companyData['Company']['limit_login_attempt']) {
                            $this->Session->write('Login.count', $this->Session->read('Login.count') + 1);
                        } else {
                            $this->Session->write('Login.count', 1);
                        }
                        $this->Session->write('Login.username', $this->data['User']['username']);
                        if (3 <= ($this->Session->read('Login.count'))) {
                            $this->User->read(null, $user['User']['id']);
                            $data['User']['status'] = 3;
                            $this->User->save($data, false);
                            $this->Session->destroy();
                            $this->Session->setFlash(__('Your account is locked', true), 'default', array('class' => 'alert-danger'));
                            $this->redirect(array('controller' => 'users', 'action' => 'login'));
                        } else {
                            $this->Session->write('Login.username', $user['User']['username']);
                        }
                        if ($companyData['Company']['limit_login_attempt']) $this->Session->setFlash(__('Incorrect login credential : You have ' . (3 - $this->Session->read('Login.count')) . ' attempts left', true), 'default', array('class' => 'alert-danger'));
                        else $this->Session->setFlash(__('Incorrect login credential', true), 'default', array('class' => 'alert-danger'));
                        $this->redirect(array('controller' => 'users', 'action' => 'login'));
                        
                    } else {
                        if ($user['User']['last_login'] == '0000-00-00 00:00:00' && $user['User']['last_activity'] == '0000-00-00 00:00:00') {
                            $this->loadModel('Company');
                            $companyUsers = $this->User->find('all', array('conditions' => array('User.company_id' => $companyId, 'User.last_login !=' => '0000-00-00 00:00:00', 'User.last_activity !=' => '0000-00-00 00:00:00'), 'recursive' => - 1));
                            if (count($companyUsers) == 0) {
                                $CompanyData['Company']['id'] = $companyId;
                                $CompanyData['Company']['flinkiso_start_date'] = date('Y-m-d H:i:s');
                                $CompanyData['Company']['flinkiso_end_date'] = date('Y-m-d H:i:s', strtotime('+15 days', strtotime(date('Y-m-d H:i:s'))));
                                $this->Company->save($CompanyData, false);
                            }
                        }
                    }
                    
                    $this->User->read(null, $user['User']['id']);
                    if ($companyData['Company']['two_way_authentication'] == 1) {
                        $officeEmailId = $user['Employee']['office_email'];
                        $personalEmailId = $user['Employee']['personal_email'];
                        if ($officeEmailId != '') {
                            $email = $officeEmailId;
                        } else if ($personalEmailId != '') {
                            $email = $personalEmailId;
                        }
                        $otp_code = $this->User->generateToken(16);
                        if ($email) {
                            try {
                                App::uses('CakeEmail', 'Network/Email');                                
                                $EmailConfig = new CakeEmail("fast");                                
                                $EmailConfig->to($email);
                                $EmailConfig->subject('One time OTP Code');
                                $EmailConfig->template('otpCode');
                                $EmailConfig->viewVars(array('otp_code' => $otp_code, 'env' => false));
                                $EmailConfig->emailFormat('html');
                                $EmailConfig->send();
                            }
                            catch(Exception $e) {
                                $this->Session->setFlash(__('Can not email OTP Code. Please check SMTP details and email address is correct.'));
                                $this->redirect(array('controller' => 'users', 'action' => 'login'));
                            }
                        }
                        if (isset($otp_code)) {
                            $this->Session->write('OPTCode', $otp_code);
                            $this->Session->write('UserIdentity', $user['User']['id']);
                        }
                    }
                    if (isset($otp_code)) {
                        $this->Session->setFlash(__('Enter OTP.'));
                        $this->redirect(array('controller' => 'users', 'action' => 'opt_check'));
                    } else {
                        
                        $_SESSION['User']['id'] = $user['User']['id'];
                        $data['User']['last_login'] = date('Y-m-d H:i:s');
                        $data['User']['last_activity'] = date('Y-m-d H:i:s');
                        $data['User']['login_status'] = 0; //1
                        $this->User->save($data, false);

                        $this->Session->write('User.id', $user['User']['id']);
                        $this->Session->write('User.employee_id', $user['User']['employee_id']);
                        $this->Session->write('User.branch_id', $user['User']['branch_id']);
                        $this->Session->write('User.department_id', $user['User']['department_id']);
                        $this->Session->write('User.designation_id', $user['Employee']['designation_id']);
                        $this->Session->write('User.branch', $user['Branch']['name']);
                        $this->Session->write('User.department', $user['Department']['name']);
                        $this->Session->write('User.name', $user['Employee']['name'] ?: $user['User']['name']);
                        $this->Session->write('User.username', $user['User']['username']);
                        $this->Session->write('User.lastLogin', $user['User']['last_login']);
                        $this->Session->write('User.is_mr', $user['User']['is_mr']);
                        $this->Session->write('User.is_super_user', !empty($user['User']['is_super_user']));
                        $this->Session->write('User.is_creator', $user['User']['is_creator']);
                        $this->Session->write('User.is_publisher', $user['User']['is_publisher']);
                        $this->Session->write('User.is_mt', $user['User']['is_mt']);
                        $this->Session->write('User.is_hod', $user['User']['is_hod']);
                        $this->Session->write('User.company_id', $user['User']['company_id']);
                        $this->Session->write('User.is_smtp', $user['Company']['is_smtp']);
                        $this->Session->write('User.division_id', $user['User']['division_id']);
                        $this->Session->write('User.company_name', $companyData['Company']['name']);
                        $this->Session->write('User.dir_name', $companyData['Company']['dir_name']);
                        $this->Session->write('User.timezone', $companyData['Company']['timezone']);
                        $this->Session->write('User.version', $companyData['Company']['version']);
                        if ($user['User']['is_mr'] == 1) $this->Session->write('User.is_view_all', 1);
                        else $this->Session->write('User.is_view_all', $user['User']['is_view_all']);
                        $this->Session->write('User.is_approver', $user['User']['is_approver']);
                        
                        if ($user['User']['agree'] && $user['User']['agree'] != 0) {
                            $this->Session->write('TANDC', 1);
                            $this->loadModel('UserSession');
                            $this->UserSession->create();
                            $data['UserSession']['ip_address'] = $_SERVER['REMOTE_ADDR'];
                            $data['UserSession']['browser_details'] = json_encode($_SERVER);
                            $data['UserSession']['start_time'] = date('Y-m-d H:i:s');
                            $data['UserSession']['end_time'] = date('Y-m-d H:i:s');
                            $data['UserSession']['user_id'] = $this->Session->read('User.id');
                            $data['UserSession']['employee_id'] = $this->Session->read('User.employee_id');
                            $data['UserSession']['company_id'] = $this->Session->read('User.company_id');
                            $data['UserSession']['division_id'] = $this->Session->read('User.division_id');
                            $this->Session->write('User.assigned_branches', $user['User']['assigned_branches']);
                            $this->UserSession->save($data, false);
                            $this->Session->write('User.user_session_id', $this->UserSession->id);
                            $this->redirect(array('controller' => 'users', 'action' => 'terms_and_conditions'));
                        } else {
                            $this->loadModel('UserSession');
                            $this->UserSession->create();
                            $data['UserSession']['ip_address'] = $_SERVER['REMOTE_ADDR'];
                            $data['UserSession']['browser_details'] = json_encode($_SERVER);
                            $data['UserSession']['start_time'] = date('Y-m-d H:i:s');
                            $data['UserSession']['end_time'] = date('Y-m-d H:i:s');
                            $data['UserSession']['user_id'] = $this->Session->read('User.id');
                            $data['UserSession']['employee_id'] = $this->Session->read('User.employee_id');
                            $data['UserSession']['company_id'] = $this->Session->read('User.company_id');
                            $this->Session->write('User.assigned_branches', $user['User']['assigned_branches']);
                            $data['UserSession']['division_id'] = $this->Session->read('User.division_id');
                            $this->UserSession->save($data, false);
                            $this->Session->write('User.user_session_id', $this->UserSession->id);
                            $this->Session->write('User.expired',0);
                            
                            if($companyData['Company']['activate_password_setting'] == 1){                            
                            $result = $this->requestAction(array('plugin' => 'password_setting_manager', 'controller' => 'password_settings', 'action' => 'get_password_change_remind', urlencode($user['User']['pwd_last_modified'])));

                            if (!$result['valid']) {
                                $this->Session->setFlash(__($result['msg']), 'default', array('class' => 'alert-danger'));
                                $this->redirect(array('controller' => 'users', 'action' => 'reset_password'));
                                }    
                            }
                            $this->redirect(array('action' => 'dashboard'));
                        }
                }
            }
            $this->Session->setFlash(__('Incorrect Login Credentials or your account is locked or already logged in', true), 'default', array('class' => 'alert-danger'));
            $this->redirect(array('controller' => 'users', 'action' => 'login'));
        }

        $this->loadModel('PasswordSetting');
        $this->loadModel('Company');
        $this->PasswordSetting->recursive = - 1;
        $this->Company->recursive = - 1;
        $password_setting = $this->PasswordSetting->find('first');
        $companies = $this->Company->find('first',array('fields'=>array('Company.id','Company.two_way_authentication','Company.activate_password_setting')));        
        $password_setting['PasswordSetting']['activate_password_setting'] = $companies['Company']['activate_password_setting'];
        $opt_code = $companies['Company']['two_way_authentication'];
        $this->set('password_setting', $password_setting['PasswordSetting']);
        $this->set('opt_code', $opt_code);
    }

    function two_way_authentication(){
        $this->loadModel('Company');  
        $company = $this->Company->find('first',array('fields'=>array('Company.id','Company.two_way_authentication','Company.activate_password_setting')));
        if ($this->request->is('post') || $this->request->is('put')) {
            if($this->Session->read('User.is_mr') == true){
                $company['Company']['two_way_authentication'] = $this->request->data['User']['two_way_authentication'];
                $this->Company->create();
                $this->Company->save($company,false); 
                if($this->request->data['User']['two_way_authentication'] == 1){
                    $this->Session->setFlash(__('Two way authentication Enabled', true), 'default', array('class' => 'alert-success'));    
                }else{
                    $this->Session->setFlash(__('Two way authentication Disabled', true), 'default', array('class' => 'alert-danger'));    
                }
                
            }
        }
        $this->set('company',$company);
    }

    function opt_check()
    {
        $this->layout = 'login';
        if ($this->request->is('post') || $this->request->is('put')) {
            $user = $this->User->find('first', array(
                'conditions' => array(
                    'User.id' => $this->Session->read('UserIdentity'),
                    'User.publish' => 1,
                    'User.soft_delete' => 0
                )
            ));
            $companyId = $user['User']['company_id'];
            $this->loadModel('Company');
            $companyData = $this->Company->find('first', array('conditions' => array('id' => $companyId), 'recursive' => - 1));
            
            if ($this->Session->read('OPTCode') == $this->request->data['User']['opt_code']) {                
                $_SESSION['User']['id'] = $user['User']['id'];
                $data['User']['last_login'] = date('Y-m-d H:i:s');
                $data['User']['last_activity'] = date('Y-m-d H:i:s');
                $data['User']['login_status'] = 0; //1
                $this->User->save($data, false);
                $this->Session->write('User.id', $user['User']['id']);
                $this->Session->write('User.employee_id', $user['Employee']['id']);
                $this->Session->write('User.branch_id', $user['User']['branch_id']);
                $this->Session->write('User.department_id', $user['User']['department_id']);
                $this->Session->write('User.designation_id', $user['Employee']['designation_id']);
                $this->Session->write('User.branch', $user['Branch']['name']);
                $this->Session->write('User.department', $user['Department']['name']);
                $this->Session->write('User.name', $user['Employee']['name']);
                $this->Session->write('User.username', $user['User']['username']);
                $this->Session->write('User.lastLogin', $user['User']['last_login']);
                $this->Session->write('User.is_mr', $user['User']['is_mr']);
                $this->Session->write('User.is_super_user', !empty($user['User']['is_super_user']));
                $this->Session->write('User.is_creator', $user['User']['is_creator']);
                $this->Session->write('User.is_publisher', $user['User']['is_publisher']);
                $this->Session->write('User.is_approver', $user['User']['is_approver']);
                $this->Session->write('User.is_mt', $user['User']['is_mt']); // view all
                $this->Session->write('User.is_hod', $user['User']['is_hod']);
                $this->Session->write('User.company_id', $user['User']['company_id']);
                $this->Session->write('User.is_smtp', $user['Company']['is_smtp']);
                $this->Session->write('User.division_id', $user['User']['division_id']);
                $this->Session->write('User.company_name', $companyData['Company']['name']);
                $this->Session->write('User.dir_name', $companyData['Company']['dir_name']);
                $this->Session->write('User.timezone', $companyData['Company']['timezone']);
                $this->Session->write('User.version', $companyData['Company']['version']);

                if ($user['User']['is_mr'] == 1) $this->Session->write('User.is_view_all', 1);
                else $this->Session->write('User.is_view_all', $user['User']['is_view_all']);
                $this->Session->write('User.is_approver', $user['User']['is_approver']);
                
                if ($user['User']['agree'] && $user['User']['agree'] != 0) {
                    $this->Session->write('TANDC', 1);
                    $this->loadModel('UserSession');
                    $this->UserSession->create();
                    $data['UserSession']['ip_address'] = $_SERVER['REMOTE_ADDR'];
                    $data['UserSession']['browser_details'] = json_encode($_SERVER);
                    $data['UserSession']['start_time'] = date('Y-m-d H:i:s');
                    $data['UserSession']['end_time'] = date('Y-m-d H:i:s');
                    $data['UserSession']['user_id'] = $this->Session->read('User.id');
                    $data['UserSession']['employee_id'] = $this->Session->read('User.employee_id');
                    $data['UserSession']['company_id'] = $this->Session->read('User.company_id');
                    $data['UserSession']['division_id'] = $this->Session->read('User.division_id');
                    $this->Session->write('User.assigned_branches', $user['User']['assigned_branches']);
                    $this->UserSession->save($data, false);
                    $this->Session->write('User.user_session_id', $this->UserSession->id);
                    $this->redirect(array('controller' => 'users', 'action' => 'terms_and_conditions'));
                } else {
                    $this->loadModel('UserSession');
                    $this->UserSession->create();
                    $data['UserSession']['ip_address'] = $_SERVER['REMOTE_ADDR'];
                    $data['UserSession']['browser_details'] = json_encode($_SERVER);
                    $data['UserSession']['start_time'] = date('Y-m-d H:i:s');
                    $data['UserSession']['end_time'] = date('Y-m-d H:i:s');
                    $data['UserSession']['user_id'] = $this->Session->read('User.id');
                    $data['UserSession']['employee_id'] = $this->Session->read('User.employee_id');
                    $data['UserSession']['company_id'] = $this->Session->read('User.company_id');
                    $this->Session->write('User.assigned_branches', $user['User']['assigned_branches']);
                    $data['UserSession']['division_id'] = $this->Session->read('User.division_id');
                    $this->UserSession->save($data, false);
                    $this->Session->write('User.user_session_id', $this->UserSession->id);
                    $this->Session->write('User.expired',0);
                    if($companyData['Company']['activate_password_setting'] == 1){                    
                    $result = $this->requestAction(array('plugin' => 'password_setting_manager', 'controller' => 'password_settings', 'action' => 'get_password_change_remind', urlencode($user['User']['pwd_last_modified'])));

                    if (!$result['valid']) {
                        $this->Session->setFlash(__($result['msg']), 'default', array('class' => 'alert-danger'));
                        $this->redirect(array('controller' => 'users', 'action' => 'reset_password'));
                        }    
                    }
                    $this->redirect(array('action' => 'dashboard'));
                }
            } else {                
                $user['User']['login_status'] = 0;                
                $this->User->save($user, false);
                $this->Session->write('User.id', NULL);
                $this->Session->destroy('User');
                $this->Session->destroy('OPTCode');
                $this->Session->destroy('UserIdentity');
                $this->Session->setFlash(__('Invalid OTP Code.'));
                $this->redirect(array(
                    'controller' => 'users',
                    'action' => 'login'
                ));
            }
        }        
    }

    public function logout() {
        if ($this->Session->read('User.id')) {
            $this->User->read(null, $this->Session->read('User.id'));
            $this->User->set('login_status', 0);
            $this->User->save();


            $this->loadModel('UserSession');
            $this->UserSession->read(null,$this->Session->read('User.user_session_id'));
            $this->UserSession->set('end_time',date('Y-m-d H:i:d'));
            $this->UserSession->save();
            
            $this->Session->write('User.id', NULL);
            $this->Session->destroy('User');


        }
        $this->Session->setFlash(__('You have been logged out' . $this->Session->read('User.id'), true));
        $this->redirect(array('controller' => 'users', 'action' => 'login'));
    }

    public function dashboard() {

        if ( ! is_writable(WWW_ROOT . DS . 'files')) {
            $this->Session->setFlash(__('Files directory is not writable. Make sure to add 0777 permission (recursive) to "'.WWW_ROOT . DS . 'files" folder'));
        }

        // check masters
        $this->User->virtualFields = array(
            'branches'=>'select COUNT(*) from branches',
            'departments'=>'select COUNT(*) from departments',
            'employees'=>'select COUNT(*) from employees',
            'users'=>'select COUNT(*) from users',
            'designations'=>'select COUNT(*) from designations',
            'qc_documents'=>'select COUNT(*) from qc_documents',
            'custom_tables'=>'select COUNT(*) from custom_tables',
        );
        $masters = $this->User->find('first',array(
            'recursive'=>-1,
            'fields'=>array(
                'User.branches',
                'User.departments',
                'User.employees',
                'User.users',
                'User.designations',
                'User.qc_documents',
                'User.custom_tables',
                'User.id'    
            )
        ));

        $this->set('masters',$masters);        
        
        $this->loadModel('Approval');
        $this->loadModel('CustomTable');
        $this->loadModel('QcDocument');
        $this->loadModel('Schedule');
        $this->CustomTable->virtualFields = array(
            'qc_parent' => 'select `qc_documents`.`parent_document_id` from `qc_documents` where `qc_documents`.`id` LIKE CustomTable.qc_document_id  LIMIT 1'
        );

        // options
        // shared with all the users
        // shared with branches
        // shared with departments

        $customTables = $this->CustomTable->find('all', array(
            'fields'=>array(
                'CustomTable.id',
                'CustomTable.name',
                'CustomTable.table_name',
                'CustomTable.table_version',
                'CustomTable.qc_document_id',
                'CustomTable.creators',
                'QcDocument.id',
                'QcDocument.title',
                'QcDocument.name',
                'QcDocument.document_number',
                'QcDocument.revision_number',
                'QcDocument.file_type',
                'QcDocument.schedule_id',
                'CustomTable.qc_parent',
                'QcDocument.data_type',
                'QcDocument.data_update_type',
                'QcDocument.data_file_type',
            ),
            'order'=>array('CustomTable.name'=>'ASC'),
            'recursive'=>0,
            'conditions' => array(
                'CustomTable.qc_parent' => -1,  
                'CustomTable.publish' => 1, 
                'QcDocument.add_records' => 1, 
                'CustomTable.table_locked' => 0, 
                'CustomTable.table_name NOT LIKE' => '%_child_%', 
                'OR' => array(
                    'QcDocument.departments LIKE ' => '%' . $this->Session->read('User.department_id') . '%', 
                    'QcDocument.branches LIKE ' => '%' . $this->Session->read('User.branch_id') . '%', 
                    'QcDocument.user_id LIKE ' => '%' . $this->Session->read('User.id') . '%',
                    )
                )
            )
        );
        
        $this->set('customTables', $customTables);
        $schedules = $this->Schedule->find('list');
        $this->set(compact('schedules'));

        $this->Approval->virtualFields = array(
            'custom_table_id'=>'select `custom_tables`.`id` from `custom_tables` where `custom_tables`.`table_name` = Approval.controller_name  LIMIT 1',
            'qc_document_id'=>'select `custom_tables`.`qc_document_id` from `custom_tables` where `custom_tables`.`table_name` = Approval.controller_name  LIMIT 1',
            'process_id'=>'select `custom_tables`.`process_id` from `custom_tables` where `custom_tables`.`table_name` = Approval.controller_name  LIMIT 1'
        );
        
        $approvalusers = $this->Approval->find('all', 
            array('order' => array('Approval.created' => 'desc'), 
                'conditions' => array(
                    'Approval.approval_status'=> 0,
                    'OR'=>array('Approval.user_id'=>array($this->Session->read('User.id'),$this->Session->read('User.employee_id')))                    
                )
            ));

        $approvalemployees = $this->Approval->find('all', array('order' => array('Approval.created' => 'desc'), 'conditions' => array(
            'OR' => array('Approval.status is NULL', 'Approval.status' => 0), 
            'Approval.user_id' => $this->Session->read('User.employee_id'),
            
        )));
        if(is_array($approvalusers) && is_array($approvalemployees))$approvals = array_merge($approvalusers,$approvalemployees);
        if(is_array($approvalusers))$approvals = $approvalusers;
        else if(is_array($approvalemployees))$approvals = $approvalemployees;

        $this->loadModel('ApprovalComment');
        

        $this->ApprovalComment->virtualFields = array(
            'custom_table_id'=>'select `custom_tables`.`id` from `custom_tables` where `custom_tables`.`table_name` = Approval.controller_name  LIMIT 1',
            'qc_document_id'=>'select `custom_tables`.`qc_document_id` from `custom_tables` where `custom_tables`.`table_name` = Approval.controller_name  LIMIT 1',
            'process_id'=>'select `custom_tables`.`process_id` from `custom_tables` where `custom_tables`.`table_name` = Approval.controller_name  LIMIT 1'
        );
        $approvalComments = $this->ApprovalComment->find('all', array('conditions' => array(
            'ApprovalComment.response'=>NULL,
            'OR'=>array('ApprovalComment.response_status'=>array(NULL,0)),
            'OR'=>array(
                'ApprovalComment.user_id'=>array($this->Session->read('User.id'),$this->Session->read('User.employee_id')))
        ), 
            // 'group' => array('ApprovalComment.user_id','ApprovalComment.approval_id'),             
            'order' => array('ApprovalComment.sr_no' => 'DESC'),
        ));
       
        $approvalSteps = $this->_dashboard_approval_steps(array_merge((array)($approvals ?? array()), (array)$approvalComments));
        $approvals = $this->_dashboard_approval_details($this->_dashboard_approval_routes((array)($approvals ?? array()), $approvalSteps), $approvalSteps);
        $approvalComments = $this->_dashboard_approval_details(
            $this->_dashboard_approval_routes((array)$approvalComments, $approvalSteps), $approvalSteps, false
        );
        $this->set(compact('approvals', 'approvalComments'));
        $this->_get_user_list();        
        
        $this->set('customTrigers',$this->_check_triggers());
        $this->set('qcDocForCoEdit',$this->_qc_doc_co_edit());

        $this->set('totalDocs',$this->QcDocument->find('count'));
        $this->set('totalTables',$this->CustomTable->find('count'));
        $this->loadModel('File');
        $this->set('totalFiles',$this->File->find('count'));

        // file storage size
        $folder = new Folder(WWW_ROOT . DS . 'files');
        $size = ($folder->dirsize() / 1000000);
        $this->set('totalFileSize',round($size));

    }

    protected function _dashboard_approval_steps($rows) {
        $ids = array();
        foreach ($rows as $row) {
            if (!empty($row['Approval']['approval_step_id'])) $ids[] = $row['Approval']['approval_step_id'];
        }
        if (!$ids) return array();

        $this->loadModel('ApprovalStep');
        $steps = $this->ApprovalStep->find('all', array(
            'recursive' => -1,
            'fields' => array('ApprovalStep.id', 'ApprovalStep.title', 'ApprovalStep.approval_mode',
                'ApprovalStep.approval_process_id', 'ApprovalStep.process_step'),
            'conditions' => array('ApprovalStep.id' => array_values(array_unique($ids)),
                'ApprovalStep.company_id' => $this->Session->read('User.company_id')),
        ));
        return array_column(array_column($steps, 'ApprovalStep'), null, 'id');
    }

    protected function _dashboard_approval_routes($rows, $steps) {
        foreach ($rows as &$row) {
            $approval = $row['Approval'];
            $step = $steps[$approval['approval_step_id'] ?? ''] ?? array();
            $row['Approval']['step_title'] = $step['title'] ?? '';
            // A step changed to View Only also limits assignments already issued.
            $canEdit = (int)($approval['approval_mode'] ?? 0) === 1 && (int)($step['approval_mode'] ?? 1) === 1;
            $row['Approval']['dashboard_action'] = $canEdit ? 'edit' : 'view';
        }
        unset($row);
        return $rows;
    }

    protected function _dashboard_approval_details($approvals, $steps, $includeDisplayComments = true) {
        if (empty($approvals) || !is_array($approvals)) return array();

        $companyId = $this->Session->read('User.company_id');
        $tableNames = array_unique(array_filter(array_column(array_column($approvals, 'Approval'), 'controller_name')));
        $customTableMap = array();
        if ($companyId && $tableNames) {
            try {
                $customTables = $this->CustomTable->find('all', array(
                    'recursive' => 0,
                    'fields' => array('CustomTable.id', 'CustomTable.table_name', 'CustomTable.fields',
                        'CustomTable.table_type', 'CustomTable.custom_table_id', 'QcDocument.parent_document_id'),
                    'conditions' => array('CustomTable.table_name' => array_values($tableNames),
                        'CustomTable.company_id' => $companyId, 'CustomTable.soft_delete' => 0)
                ));
                foreach ($customTables as $table) {
                    $config = $table['CustomTable'];
                    if ((int)$config['table_type'] !== 2 && empty($config['custom_table_id'])) {
                        $config['parent_document_id'] = $table['QcDocument']['parent_document_id'] ?? '';
                    }
                    $customTableMap[$config['table_name']] = $config;
                }
            } catch (Throwable $e) {
                // Approval titles can still be shown if custom table metadata is unavailable.
            }
        }

        $previousStepCache = $parentTables = $parentRecords = array();
        foreach ($approvals as &$row) {
            $approval = &$row['Approval'];
            $approval['record_details'] = array();
            if ($includeDisplayComments) {
                $currentStep = $steps[$approval['approval_step_id'] ?? ''] ?? array();
                $approval['display_comments'] = $this->_dashboard_approval_comment($row, $currentStep, $previousStepCache);
            }

            $table = $customTableMap[$approval['controller_name'] ?? ''] ?? array();
            $recordId = $approval['record'] ?? '';
            if (!$table || !$recordId) continue;
            $parentDocumentId = (string)($table['parent_document_id'] ?? '');
            $lookupParent = $parentDocumentId !== '' && $parentDocumentId !== '-1';
            try {
                $record = $this->_dashboard_display_record($table, $recordId, $companyId, $lookupParent);
                $approval['record_details'] = $record['details'] ?? array();
                $parentId = $record['parent_id'] ?? '';
                if (!$parentId || $parentId === '-1' || $parentId === 'unsaved') continue;

                if (!isset($parentRecords[$parentDocumentId][$parentId])) {
                    $parentRecords[$parentDocumentId][$parentId] = $this->_dashboard_parent_details(
                        $parentDocumentId, $parentId, $companyId, $parentTables
                    );
                }
                $approval['parent_record_details'] = $parentRecords[$parentDocumentId][$parentId];
            } catch (Throwable $e) {
                // Missing or stale records should leave the existing title and any child fields intact.
            }
        }
        unset($row, $approval);

        return $approvals;
    }

    private function _dashboard_display_record($table, $recordId, $companyId, $lookupParent = false, $parentDocumentId = null) {
        $modelName = Inflector::classify($table['table_name']);
        $this->loadModel($modelName);
        $model = $this->$modelName;
        if ($model->useTable !== $table['table_name']) return array();
        $schema = $model->schema();
        if (!isset($schema['company_id'])) return array();

        $defaultFields = array();
        foreach ((array)json_decode($table['fields'] ?? '', true) as $field) {
            $name = $field['field_name'] ?? null;
            if (!empty($field['default_field']) && is_string($name) && isset($schema[$name])) {
                $defaultFields[$name] = $field;
            }
        }
        $includeParentId = $lookupParent && isset($schema['parent_id']);
        if (!$defaultFields && !$includeParentId) return array();

        $fields = array_keys($defaultFields);
        if ($includeParentId) $fields[] = 'parent_id';
        $conditions = array($modelName.'.id' => $recordId, $modelName.'.company_id' => $companyId);
        if ($parentDocumentId !== null) {
            if (isset($schema['soft_delete'])) $conditions[$modelName.'.soft_delete'] = 0;
            if (isset($schema['qc_document_id'])) $conditions[$modelName.'.qc_document_id'] = $parentDocumentId;
            if (isset($schema['custom_table_id'])) $conditions[$modelName.'.custom_table_id'] = $table['id'];
            if (!$this->Session->read('User.is_mr') && $this->Session->read('User.is_view_all') && isset($schema['branchid'])) {
                $branches = (array)json_decode($this->Session->read('User.assigned_branches') ?? '', true);
                $branches[] = $this->Session->read('User.branch_id');
                $conditions[$modelName.'.branchid'] = $branches;
            }
        }

        $result = $model->find('first', array(
            'recursive' => -1,
            'fields' => array_map(function ($name) use ($modelName) { return $modelName.'.'.$name; }, array_unique($fields)),
            'conditions' => $conditions
        ));
        $record = $result[$modelName] ?? array();
        if (!$record) return array();

        $details = array();
        foreach ($defaultFields as $name => $field) {
            $value = $this->_dashboard_record_value($record[$name] ?? null, $field);
            if ($value === '') continue;
            $details[] = array('label' => $this->_dashboard_field_label($field, $name), 'value' => $value);
        }
        return array('details' => $details, 'parent_id' => $includeParentId ? ($record['parent_id'] ?? '') : '');
    }

    private function _dashboard_parent_details($documentId, $recordId, $companyId, &$parentTables) {
        $parentQuery = array(
            'recursive' => 0,
            'fields' => array('CustomTable.id', 'CustomTable.table_name', 'CustomTable.fields'),
            'conditions' => array(
                'CustomTable.qc_document_id' => $documentId,
                'CustomTable.company_id' => $companyId,
                'CustomTable.soft_delete' => 0,
                'CustomTable.table_type !=' => 2,
                'QcDocument.company_id' => $companyId,
                'QcDocument.soft_delete' => 0
            )
        );
        if (!isset($parentTables[$documentId])) {
            $parentTables[$documentId] = array();
            $query = $parentQuery;
            if (!$this->Session->read('User.is_mr')) {
                if (!$this->_is_super_user()) {
                    $query['conditions'][] = $this->_qc_document_json_member_sql('CustomTable.viewers', $this->Session->read('User.id'));
                }
                $documentAccess = array($this->_qc_document_access_virtual_field().' > 0');
                $employeeId = $this->Session->read('User.employee_id');
                if ($employeeId) {
                    $documentAccess['QcDocument.prepared_by LIKE'] = '%'.$employeeId.'%';
                    $documentAccess['QcDocument.approved_by LIKE'] = '%'.$employeeId.'%';
                }
                $query['conditions']['OR'] = $documentAccess;
            }
            $parentTables[$documentId] = $this->CustomTable->find('all', $query);
        }

        $allowedTables = $parentTables[$documentId];
        if (!$this->Session->read('User.is_mr')) {
            $participantIds = array_values(array_filter(array($this->Session->read('User.id'),
                $this->Session->read('User.employee_id'))));
            if ($participantIds) {
                // An assignment can grant access to the exact record through the workflow.
                $this->loadModel('Approval');
                $assignedTables = $this->Approval->find('list', array(
                    'recursive' => -1,
                    'fields' => array('Approval.id', 'Approval.controller_name'),
                    'conditions' => array(
                        'Approval.record' => $recordId,
                        'Approval.company_id' => $companyId,
                        'Approval.user_id' => $participantIds,
                        'Approval.soft_delete' => 0,
                        'OR' => array('Approval.approval_status' => array(0, 1), 'Approval.approval_status IS NULL')
                    )
                ));
                $uncheckedTables = array_diff(array_unique($assignedTables),
                    array_column(array_column($allowedTables, 'CustomTable'), 'table_name'));
                if ($uncheckedTables) {
                    $parentQuery['conditions']['CustomTable.table_name'] = array_values($uncheckedTables);
                    $allowedTables = array_merge($allowedTables, $this->CustomTable->find('all', $parentQuery));
                }
            }
        }

        foreach ($allowedTables as $parent) {
            try {
                $record = $this->_dashboard_display_record($parent['CustomTable'], $recordId, $companyId, false, $documentId);
                if ($record) return $record['details'];
            } catch (Throwable $e) {
                // A removed physical table should not prevent checking other versions.
            }
        }
        return array();
    }

    protected function _dashboard_approval_comment($approval, $currentStep, &$previousStepCache) {
        $fallback = $approval['Approval']['comments'] ?? '';
        if (!$currentStep) return $fallback;

        try {
            $stepId = $currentStep['id'];
            if (!array_key_exists($stepId, $previousStepCache)) {
                $previousStep = $this->ApprovalStep->find('first', array(
                    'recursive' => -1,
                    'fields' => array('ApprovalStep.id'),
                    'conditions' => array(
                        'ApprovalStep.approval_process_id' => $currentStep['approval_process_id'],
                        'ApprovalStep.process_step <' => $currentStep['process_step'],
                        'ApprovalStep.publish' => 1,
                        'ApprovalStep.soft_delete' => 0
                    ),
                    'order' => array('ApprovalStep.process_step' => 'DESC')
                ));
                $previousStepCache[$stepId] = $previousStep['ApprovalStep']['id'] ?? null;
            }
            if(empty($previousStepCache[$stepId])) return $fallback;

            $conditions = array(
                'Approval.record' => $approval['Approval']['record'],
                'Approval.model_name' => $approval['Approval']['model_name'],
                'Approval.approval_step_id' => $previousStepCache[$stepId],
                'Approval.approval_status' => 1,
                'Approval.approver_comments !=' => null,
                'Approval.approver_comments != ' => ''
            );
            if(isset($approval['Approval']['approval_cycle'])){
                $conditions['Approval.approval_cycle'] = $approval['Approval']['approval_cycle'];
            }
            $previousApproval = $this->Approval->find('first', array(
                'recursive' => -1,
                'fields' => array('Approval.approver_comments'),
                'conditions' => $conditions,
                'order' => array('Approval.modified' => 'DESC')
            ));
            if(!empty($previousApproval['Approval']['approver_comments'])) return $previousApproval['Approval']['approver_comments'];
        } catch(Exception $e) {
        }

        return $fallback;
    }

    protected function _dashboard_record_value($value, $field = array()) {
        if($value === null || $value === '') return '';
        $decoded = is_string($value) ? json_decode($value, true) : null;
        if(is_array($decoded)){
            $values = array();
            array_walk_recursive($decoded, function($item) use (&$values){
                if($item !== null && $item !== '') $values[] = $item;
            });
            $value = implode(', ', $values);
        }
        if(isset($field['csvoptions']) && $field['csvoptions'] !== '' && is_numeric($value)){
            $options = array_map('trim', explode(',', $field['csvoptions']));
            if(isset($options[(int)$value])) $value = $options[(int)$value];
        }
        $value = trim(strip_tags((string)$value));
        if(function_exists('mb_strlen') && mb_strlen($value) > 180) return mb_substr($value, 0, 177).'...';
        if(strlen($value) > 180) return substr($value, 0, 177).'...';
        return $value;
    }

    protected function _dashboard_field_label($field = array(), $fieldName = '') {
        if(empty($field['field_label'])) return Inflector::humanize($fieldName);

        $storedLabel = $field['field_label'];
        $decodedLabel = base64_decode($storedLabel, true);
        if($decodedLabel !== false && $decodedLabel !== '' && preg_match('//u', $decodedLabel)){
            return $decodedLabel;
        }
        return $storedLabel;
    }

    public function _qc_doc_co_edit(){
        $this->loadModel('QcDocument');
        $qcDocs = $this->QcDocument->find('all',array(
            'fields'=>array(
                'QcDocument.id',
                'QcDocument.title',
                'QcDocument.name',
                'QcDocument.document_number',
                'QcDocument.standard_id',
                'QcDocument.clause_id',
                'QcDocument.document_status',
                'QcDocument.prepared_by',
                'QcDocument.qc_document_category_id',
                'PreparedBy.id',
                'PreparedBy.name',
                'QcDocumentCategory.id',
                'QcDocumentCategory.name',
                'QcDocument.created',
                'QcDocument.modified',
                'Standard.id',
                'Standard.name',
                'Clause.id',
                'Clause.title',
            ),
            'recursive'=>0,
            'conditions'=>array(
                'QcDocument.document_status'=>0,
                'OR'=>array(
                    'QcDocument.user_id'=> '%'. $this->Session->read('User.id'),
                    'QcDocument.prepared_by'=> '%'. $this->Session->read('User.employee_id'),
                    'QcDocument.editors LIKE ' => '%' . $this->Session->read('User.id') . '%'
                ),
                
                
            )
        ));
        return $qcDocs;
    }


    public function _getDbSize() {
        return 0;
    }
    public function _foldersize($dir) {
        $count_size = 0;
        $count = 0;
        $dir_array = scandir($dir);
        foreach ($dir_array as $key => $filename) {
            if ($filename != ".." && $filename != ".") {
                if (is_dir($dir . "/" . $filename)) {
                    $new_foldersize = $this->_foldersize($dir . "/" . $filename);
                    $count_size = $count_size + $new_foldersize[0];
                    $count = $count + $new_foldersize[1];
                } else if (is_file($dir . "/" . $filename)) {
                    $count_size = $count_size + filesize($dir . "/" . $filename);
                    $count++;
                }
            }
        }
        return array($count_size, $count);
    }
    public function user_access($id = null) {
        
    }
    public function access_denied() {
    }

    public function _check_triggers(){
    }

    public function register()
    {
        $this->layout = 'login';
        if ($this->User->find('count') > 0) {
            return $this->redirect(array('action' => 'login'));
        }

        $token = $this->Session->read('Registration.token');
        if (!$token) {
            $token = bin2hex(openssl_random_pseudo_bytes(32));
            $this->Session->write('Registration.token', $token);
        }
        $this->set('registrationToken', $token);

        if (!$this->request->is('post')) {
            return;
        }

        $form = (array)Hash::get($this->request->data, 'register');
        $submittedToken = Hash::get($form, 'token');
        if (!is_string($submittedToken) || !hash_equals($token, $submittedToken)) {
            throw new ForbiddenException(__('Reload the registration page and try again.'));
        }

        $email = Hash::get($form, 'email');
        $password = Hash::get($form, 'password');
        $confirmation = Hash::get($form, 'password_confirmation');
        $department = Hash::get($form, 'department');
        $designation = Hash::get($form, 'designation');
        $department = is_string($department) ? trim($department) : '';
        $designation = is_string($designation) ? trim($designation) : '';
        $email = is_string($email) ? trim($email) : '';
        unset($this->request->data['register']['password'], $this->request->data['register']['password_confirmation']);
        if (strlen($email) > 240 || !Validation::email($email)) {
            $this->Session->setFlash(__('Enter a valid email address.'));
            return;
        }
        if (!is_string($password) || $password === '' || $password !== $confirmation) {
            $this->Session->setFlash(__('Enter a password and confirm it.'));
            return;
        }
        if ($department === '' || $designation === '' || mb_strlen($department, 'UTF-8') > 120
            || mb_strlen($designation, 'UTF-8') > 120) {
            $this->Session->setFlash(__('Enter a department and designation of up to 120 characters each.'));
            return;
        }

        try {
            $account = $this->_registrationAccount($email);
            if (!$account) {
                $this->Session->setFlash(__('This email address is not registered with FlinkISO.'));
                return;
            }
            $created = $this->_registerFirstAdministrator($account, Security::hash($password, 'md5', true), $department, $designation);
        } catch (Exception $exception) {
            $this->Session->setFlash(get_class($exception) === 'RuntimeException'
                ? $exception->getMessage()
                : __('Registration could not be completed. Check the database and files directory, then try again.'));
            return;
        }

        $this->Session->delete('Registration.token');
        if ($created) {
            $this->Session->setFlash(__('Account created. Sign in using your email address and the password you chose.'));
        }
        return $this->redirect(array('action' => 'login'));
    }

    protected function _registrationAccount($email)
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException(__('Enable PHP cURL to look up your FlinkISO account.'));
        }
        $url = Configure::read('ApiPath') . 'on_premise_users/register/' . rawurlencode($email);
        $curl = curl_init($url);
        curl_setopt_array($curl, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30
        ));
        $response = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $payload = $response ? json_decode($response, true) : null;
        if ($status !== 200 || !is_array($payload) || !array_key_exists('user', $payload)) {
            throw new RuntimeException(__('The FlinkISO registration service is unavailable. Try again later.'));
        }
        if ($payload['user'] === false) {
            return null;
        }

        $user = is_string($payload['user']) ? json_decode($payload['user'], true) : $payload['user'];
        $account = Hash::get((array)$user, 'OnPremiseUser');
        if (!is_array($account) ||
            !is_string(Hash::get($account, 'id')) || !Validation::uuid($account['id']) ||
            !is_string(Hash::get($account, 'company')) || trim($account['company']) === '' ||
            !is_string(Hash::get($account, 'name')) || trim($account['name']) === '' ||
            !is_string(Hash::get($account, 'email')) || strcasecmp(trim($account['email']), $email) !== 0) {
            throw new RuntimeException(__('The FlinkISO registration service returned incomplete account details.'));
        }
        return $account;
    }

    protected function _registerFirstAdministrator(array $account, $passwordHash, $department, $designation)
    {
        $db = $this->User->getDataSource();
        $lockName = "CONCAT('flinkiso-register:', SHA1(DATABASE()))";
        $lock = $db->fetchRow("SELECT GET_LOCK($lockName, 5) AS acquired");
        if (empty($lock[0]['acquired'])) {
            throw new RuntimeException(__('Registration is in progress. Try again shortly.'));
        }

        $companyId = $account['id'];
        $userId = CakeText::uuid();
        $employeeId = CakeText::uuid();
        $branchId = CakeText::uuid();
        $files = WWW_ROOT . 'files' . DS;
        $template = $files . 'dir_name_to_be_changed';
        $companyFiles = $files . $companyId;
        $moved = false;
        $inTransaction = false;

        try {
            if ($this->User->find('count') > 0) {
                return false;
            }

            $this->loadModel('Company');
            $this->loadModel('Branch');
            $this->loadModel('Department');
            $this->loadModel('Designation');
            $this->loadModel('Employee');
            $this->loadModel('CustomTable');
            $this->loadModel('QcDocument');
            if ($this->Company->find('count') > 0) {
                throw new RuntimeException(__('First-time registration requires a fresh installation database.'));
            }

            // Registration must be able to roll back every database change.
            $tables = array();
            $models = array($this->User, $this->Company, $this->Branch, $this->Department, $this->Designation,
                $this->Employee, $this->CustomTable, $this->QcDocument);
            foreach ($models as $model) {
                $tables[] = $db->value($db->fullTableName($model, false, false), 'string');
            }
            $engines = $db->fetchAll(
                "SHOW TABLE STATUS WHERE Engine = 'InnoDB' AND Name IN (" . implode(', ', $tables) . ')',
                false
            );
            if (count((array)$engines) !== count($tables)) {
                throw new RuntimeException(__('Import the current installation schema into a fresh database before registering.'));
            }

            $inTransaction = $db->begin();
            if (!$inTransaction) {
                throw new RuntimeException(__('Could not begin registration in the database.'));
            }

            $ownership = array(
                'company_id' => $companyId, 'created_by' => $userId, 'modified_by' => $userId,
                'branchid' => $branchId, 'departmentid' => '0'
            );
            $company = $ownership + array(
                'id' => $companyId, 'name' => trim($account['company']), 'dir_name' => $companyId,
                'description' => '', 'number_of_branches' => 1, 'sample_data' => 0,
                'flinkiso_start_date' => date('Y-m-d'),
                'flinkiso_end_date' => date('Y-m-d', strtotime('+1 month')),
                'timezone' => Hash::get($account, 'timezone'),
                'liscence_key' => Hash::get($account, 'liscence_key_installed'),
                'publish' => 1
            );
            // Bootstrap writes supply their audit fields before there is a signed-in user.
            $options = array('validate' => false, 'callbacks' => false);
            $this->Company->create();
            if (!$this->Company->save($company, $options)) {
                throw new RuntimeException(__('Could not save the company.'));
            }

            $departmentId = $this->_registrationProfileId($this->Department, $department, $ownership, $options);
            $ownership['departmentid'] = $departmentId;
            $designationId = $this->_registrationProfileId($this->Designation, $designation, $ownership, $options);
            $branch = $ownership + array(
                'id' => $branchId, 'name' => 'Default', 'departments' => json_encode(array($departmentId)), 'publish' => 1
            );
            $this->Branch->create();
            if (!$this->Branch->save($branch, $options)) {
                throw new RuntimeException(__('Could not save the Default branch.'));
            }

            $name = trim($account['name']);
            $email = trim($account['email']);
            $employee = $ownership + array(
                'id' => $employeeId, 'name' => mb_substr($name, 0, 50, 'UTF-8'),
                'employee_number' => 'EMP-001', 'office_email' => $email,
                'branch_id' => $branchId, 'department_id' => $departmentId, 'designation_id' => $designationId,
                'joining_date' => date('Y-m-d'), 'employment_status' => 1,
                'is_approver' => 1, 'publish' => 1
            );
            $now = date('Y-m-d H:i:s');
            $user = $ownership + array(
                'id' => $userId, 'employee_id' => $employeeId, 'branch_id' => $branchId, 'department_id' => $departmentId,
                'name' => $name, 'username' => $email,
                'password' => $passwordHash, 'password_token' => $this->User->generateToken(),
                'is_mr' => 1, 'is_super_user' => 1, 'is_mt' => 1, 'is_view_all' => 1, 'is_approver' => 1,
                'is_creator' => 1, 'is_publisher' => 1, 'status' => 1, 'publish' => 1,
                'assigned_branches' => json_encode(array($branchId)), 'user_access' => $this->Ctrl->get_defaults(),
                'last_login' => $now, 'last_activity' => $now, 'pwd_last_modified' => $now
            );
            $this->Employee->create();
            if (!$this->Employee->save($employee, $options)) {
                throw new RuntimeException(__('Could not save the first employee.'));
            }

            // First-time registration is the only privilege grant before an administrator exists.
            $this->User->create();
            if (!$this->User->save($user, $options)) {
                throw new RuntimeException(__('Could not save the first administrator.'));
            }

            $admin = json_encode(array($userId));
            $permissions = $ownership + array(
                'branches' => '[]', 'departments' => '[]', 'designations' => '[]', 'editors' => $admin
            );
            $this->_setRegistrationMetadata($this->CustomTable, $permissions + array(
                'users' => $admin, 'creators' => $admin, 'viewers' => $admin, 'approvers' => $admin,
                'password' => $passwordHash, 'approved_by' => null, 'prepared_by' => null
            ));
            $this->_setRegistrationMetadata($this->QcDocument, $permissions + array(
                'user_id' => $admin, 'approved_by' => null, 'prepared_by' => null, 'issued_by' => null,
                'published_by' => null, 'issuing_authority_id' => null, 'reviewed_by' => null
            ));

            if (is_dir($template)) {
                if (file_exists($companyFiles) || is_link($companyFiles) || !rename($template, $companyFiles)) {
                    throw new RuntimeException(__('Could not rename the starter files directory to the company ID.'));
                }
                $moved = true;
            } elseif (!is_dir($companyFiles) || is_link($companyFiles)) {
                // The same account ID can resume if a previous request stopped after the rename.
                throw new RuntimeException(__('The starter files directory is missing.'));
            }

            if (!$db->commit()) {
                throw new RuntimeException(__('Could not commit first-time registration.'));
            }
            $inTransaction = false;
            return true;
        } finally {
            try {
                if ($inTransaction) {
                    $db->rollback();
                    if ($moved && !rename($companyFiles, $template)) {
                        CakeLog::write('error', 'Unable to restore the starter files directory after registration failed.');
                    }
                }
            } finally {
                $db->fetchRow("SELECT RELEASE_LOCK($lockName)");
            }
        }
    }

    protected function _registrationProfileId(Model $model, $name, array $ownership, array $options)
    {
        $alias = $model->alias;
        $existing = $model->find('first', array(
            'conditions' => array($alias . '.name' => $name),
            'fields' => array($alias . '.id', $alias . '.publish', $alias . '.soft_delete'),
            'recursive' => -1
        ));
        if ($existing) {
            if (empty($existing[$alias]['publish']) || !empty($existing[$alias]['soft_delete'])) {
                throw new RuntimeException(__('A department or designation with that name is inactive. Enter a different name.'));
            }
            return $existing[$alias]['id'];
        }

        $model->create();
        if (!$model->save($ownership + array('name' => $name, 'publish' => 1), $options)) {
            throw new RuntimeException(__('Could not save the department or designation.'));
        }
        return $model->id;
    }

    protected function _setRegistrationMetadata(Model $model, array $fields)
    {
        $db = $model->getDataSource();
        $updates = array();
        foreach ($fields as $field => $value) {
            $updates[$model->alias . '.' . $field] = $db->value($value, 'string');
        }
        if (!$model->updateAll($updates, true)) {
            throw new RuntimeException(__('Could not initialize starter forms and documents.'));
        }
    }

    public function _check_updates(){
        try {
            $updates = Xml::build('https://www.flinkiso.com/flinkiso-updates/application-updates.xml', array(
                'return' => 'simplexml'
            ));
            if ($updates) {
                foreach ($updates as $update):  
                    if($update->number > $this->Session->read('User.version')){ 
                        $this->Session->write('Update.update',1);
                    }else if($update->number == $this->Session->read('User.version')){
                        $this->Session->write('Update.update',0);
                    }else{
                        $this->Session->write('Update.update',0);
                    }
                endforeach;
                
            } else {
                $this->Session->write('Update.update',0);
            }
            
        }
        catch (Exception $e) {
            $this->Session->write('Update.update',0);
        }
    }

    public function install_updates(){
        $this->autoRender = false;
        $this->loadModel('Company');
        // check if user is on-premise or on-clould (may not require because of below step)
        // check if user is eligible for update by API call and check if billing etc is OK
        // if TRUE
        // Download MVC from fixed location to user's DIR
        // Download & RUN SQL on the server with the $updates->number.sql name
        // Once the SQL is run, update version in companies table with new version number.
        // redirect to login.

    }

    public function copy_access_from($from = null, $to = null){
        if($this->Session->read('User.is_mr') == false){
            if($this->request->is('ajax') == false){
                $this->Session->setFlash(__('You are not authorized to view this section'), 'default', array('class' => 'alert alert-danger'));
                $this->redirect(array('controller' => 'users', 'action' => 'access_denied',$n));
            }else{                
                exit;
            }
        }

        // copy from qcDocuments
        $this->loadModel('QcDocument');
        $this->loadModel('CustomTable');

        $fromCheck = $this->User->find('count',array('conditions'=>array('User.id'=>$from)));
        $toCheck = $this->User->find('count',array('conditions'=>array('User.id'=>$to)));
        
        if($fromCheck == 1 && $toCheck == 1){

            //first add
            $qcDocuments = $this->QcDocument->find('all',array(
                'recursive'=>-1,
                'fields'=>array(
                    'QcDocument.id',
                    'QcDocument.user_id',
                    'QcDocument.editors',
                ),
                'conditions'=>array(                    
                )
            ));

            if($qcDocuments){
                foreach($qcDocuments as $qcDocument){
                    // view
                    $users = json_decode($qcDocument['QcDocument']['user_id'],true);
                    if($users){
                        if(in_array($from, $users)){
                            $users[] = $to;
                        }else if(in_array($to,$users)){
                            $users = $this->_remove_from_array($users,$to);
                        }
                    }
                    

                    //edit
                    $editors = json_decode($qcDocument['QcDocument']['editors'],true);
                    if($editors){
                        if(in_array($from, $editors)){
                            $editors[] = $to;
                        }else if(in_array($to,$editors)){
                            $editors = $this->_remove_from_array($editors,$to);
                        }
                    }

                    $qcDocument['QcDocument']['user_id'] = json_encode($users);
                    $qcDocument['QcDocument']['editors'] = json_encode($editors);
                    $this->QcDocument->create();
                    $this->QcDocument->save($qcDocument,false);

                }
            }            

            $customTables = $this->CustomTable->find('all',array(
                'recursive'=>-1,
                'conditions'=>array('custom_table_id'=> ''),
                'fields'=>array(
                    'CustomTable.id',
                    'CustomTable.custom_table_id',
                    'CustomTable.creators',
                    'CustomTable.editors',
                    'CustomTable.viewers',
                    'CustomTable.approvers',
                )
            ));

            
            if($customTables){
                foreach($customTables as $customTable){
                    //creators
                    $users = json_decode($customTable['CustomTable']['creators'],true);
                    if(is_array($users)){
                        if(in_array($from, $users)){
                            $users[] = $to;
                        }else if(in_array($to,$users)){
                            $users = $this->_remove_from_array($users,$to);
                        }
                        $customTable['CustomTable']['creators'] = json_encode($users);
                        // $users = array();
                    }else{
                        $customTable['CustomTable']['creators'] = NULL;
                    }
                    
                    $users = json_decode($customTable['CustomTable']['editors'],true);
                    if(is_array($users)){
                        if(in_array($from, $users)){
                            $users[] = $to;
                        }else if(in_array($to,$users)){
                            $users = $this->_remove_from_array($users,$to);
                        }
                        $customTable['CustomTable']['editors'] = json_encode($users);
                        // $users = array();
                    }else{
                        $customTable['CustomTable']['editors'] = NULL;
                    }

                    $users = json_decode($customTable['CustomTable']['viewers'],true);
                    if(is_array($users)){
                        if(in_array($from, $users)){
                            $users[] = $to;
                        }else if(in_array($to,$users)){
                            $users = $this->_remove_from_array($users,$to);
                        }
                        $customTable['CustomTable']['viewers'] = json_encode($users);
                        // $users = array();
                    }else{
                        $customTable['CustomTable']['viewers'] = NULL;
                    }

                    $users = json_decode($customTable['CustomTable']['approvers'],true);
                    if(is_array($users)){
                        if(in_array($from, $users)){
                            $users[] = $to;
                        }else if(in_array($to,$users)){
                            $users = $this->_remove_from_array($users,$to);
                        }
                        $customTable['CustomTable']['approvers'] = json_encode($users);
                        // $users = array();
                    }else{
                        $customTable['CustomTable']['approvers'] = NULL;
                    }

                    $this->CustomTable->create();
                    $this->CustomTable->save($customTable,false);
                }
            }
            
            // update user's copy_acl_from
            $user = $this->User->find('first',array('conditions'=>array('User.id'=>$to),'recursive'=>-1));
            $user['User']['copy_acl_from'] = $from;
            $this->User->create();
            $this->User->save($user,false);

            return true;
        }
    }

    public function _remove_from_array($arraytobecleaned = null,$valuetoberemoved = null){
        if(is_array($arraytobecleaned)){
            foreach($arraytobecleaned as $arr){
                if($arr == $valuetoberemoved){

                }else{
                    $newarray[] = $arr;
                }
            }

            return $newarray;
        }
    }

}
