<?php

namespace Prototypr;

class Orm {

	use ConstructTrait;

	protected $modelCache = [];
	protected $changeCache = null;

	protected $tableName = '{namespace}_{name}';
	protected $modelClass = [ '{namespace}\Model\{name}' ];

	protected $namespace = 'App';

	protected function onConstruct(array $opts) {
		//use custom namesapce?
		if($ns = $this->kernel->config('namespace')) {
			$this->namespace = $ns;
		}
	}

	protected function changes() {
		//create map?
		if(!$this->changeCache instanceof \WeakMap) {
			$this->changeCache = new \WeakMap;
		}
		//return
		return $this->changeCache;
	}

	public function create($name, array $opts=[]) {
		//set vars
		$class = $this->formatClass($name);
		$meta = $this->classMeta($class);
		//check ID cache?
		if(isset($opts[$meta['id']]) && $opts[$meta['id']]) {
			//get cache key
			$idCacheKey = $this->formatKey($class, [ $meta['id'] => $opts[$meta['id']] ]);
			//cache hit?
			if(isset($this->modelCache[$idCacheKey])) {
				return $this->modelCache[$idCacheKey];
			}
		}
		//pass kernel
		$opts['kernel'] = $this->kernel;
		//create model
		$model = new $class($opts);
		//sync relations
		foreach($meta['relations'] as $k => $v) {
			$model->$k = $this->syncRelation($model, $k, $v);
		}
		//update model cache?
		if($idVal = $model->{$meta['id']}) {
			$idCacheKey = $this->formatKey($class, [ $meta['id'] => $idVal ]);
			$this->modelCache[$idCacheKey] = $model;
		}
		//return
		return $model;
	}

	public function load($name, $conditions, array $opts=[]) {
		if(!empty($opts['lock'])) {
			$opts['refresh'] = true;
			$opts['create'] = false;
		}
		//set vars
		$data = [];
		$idCacheKey = null;
		$conCacheKey = null;
		$class = $this->formatClass($name);
		$meta = $this->classMeta($class);
		//convert to array?
		if(!is_array($conditions)) {
			$conditions = $conditions ? [ $meta['id'] => $conditions ] : [];
		}
		//check if all conditions empty?
		if(!array_filter($conditions, function($item) { return !empty($item); })) {
			$conditions = [];
		}
		//has conditions?
		if(!empty($conditions)) {
			//generate con cache key
			$conCacheKey = $this->formatKey($class, $conditions);
			//generate ID cache key?
			if(isset($conditions[$meta['id']]) && $conditions[$meta['id']]) {
				$idCacheKey = $this->formatKey($class, [ $meta['id'] => $conditions[$meta['id']] ]);
			}
			//check cache keys
			if(empty($opts['refresh'])) {
				foreach([ $idCacheKey, $conCacheKey ] as $key) {
					//cache hit found?
					if(!$key || !isset($this->modelCache[$key])) {
						continue;
					}
					//A model built by an earlier miss on these conditions is cached under
					//them so that load() keeps returning the same unsaved object. It is
					//not a database row, so it does not answer a lookup that asked for
					//no model to be created (find()). Fall through to the query.
					if(isset($opts['create']) && $opts['create'] === false && !$this->modelCache[$key]->{$meta['id']}) {
						continue;
					}
					//A cached model is only a complete answer when the relations requested
					//for this load are already resolved.
					if(!$this->eagerRelationsLoaded($this->modelCache[$key], $meta, $opts)) {
						continue;
					}
					//A model cached under its ID answers a lookup by ID alone. When the
					//caller gave other conditions as well, they are part of the question:
					//the cached model is only the answer if it meets them. It used to be
					//returned regardless, so load([ id, organisation_id ]) handed back a
					//row belonging to another organisation once that row had been loaded
					//by ID. A mismatch falls through to the query, which applies them all.
					if($key === $idCacheKey && count($conditions) > 1 && !$this->meetsConditions($this->modelCache[$key], $conditions)) {
						continue;
					}
					return $this->modelCache[$key];
				}
			}
			//query data?
			list($sql, $params) = $this->modelQuery($name, $conditions, 1, $opts);
			$models = $this->query($sql, $params, $opts);
			if($models->count()) {
				$model = $models->get(0);
				if($conCacheKey) {
					$this->modelCache[$conCacheKey] = $model;
				}
				return $model;
			}
			//A refresh by identity is authoritative: if the row disappeared, stop
			//returning the stale instance from the identity map. For a non-ID
			//condition only the condition alias is known to be stale.
			if(!empty($opts['refresh'])) {
				$identityOnly = count($conditions) === 1
					&& isset($conditions[$meta['id']])
					&& $conditions[$meta['id']];
				if($identityOnly && $idCacheKey && isset($this->modelCache[$idCacheKey])) {
					$this->forgetCachedModel($this->modelCache[$idCacheKey]);
				} else if($conCacheKey) {
					unset($this->modelCache[$conCacheKey]);
				}
			}
			//pass conditions
			$data = $conditions;
			//remove id field?
			if(isset($data[$meta['id']])) {
				unset($data[$meta['id']]);
			}
		}
		//create missing model?
		if(isset($opts['create']) && $opts['create'] === false) {
			return null;
		}
		//create model
		$model = $this->create($name, $data);
		//update isNew meta?
		if($idVal = $model->{$meta['id']}) {
			$this->classMeta($class, [ 'object' => $model, 'key' => 'isNew', 'val' => false ]);
		}
		//update con cache?
		if($conditions && $conCacheKey) {
			$this->modelCache[$conCacheKey] = $model;
		}
		//return
		return $model;
	}

	public function find($name, $conditions, array $opts=[]) {
		$opts['create'] = false;
		return $this->load($name, $conditions, $opts);
	}

	//Does a loaded model hold these values? Scalars are compared as strings, as
	//a database row would be; anything else must be identical.
	protected function meetsConditions($model, array $conditions) {
		foreach($conditions as $key => $val) {
			if(!property_exists($model, $key)) {
				return false;
			}
			$have = $model->$key;
			if((is_scalar($have) || $have === null) && (is_scalar($val) || $val === null)) {
				if((string) $have !== (string) $val) {
					return false;
				}
			} else if($have !== $val) {
				return false;
			}
		}
		return true;
	}

