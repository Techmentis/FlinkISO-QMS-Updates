<?php
App::uses('AppController', 'Controller');
App::uses('CakeText', 'Utility');
/**
 * PdfTemplatees Controller
 *
 * @property PdfTemplate $PdfTemplate
 * @property PaginatorComponent $Paginator
 */
class PdfTemplatesController extends AppController {
/**
 * Components
 *
 * @var array
 */
public $components = array('Paginator');

public function _commons(){
    $companies = $this->PdfTemplate->Company->find('list', array('conditions' => array('Company.publish' => 1, 'Company.soft_delete' => 0)));
    $preparedBies = $this->PdfTemplate->PreparedBy->find('list', array('conditions' => array('PreparedBy.publish' => 1, 'PreparedBy.soft_delete' => 0)));
    $approvedBies = $this->PdfTemplate->ApprovedBy->find('list', array('conditions' => array('ApprovedBy.publish' => 1, 'ApprovedBy.soft_delete' => 0)));
    $createdBies = $this->PdfTemplate->CreatedBy->find('list', array('conditions' => array('CreatedBy.publish' => 1, 'CreatedBy.soft_delete' => 0)));
    $modifiedBies = $this->PdfTemplate->ModifiedBy->find('list', array('conditions' => array('ModifiedBy.publish' => 1, 'ModifiedBy.soft_delete' => 0)));
    $this->set(compact('systemTables', 'companies', 'preparedBies', 'approvedBies', 'createdBies', 'modifiedBies'));
    $count = $this->PdfTemplate->find('count');
    $published = $this->PdfTemplate->find('count', array('conditions' => array('PdfTemplate.publish' => 1)));
    $unpublished = $this->PdfTemplate->find('count', array('conditions' => array('PdfTemplate.publish' => 0)));
    $this->set(compact('count', 'published', 'unpublished'));
    $this->_get_department_list();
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
    if($this->request->params['pass'][0])$existing = array('PdfTemplate.custom_table_id'=>$this->request->params['pass'][0]);
    else $existing;
    $this->paginate = array('order' => array('PdfTemplate.sr_no' => 'DESC'), 'conditions' => array($conditions,$existing));
    $this->PdfTemplate->recursive = 0;
    $this->set('pdfTemplates', $this->paginate());
    $this->_get_count();
    $this->_get_department_list(); 
    $headerFile = Configure::read('files') . DS . 'pdf_template' . DS . 'header/template.docx';
    if(file_exists($headerFile)){
        $this->set('headerFileExists',true);
    }else{
        $this->set('headerFileExists',false);
    } 
}

public function add($custom_table_id = null,$qc_document_id = null){
    $customTables = $this->PdfTemplate->CustomTable->find('list', array(
        'conditions' => array('CustomTable.publish' => 1, 'CustomTable.soft_delete' => 0)
    ));
    $isPost = $this->request->is('post');
    $header = $custom_table_id === 'HeaderTemplate';
    if ($isPost && !$header && !empty($this->request->data['PdfTemplate']['custom_table_id'])) {
        $custom_table_id = $this->request->data['PdfTemplate']['custom_table_id'];
    }
    if (!$header && (!is_string($custom_table_id) || !isset($customTables[$custom_table_id]))) {
        $custom_table_id = null;
    }

    $companyId = $this->Session->read('User.company_id');
    $root = Configure::read('files') . DS . 'pdf_template';
    $this->set(array(
        'customTables' => $customTables,
        'selectedTableId' => $custom_table_id,
        'qcDocumentId' => $qc_document_id,
        'header' => $header,
        'headerFileExists' => is_file($root . DS . 'header' . DS . 'template.docx'),
        'qcDocument' => array(),
        'customTable' => array(),
        'childTables' => array(),
    ));

    if ($isPost) {
        $error = __('Select a custom table before saving the template.');
        if ($header || $custom_table_id) {
            $recordId = $header ? 'header' : $custom_table_id;
            $path = $root . DS . $recordId;
            $url = Router::url('/', true) . 'files/' . $companyId . '/pdf_template/' . $recordId . '/template.docx';
            $error = __('The source document is missing. Reopen the template and try again.');
            if (is_file($path . DS . 'template.docx')) {
                $html = $this->_convert_to_html($url, 'docx', 'html', null, $header ? 'Header' : 'Template', $recordId, $companyId);
                $error = __('The source document could not be converted. Please try saving again.');
                if (is_string($html) && trim($html) !== '') {
                    if ($header) {
                        $settings = isset($this->request->data['PdfTemplates']) ? $this->request->data['PdfTemplates'] : array();
                        $font = isset($settings['font_face']) && in_array($settings['font_face'], array('Arial', 'Times New Roman', 'Tahoma', 'Helvetica'), true)
                            ? $settings['font_face'] : 'Arial';
                        $size = isset($settings['font_size']) ? (int)$settings['font_size'] : 11;
                        $style = "<style>body{font-family:'$font';font-size:{$size}px}table{width:100%;font-size:{$size}px}p{padding:1px;margin:0}</style>";
                        $output = str_replace(array('<td width="', '&apos;', '</head>'), array('<td alt="', '"', $style . '</head>'), $html);
                        if (file_put_contents($path . DS . 'template.html', $output) !== false) {
                            $this->Session->setFlash(__('Header Created'), 'default', array('class' => 'alert-success'));
                            return $this->redirect(array('action' => 'add', 'HeaderTemplate'));
                        }
                    } else {
                        $data = $this->request->data['PdfTemplate'];
                        $data['custom_table_id'] = $custom_table_id;
                        $data['template'] = $html;
                        $data['child_table_fields'] = json_encode(isset($data['child_table_fields']) ? $data['child_table_fields'] : array());
                        $output = preg_replace('/(<[^>]+) style=".*?"/i', '$1', $html);
                        $output = preg_replace('/cellspacing=".*?"/i', ' cellspacing="1"', $output);
                        $output = preg_replace('/cellpadding=".*?"/i', ' cellpadding="3"', $output);
                        $output = preg_replace('/border=".*?"/i', ' border="1"', $output);
                        $output = str_replace(array('<span>', '</span>', '<td width="', '</head>'),
                            array('', '', '<td alt="', '<style>table{width:100%;}</style></head>'), $output);

                        $data['id'] = CakeText::uuid();
                        $data['sr_no'] = 0;
                        $new = $root . DS . $data['id'];
                        $source = new Folder($path);
                        $saved = false;
                        try {
                            if ($source->copy(array('to' => $new, 'mode' => 0777)) &&
                                file_put_contents($new . DS . 'template.html', $output) === strlen($output)) {
                                $this->PdfTemplate->create();
                                $saved = $this->PdfTemplate->save(
                                    array('PdfTemplate' => $data),
                                    array('validate' => false, 'atomic' => false)
                                );
                            }
                        } catch (Exception $exception) {
                            $this->log($exception->getMessage(), 'error');
                        }
                        if ($saved) {
                            $source->delete($path);
                            $this->Session->setFlash(__('Template Created'), 'default', array('class' => 'alert-success'));
                            return $this->redirect(array('action' => 'edit', $data['id']));
                        }
                        if (is_dir($new)) {
                            $destination = new Folder($new);
                            $destination->delete();
                        }
                    }
                    $error = __('The template could not be saved. Please try again.');
                }
            }
        }
        $this->Session->setFlash($error, 'default', array('class' => 'alert-danger'));
    }

    if ($custom_table_id) {
        if ($header) {
            $qcDocument['QcDocument']['title'] = 'PDF Header';
            $this->set('qcDocument',$qcDocument);
            $headerFile = Configure::read('files') . DS . 'pdf_template' . DS . 'header/template.docx';
            $headerFileHtml = $root . DS . 'header' . DS . 'template.html';
            if (!$isPost && !is_file($headerFile)) {
                $this->_generate_header();
            }
            $this->set('headerFileHtml', is_file($headerFileHtml) ? file_get_contents($headerFileHtml) : '');
            $key = $this->_generate_onlyoffice_key('template' . date('Ymdhis'));
            $this->set('key',$key);
            $this->set('sourceReady', is_file($headerFile));
        }else{
            $customTable = $this->PdfTemplate->CustomTable->find('first',array(
                'fields'=>array(
                    'CustomTable.id',
                    'CustomTable.name',
                    'CustomTable.table_name',
                    'CustomTable.table_version',
                    'CustomTable.qc_document_id',
                    'CustomTable.fields',
                    'CustomTable.belongs_to',
                    'CustomTable.has_many',
                    'CustomTable.child_tables_fields',
                    'CustomTable.form_layout',
                    'CustomTable.custom_table_id',
                    'QcDocument.id',
                ),
                'conditions'=>array(
                    'CustomTable.id'=>$custom_table_id,
                )
            ));
            $path = $root . DS . $custom_table_id;
            $qcDocument = $this->PdfTemplate->CustomTable->QcDocument->find('first', array(
                'conditions' => array('QcDocument.id' => $qc_document_id ?: $customTable['CustomTable']['qc_document_id']),
                'recursive' => -1,
            ));
            $document = isset($qcDocument['QcDocument']) ? $qcDocument['QcDocument'] : array();
            $this->set('pdfTemplateCount', $this->PdfTemplate->find('count', array(
                'conditions' => array('PdfTemplate.custom_table_id' => $custom_table_id)
            )));
            $url = Router::url('/', true) . 'files/' . $companyId . '/pdf_template/' . $custom_table_id . '/';
            if (!is_file($path . DS . 'template.docx') && !$isPost) {
                $folder = new Folder();
                if ($folder->create($path, 0777)) {
                    if (isset($document['file_type']) && in_array($document['file_type'], array('doc', 'docx'), true)) {
                        $fileName = $this->_clean_table_names($document['document_number'] . '-' . $document['title'] . '-' . $document['revision_number']);
                        $source = Configure::read('files') . DS . 'qc_documents' . DS . $document['id'] . DS . $fileName . '.' . $document['file_type'];
                        if (is_file($source) && copy($source, $path . DS . 'template.' . $document['file_type']) && $document['file_type'] === 'doc') {
                            $this->_convert_to_html($url . 'template.doc', 'doc', 'docx', null, $customTable['CustomTable']['name'], $custom_table_id, $companyId);
                        }
                    } else {
                        $content = $this->_generate_content($customTable['CustomTable']['fields'], $customTable, Inflector::classify($customTable['CustomTable']['table_name']), '12', 'arial');
                        if (file_put_contents($path . DS . 'template.html', $content) !== false) {
                            $this->_convert_to_html($url . 'template.html', 'html', 'docx', null, $customTable['CustomTable']['name'], $custom_table_id, $companyId);
                        }
                    }
                }
            }
            $url .= 'template.docx';
            $this->set('sourceReady', is_file($path . DS . 'template.docx'));
            $this->set('url',$url);
            $this->set('customTable',$customTable);
            $key = $this->_generate_onlyoffice_key($customTable['CustomTable']['id'] . date('Ymdhis'));
            $this->set('key',$key);
            $childTables = $this->PdfTemplate->CustomTable->find('all',array(
                'fields'=>array(
                    'CustomTable.id',
                    'CustomTable.name',
                    'CustomTable.table_name',
                    'CustomTable.table_version',
                    'CustomTable.qc_document_id',
                    'CustomTable.fields',
                    'CustomTable.belongs_to',
                    'CustomTable.has_many',
                    'CustomTable.child_tables_fields',
                    'CustomTable.form_layout',
                    'CustomTable.custom_table_id',
                    'QcDocument.id',
                ),
                'conditions'=>array(
                    'OR'=>array(
                        'CustomTable.custom_table_id'=>$custom_table_id
                    )
                )
            ));
            $this->set('qcDocument',$qcDocument);
            $this->set('childTables',$childTables);
        }
    }
}

public function _generate_content($fields = null, $record = null, $model = null,$fontsize = null,$fontface = null){
    $this->set('fontsize',$fontsize);
    $this->set('fontface',$fontface);
    $fields = (array)json_decode($fields,true);
    $belongsTo = isset($this->$model->belongsTo) ? $this->$model->belongsTo : array();
    $str = "<style>
    body{font-family: '".$fontface."'; font-size:".$fontsize."px}
    table{background-color: #ccc; border-color: #ccc; font-size:".$fontsize."px}
    tr{background-color: #fff; text-align: left;}
    td,th{background-color: #fff; text-align: left;}
    </style>";
    $str .= '<table width="100%" border="1" cellspacing="1" cellpadding="3">';
    foreach($fields as $field){ 
        if($field['linked_to'] != -1){
            foreach($belongsTo as $modelname => $fieldDetails){
                if($fieldDetails['foreignKey'] == $field['field_name']){
                    $this->loadModel($modelname);
                    $displayField = $this->$modelname->displayField;
                    $str .= '<tr><th>'.base64_decode($field["field_label"]).'</th><td>$record["'.$modelname.'"]["'.$displayField.'"]</td>';
                }
            }
        }
        else{
            $str .= '<tr><th>'.base64_decode($field["field_label"]).'</th><td>$record["'.$model.'"]["'.$field["field_name"].'"]</td>';
        }

    }
    $str .= '<tr><th>Prepared By</th><td>$record["PreparedBy"]["name"]</td>';
    $str .= '<tr><th>Prepared By</th><td>$record["ApprovedBy"]["name"]</td>';
    $str .= "</table>";
    $t = 0;
    $childTables = $this->PdfTemplate->CustomTable->find('all',array(
        'recursive'=>-1,
        'fields'=>array(
            'CustomTable.id',
            'CustomTable.table_name',
            'CustomTable.name',
            'CustomTable.table_version',
            'CustomTable.table_type',
            'CustomTable.qc_document_id',
            'CustomTable.custom_table_id',
            'CustomTable.display_field',
            'CustomTable.fields',
            'CustomTable.form_layout',
        ),
        'conditions'=>array(
            'CustomTable.custom_table_id'=>$record['CustomTable']['id'])
    ));

    if($childTables){
        foreach($childTables as $childTable){
            $str .= "<table width='100%' border=1 cellspacing=1 cellpadding=3>";
            $str .= '<h1>' . $childTable['CustomTable']['name'] .' <small class="pull-right">Loop Tables</small></h1>';
            $childTableModel = Inflector::classify($childTable['CustomTable']['table_name']);
            $this->loadModel($childTableModel);
            $str .= '<tr>';
            foreach(json_decode($childTable['CustomTable']['fields'],true) as $field){
                $str .= '<th>' . base64_decode($field['field_label']). '</th>';
            }
            $str .= '</tr>';
            $str .= '<tr>';
            foreach(json_decode($childTable['CustomTable']['fields'],true) as $field){
                $belongsTo = $this->$model->belongsTo;
                if($field['linked_to'] != -1){
                    foreach($belongsTo as $childTableModel => $fieldDetails){
                        if($fieldDetails['foreignKey'] == $field['field_name']){
                            $this->loadModel($modelname);
                            $displayField = $this->$modelname->displayField;
                            $str .= "<td></td>"; 
                        }
                    }
                }else if($field['data_type'] == 'radio'){
                    $csvoptions = explode(',',$field['csvoptions']);
                    $str .= "<td></td>";
                }else{
                    $str .= "<td></td>";
                }
            }
            $str .= '</tr>';
            $t++;
            $str .= "</table>"; 
        }
    }
    return $str;
}

public function _convert_to_html($url = null,$filetype = null,$outputtype = null, $password = null, $title = null,$record_id = null,$company_id = null, $persist = true){

    $delpath = New Folder(WWW_ROOT .'files'. DS . 'pdf' . DS .$this->Session->read('User.id') . DS . $record_id);
    if($persist && $record_id){
        $delpath->delete(); 
    }
    $path = Configure::read('OnlyofficeConversionApi'). '/ConvertService.ashx';
    
    $key = $this->_generate_onlyoffice_key($record_id . ($persist ? date('Ymdhis') : CakeText::uuid()));
    $payload = array(
        'async'=>false,
        'url'=>$url,
        'outputtype'=>$outputtype,
        'filetype'=>$filetype,
        'title'=>$title,
        'key'=>$key,
    );
    $token = $this->jwtencode(json_encode($payload));
    $arr = [
        'async'=>false,
        'url'=>$url,
        'outputtype'=>$outputtype,
        'filetype'=>$filetype,
        'title'=>$title,
        'key'=>$key, 
    ];
    // add header token
    $headerToken = "";
    $aurl = array(
        'controller' => 'pdf_templates',
        'action' => 'jwtencode',
        'payload'=>base64_encode(json_encode($arr))
    );


    $token =$this->requestAction($aurl);
    $arr['token'] = $token;
    
    $jwtHeader = Configure::read('onlyofficesecret');
    $headerToken = $this->jwtEncode([ "payload" => $arr ]);
    $data = json_encode($arr);
    // request parameters 
    $opts = array('http' => array(
        'method'=> 'POST',
        'timeout' => 30,
        'header'=> "Content-type: application/json\r\n" . 
        "Accept: application/json\r\n" .
        (empty($headerToken) ? "" : $jwtHeader.": Bearer $headerToken\r\n"),
        'content' => $data
    )
);
    $context = stream_context_create($opts);
    $response = @file_get_contents($path, false, $context);
    $conversion = $response === false ? null : json_decode($response, true);
    if (empty($conversion['fileUrl'])) {
        return false;
    }
    $new_data = @file_get_contents($conversion['fileUrl'], false, stream_context_create(array(
        'http' => array('timeout' => 30),
    )));
    if ($new_data === false || $new_data === '') {
        return false;
    }
    $settings = isset($this->request->data['PdfTemplate']) ? $this->request->data['PdfTemplate'] : array();
    if ($outputtype === 'html') {
        if ($persist && isset($settings['html_cleanup']) && (string)$settings['html_cleanup'] === '0' && $record_id !== 'cover') {
            $new_data = $this->_html_cleanup($new_data);
        }
        $new_data = str_replace('&quot;', '"', $new_data);
    }
    if (!$persist) {
        return $new_data;
    }
    $savepath = WWW_ROOT . 'files' . DS . $company_id . DS . 'pdf_template' . DS . $record_id;
    $folder = new Folder();
    if (!$folder->create($savepath, 0777)) {
        return false;
    }
    $file = $savepath . DS . 'template.' . $outputtype;
    return file_put_contents($file, $new_data) !== false ? $new_data : false;

}

public function edit($id = null){
    $id = $id ?: (isset($this->request->data['PdfTemplate']['id']) ? $this->request->data['PdfTemplate']['id'] : null);
    $companyId = $this->Session->read('User.company_id');
    $pdfTemplate = $this->PdfTemplate->find('first', array('conditions' => array(
        'PdfTemplate.id' => $id, 'PdfTemplate.company_id' => $companyId
    )));
    if (!$pdfTemplate) {
        throw new NotFoundException(__('Template not found'));
    }
    if ($pdfTemplate['PdfTemplate']['template_type'] == 3) {
        return $this->redirect(array('action' => 'add_cover', 'CoverTemplate'));
    }

    $directory = Configure::read('files') . DS . 'pdf_template' . DS . $id;
    if ($this->request->is('get') && !empty($this->request->query['preview_status'])) {
        $state = $this->_template_preview_state($directory);
        if ($state['status'] === 'ready' && $state['revision'] !== ($this->request->query['revision'] ?? '')) {
            $state['html'] = (string)file_get_contents($directory . DS . 'template.html');
        }
        $this->response->disableCache();
        $this->response->type('json');
        $this->response->body(json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE));
        return $this->response;
    }

    $linkedTosFields = array();
    if ($this->request->is(array('post', 'put'))) {
        $data = $this->request->data['PdfTemplate'];
        unset($data['id'], $data['company_id'], $data['template']);
        if (isset($data['child_table_fields'])) {
            $data['child_table_fields'] = json_encode($data['child_table_fields']);
        }
        if ($this->_update_template_preview($id, $companyId, $directory, $data)) {
            $this->Session->setFlash(__('Template saved. Preview updated.'), 'default', array('class' => 'alert-success'));
        } else {
            $this->Session->setFlash(__('The template preview could not be generated. Please try saving again.'), 'default', array('class' => 'alert-danger'));
        }
        return $this->redirect(array('action' => 'edit', $id));
    }
    $previewState = $this->_template_preview_state($directory);
    App::uses('OnlyofficeRecordCallback', 'Lib');
    $previewSignature = OnlyofficeRecordCallback::signature($companyId, $id, $this->Session->read('User.id'), 'pdf-template');
    $previewFile = $directory . DS . 'template.html';
    $previewHtml = is_file($previewFile) ? file_get_contents($previewFile) : $pdfTemplate['PdfTemplate']['template'];
    $this->set(compact('previewSignature', 'previewState', 'previewHtml'));

    if ($pdfTemplate) {
        $this->request->data = $pdfTemplate;
        $customTable = $this->PdfTemplate->CustomTable->find('first',array(
            'fields'=>array(
                'CustomTable.id',
                'CustomTable.name',
                'CustomTable.table_name',
                'CustomTable.table_version',
                'CustomTable.qc_document_id',
                'CustomTable.fields',
                'CustomTable.belongs_to',
                'CustomTable.has_many',
                'CustomTable.child_tables_fields',
                'CustomTable.form_layout',
                'CustomTable.custom_table_id',
                'QcDocument.id',
            ),
            'conditions'=>array(
                'CustomTable.id'=>$pdfTemplate['PdfTemplate']['custom_table_id'],
            )
        ));
        $skiparray = array('id','sr_no','record_status','status_user_id','soft_delete','branchid','departmentid','created_by','created','system_table_id','company_id','qc_document_id','custom_table_id','file_id','file_key','parent_id','additional_files');
        $fields = json_decode($customTable['CustomTable']['fields'],true);
        if($fields){
            foreach($fields as $field){
                $parentFields[$customTable['CustomTable']['table_name']][$field['field_name']] = $field['field_label'];
                if($field['data_type'] == 'dropdown-s'){
                    $linkedToModel = Inflector::classify($field['linked_to']);
                    try{
                        $this->loadModel($linkedToModel);
                        foreach(array_keys($this->$linkedToModel->schema()) as $linkedToFields){
                            if(!in_array($linkedToFields,$skiparray)){
                                $linkedTosFields[Inflector::classify($field['field_name'])][$linkedToFields] = $linkedToFields;
                            }
                        }
                    }catch(Exception $e){
                    }
                }
            }
        }
        $parentFields[$customTable['CustomTable']['table_name']]['prepared_by'] = base64_encode('prepared_by');
        $parentFields[$customTable['CustomTable']['table_name']]['approved_by'] = base64_encode('approved_by');
        $parentFields[$customTable['CustomTable']['table_name']]['created'] = base64_encode('created');
        $parentFields[$customTable['CustomTable']['table_name']]['modified'] = base64_encode('modified');
        $childTables = $this->PdfTemplate->CustomTable->find('all',array(
            'fields'=>array(
                'CustomTable.id',
                'CustomTable.name',
                'CustomTable.table_name',
                'CustomTable.table_version',
                'CustomTable.qc_document_id',
                'CustomTable.fields',
                'CustomTable.belongs_to',
                'CustomTable.has_many',
                'CustomTable.child_tables_fields',
                'CustomTable.form_layout',
                'CustomTable.custom_table_id',
                'QcDocument.id',
            ),
            'conditions'=>array(
                'OR'=>array(
                    'CustomTable.custom_table_id'=>$pdfTemplate['PdfTemplate']['custom_table_id']
                )
            )
        ));
        $linkedDocumentTables = $this->_pdf_linked_document_tables(
            $this->PdfTemplate->CustomTable,
            $this->Session->read('User.company_id'),
            $customTable['CustomTable']['qc_document_id'],
            array('CustomTable.id', 'CustomTable.name', 'CustomTable.table_name', 'CustomTable.fields', 'CustomTable.qc_document_id')
        );
        foreach ($linkedDocumentTables as &$linkedDocumentTable) {
            $linkedDocumentTable['isLinkedDocument'] = true;
        }
        unset($linkedDocumentTable);
        $childTables = array_merge($childTables, $linkedDocumentTables);
        $childConfiguration = json_decode((string)$pdfTemplate['PdfTemplate']['child_table_fields'], true);
        foreach ($childTables as &$childTable) {
            $childTable['CustomTable']['orderedFields'] = array_keys(
                $this->PdfTemplate->orderedChildFields($childTable['CustomTable'], $childConfiguration)
            );
        }
        unset($childTable);
        $this->set('customTable',$customTable);
        $key = $this->_generate_onlyoffice_key($pdfTemplate['PdfTemplate']['id'] . date('Ymdhis'));
        $this->set('key',$key);
        $this->set('childTables',$childTables);
        $this->set('parentFields',$parentFields);
        $this->set('linkedTosFields',$linkedTosFields);
    }else{

    }
    $customTables = $this->PdfTemplate->CustomTable->find('list', array('conditions' => array('CustomTable.publish' => 1, 'CustomTable.soft_delete' => 0)));
    $this->set('customTables',$customTables);
}

protected function _template_preview_state($directory) {
    $file = $directory . DS . 'preview-status.json';
    $state = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (empty($state['revision'])) {
        return array('revision' => '', 'status' => 'idle');
    }
    if ($state['status'] === 'generating' && time() - $state['updated'] > 120) {
        $state['status'] = 'failed';
    }
    unset($state['updated']);
    return $state;
}

protected function _update_template_preview($id, $companyId, $directory, $settings = array(), $downloadUrl = null, $saveFailed = false) {
    $lock = is_dir($directory) ? @fopen($directory . DS . '.preview.lock', 'c') : false;
    if (!$lock) {
        return false;
    }

    $stateFile = $directory . DS . 'preview-status.json';
    $state = array('revision' => CakeText::uuid(), 'status' => 'generating', 'updated' => time());
    try {
        if (!flock($lock, LOCK_EX)) {
            return false;
        }
        $this->_write_to_file($directory, $stateFile, json_encode($state));
        if ($saveFailed) {
            throw new RuntimeException('ONLYOFFICE could not save the document.');
        }
        if ($downloadUrl !== null) {
            $docx = @file_get_contents($downloadUrl, false, stream_context_create(array(
                'http' => array('timeout' => 30),
            )));
            if ($docx === false || strncmp($docx, "PK\x03\x04", 4) !== 0) {
                throw new RuntimeException('The saved DOCX could not be downloaded.');
            }
            $this->_write_to_file($directory, $directory . DS . 'template.docx', $docx);
        }
        if (!is_file($directory . DS . 'template.docx')) {
            throw new RuntimeException('The template source document is missing.');
        }
        $url = Router::url('/', true) . 'files/' . $companyId . '/pdf_template/' . $id . '/template.docx';
        $html = $this->_convert_to_html($url, 'docx', 'html', null, 'Template', $id, $companyId, false);
        if ($html === false || trim($html) === '') {
            throw new RuntimeException('ONLYOFFICE could not convert the template to HTML.');
        }
        $this->PdfTemplate->id = $id;
        $cleanup = isset($settings['html_cleanup']) ? $settings['html_cleanup'] : $this->PdfTemplate->field('html_cleanup');
        if ((string)$cleanup === '0') {
            $html = $this->_html_cleanup($html);
        }

        $settings['template'] = $html;
        if (!$this->PdfTemplate->save(array('PdfTemplate' => $settings), false)) {
            throw new RuntimeException('The converted template could not be saved.');
        }
        $this->_write_to_file($directory, $directory . DS . 'template.html', $html);
        $state['status'] = 'ready';
        $this->_write_to_file($directory, $stateFile, json_encode($state));
        return true;
    } catch (Exception $exception) {
        $this->log($exception->getMessage(), 'error');
        $state['status'] = 'failed';
        try {
            $this->_write_to_file($directory, $stateFile, json_encode($state));
        } catch (Exception $stateError) {
            $this->log($stateError->getMessage(), 'error');
        }
        return false;
    } finally {
        fclose($lock);
    }
}

protected function _save_synced_template($local, $data) {
    $id = $local['record_id'] ?? '';
    $companyId = $local['company_id'] ?? '';
    $status = (int)($data['status'] ?? 0);
    App::uses('Validation', 'Utility');
    App::uses('OnlyofficeRecordCallback', 'Lib');
    $signature = OnlyofficeRecordCallback::signature($companyId, $id, $local['user'] ?? '', 'pdf-template');
    if (!Validation::uuid($id) || !Validation::uuid($companyId) || $signature === null ||
        !hash_equals($signature, (string)($local['preview_signature'] ?? ''))) {
        return false;
    }
    if (!in_array($status, array(2, 3, 6, 7), true)) {
        return true;
    }
    $exists = $this->PdfTemplate->find('count', array('conditions' => array(
        'PdfTemplate.id' => $id, 'PdfTemplate.company_id' => $companyId, 'PdfTemplate.soft_delete' => 0
    )));
    if (!$exists) {
        return false;
    }
    $directory = WWW_ROOT . 'files' . DS . $companyId . DS . 'pdf_template' . DS . $id;
    $url = $data['url'] ?? '';
    $saveFailed = in_array($status, array(3, 7), true) || !preg_match('~^https?://~i', $url);
    return $this->_update_template_preview($id, $companyId, $directory, array(), $url, $saveFailed);
}

public function save_template() {
    $this->autoRender = false;
    $local = $this->request->params['named'];
    if (($body_stream = file_get_contents("php://input")) === FALSE) {
        echo __("Bad Request");
    }
    
    $data = json_decode($body_stream, TRUE);
    if (isset($local['preview_signature'])) {
        $this->response->type('json');
        $this->response->body(json_encode(array('error' => $this->_save_synced_template($local, $data) ? 0 : 1)));
        return $this->response;
    }
    if ($data["status"] == 2) {
        $data = json_decode($body_stream, TRUE);
        $record_id = $this->request->params['named']['record_id'];
        $path_for_save = WWW_ROOT . 'files' . DS . $local['company_id'] . DS . 'pdf_template' . DS . $local['record_id'];
        $file_for_save = $path_for_save . DS . 'template.docx';
        $testfolder = new Folder($path_for_save,true, 0777);
        $testfolder->create($path_for_save);
        try{
            chmod($path_for_save, 0777);
        }catch (Exception $e){

        }

        try{
            chmod($file_for_save, 0777);
        }catch (Exception $e){

        }

        $downloadUri = $data["url"];
        if (file_get_contents($downloadUri) === FALSE) {

        } else {
            $new_data = file_get_contents($downloadUri);
            if (file_put_contents($file_for_save, $new_data)) {
                $key = $this->_generate_onlyoffice_key($record_id . date('Ymdhis'));
                $url = Router::url('/', true) . 'files/'.$local['company_id'].'/pdf_template/' . $record_id .'/template.docx' ;
                $html = $this->_convert_to_html($url,'docx','html',null,'Template',$record_id,$local['company_id']);
                // add clean up here
                $html = str_replace('&quot;','"',$html);
                // strip_tags($output,'style');
                $pdfTemplate = $this->PdfTemplate->find('first',array('conditions'=>array('PdfTemplate.id'=>$record_id),'recursive'=>-1));
                if($record_id != 'cover' && (isset($pdfTemplate) && $pdfTemplate['PdfTemplate']['html_cleanup'] == 0)){
                    $html = $this->_html_cleanup($html);
                }
                if($pdfTemplate['PdfTemplate']['template_type'] == 3){
                    $path = Configure::read('files') . DS . 'pdf_template' . DS . 'cover';
                }else{
                    $path = Configure::read('files') . DS . 'pdf_template' . DS .$record_id ;
                }
                $file = $path .DS . "template.html" ;
                $myfile = fopen($file, "w") or die("Unable to open file - 1");
                fwrite($myfile, $html);
                fclose($myfile);
                $pdfTemplate['PdfTemplate']['template'] = $html;
                $this->PdfTemplate->create();
                $this->PdfTemplate->save($pdfTemplate,false);
            } else {
            }
        }
    }
    echo __("{\"error\":0}");
}

public function view($id = null){
    if($id){
        $pdfTemplate = $this->PdfTemplate->find('first',array('conditions'=>array('PdfTemplate.id'=>$id)));
        if($pdfTemplate){
            $templateFile = Configure::read('files') . DS .'pdf_template' . DS . $id . DS . 'template.html';
            $filetoread = new File($templateFile);
            $html = $filetoread->read();
            $filetoread->close();
            $this->set('html',$html);
            $this->set('pdfTemplate',$pdfTemplate);
        }else{
            $this->Session->setFlash(__('Template not found', true), 'default', array('class' => 'alert-danger'));
            $this->redirect(array('action' => 'index'));
        }
    }else{
        $this->Session->setFlash(__('Template not found', true), 'default', array('class' => 'alert-danger'));
        $this->redirect(array('action' => 'index'));
    }
}

public function delete($id = null){
    $this->PdfTemplate->delete($id);
    $path = Configure::read('files') . DS . 'pdf_template' . DS .$id ;
    $folderToDelete = new Folder($path);
    $folderToDelete->delete();
    $this->Session->setFlash(__('Template deleted', true), 'default', array('class' => 'alert-success'));
    $this->redirect(array('action' => 'index'));
}

public function _generate_header(){
    $table ="<!DOCTYPE html><html><head>";
    $table .= "<style>
    body{font-family: '\$fontface'; font-size:10px}
    table{background-color: #ccc; border-color: #ccc; font-family:'\$fontface'}
    tr{background-color: #fff; text-align: left;}
    td,th{background-color: #fff; text-align: left;}
    </style></head><body>";
    $table .= "<h2 style=\"font-size:24px;margin-bottom:10px\">\$qcDocument['QcDocument']['title']</h2>";
    $table .= "<table style=\"background-color:#000\" width=\"100%\" border=\"1\" cellspacing=\"1\" cellpadding=\"5\">
    <tr>
    <th style=\"border:1px solid #ccc\">Document Number</th>
    <td style=\"border:1px solid #ccc\">\$qcDocument['QcDocument']['document_number']</td>
    <th style=\"border:1px solid #ccc\">Revision Number</th>
    <td style=\"border:1px solid #ccc\">\$qcDocument['QcDocument']['revision_number']</td>
    <th style=\"border:1px solid #ccc\">Date Of Issue</th>
    <td style=\"border:1px solid #ccc\">\$document['QcDocument']['date_of_issue']</td>
    </tr>
    <tr>
    <th style=\"border:1px solid #ccc\">Prepared By</th>
    <td style=\"border:1px solid #ccc\">\$qcDocument['PreparedBy']['name']</td>
    <th style=\"border:1px solid #ccc\">Approved By</th>
    <td style=\"border:1px solid #ccc\">\$qcDocument['ApprovedBy']['name']</td>
    <th style=\"border:1px solid #ccc\">Issueed By</th>
    <td style=\"border:1px solid #ccc\">\$qcDocument['IssuedBy']['name']</td>
    </tr>
    </table>
    ";
    $table .= "</table></body></html>"; 
    $path = Configure::read('files') . DS . 'pdf_template' . DS . 'header';
    $headerFolder = new Folder();
    $headerFolder->create($path,0777);
    $this->_write_html_file('template',$table,'header');
}

public function _write_html_file($filename = null, $content = null, $record_id = null){
    $path = Configure::read('files') . DS . 'pdf_template' . DS . $record_id;
    $folder = new Folder();
    if ($folder->create($path,0777)) {
    } else {
        echo __("Folder creation failed.");
        exit;
    }
    $file = $path . DS . $filename .".html" ;
    $myfile = fopen($file, "w") or die("Unable to open file - 12");
    fwrite($myfile, $content);
    fclose($myfile);
    $url = Router::url('/', true) . 'files/'.$this->Session->read('User.company_id').'/pdf_template/'.$record_id.'/'.$filename.'.html';
    $key = $this->_generate_onlyoffice_key('template'. date('Ymdhis'));
    $html = $this->_convert_to_html($url,'html','docx',null,$record_id,$record_id,$this->Session->read('User.company_id'));
}

public function add_cover(){
    $path = Configure::read('files') . DS . 'pdf_template' . DS . 'cover' . DS . 'template.docx';    
    if(file_exists($path)){
        $url = Router::url('/', true) . 'files/'.$this->Session->read('User.company_id').'/pdf_template/cover/template.docx';
        $key = $this->_generate_onlyoffice_key($pdfTemplate['PdfTemplate']['id'] . date('Ymdhis'));
        $this->set('key',$key);
        $this->set('url',$url);
        $this->request->data = $this->PdfTemplate->find('first',array('conditions'=>array('PdfTemplate.template_type'=>3,'PdfTemplate.custom_table_id'=>'PdfTemplate'))); 
        $this->set('cover',$cover);
        $url = Router::url('/', true) . 'files/'.$this->Session->read('User.company_id').'/pdf_template/cover/template.docx' ;
        $cover = $this->PdfTemplate->find('first',array('conditions'=>array('PdfTemplate.template_type'=>3,'PdfTemplate.custom_table_id'=>'PdfTemplate')));
        $this->set('cover',$cover);
    }else{
        $table =$this->_generate_cover();
        $data['PdfTemplate']['name'] = 'cover';
        $data['PdfTemplate']['custom_table_id'] = 'PdfTemplate';
        $data['PdfTemplate']['template_type'] = 3;
        $data['PdfTemplate']['header'] = 0;
        $data['PdfTemplate']['outline'] = 0;
        $data['PdfTemplate']['dpi'] = 360;
        $data['PdfTemplate']['outline_depth'] = 2;
        $data['PdfTemplate']['header_spacing'] = 0;
        $data['PdfTemplate']['footer_left'] = '';
        $data['PdfTemplate']['footer_center'] = '';
        $data['PdfTemplate']['footer_right'] = '';
        $data['PdfTemplate']['footer_font_size'] = '';
        $data['PdfTemplate']['margin_bottom'] = 5;
        $data['PdfTemplate']['margin_left'] = 10;
        $data['PdfTemplate']['margin_right'] = 10;
        $data['PdfTemplate']['margin_top'] = 20;
        $data['PdfTemplate']['html_cleanup'] = 1;
        $data['PdfTemplate']['template'] = $table;
        $this->PdfTemplate->create();
        $this->PdfTemplate->save($data,false);
        $cover = $this->PdfTemplate->find('first',array('conditions'=>array('PdfTemplate.template_type'=>3,'PdfTemplate.custom_table_id'=>'PdfTemplate')));
        $this->set('cover',$cover);
    }
}

public function _generate_cover(){
        // check if cover file exists
        $table ="<!DOCTYPE html>
        <html>
        <head>";
        $table .= "
        <style>
        body{font-family: '\$fontface'; font-size:10px}
        table{background-color: #ccc; border-color: #ccc; font-family:'\$fontface'}
        tr{background-color: #fff; text-align: left;}
        td,th{background-color: #fff; text-align: left;}
        </style>
        </head>
        <body>";
        $table .= "
        <h2 style=\"font-size:24px;margin-bottom:10px\">\$qcDocument['QcDocument']['title']</h2><br /><br /><br /><br /><br /><br />";
        $table .= "
        <table class=\"table table-responsive table-bordered\">
        <thead><h4>Document Details</h4></thead>
        <tbody>
        <tr><th>Document Name</th><td>\$qcDocument['QcDocument']['name']&nbsp;</td></tr>
        <tr><th>Document Number</th><td>\$qcDocument['QcDocument']['document_number']&nbsp;</td></tr>
        <tr><th>Standard</th><td>\$qcDocument['Standard']['name']</td></tr>
        <tr><th>'Clause</th><td>\$qcDocument['Clause']['title']&nbsp;</td></tr> 
        <tr><th>Qc Document Category</th><td>\$qcDocument['QcDocumentCategory']['name']&nbsp;</td></tr> 
        <tr><th>Issue Number</th><td>\$qcDocument['QcDocument']['issue_number']&nbsp;</td></tr>
        <tr><th>Date Of Issue</th><td>\$qcDocument['QcDocument']['date_of_issue']&nbsp;</td></tr>
        <tr><th>Date Of Next Issue</th><td>\$qcDocument['QcDocument']['date_of_next_issue']&nbsp;</td></tr>
        </tr><th>Effective From Date</th><td>\$qcDocument['QcDocument']['effective_from_date']&nbsp;</td></tr>
        </tr><th>Date Of Review</th><td>\$qcDocument['QcDocument']['date_of_review']&nbsp;</td></tr>
        </tr><th>Revision Date</th><td>\$qcDocument['QcDocument']['revision_date']&nbsp;</td></tr>
        </tr><th>Document Type</th><td>\$customArray['documentTypes'][\$qcDocument['QcDocument']['document_type']]&nbsp;</td></tr>
        </tr><th>Document Security</th><td>\$customArray['itCategories'][\$qcDocument['QcDocument']['it_categories']]&nbsp;</td></tr>
        </tr><th>Issued By</th><td>\$qcDocument['IssuedBy']['name']&nbsp;</td></tr>
        <tr><th>Issuing Authority</th><td>\$qcDocument['IssuingAuthority']['name']&nbsp;</td></tr>
        <tr><th>Prepared By</th><td>\$qcDocument['PreparedBy']['name']&nbsp;</td></tr>
        <tr><th>Approved By</th><td>\$qcDocument['ApprovedBy']['name']&nbsp;</td></tr>
        </tbody>
        </table>
        ";
        $table .= "
        </body>
        </html>"; 

        $path = Configure::read('files') . DS . 'pdf_template' . DS . 'cover';
        $headerFolder = new Folder();
        $headerFolder->create($path,0777);
        $this->_write_html_file('template',$table,'cover');
        return $table;
    }
}
