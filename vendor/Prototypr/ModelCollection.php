<?php

namespace Prototypr;

class ModelCollection extends \ArrayObject {

	protected $orm;
	protected $name = '';
	protected $conditions = [];
	protected $ownerKeys = [];
	protected $loaded = false;
	protected $loadOpts = [];
	protected $loader = null;
	protected $sync = null;
	protected $unlink = null;
	
	use ConstructTrait;

	protected function onConstruct(array $opts) {
		//name set?
		if(!$this->name) {
			throw new \Exception("Collection name required");
		}
		//orm set?
		if(!$this->orm) {
			throw new \Exception("ORM object not set");
		}
		//get data
		$data = isset($opts['models']) ? $opts['models'] : [];
		//call parent
		parent::__construct($data);
		//mark as loaded?
		if(!empty($data)) {
			$this->loaded = true;
		}
	}

	public function name() {
		return $this->name;
	}

	public function isLoaded() {
		return $this->loaded;
	}

	public function toArray() {
		//lazy load
		$this->lazyLoad();
		//return
		return (array) $this;
	}

	public function errors($flatten=true) {
		//set vars
		$errors = [];
		//check for errors?
		if($this->loaded) {
			//loop through array
			foreach($this as $key => $model) {
				//loop through errors
				foreach($model->errors() as $k => $v) {
					//flatten errors?
					if($flatten) {
						//add error
						$errors[$k] = $v;
					} else {
						//create array?
						if(!isset($errors[$key])) {
							$errors[$key] = [];
						}
						//add error
						$errors[$key][$k] = $v;
					}
				}
			}
		}
		//return
		return $errors;
	}

	public function isValid() {
		//set vars
		$isValid = true;
		//check for errors?
		if($this->loaded) {
			//loop through array
			foreach($this as $model) {
				//is valid?
				if(!$model->isValid()) {
					$isValid = false;
				}
			}
		}
		//return
		return $isValid;
	}

	public function get($key) {
		//lazy load
		$this->lazyLoad();
		//does model exist?
		if(!isset($this[$key])) {
			throw new \Exception("Model not found: $key");
		}
		//return
		return $this[$key];
	}

	public function set(array $models, array $opts=[]) {
		//set opts
		$opts = array_merge([
			'overwrite' => true,
		], $opts);
		//lazy load
		$this->lazyLoad();
		//delete existing?
		if($opts['overwrite']) {
			$this->delete();
		}
		//loop through array
		foreach($models as $model) {
			$this[] = $this->createModel($model);
		}
		//return
		return $this;
	}

	public function add($model) {
		//lazy load
		$this->lazyLoad();
		//add to array
		$this[] = $this->createModel($model);
		//return
		return true;
	}

	public function remove($model) {
		return $this->delete($model);
	}

	public function inject($prop, $val=null) {
		//convert to array?
		if(!is_array($prop)) {
			$prop = [ $prop => $val ];
		}
		//update relation conditions
		$this->conditions = array_merge($this->conditions, $prop);
		//lazy load
		$this->lazyLoad();
		//loop through models
		foreach($this as $model) {
			//loop through props
			foreach($prop as $k => $v) {
				$model->$k = $v;
			}
		}
		//return
		return true;
	}

	public function save() {
		//set vars
		$res = true;
		//should save?
		if($this->loaded) {
			//loop through models
			foreach($this as $model) {
				//Any child that was asked to persist must report failure to the
				//collection. Silently accepting a failed new child lets the parent
				//report success even though a required relation was never written.
				if($this->orm->save($model) === false) {
					$res = false;
				}
			}
			//sync relation membership?
			if($res && $this->sync && call_user_func($this->sync, $this->getArrayCopy()) === false) {
				$res = false;
			}
		}
		//return
		return $res;
	}

