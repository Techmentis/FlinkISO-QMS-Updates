<?php
App::uses('AppModel', 'Model');
/**
 * File Model
 *
 * @property PreFile $PreFile
 * @property User $User
 * @property QcDocumemt $QcDocument
 * @property StatusUser $StatusUser
 * @property Company $Company
 */
class PdfTemplate extends AppModel {	
	
/**
 * Validation rules
 *
 * @var array
 */
public $validate = array(
	'sr_no' => array(
		'numeric' => array(
			'rule' => array('numeric'),
				//'message' => 'Your custom message here',
				//'allowEmpty' => false,
				//'required' => false,
				//'last' => false, // Stop validation after this rule
				//'on' => 'create', // Limit validation to 'create' or 'update' operations
		),
	),
	'name' => array(
		'notBlank' => array(
			'rule' => array('notBlank'),
				//'message' => 'Your custom message here',
				//'allowEmpty' => false,
				//'required' => false,
				//'last' => false, // Stop validation after this rule
				//'on' => 'create', // Limit validation to 'create' or 'update' operations
		),
	),
	'template' => array(
		'notBlank' => array(
			'rule' => array('notBlank'),
				//'message' => 'Your custom message here',
				//'allowEmpty' => false,
				//'required' => false,
				//'last' => false, // Stop validation after this rule
				//'on' => 'create', // Limit validation to 'create' or 'update' operations
		),
	),
	'custom_table_id' => array(
		'uuid' => array(
			'rule' => array('uuid'),
				//'message' => 'Your custom message here',
				//'allowEmpty' => false,
				//'required' => false,
				//'last' => false, // Stop validation after this rule
				//'on' => 'create', // Limit validation to 'create' or 'update' operations
		),
	),
	'created_by' => array(
		'uuid' => array(
			'rule' => array('uuid'),
				//'message' => 'Your custom message here',
				//'allowEmpty' => false,
				//'required' => false,
				//'last' => false, // Stop validation after this rule
				//'on' => 'create', // Limit validation to 'create' or 'update' operations
		),
	),
	'modified_by' => array(
		'uuid' => array(
			'rule' => array('uuid'),
				//'message' => 'Your custom message here',
				//'allowEmpty' => false,
				//'required' => false,
				//'last' => false, // Stop validation after this rule
				//'on' => 'create', // Limit validation to 'create' or 'update' operations
		),
	),
	'soft_delete' => array(
		'boolean' => array(
			'rule' => array('boolean'),
				//'message' => 'Your custom message here',
				//'allowEmpty' => false,
				//'required' => false,
				//'last' => false, // Stop validation after this rule
				//'on' => 'create', // Limit validation to 'create' or 'update' operations
		),
	),
);

	//The Associations below have been created with all possible keys, those that are not needed can be removed

/**
 * belongsTo associations
 *
 * @var array
 */
public $belongsTo = array(
	'CustomTable' => array(
		'className' => 'CustomTable',
		'foreignKey' => 'custom_table_id',
		'conditions' => '',
		// 'fields' => array('id', 'name'),
		'order' => ''
	),
	'Company' => array(
		'className' => 'Company',
		'foreignKey' => 'company_id',
		'conditions' => '',
		'fields' => array('id', 'name'),
		'order' => ''
	),
	'BranchIds' => array(
		'className' => 'Branch',
		'foreignKey' => 'branchid',
		'conditions' => '',
		'fields' => array('id', 'name'),
		'order' => ''
	),
	'DepartmentIds' => array(
		'className' => 'Department',
		'foreignKey' => 'departmentid',
		'conditions' => '',
		'fields' => array('id', 'name'),
		'order' => ''
	),
	'PreparedBy' => array(
		'className' => 'Employee',
		'foreignKey' => 'prepared_by',
		'conditions' => '',
		'fields' => array('id', 'name'),
		'order' => ''
	),
	'ApprovedBy' => array(
		'className' => 'Employee',
		'foreignKey' => 'approved_by',
		'conditions' => '',
		'fields' => array('id', 'name'),
		'order' => ''
	)
);



/**
 * Resolve saved column order against current child form definitions.
 */
public function orderedChildFields($child, $configuration) {
    $fields = array();
    $aliases = array();
    foreach ((array)json_decode($child['fields'], true) as $field) {
        $fields[$field['field_name']] = $field;
        if (!empty($field['linked_to_field_name'])) {
            $aliases[$field['linked_to_field_name']] = $field['field_name'];
        }
    }

    $ordered = array();
    foreach ((array)$configuration as $entry) {
        if (is_string($entry)) {
            $entry = json_decode($entry, true);
        }
        if (empty($entry['fields']) || !is_string($entry['fields'])) {
            continue;
        }
        $matches = !empty($entry['id']) ? $entry['id'] === $child['id']
            : isset($entry['name']) && $entry['name'] === $child['table_name'];
        if (!$matches) {
            continue;
        }
        foreach (explode(',', $entry['fields']) as $name) {
            $name = trim($name);
            if (!isset($fields[$name]) && isset($aliases[$name])) {
                $name = $aliases[$name];
            }
            if (isset($fields[$name])) {
                $ordered[$name] = $fields[$name];
            }
        }
        break;
    }
    return $ordered + $fields;
}
}