	public function loadCollection($name, array $conditions=[], array $opts=[]) {
		if(!empty($opts['lock'])) {
			$opts['refresh'] = true;
		}
		$opts = array_merge([
			'wrap' => true,
		], $opts);
		//wrap?
		if($opts['wrap']) {
			return new ModelCollection([
				'name' => $name,
				'conditions' => $conditions,
				'loadOpts' => $opts,
				'orm' => $this,
			]);
		}
		//legacy behaviour: an empty condition set does not load every row
		if(!$conditions) {
			return [];
		}
		//query models
		list($sql, $params) = $this->modelQuery($name, $conditions, null, $opts);
		return $this->query($sql, $params, $opts)->getArrayCopy();
	}

	public function hydrate($model, array $conditions, array $opts=[]) {
		if(!empty($opts['lock'])) {
			$opts['refresh'] = true;
		}
		//set vars
		$class = get_class($model);
		$meta = $this->classMeta($class, [ 'object' => $model ]);
		//query data?
		$found = null;
		if($conditions) {
			list($sql, $params) = $this->modelQuery($class, $conditions, 1, $opts);
			$models = $this->query($sql, $params, $opts);
			$found = $models->count() ? $models->get(0) : null;
		}
		if($found) {
			$data = $found->toArray();
		} else {
			//pass conditions
			$data = $conditions;
			//remove id field?
			if(isset($data[$meta['id']])) {
				unset($data[$meta['id']]);
			}
		}
		//set object props
		foreach($data as $key => $val) {
			//skip a column the model does not declare (database ahead of the model file):
			//Model::__set() throws on it, which took the whole page down
			if($model instanceof Model && !isset($model->$key)) {
				continue;
			}
			$model->$key = $val;
		}
		//has ID?
		if($idVal = $model->{$meta['id']}) {
			//update model cache
			$idCacheKey = $this->formatKey($class, [ $meta['id'] => $idVal ]);
			$this->modelCache[$idCacheKey] = $model;
			//update isNew meta
			$this->classMeta($class, [ 'object' => $model, 'key' => 'isNew', 'val' => false ]);
		}
		//update con cache?
		if(!empty($conditions)) {
			$conCacheKey = $this->formatKey($class, $conditions);
			$this->modelCache[$conCacheKey] = $model;
		}
		//sync relations
		$with = $this->withRelations($meta, $opts);
		foreach($meta['relations'] as $k => $v) {
			$model->$k = ($found && isset($with[$k]))
				? $found->$k
				: $this->syncRelation($model, $k, $v);
		}
		//return
		return $model;
	}

	public function save($model) {
		return $model instanceof Model ? $model->save() : $this->persist($model);
	}

	public function persist($model) {
		//set vars
		$data = [];
		$dataOld = [];
		$result = null;
		$class = get_class($model);
		$table = $this->dbTable($class);
		$meta = $this->classMeta($class, [ 'object' => $model ]);
		//valid model?
		if(!property_exists($model, $meta['id'])) {
			throw new \Exception("Model cannot be saved without an ID field: " . $meta['id']);
		}
		//cache keys
		$idVal = $model->{$meta['id']};
		$changes = $this->changes();
		$modelCacheKey = $this->formatKey($class, [ $meta['id'] => $idVal ]);
		$allEmpty = empty($idVal);
		//get public data
		if($model instanceOf Model && $idVal) {
			//use change cache?
			if(isset($changes[$model])) {
				//loop through changes
				foreach($changes[$model] as $k => $v) {
					$data[$k] = $v['to'];
					$dataOld[$k] = $v['from'];
				}
			}
		} else if(method_exists($model, 'toArray')) {
			//data as array
			$data = $model->toArray();
		} else {
			//use reflection
			$ref = new \ReflectionObject($model);
			//loop through props
			foreach($ref->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
				//get name
				$name = $prop->getName();
				//add to array?
				if(!$prop->isStatic() && $prop->isInitialized($model)) {
					$data[$name] = $prop->getValue($model);
				}
			}
		}
		//ignore ID?
		if($meta['id'] && !$idVal) {
			$meta['ignore'][] = $meta['id'];
		}
		//filter data
		foreach($data as $k => $v) {
			//remove key?
			if(in_array($k, $meta['ignore']) || is_object($v)) {
				//remove key
				unset($data[$k]);
				//remove old key?
				if(array_key_exists($k, $dataOld)) {
					unset($dataOld[$k]);
				}
				//next
				continue;
			}
			//update key?
			if(empty($v) && isset($meta['props'][$k]) && $meta['props'][$k]['null']) {
				$data[$k] = NULL;
			} else if(is_bool($v)) {
				$data[$k] = $v ? 1 : 0;
			} else if(is_array($v)) {
				$data[$k] = json_encode($v);
			}
			//update old key?
			if(array_key_exists($k, $dataOld)) {
				if(empty($dataOld[$k]) && isset($meta['props'][$k]) && $meta['props'][$k]['null']) {
					$dataOld[$k] = NULL;
				} else if(is_bool($dataOld[$k])) {
					$dataOld[$k] = $dataOld[$k] ? 1 : 0;
				} else if(is_array($dataOld[$k])) {
					$dataOld[$k] = json_encode($dataOld[$k]);
				}
				//does old equal new?
				if($dataOld[$k] === $data[$k]) {
					unset($data[$k], $dataOld[$k]);
					continue;
				}
			}
			//is non-empty value?
			if(!empty($data[$k])) {
				$allEmpty = false;
			}
		}
		//wipe data?
		if($allEmpty) {
			$data = [];
		}
		//call save event?
		if(!empty($data)) {
			$data = $this->kernel->event('orm.save', $data, $dataOld, $model);
			if($data === false) {
				return false;
			}
		}
		//anything to save?
		if(!empty($data)) {
			$rollbackState = $this->kernel->db->transactionActive()
				? $this->rollbackState($model, $meta)
				: null;
			//insert or update?
			if($meta['isNew'] === true || ($meta['isNew'] === null && !$idVal)) {
				//insert query
				$result = $this->kernel->db->insert($table, $data);
				//cache insert ID?
				if($result !== false) {
					$this->registerRollbackState($model, $meta, $rollbackState);
					//update ID
					$model->{$meta['id']} = $idVal = $this->kernel->db->insert_id;
					//the cache key was built before the row had an ID; a new record was
					//cached under the "ID 0" key, where the next new record replaced it
					//and a load by its real ID missed it and built a second object
					$modelCacheKey = $this->formatKey($class, [ $meta['id'] => $idVal ]);
					//update isNew meta
					$this->classMeta($class, [
						'object' => $model,
						'key' => 'isNew',
						'val' => false,
					]);
				}
			} else {
				//update query
				$result = $this->kernel->db->update($table, $data, [ $meta['id'] => $idVal ]);
				if($result !== false) {
					$this->registerRollbackState($model, $meta, $rollbackState);
				}
			}
			//update caches?
			if($result !== false) {
				//condition aliases may have been created while this Model was dirty
				$this->invalidateModelAliases($model);
				//update load cache
				$this->modelCache[$modelCacheKey] = $model;
				//reset change cache
				unset($changes[$model]);
				//sync relations
				foreach($meta['relations'] as $k => $v) {
					$model->$k = $this->syncRelation($model, $k, $v);
				}
				//call saved event
				$this->kernel->event('orm.saved', $data, $dataOld, $model);
			}
		}
		//return
		return ($result !== false && $idVal) ? $idVal : false;
	}

