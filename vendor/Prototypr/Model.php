<?php

namespace Prototypr;

class Model {

	private $__meta = [];
	private static $__metaTpl = [];

	protected $kernel;

	public final function __construct(array $opts=[], $merge=true) {
		//set meta
		$this->__meta = self::__meta();
		//set kernel
		$this->kernel = (isset($opts['kernel']) && $opts['kernel']) ? $opts['kernel'] : prototypr();
		//start hydrating
		$this->__meta['hydrating'] = true;
		//loop through props
		foreach($this as $k => $v) {
			//delete property?
			if(isset($this->__meta['props'][$k])) {
				unset($this->$k);
			}
			//set property?
			if(array_key_exists($k, $opts)) {
				$this->$k = $opts[$k];
			}
		}
		//finish hydrating
		$this->__meta['hydrating'] = false;
		//construct hook
		$this->onConstruct($opts);
	}

	public final function __isset($key) {
		return isset($this->__meta['props'][$key]);
	}

	public final function __get($key) {
		//property exists?
		if(!isset($this->__meta['props'][$key])) {
			throw new \Exception("Property $key not found");
		}
		//return
		return $this->__meta['props'][$key]['value'];
	}

	public final function __set($key, $val) {
		//read only?
		if($this->__meta['readonly'] && !$this->__meta['hydrating']) {
			throw new \Exception("Model is read only");
		}
		//property exists?
		if(!isset($this->__meta['props'][$key])) {
			throw new \Exception("Property $key not found");
		}
		//run custom filters
		$filters = $this->__meta['props'][$key]['filters'];
		if($filters) {
			//resolve directly so service re-entry is handled by Kernel::service()
			if(!$validator = $this->kernel->service('validator')) {
				throw new \Exception("Service validator not found");
			}
			$val = $validator->filter($filters, $val);
		}
		//type cast value
		$val = $this->onTypecast($key, $val);
		//filter value
		$val = $this->onFilter($key, $val);
		//update value?
		if(!$this->__same($this->__meta['props'][$key]['value'], $val)) {
			//cache old value
			$oldVal = $this->__meta['props'][$key]['value'];
			//set new value
			$this->__meta['props'][$key]['value'] = $val;
			//notify model
			$this->onChange($key, $val, $this->__meta['hydrating']);
			//notify orm?
			if(!$this->__meta['hydrating']) {
				$this->kernel->orm->onChange($this, $key, $oldVal, $val);
			}
		}
	}

	//Is a new value the same as the one already held?
	//
	//This was a loose !=, under which '01234567' equals '1234567', '1.0' equals '1' and 0 equals '':
	//the change was dropped, nothing was written and save() still reported success. Scalars are
	//now compared as strings, so 5 and '5' are still the same value (form input against a number
	//read from the database) but two different strings never are. Null only equals null.
	private function __same($a, $b) {
		//both scalar or null?
		if((is_scalar($a) || is_null($a)) && (is_scalar($b) || is_null($b))) {
			if(is_null($a) || is_null($b)) {
				return is_null($a) && is_null($b);
			}
			if(is_bool($a)) $a = (int) $a;
			if(is_bool($b)) $b = (int) $b;
			return (string) $a === (string) $b;
		}
		//arrays and objects
		return $a === $b;
	}

	public final function id() {
		return $this->{$this->__meta['id']};
	}

	public final function toArray() {
		//set vars
		$arr = [];
		//loop through data
		foreach($this->__meta['props'] as $key => $meta) {
			$arr[$key] = $meta['value'];
		}
		//return
		return $arr;
	}

	public final function readOnly($readOnly=true) {
		//mark as read only
		$this->__meta['readonly'] = (bool) $readOnly;
	}

	public final function errors($reset=false) {
		//cache errors
		$errors = $this->__meta['errors'];
		//reset now?
		if($reset && $errors) {
			$this->__meta['errors'] = [];
		}
		//return
		return $errors;
	}

	public final function isValid() {
		//already validating?
		if($this->__meta['validating']) {
			return empty($this->__meta['errors']);
		}
		//start validating
		$this->__meta['validating'] = true;
		try {
			return $this->__isValid();
		} finally {
			$this->__meta['validating'] = false;
		}
	}