	public function delete($model=null) {
		//relation collection with unlink semantics?
		if($this->unlink) {
			//unlink everything without loading the targets first
			if(!$model) {
				if(call_user_func($this->unlink, null) === false) {
					return false;
				}
				$this->exchangeArray([]);
				$this->loaded = true;
				return true;
			}
			//load so object identity can be matched as normal
			$this->lazyLoad();
			foreach($this->getArrayCopy() as $key => $val) {
				if($model === $val) {
					if(call_user_func($this->unlink, $val) === false) {
						return false;
					}
					unset($this[$key]);
					break;
				}
			}
			return true;
		}
		//set vars
		$res = true;
		//lazy load
		$this->lazyLoad();
		//loop through a copy: removing entries from the collection while walking
		//it skipped every other model
		foreach($this->getArrayCopy() as $key => $val) {
			//match found?
			if(!$model || $model === $val) {
				//A model leaves the collection only once it is known to be deleted.
				//One that could not be deleted stays, so the collection still
				//matches the database and the delete can be tried again.
				if($val->delete()) {
					unset($this[$key]);
				} else {
					$res = false;
				}
			}
		}
		//return
		return $res;
	}

	public function offsetIsset($key) {
		//lazy load
		$this->lazyLoad();
		//call parent
		return parent::offsetIsset($key);
	}

	#[\ReturnTypeWillChange]
	public function offsetGet($key) {
		//lazy load
		$this->lazyLoad();
		//call parent
		return parent::offsetGet($key);
	}

	#[\ReturnTypeWillChange]
	public function offsetSet($key, $val) {
		//lazy load
		$this->lazyLoad();
		//create model
		$val = $this->createModel($val);
		//call parent
		return parent::offsetSet($key, $val);
	}

	#[\ReturnTypeWillChange]
	public function offsetUnset($key) {
		//lazy load
		$this->lazyLoad();
		//call parent
		return parent::offsetUnset($key);
	}

	#[\ReturnTypeWillChange]
	public function getIterator() {
		//lazy load
		$this->lazyLoad();
		//call parent
		return parent::getIterator();
	}

	#[\ReturnTypeWillChange]
	public function count() {
		//lazy load
		$this->lazyLoad();
		//call parent
		return parent::count();
	}

	protected function lazyLoad() {
		//stop here?
		if($this->loaded) {
			return;
		}
		//custom relation loader?
		if($this->loader) {
			$models = (array) call_user_func($this->loader);
		} else {
			//nothing to load?
			if(!$this->conditions) {
				return;
			}
			//A relation whose owner has no identity yet has no rows: do not ask
			//the database for children of "owner 0". Not marked as loaded, so the
			//collection loads normally once the owner is saved or hydrated and
			//its identity is injected. A zero in any other condition still queries.
			if($this->ownerUnidentified()) {
				return;
			}
			//get collection as array
			$models = $this->orm->loadCollection($this->name, $this->conditions, array_merge(
				$this->loadOpts,
				[ 'wrap' => false ]
			));
		}
		//createModel/offsetSet must see the collection as loaded while materialising
		$this->loaded = true;
		try {
			foreach($models as $model) {
				$this[] = $this->createModel($model);
			}
		} catch(\Throwable $e) {
			$this->exchangeArray([]);
			$this->loaded = false;
			throw $e;
		}
	}

	protected function ownerUnidentified() {
		foreach($this->ownerKeys as $key) {
			$val = $this->conditions[$key] ?? null;
			if($val === null || $val === '' || $val === false || $val === 0 || $val === '0') {
				return true;
			}
		}
		return false;
	}

	protected function createModel($model) {
		//has loaded?
		if(!$this->loaded) {
			//lazy load
			$this->lazyLoad();
			//mark as loaded
			$this->loaded = true;
		}
		//create model?
		if(is_array($model)) {
			$model = $this->orm->create($this->name, $model);
		}
		//valid model?
		if(!is_object($model)) {
			throw new \Exception("Unable to create model");
		}
		//add conditions
		foreach($this->conditions as $k => $v) {
			$model->$k = $v;
		}
		//return
		return $model;
	}

}