	public function delete($model) {
		return $model instanceof Model ? $model->delete() : $this->remove($model);
	}

	public function remove($model) {
		//set vars
		$result = true;
		$class = get_class($model);
		$table = $this->dbTable($class);
		$meta = $this->classMeta($class, [ 'object' => $model ]);
		//valid model?
		if(!property_exists($model, $meta['id'])) {
			throw new \Exception("Model cannot be deleted without an ID field: " . $meta['id']);
		}
		//anything to delete?
		if($idVal = $model->{$meta['id']}) {
			//delete event
			$tmp = $this->kernel->event('orm.delete', $model);
			if($tmp === false) {
				return false;
			}
			//delete query
			$rollbackState = $this->kernel->db->transactionActive()
				? $this->rollbackState($model, $meta)
				: null;
			$result = $this->kernel->db->delete($table, [ $meta['id'] => $idVal ]);
			//A failed delete changes nothing here: the row is still there, so the
			//model keeps its ID and its place in the cache and the delete can be
			//tried again on the same object. It used to be reset regardless, and
			//the next save of that object inserted a second copy of the row.
			if($result === false) {
				return false;
			}
			$this->registerRollbackState($model, $meta, $rollbackState);
			//unset value
			$model->{$meta['id']} = null;
			//reset isNew meta
			$this->classMeta($class, [ 'object' => $model, 'key' => 'isNew', 'val' => true ]);
			//delete change cache
			unset($this->changes()[$model]);
			//delete model cache: every key that points at this model, not only the ID key.
			//load() and hydrate() also cache by the conditions used, and an entry left behind
			//handed the deleted object to the next load by those conditions, to be re-inserted on save.
			foreach($this->modelCache as $cacheKey => $cached) {
				if($cached === $model) {
					unset($this->modelCache[$cacheKey]);
				}
			}
		}
		//return
		return ($result !== false);
	}

	protected function rollbackState($model, array $meta) {
		$cacheKeys = [];
		foreach($this->modelCache as $cacheKey => $cached) {
			if($cached === $model) {
				$cacheKeys[] = $cacheKey;
			}
		}

		$changes = $this->changes();
		return [
			'id' => $model->{$meta['id']},
			'isNew' => $meta['isNew'],
			'cacheKeys' => $cacheKeys,
			'changes' => isset($changes[$model]) ? $changes[$model] : [],
		];
	}

	protected function registerRollbackState($model, array $meta, $state) {
		if($state === null) {
			return;
		}

		$this->kernel->db->afterTransaction('rollback', function() use($model, $meta, $state) {
			$this->restoreRollbackState($model, $meta, $state);
		});
	}

	protected function restoreRollbackState($model, array $meta, array $state) {
		$currentId = $model->{$meta['id']};
		$this->forgetCachedModel($model);
		$this->setHydratedModelValue($model, $meta['id'], $state['id']);
		$this->classMeta(get_class($model), [
			'object' => $model,
			'key' => 'isNew',
			'val' => $state['isNew'],
		]);

		foreach($state['cacheKeys'] as $cacheKey) {
			$this->modelCache[$cacheKey] = $model;
		}

		$this->restoreRollbackChanges($model, $state['changes']);

		//An inserted parent may have propagated its generated identity into
		//relations before the outer transaction failed. Restore those relation
		//conditions after returning the parent to its pre-insert identity.
		if(!$state['id'] && $currentId && !empty($meta['relations'])) {
			foreach($meta['relations'] as $prop => $relation) {
				$model->$prop = $this->syncRelation($model, $prop, $relation);
			}
		}
	}

	protected function restoreRollbackChanges($model, array $before) {
		if(!$model instanceof Model) {
			return;
		}

		$changes = $this->changes();
		$current = isset($changes[$model]) ? $changes[$model] : [];
		foreach($before as $key => $change) {
			if(!property_exists($model, $key)) {
				continue;
			}
			$to = $model->$key;
			if($this->sameModelValue($change['from'], $to)) {
				unset($current[$key]);
			} else {
				$current[$key] = [
					'from' => $change['from'],
					'to' => $to,
				];
			}
		}

		if($current) {
			$changes[$model] = $current;
		} else if(isset($changes[$model])) {
			unset($changes[$model]);
		}
	}

	protected function setHydratedModelValue($model, $key, $value) {
		if(!$model instanceof Model) {
			$model->$key = $value;
			return;
		}

		$class = get_class($model);
		$hydrating = $this->classMeta($class, [ 'object' => $model, 'key' => 'hydrating' ]);
		$this->classMeta($class, [ 'object' => $model, 'key' => 'hydrating', 'val' => true ]);
		try {
			$model->$key = $value;
		} finally {
			$this->classMeta($class, [ 'object' => $model, 'key' => 'hydrating', 'val' => $hydrating ]);
		}
	}