	private function __isValid() {
		//reset errors
		$this->__meta['errors'] = [];
		$validator = null;
		//get validator if needed
		foreach($this->__meta['props'] as $meta) {
			if($meta['rules']) {
				//resolve directly so service re-entry is handled by Kernel::service()
				if(!$validator = $this->kernel->service('validator')) {
					throw new \Exception("Service validator not found");
				}
				break;
			}
		}
		//loop through props
		foreach($this->__meta['props'] as $key => $meta) {
			//get value
			$val = $this->__meta['props'][$key]['value'];
			//process custom rules
			if($validator) {
				$validator->isValid($this->__meta['props'][$key]['rules'], $val);
				//process validation errors
				foreach($validator->errors() as $error) {
					$this->addError($key, $error);
				}
			}
		}
		//validate hook
		$this->onValidate();
		//check relations
		foreach($this->__meta['relations'] as $prop => $meta) {
			//get relation
			$rel = $this->$prop;
			//an untouched lazy relation has nothing to validate, and asking would load it
			if($rel instanceof Proxy && !$rel->__resolved()) {
				continue;
			}
			//can validate?
			if($meta['onValidate'] && $rel) {
				//is relation valid?
				if(!$rel->isValid()) {
					//set errors
					foreach($rel->errors() as $k => $v) {
						$this->addError($k, $v);
					}
				}
			}
		}
		//return
		return empty($this->__meta['errors']);
	}

	public final function get(array $where=[]) {
		//is hydrated?
		if(!$this->id()) {
			//start hydrating
			$this->__meta['hydrating'] = true;
			//hydrate data
			try {
				$this->kernel->orm->hydrate($this, $where);
			} finally {
				//finish hydrating, also when the query throws: left set, later changes were not recorded
				$this->__meta['hydrating'] = false;
			}
		}
		//return
		return $this->id();
	}

	public final function set(array $data, array $opts=[]) {
		//set opts
		$opts = array_merge([
			'relFields' => [],
		], $opts);
		//setter hook
		if(!$data = $this->onSet($data)) {
			return $this;
		}
		//loop through data
		foreach($data as $k => $v) {
			//set property?
			if(isset($this->__meta['props'][$k])) {
				$this->$k = $v;
				unset($data[$k]);
			}
		}
		//stop here?
		if(empty($data)) {
			return $this;
		}
		//check relations
		foreach($this->__meta['relations'] as $prop => $meta) {
			//get relation
			$rel = $this->$prop;
			//can set?
			if($meta['onSet'] && $rel) {
				//set vars
				$tmp = [];
				$field = isset($opts['relFields'][$prop]) ? $opts['relFields'][$prop] : $prop;
				//a lazy relation stays unloaded unless there is data for it below
				//loop through data
				foreach($data as $k => $v) {
					//skip field?
					if(in_array($k, $meta['skipFields'])) {
						continue;
					}
					//field matched?
					if(preg_match("/(^" . $field . "$)|(\_" . $field . "$)/i", $k)) {
						unset($data[$k]);
						$tmp = is_array($v) ? $v : [];
						break;
					}
				}
				//is collection?
				if($rel instanceOf ModelCollection) {
					//first key
					$fk = array_key_first($tmp);
					//reset data?
					if(is_null($fk) || !is_array($tmp[$fk])) {
						$tmp = [];
					}
				}
				//set data?
				if(!empty($tmp)) {
					$rel->set($tmp, $opts);
				}
			}
		}
		//chain it
		return $this;
	}

	public final function save($delete = false) {
		//is valid?
		if(!$this->isValid()) {
			return false;
		}
		//read only?
		if($this->__meta['readonly']) {
			return ($this->id() && !$delete) ? $this->id() : false;
		}
		//set vars
		$method = $delete ? 'delete' : 'save';
		$persistMethod = $delete ? 'remove' : 'persist';
		$hook = 'on' . ($delete ? 'Delete' : 'Save');
		//data saved?
		if(!$id = $this->kernel->orm->$persistMethod($this)) {
			$this->addError('unknown', 'Unable to ' . $method . ' record. Please try again.');
			return false;
		}
		//currently processing?
		if(!$this->__meta['processing']) {
			//start saving
			$this->__meta['processing'] = true;
			try {
				//check relations
				foreach($this->__meta['relations'] as $prop => $meta) {
					//get relation
					$rel = $this->$prop;
					//A lazy relation nobody has touched has nothing to save. Calling save on it
					//loaded it first, and when its key was empty or pointed at a deleted row the
					//load produced a blank model, which was then inserted as a new row.
					if($rel instanceof Proxy && !$rel->__resolved()) {
						continue;
					}
					//can save?
					if($meta[$hook] && $rel) {
						//save relation?
						if(!$rel->$method()) {
							//set errors
							$relErrors = $rel->errors();
							foreach($relErrors as $k => $v) {
								$this->addError($k, $v);
							}
							//A collection reports a child it could not save or delete without
							//any error text of its own. Without one here the parent's result
							//was unchanged and the failure went unseen.
							if(!$relErrors && $rel instanceof ModelCollection) {
								$this->addError($prop, 'Unable to ' . $method . ' related records. Please try again.');
							}
						}
					}
				}
				//save hook
				$this->$hook();
			} finally {
				//finish saving, also when a hook throws: left set, the next save skipped relations and hooks
				$this->__meta['processing'] = false;
			}
		}
		//return
		return $this->__meta['errors'] ? false : ($delete ? true : $id);
	}

