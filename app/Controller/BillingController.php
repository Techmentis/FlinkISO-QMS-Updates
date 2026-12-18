<?php
App::uses('AppController', 'Controller');
/**
 * Users Controller
 *
 * @property User $User
 * @property PaginatorComponent $Paginator
 */
class BillingController extends AppController {

    public function index(){
        exit;
    }

    public function monthly_usage(){

    }

    public function usage_details(){

    }

    public function daily_usage(){

    }

    public function generate_invoice(){


    }

    public function check_invoice_date(){

    }

    public function invoices($status = null){                



    }

    public function renew($invoice_number = null){

    }

    public function add_customer_details(){


    }

    public function view_invoice($id = null, $company_id = null){        

    }

    public function update() {
        return $this->redirect(array(
            'controller' => 'flinkiso_updater', 'action' => 'index'
        ) + (array)$this->request->params['named'], 303);
    }

    // Old URLs cannot bypass the new ordered, authenticated workflow.
    public function back_up() { return $this->_retiredUpdater(); }
    public function authentication() { return $this->_retiredUpdater(); }
    public function backup() { return $this->_retiredUpdater(); }
    public function downloading_update() { return $this->_retiredUpdater(); }
    public function updating_sql() { return $this->_retiredUpdater(); }
    public function copy_files() { return $this->_retiredUpdater(); }
    public function install_updates() { return $this->_retiredUpdater(); }

    protected function _retiredUpdater() {
        throw new MethodNotAllowedException(__('Open FlinkISO Updater to run the complete update.'));
    }
}