	protected function sameModelValue($a, $b) {
		if((is_scalar($a) || is_null($a)) && (is_scalar($b) || is_null($b))) {
			if(is_null($a) || is_null($b)) {
				return is_null($a) && is_null($b);
			}
			if(is_bool($a)) $a = (int) $a;
			if(is_bool($b)) $b = (int) $b;
			return (string) $a === (string) $b;
		}
		return $a === $b;
	}

	public function onChange($model, $key, $fromVal, $toVal) {
		//get changes for this model (read, modify, write back: no nested writes into the map)
		$changes = $this->changes();
		$modelChanges = isset($changes[$model]) ? $changes[$model] : [];
		//first change to this key?
		if(!isset($modelChanges[$key])) {
			//set from and to value
			$modelChanges[$key] = [
				'from' => $fromVal,
				'to' => $toVal,
			];
		}
		//update to value
		$modelChanges[$key]['to'] = $toVal;
		//store
		$changes[$model] = $modelChanges;
		//condition cache keys describe values that have now changed
		$this->invalidateModelAliases($model);
	}

	protected function invalidateModelAliases($model) {
		$class = get_class($model);
		$meta = $this->classMeta($class, [ 'object' => $model ]);
		$idVal = $model->{$meta['id']};
		$idKey = $idVal ? $this->formatKey($class, [ $meta['id'] => $idVal ]) : null;
		foreach($this->modelCache as $cacheKey => $cached) {
			if($cached === $model && $cacheKey !== $idKey) {
				unset($this->modelCache[$cacheKey]);
			}
		}
	}

	protected function forgetCachedModel($model) {
		foreach($this->modelCache as $cacheKey => $cached) {
			if($cached === $model) {
				unset($this->modelCache[$cacheKey]);
			}
		}
	}

	public function clearCache() {
		//clear vars
		$this->modelCache = [];
		$this->changeCache = null;
		//return
		return true;
	}

	public function dbTable($name) {
		//explicit mapped model?
		$mappedName = $this->mappedModelName($name);
		//is table?
		if(strpos($name, '_') !== false && !$mappedName) {
			$table = $name;
			$namespace = $this->namespace;
		} else {
			$class = $this->formatClass($name);
			$meta = $this->classMeta($class);
			$table = $meta['table'] ?: $this->tableName;
			$namespace = strtolower(explode('\\', $class)[0]);
			$name = $mappedName ?: strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
		}
		//update placeholders
		$table = str_replace([ '{namespace}', '{name}' ], [ $namespace, $name ], $table);
		//allow ORM-specific table changes, then let Db resolve database placeholders
		$table = $this->kernel->event('orm.table', $table, $name);
		return $this->kernel->db->table($table);
	}

	//Run SQL that selects complete model rows. The root FROM alias names the
	//Model, and selected relation wildcards must match declared relation props:
	//SELECT opportunity.*, stage.* FROM ... AS opportunity JOIN ... AS stage ...
	public function query($sql, array $params=[], array $opts=[]) {
		//A locking read must observe the database, not an identity-map snapshot.
		//This also covers custom ORM queries that add FOR UPDATE themselves.
		if(preg_match('/\bFOR\s+UPDATE\b/i', (string) $sql)) {
			if(!$this->kernel->db->transactionActive()) {
				throw new \RuntimeException('ORM FOR UPDATE queries require an active transaction');
			}
			$opts['refresh'] = true;
		}
		$map = $this->queryMap($sql);
		$query = $params ? $this->kernel->db->prepare($map['sql'], $params) : $map['sql'];
		$rows = (array) $this->kernel->db->get_results($query);
		$models = [];
		$state = [
			'relations' => [],
			'refreshed' => [],
		];

		foreach($rows as $row) {
			$model = $this->hydrateQueryRow((array) $row, $map, $state, $opts);
			$models[(string) $model->id()] = $model;
		}

		return new ModelCollection([
			'name' => $map['class'],
			'models' => array_values($models),
			'loaded' => true,
			'orm' => $this,
			'kernel' => $this->kernel,
		]);
	}

	//Build the simple equality queries used by the existing ORM APIs.
	//Runtime `with` relations become LEFT JOINs and relation.* projections;
	//query() remains the single graph hydrator.
	protected function modelQuery($name, array $conditions, $limit=null, array $opts=[]) {
		$class = $this->formatClass($name);
		$meta = $this->classMeta($class);
		$table = $this->dbTable($class);
		$alias = $this->modelAlias($class);
		$select = [ $alias . '.*' ];
		$joins = [];
		$joinParams = [];
		$hasEagerMany = false;
		$where = [];
		$whereParams = [];

		foreach($this->withRelations($meta, $opts) as $prop => $relation) {
			list($relationJoins, $relationParams) = $this->relationJoins(
				$class,
				$alias,
				$prop,
				$relation
			);
			$select[] = $prop . '.*';
			$joins = array_merge($joins, $relationJoins);
			$joinParams = array_merge($joinParams, $relationParams);
			if($this->isManyRelation($relation)) {
				$hasEagerMany = true;
			}
		}

		foreach($conditions as $field => $value) {
			$where[] = $alias . '.' . $field . ' = %s';
			$whereParams[] = (string) $value;
		}

		//A row LIMIT on a joined collection would truncate its children. Limit the
		//root inside a derived join instead, preserving both the old single-root
		//load semantics and the complete eager collection in one SQL statement.
		if($limit !== null && $hasEagerMany) {
			$limitAlias = $alias . '__limit';
			$limitWhere = [];
			foreach($conditions as $field => $value) {
				$limitWhere[] = $limitAlias . '.' . $field . ' = %s';
			}
			$joins[] = 'JOIN (SELECT ' . $meta['id'] . ' FROM ' . $table
				. ' AS ' . $limitAlias
				. ' WHERE ' . ($limitWhere ? implode(' AND ', $limitWhere) : '1=1')
				. ' LIMIT ' . max(0, (int) $limit) . ') AS ' . $limitAlias
				. ' ON ' . $limitAlias . '.' . $meta['id']
				. ' = ' . $alias . '.' . $meta['id'];
			$where = [];
		}

		$sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . $table . ' AS ' . $alias
			. ($joins ? ' ' . implode(' ', $joins) : '')
			. ' WHERE ' . ($where ? implode(' AND ', $where) : '1=1');
		if($limit !== null && !$hasEagerMany) {
			$sql .= ' LIMIT ' . max(0, (int) $limit);
		}
		if(!empty($opts['lock'])) {
			$sql .= ' FOR UPDATE';
		}
		return [ $sql, array_merge($joinParams, $whereParams) ];
	}