	public final function delete() {
		return $this->save(true);
	}

	protected final function addError($key, $val) {
		//multiple errors per kay?
		if($this->__meta['errorsArray']) {
			//create array?
			if(!isset($this->__meta['errors'][$key])) {
				$this->__meta['errors'][$key] = [];
			}
			//add to array
			foreach((array) $val as $v) {
				//is dupe?
				if($v && !in_array($v, $this->__meta['errors'][$key])) {
					$this->__meta['errors'][$key][] = $v;
				}
			}
		} else {
			//update value?
			if(!empty($val)) {
				$this->__meta['errors'][$key] = $val;
			}
		}
	}

	/* HOOK METHODS */

	protected function onConstruct(array $opts) {
		return;
	}

	protected function onSet(array $data) {
		return $data;
	}

	protected function onTypecast($key, $val) {
		//set vars
		$type = $this->__meta['props'][$key]['type'];
		$orgVal = $this->__meta['props'][$key]['value'];
		//scalar mis-match?
		if(!is_null($orgVal) && !is_null($val)) {
			if(is_scalar($orgVal) !== is_scalar($val)) {
				return $orgVal;
			}
		}
		//cast by type
		if($type === 'string') {
			//a string is kept as given ('0' is a value); other empty values still become ''
			$val = is_string($val) ? trim($val) : trim($val ?: '');
		} else if($type === 'integer') {
			$val = $val ?: 0;
		} else if($type === 'double') {
			$val = $val ?: 0;
		} else if($type === 'array') {
			$val = $val ?: [];
		} else {
			$val = $val ?: NULL;
		}
		//return
		return $val;
	}

	protected function onFilter($key, $val) {
		return $val;
	}

	protected function onChange($key, $val, $isHydrating) {
		return;
	}

	protected function onValidate() {
		return;
	}

	protected function onSave() {
		return;
	}

	protected function onDelete() {
		return;
	}

	/* Static helpers */

	public final static function __meta($opts=[]) {
		//opts to array?
		if($opts && is_string($opts)) {
			$opts = [ 'key' => $opts ];
		}
		//default opts
		$opts = array_merge([
			'object' => null,
			'key' => null,
			'val' => '%%null%%',
		], $opts);
		//get class
		$class = static::class;
		//generate meta template?
		if(!isset(self::$__metaTpl[$class])) {
			//meta data
			$meta = [
				'id' => 'id',
				'table' => '',
				'ignore' => [],
				'props' => [],
				'relations' => [],
				'errors' => [],
				'errorsArray' => false,
				'readonly' => false,
				'hydrating' => false,
				'processing' => false,
				'validating' => false,
				'isNew' => true,
			];
			//default rel
			$defRel = [
				'model' => null,
				'where' => [],
				'type' => 'hasOne',
				'through' => null,
				'localKey' => null,
				'foreignKey' => null,
				'onSet' => true,
				'onValidate' => true,
				'onSave' => true,
				'onDelete' => false,
				'skipFields' => [],
				'if' => [],
			];
			//parse meta
			$parse = Meta::parse($class, [
				'props' => true,
			]);
			//loop through annotations
			foreach($parse['annotations'] as $param => $args) {
				//set property meta?
				if(isset($meta[$param])) {
					//cast type?
					if(is_string($meta[$param])) {
						$args = implode(',', $args);
					} else if(is_bool($meta[$param])) {
						$args = (!$args || $args[0] !== 'false');
					}
					//set param?
					if(!empty($args)) {
						$meta[$param] = $args;
					}
				}
			}
			//loop through properties
			foreach($parse['properties'] as $name => $prop) {
				//skip property?
				if($prop['static'] || $prop['scope'] !== 'public') {
					continue;
				}
				//add to meta data
				$meta['props'][$name] = [
					'type' => $prop['type'],
					'value' => $prop['value'],
					'null' => (strtolower($prop['type']) === 'null'),
					'filters' => [],
					'rules' => [],
				];
				//loop through property annotations
				foreach($prop['annotations'] as $param => $args) {
					//is relation?
					if($param === 'relation') {
						$defRel['model'] = $param;
						$meta['relations'][$name] = array_merge($defRel, $args);
						unset($meta['props'][$name]);
						break;
					}
					//set property meta?
					if(isset($meta['props'][$name][$param])) {
						$meta['props'][$name][$param] = $args;
					}
				}
			}
			//set template
			self::$__metaTpl[$class] = $meta;
		}
		//update object value?
		if($opts['object'] && $opts['key'] && $opts['val'] !== '%%null%%') {
			$opts['object']->__meta[$opts['key']] = $opts['val'];
		}
		//get meta data
		$meta = $opts['object'] ? $opts['object']->__meta : self::$__metaTpl[$class];
		//return
		return $opts['key'] ? (isset($meta[$opts['key']]) ? $meta[$opts['key']] : null) : $meta;
	}

}