	protected function modelAlias($name) {
		$class = $this->formatClass($name);
		if($mappedName = $this->mappedModelName($class)) {
			return $mappedName . '_';
		}
		$parts = explode('\\', $class);
		$name = end($parts);
		return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $name)) . '_';
	}

	protected function relationJoins($class, $alias, $prop, array $relation) {
		$relationClass = $this->formatClass($relation['model']);
		if(!class_exists($relationClass) || !is_a($relationClass, Model::class, true)) {
			throw new \InvalidArgumentException(
				'ORM relation does not resolve to a Model: ' . $prop
			);
		}

		$relationTable = $this->dbTable($relationClass);
		$ifSql = [];
		$ifParams = [];
		foreach($relation['if'] as $field => $value) {
			$ifSql[] = $alias . '.' . $field . ' = %s';
			$ifParams[] = (string) $value;
		}

		if($this->isManyManyRelation($relation)) {
			$config = $this->manyManyConfig($class, $relation);
			$linkAlias = $prop . '__link';
			$linkOn = [
				$linkAlias . '.' . $config['localKey']
					. ' = ' . $alias . '.' . $config['ownerId'],
			];
			$linkOn = array_merge($linkOn, $ifSql);
			return [[
				'LEFT JOIN ' . $config['through'] . ' AS ' . $linkAlias
					. ' ON ' . implode(' AND ', $linkOn),
				'LEFT JOIN ' . $relationTable . ' AS ' . $prop
					. ' ON ' . $prop . '.' . $config['targetId']
					. ' = ' . $linkAlias . '.' . $config['foreignKey'],
			], $ifParams];
		}

		$on = [];
		$params = [];
		foreach($relation['where'] as $field => $value) {
			if(is_string($value) && $value !== '' && $value[0] === ':') {
				$on[] = $prop . '.' . $field . ' = ' . $alias . '.' . substr($value, 1);
			} else {
				$on[] = $prop . '.' . $field . ' = %s';
				$params[] = (string) $value;
			}
		}
		$on = array_merge($on, $ifSql);
		$params = array_merge($params, $ifParams);
		if(!$on) {
			throw new \InvalidArgumentException(
				'Eager ORM relation requires join conditions: ' . $prop
			);
		}
		return [[
			'LEFT JOIN ' . $relationTable . ' AS ' . $prop
				. ' ON ' . implode(' AND ', $on),
		], $params];
	}

	//Resolve the root Model and expand direct relation wildcards to prefixed
	//columns so joined rows remain unambiguous.
	protected function queryMap($sql) {
		if(!is_string($sql) || !preg_match(
			'/^\\s*SELECT\\s+(.*?)\\s+FROM\\s+([^\\s,()]+)\\s+(?:AS\\s+)?([a-zA-Z_][a-zA-Z0-9_]*)\\b/is',
			$sql,
			$match
		)) {
			throw new \InvalidArgumentException(
				'ORM query must be SELECT ... FROM table AS model_alias'
			);
		}

		$select = trim($match[1]);
		$distinct = false;
		if(preg_match('/^DISTINCT\\s+/i', $select)) {
			$distinct = true;
			$select = preg_replace('/^DISTINCT\\s+/i', '', $select, 1);
		}

		$alias = $match[3];
		$class = $this->formatClass($alias);
		if(!class_exists($class) || !is_a($class, Model::class, true)) {
			throw new \InvalidArgumentException(
				'ORM query root alias does not resolve to a Model: ' . $alias
			);
		}

		$meta = $this->classMeta($class);
		$relations = [];
		$expanded = [];
		$hasRoot = false;

		foreach(preg_split('/\\s*,\\s*/', $select) as $item) {
			if(!preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\\.\\*$/', trim($item), $part)) {
				throw new \InvalidArgumentException(
					'ORM query SELECT may only contain model.* wildcards'
				);
			}

			$name = $part[1];
			if(strcasecmp($name, $alias) === 0) {
				$hasRoot = true;
				$expanded[] = $alias . '.*';
				continue;
			}
			if(!isset($meta['relations'][$name])) {
				throw new \InvalidArgumentException(
					'ORM query relation is not declared on the root Model: ' . $name
				);
			}

			$relation = $meta['relations'][$name];
			$relationClass = $this->formatClass($relation['model']);
			if(!class_exists($relationClass) || !is_a($relationClass, Model::class, true)) {
				throw new \InvalidArgumentException(
					'ORM query relation does not resolve to a Model: ' . $name
				);
			}
			$relationMeta = $this->classMeta($relationClass);
			$relations[$name] = [
				'class' => $relationClass,
				'meta' => $relationMeta,
				'relation' => $relation,
			];

			foreach($relationMeta['props'] as $field => $propMeta) {
				$expanded[] = $name . '.' . $field . ' AS ' . $name . '__' . $field;
			}
		}

		if(!$hasRoot) {
			throw new \InvalidArgumentException(
				'ORM query must select the root Model as ' . $alias . '.*'
			);
		}

		$prefix = 'SELECT ' . ($distinct ? 'DISTINCT ' : '')
			. implode(', ', $expanded) . ' FROM ';
		$sql = preg_replace(
			'/^\\s*SELECT\\s+.*?\\s+FROM\\s+/is',
			$prefix,
			$sql,
			1
		);

		return [
			'sql' => $sql,
			'class' => $class,
			'meta' => $meta,
			'relations' => $relations,
		];
	}

	protected function hydrateQueryRow(array $row, array $map, array &$state, array $opts=[]) {
		$data = [];
		foreach($map['meta']['props'] as $field => $propMeta) {
			if(array_key_exists($field, $row)) {
				$data[$field] = $row[$field];
			}
		}

		$idField = $map['meta']['id'];
		if(empty($data[$idField])) {
			throw new \RuntimeException(
				'ORM query result is missing root identity field: ' . $idField
			);
		}

		$model = $this->materializeQueryModel($map['class'], $data, $state, $opts);
		$objectId = spl_object_id($model);

		foreach($map['relations'] as $name => $relationMap) {
			if(!$this->relationApplies($model, $relationMap['relation'])) {
				$model->$name = null;
				continue;
			}
			$relationData = [];
			foreach($relationMap['meta']['props'] as $field => $propMeta) {
				$key = $name . '__' . $field;
				if(array_key_exists($key, $row)) {
					$relationData[$field] = $row[$key];
				}
			}

			$relationId = $relationMap['meta']['id'];
			$child = !empty($relationData[$relationId])
				? $this->materializeQueryModel($relationMap['class'], $relationData, $state, $opts)
				: null;

			if($this->isManyRelation($relationMap['relation'])) {
				if(!isset($state['relations'][$objectId][$name])) {
					$collection = $this->relationCollection(
						$model,
						$relationMap['relation'],
						[],
						true
					);
					$state['relations'][$objectId][$name] = [
						'collection' => $collection,
						'ids' => [],
					];
					$model->$name = $collection;
				}
				if($child) {
					$childId = (string) $child->id();
					if(!isset($state['relations'][$objectId][$name]['ids'][$childId])) {
						$state['relations'][$objectId][$name]['collection']->add($child);
						$state['relations'][$objectId][$name]['ids'][$childId] = true;
					}
				}
			} else {
				$model->$name = $child;
			}
		}

		return $model;
	}

	protected function materializeQueryModel($class, array $data, array &$state, array $opts=[]) {
		$meta = $this->classMeta($class);
		$data = $this->decodeRow($data, $meta['props']);
		$id = $data[$meta['id']] ?? null;
		if(!$id) {
			return null;
		}

		$key = $this->formatKey($class, [ $meta['id'] => $id ]);
		if(isset($this->modelCache[$key])) {
			$model = $this->modelCache[$key];
			$refreshKey = $class . ':' . (string) $id;
			if(!empty($opts['refresh']) && empty($state['refreshed'][$refreshKey])) {
				$this->refreshQueryModel($model, $data, $meta);
				$state['refreshed'][$refreshKey] = true;
			}
			return $model;
		}

		$model = $this->create($class, $data);
		$this->classMeta($class, [
			'object' => $model,
			'key' => 'isNew',
			'val' => false,
		]);
		if(!empty($opts['refresh'])) {
			$state['refreshed'][$class . ':' . (string) $id] = true;
		}
		return $model;
	}

	protected function refreshQueryModel($model, array $data, array $meta) {
		$class = get_class($model);
		$hydrating = $this->classMeta($class, [ 'object' => $model, 'key' => 'hydrating' ]);
		$this->forgetCachedModel($model);
		$this->classMeta($class, [ 'object' => $model, 'key' => 'hydrating', 'val' => true ]);
		try {
			foreach($data as $key => $val) {
				if($model instanceof Model && !isset($model->$key)) {
					continue;
				}
				$model->$key = $val;
			}
			foreach($meta['relations'] as $prop => $relation) {
				$model->$prop = null;
				$model->$prop = $this->syncRelation($model, $prop, $relation);
			}
		} finally {
			$this->classMeta($class, [ 'object' => $model, 'key' => 'hydrating', 'val' => $hydrating ]);
		}

		unset($this->changes()[$model]);
		$this->classMeta($class, [ 'object' => $model, 'key' => 'isNew', 'val' => false ]);

		$id = $model->{$meta['id']};
		if($id) {
			$key = $this->formatKey($class, [ $meta['id'] => $id ]);
			$this->modelCache[$key] = $model;
		}
	}

	protected function syncRelation($model, $prop, array $meta) {
		//check conditionals
		if(!$this->relationApplies($model, $meta)) {
			return null;
		}
		//many-to-many collections load and persist through their pivot table
		if($this->isManyManyRelation($meta)) {
			if($model->$prop instanceof ModelCollection) {
				return $model->$prop;
			}
			return $this->relationCollection($model, $meta);
		}
		//resolve where conditions (noting first which are bound to the owner's identity)
		$ownerMeta = $this->classMeta(get_class($model));
		$meta['ownerId'] = $ownerMeta['id'] ?? 'id';
		$meta['ownerKeys'] = $this->relationOwnerKeys($meta);
		$meta['where'] = $this->relationWhere($model, $meta);
		//does relation exist?
		$relation = $model->$prop;
		//an unresolved Proxy captured the old relation conditions; rebuild it below
		if($relation instanceof Proxy && !$relation->__resolved()) {
			$relation = null;
		}
		if($relation) {
			//is collection?
			if($relation instanceOf ModelCollection) {
				$relation->inject($meta['where']);
			}
			//is model?
			if($relation instanceOf Model) {
				//replace relation?
				if(isset($meta['where']['id']) && $meta['where']['id'] != $relation->id) {
					$relation = $meta['where']['id']
						? $this->load($meta['model'], $meta['where'])
						: null;
				} else {
					//loop through conditions
					foreach($meta['where'] as $k => $v) {
						$relation->$k = $v;
					}
				}
			}
		} else {
			//model or collection?
			if($this->isManyRelation($meta)) {
				$relation = $this->relationCollection($model, $meta);
			} else {
				//set vars
				$orm = $this;
				//create proxy relation
				$relation = new Proxy(function() use($orm, $model, $prop, $meta) {
					//load model
					$rel = $orm->load($meta['model'], $meta['where']);
					//set prop
					$model->$prop = $rel;
					//return
					return $rel;
				});
			}
		}
		//return
		return $relation;
	}

	protected function eagerRelationsLoaded($model, array $meta, array $opts=[]) {
		foreach($this->withRelations($meta, $opts) as $prop => $relation) {
			if(!$this->relationApplies($model, $relation)) {
				continue;
			}
			$value = $model->$prop;
			if($value instanceof Proxy && !$value->__resolved()) {
				return false;
			}
			if($value instanceof ModelCollection && !$value->isLoaded()) {
				return false;
			}
		}
		return true;
	}

	protected function withRelations(array $meta, array $opts) {
		$with = $opts['with'] ?? [];
		if($with === true) {
			return $meta['relations'];
		}
		if($with === false || $with === null || $with === []) {
			return [];
		}
		if(!is_array($with)) {
			throw new \InvalidArgumentException('ORM load option `with` must be true or an array of relation names');
		}

		$relations = [];
		foreach($with as $name) {
			if(!is_string($name) || !isset($meta['relations'][$name])) {
				throw new \InvalidArgumentException('ORM eager relation is not declared on the Model: ' . (string) $name);
			}
			$relations[$name] = $meta['relations'][$name];
		}
		return $relations;
	}

	protected function relationApplies($model, array $meta) {
		foreach($meta['if'] as $key => $value) {
			if(!property_exists($model, $key) || $model->$key != $value) {
				return false;
			}
		}
		return true;
	}

	protected function relationWhere($model, array $meta) {
		$where = $meta['where'];
		foreach($where as $key => $value) {
			if(is_string($value) && $value !== '' && $value[0] === ':') {
				$where[$key] = $model->{substr($value, 1)};
			}
		}
		return $where;
	}

	//The relation conditions whose value is read from the owner's configured
	//identity property (normally ":id"). Other owner-derived conditions such
	//as ":status" may legitimately be zero and must not suppress a query.
	protected function relationOwnerKeys(array $meta) {
		if(isset($meta['ownerKeys'])) {
			return $meta['ownerKeys'];
		}
		$identityRef = ':' . ($meta['ownerId'] ?? 'id');
		$keys = [];
		foreach($meta['where'] as $key => $value) {
			if($value === $identityRef) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	protected function relationCollection($model, array $meta, array $models=[], $loaded=false) {
		$opts = [
			'name' => $meta['model'],
			'models' => $models,
			'loaded' => $loaded,
			'orm' => $this,
			'kernel' => $this->kernel,
		];

		if($this->isManyManyRelation($meta)) {
			$ownerId = $model->id();
			$opts['loader'] = function() use($model, $meta, $ownerId) {
				return $this->loadManyMany($model, $meta, $ownerId);
			};
			$opts['sync'] = function(array $models) use($model, $meta, $ownerId) {
				return $this->syncManyMany($model, $meta, $models, $ownerId);
			};
			$opts['unlink'] = function($target=null) use($model, $meta, $ownerId) {
				return $this->unlinkManyMany($model, $meta, $target, $ownerId);
			};
		} else {
			if(!isset($meta['ownerId'])) {
				$ownerMeta = $this->classMeta(get_class($model));
				$meta['ownerId'] = $ownerMeta['id'] ?? 'id';
			}
			$opts['ownerKeys'] = $this->relationOwnerKeys($meta);
			$opts['conditions'] = $this->relationWhere($model, $meta);
		}

		return new ModelCollection($opts);
	}

	protected function isManyRelation(array $meta) {
		return stripos((string) $meta['type'], 'many') !== false;
	}

	protected function isManyManyRelation(array $meta) {
		return strtolower((string) $meta['type']) === 'manymany';
	}

	protected function manyManyConfig($owner, array $meta) {
		foreach([ 'through', 'localKey', 'foreignKey' ] as $key) {
			if(empty($meta[$key])) {
				throw new \InvalidArgumentException(
					'manyMany relation requires ' . $key
				);
			}
		}
		if(!empty($meta['where'])) {
			throw new \InvalidArgumentException(
				'manyMany is for pure pivots; use an association Model when relation conditions are required'
			);
		}

		$ownerClass = is_object($owner) ? get_class($owner) : $this->formatClass($owner);
		$ownerMeta = $this->classMeta($ownerClass);
		$targetClass = $this->formatClass($meta['model']);
		if(!class_exists($targetClass) || !is_a($targetClass, Model::class, true)) {
			throw new \InvalidArgumentException(
				'manyMany target does not resolve to a Model: ' . $meta['model']
			);
		}
		$targetMeta = $this->classMeta($targetClass);

		return [
			'through' => $this->dbTable($meta['through']),
			'localKey' => $meta['localKey'],
			'foreignKey' => $meta['foreignKey'],
			'ownerId' => $ownerMeta['id'],
			'targetClass' => $targetClass,
			'targetId' => $targetMeta['id'],
		];
	}

	protected function loadManyMany($owner, array $meta, $ownerId=null) {
		if(!$this->relationApplies($owner, $meta)) {
			return [];
		}
		$config = $this->manyManyConfig($owner, $meta);
		$ownerId = $owner->id() ?: $ownerId;
		if(!$ownerId) {
			return [];
		}

		$alias = $this->modelAlias($config['targetClass']);
		$linkAlias = $alias . '__link';
		$sql = 'SELECT ' . $alias . '.* FROM ' . $this->dbTable($config['targetClass'])
			. ' AS ' . $alias
			. ' JOIN ' . $config['through'] . ' AS ' . $linkAlias
			. ' ON ' . $linkAlias . '.' . $config['foreignKey']
			. ' = ' . $alias . '.' . $config['targetId']
			. ' WHERE ' . $linkAlias . '.' . $config['localKey'] . ' = %s';

		return $this->query($sql, [ (string) $ownerId ])->getArrayCopy();
	}

	protected function syncManyMany($owner, array $meta, array $models, $ownerId=null) {
		$config = $this->manyManyConfig($owner, $meta);
		$ownerId = $owner->id() ?: $ownerId;
		if(!$ownerId) {
			return empty($models);
		}

		$desired = [];
		foreach($models as $model) {
			if(!$model instanceof $config['targetClass']) {
				throw new \InvalidArgumentException(
					'manyMany collection contains the wrong Model type'
				);
			}
			if(!$model->id()) {
				return false;
			}
			$desired[(string) $model->id()] = $model->id();
		}

		$sql = 'SELECT ' . $config['foreignKey']
			. ' FROM ' . $config['through']
			. ' WHERE ' . $config['localKey'] . ' = %s';
		$sql = $this->kernel->db->prepare($sql, [ (string) $ownerId ]);
		$existing = [];
		foreach($this->kernel->db->get_col($sql) as $id) {
			$existing[(string) $id] = $id;
		}

		foreach(array_diff_key($existing, $desired) as $id) {
			if($this->kernel->db->delete($config['through'], [
				$config['localKey'] => $ownerId,
				$config['foreignKey'] => $id,
			]) === false) {
				return false;
			}
		}
		foreach(array_diff_key($desired, $existing) as $id) {
			if($this->kernel->db->insert($config['through'], [
				$config['localKey'] => $ownerId,
				$config['foreignKey'] => $id,
			]) === false) {
				return false;
			}
		}
		return true;
	}

	protected function unlinkManyMany($owner, array $meta, $target=null, $ownerId=null) {
		$config = $this->manyManyConfig($owner, $meta);
		$ownerId = $owner->id() ?: $ownerId;
		if(!$ownerId) {
			return true;
		}

		$where = [ $config['localKey'] => $ownerId ];
		if($target) {
			if(!$target instanceof $config['targetClass']) {
				throw new \InvalidArgumentException(
					'manyMany collection contains the wrong Model type'
				);
			}
			if(!$target->id()) {
				return true;
			}
			$where[$config['foreignKey']] = $target->id();
		}
		return $this->kernel->db->delete($config['through'], $where) !== false;
	}

	protected function classMeta($class, array $opts=[]) {
		//has class meta?
		if(method_exists($class, '__meta')) {
			return $class::__meta($opts);
		}
		//default
		return [
			'id' => 'id',
			'table' => '',
			'ignore' => [],
			'props' => [],
			'relations' => [],
			'errors' => [],
			'errorsArray' => null,
			'readonly' => null,
			'hydrating' => null,
			'processing' => null,
			'isNew' => null,
		];
	}

	protected function modelName($name) {
		//class basename?
		if(strpos($name, '\\') !== false) {
			$parts = explode('\\', $name);
			$name = end($parts);
		}
		//strip ORM alias suffix
		if($name !== '' && substr($name, -1) === '_') {
			$name = substr($name, 0, -1);
		}
		//camelCase/PascalCase to snake_case
		return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
	}

	protected function modelClassRules() {
		$templates = [];
		$mapped = [];
		foreach((array) $this->modelClass as $name => $class) {
			if(is_int($name)) {
				$templates[] = $class;
				continue;
			}
			$logicalName = $this->modelName($name);
			if(isset($mapped[$logicalName]) && $mapped[$logicalName] !== $class) {
				throw new \RuntimeException(
					'Ambiguous ORM model mapping "' . $logicalName . '"'
				);
			}
			$mapped[$logicalName] = $class;
		}
		return [ $templates, $mapped ];
	}

	protected function mappedModelName($name) {
		list(, $mapped) = $this->modelClassRules();
		$logicalName = $this->modelName($name);

		//direct logical mapping
		if(strpos($name, '\\') === false && isset($mapped[$logicalName])) {
			return $logicalName;
		}

		//reverse class mapping
		if(strpos($name, '\\') !== false) {
			$matches = [];
			foreach($mapped as $mappedName => $class) {
				$className = str_replace('_', '', ucwords($mappedName, '_'));
				$class = str_replace(
					[ '{namespace}', '{name}' ],
					[ $this->namespace, $className ],
					$class
				);
				if(strcasecmp(ltrim($class, '\\'), ltrim($name, '\\')) === 0) {
					$matches[] = $mappedName;
				}
			}
			if(count($matches) > 1) {
				throw new \RuntimeException(
					'Ambiguous ORM model class "' . $name . '": ' . implode(', ', $matches)
				);
			}
			if($matches) {
				return reset($matches);
			}
		}

		return null;
	}

	protected function formatClass($name) {
		//is class?
		if(strpos($name, '\\') !== false) {
			$class = $name;
		} else {
			$logicalName = $this->modelName($name);
			$name = str_replace('_', '', ucwords($logicalName, '_'));
			list($templates, $mapped) = $this->modelClassRules();
			//explicit mapping?
			if(isset($mapped[$logicalName])) {
				$class = $mapped[$logicalName];
			} else {
				$matches = [];
				foreach($templates as $template) {
					$class = str_replace([ '{namespace}', '{name}' ], [ $this->namespace, $name ], $template);
					if(class_exists($class) && is_a($class, Model::class, true)) {
						$matches[] = $class;
					}
				}
				if(count($matches) > 1) {
					throw new \RuntimeException(
						'Ambiguous ORM model "' . $name . '": ' . implode(', ', $matches)
					);
				}
				$class = $matches ? reset($matches) : reset($templates);
			}
		}
		//update placeholders
		$class = str_replace([ '{namespace}', '{name}' ], [ $this->namespace, $name ], $class);
		//return
		return $this->kernel->event('orm.class', $class, $name);
	}

	protected function formatKey($class, $data) {
		//loop through data
		foreach($data as $k => $v) {
			if(is_numeric($v)) {
				$data[$k] = (string) $v;
			}
		}
		//return
		return md5($class . json_encode($data));
	}

	//Turn one database row (all strings) into property values.
	//
	//Every value used to go through json_decode(), whatever the column held: "1.10" came back
	//as 1.1, "true" as true, "1e5" as 100000, a 20-digit reference as a float and a name stored
	//with quotes lost them, and the changed value was written back on the next save. A column
	//is now decoded according to the type its property declares:
	//
	//  string           left exactly as stored
	//  array            JSON decoded
	//  integer, double  numeric strings become numbers, as before
	//  anything else    (null default, or a class with no property meta) JSON objects and
	//                   arrays are decoded and whole numbers become integers, as before;
	//                   nothing else is touched
	protected function decodeRow(array $row, array $props) {
		//loop through columns
		foreach($row as $key => $val) {
			//only non-empty strings need work
			if(!is_string($val) || $val === '') {
				continue;
			}
			//get declared type
			$type = isset($props[$key]) ? $props[$key]['type'] : null;
			//decode by type
			if($type === 'string') {
				continue;
			} else if($type === 'array') {
				$decoded = json_decode($val, true);
				if(json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
					$row[$key] = $decoded;
				}
			} else if($type === 'integer' || $type === 'double' || $type === 'int' || $type === 'float') {
				if(is_numeric($val)) {
					$row[$key] = $val + 0;
				}
			} else if($val[0] === '{' || $val[0] === '[') {
				$decoded = json_decode($val, true);
				if(json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
					$row[$key] = $decoded;
				}
			} else if((string) (int) $val === $val) {
				$row[$key] = (int) $val;
			}
		}
		//return
		return $row;
	}

}