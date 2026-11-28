<?php

namespace Prototypr;

class PDOStatement extends \PDOStatement {

	public $params = [];

}

class DbException extends \PDOException {

	public $debug = [];

	public function __construct(\PDOException $previous) {
		parent::__construct($previous->getMessage(), 0, $previous);
		$this->code = $previous->getCode();
		$this->errorInfo = $previous->errorInfo;
	}

}

class Db extends \PDO {

	protected $driver = 'mysql';
	protected $host = 'localhost';
	protected $name = '';
	protected $user = '';
	protected $pass = '';
	protected $prefix = '';
	protected $base_prefix = '';
	protected $options = [];

	protected $num_rows = 0;
	protected $insert_id = 0;
	protected $rows_affected = 0;

	protected $num_queries = 0;
	protected $queries = [];
	protected $query_cache = [];
	protected $migrate_checked = [];

	protected $transaction_depth = 0;
	protected $transaction_rollback = false;
	protected $transaction_error = null;
	protected $after_transaction = [];

	public function __construct($dsn, $username=null, $password=null, ?array $options=null) {
		//set opts?
		if(is_array($dsn)) {
			//loop through array
			foreach($dsn as $k => $v) {
				//property exists?
				if(property_exists($this, $k)) {
					$this->$k = $v;
				}
			}
			//create dsn
			$dsn = $this->driver . ':host=' . $this->host . ';dbname=' . $this->name;
			$username = $this->user;
			$password = $this->pass;
			$options = $this->options;
		}
		//call parent
		parent::__construct($dsn, $username, $password, $options);
		//throw exceptions
		$this->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
		//set PDOstatement class
		$this->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [ __NAMESPACE__ . '\\PDOStatement' ]);
	}

	public function __get($key) {
		//property exists?
		if(property_exists($this, $key)) {
			return $this->$key;
		}
		//not found
		return NULL;
	}

	public function table($table) {
		$prefix = isset($this->prefix) ? (string) $this->prefix : '';
		$basePrefix = isset($this->base_prefix) && $this->base_prefix !== ''
			? (string) $this->base_prefix
			: $prefix;
		return str_replace(
			[ '{prefix}', '{base_prefix}' ],
			[ $prefix, $basePrefix ],
			(string) $table
		);
	}

	public function schema($schema) {
		//set vars
		$parts = [];
		//is path?
		if(strpos($schema, ' ') === false) {
			//is file?
			if(strpos($schema, '.') !== false) {
				$files = [ $schema ];
			} else {
				$files = glob(rtrim($schema, '/') . '/*.sql');
			}
			//loop through files
			foreach($files as $file) {
				//has content?
				if($content = file_get_contents($file)) {
					$parts[] = $content;
				}
			}
		} else {
			$parts[] = $schema;
		}
		//loop through parts
		foreach($parts as $part) {
			//loop through queries
			foreach(explode(';', $part) as $query) {
				//trim query
				$query = trim($query);
				//execute query?
				if(!empty($query)) {
					$this->query($query);
				}
			}
		}
		//return
		return true;
	}

	public function migrate($name, array $migrations) {
		//validate migration name
		$name = trim((string) $name);
		if(!$name || strlen($name) > 191) {
			throw new \InvalidArgumentException('Migration name must be between 1 and 191 characters');
		}

		//validate and order migration steps
		$steps = [];
		foreach($migrations as $version => $callback) {
			if(!is_int($version) && !(is_string($version) && ctype_digit($version))) {
				throw new \InvalidArgumentException('Migration versions must be positive integers');
			}
			$version = (int) $version;
			if($version < 1) {
				throw new \InvalidArgumentException('Migration versions must be positive integers');
			}
			if(!is_callable($callback)) {
				throw new \InvalidArgumentException("Migration version {$version} must be callable");
			}
			$steps[$version] = $callback;
		}
		if(!$steps) {
			return true;
		}
		ksort($steps, SORT_NUMERIC);

		//migration state lives in the database being migrated
		$table = $this->table('{prefix}prototypr_migrations');
		if(!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
			throw new \RuntimeException('Invalid database table prefix for migrations');
		}

		//ensure migration state table exists
		if(empty($this->migrate_checked[$table])) {
			$sql = "CREATE TABLE IF NOT EXISTS `{$table}` (
				`name` varchar(191) NOT NULL,
				`version` bigint unsigned NOT NULL DEFAULT 0,
				`date_updated` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY (`name`)
			)";
			if($this->query($sql) === false) {
				throw new \RuntimeException("Could not create migration state table {$table}");
			}
			$this->migrate_checked[$table] = true;
		}

		$current = (int) $this->get_var($this->prepare(
			"SELECT `version` FROM `{$table}` WHERE `name` = %s LIMIT 1",
			$name
		));
		$expected = $current + 1;

		//run pending steps in order; callbacks must be safe to retry
		foreach($steps as $version => $callback) {
			if($version <= $current) {
				continue;
			}
			if($version !== $expected) {
				throw new \RuntimeException("Missing migration version {$expected} for {$name}");
			}

			if($callback() === false) {
				return false;
			}

			//never let a slower concurrent runner move migration state backwards
			$sql = $this->prepare(
				"INSERT INTO `{$table}` (`name`, `version`) VALUES (%s, %d)
				 ON DUPLICATE KEY UPDATE
				 `version` = GREATEST(`version`, %d),
				 `date_updated` = CURRENT_TIMESTAMP",
				$name,
				$version,
				$version
			);
			if($this->query($sql) === false) {
				throw new \RuntimeException("Could not persist migration version {$version} for {$name}");
			}

			$current = $version;
			$expected = $current + 1;
		}

		return true;
	}

	public function cache($method, $query, $params = []) {
		//set vars
		$s = null;
		//params to array?
		if(!is_array($params)) {
			$params = func_get_args();
			array_shift($params);
			array_shift($params);
		}
		//is statement?
		if(is_object($query)) {
			$s = $query;
			$query = $s->queryString;
			$params = array_merge($s->params, $params);
		}
		//generate cache ID
		//The SQL is keyed exactly as written. Whitespace used to be stripped from
		//the whole key, which also removed it from inside string literals, so two
		//different queries ('Acme Ltd' and 'AcmeLtd') shared one cached result.
		//The cache belongs to this connection instance. A function-static cache
		//cannot safely be namespaced with spl_object_id(): PHP may reuse an object
		//ID after the old connection is destroyed, exposing its cached result to a
		//later connection in the same request.
		$id = md5($method . "\n" . $query . "\n" . http_build_query($params));
		//execute query?
		if(!isset($this->query_cache[$id])) {
			//prepare statement?
			if(!$s && $params) {
				$s = $this->prepare($query, $params);
			} else if(!$s) {
				$s = $query;
			}
			//run query
			$this->query_cache[$id] = $this->$method($s);
		}
		//return
		return $this->query_cache[$id];
	}

	public function get_var($query, $column_offset = 0, $row_offset = 0) {
		//set vars
		$res = NULL;
		$params = [];
		//has params?
		if(is_array($column_offset)) {
			$params = $column_offset;
			$column_offset = 0;
		}
		//run query
		if($s = $this->query($query, $params)) {
			$res = $s->fetchColumn($column_offset);
		}
		//fetchColumn() returns false when no row exists; zero is a valid scalar
		$this->num_rows = ($res === false) ? 0 : 1;
		//return
		return ($res === false) ? NULL : $res;
	}

	public function get_row($query, $output_type = NULL, $row_offset = 0) {
		//set vars
		$res = NULL;
		$params = [];
		//has params?
		if(is_array($output_type)) {
			$params = $output_type;
			$output_type = NULL;
		}
		//run query
		if($s = $this->query($query, $params)) {
			$res = $s->fetch(\PDO::FETCH_OBJ, \PDO::FETCH_ORI_ABS, $row_offset);
		}
		//set num rows
		$this->num_rows = $res ? 1 : 0;
		//return
		return $res ?: NULL;
	}

	public function get_col($query, $column_offset = 0) {
		//set vars
		$res = NULL;
		$params = [];
		//has params?
		if(is_array($column_offset)) {
			$params = $column_offset;
			$column_offset = 0;
		}
		//run query
		if($s = $this->query($query, $params)) {
			$res = $s->fetchAll(\PDO::FETCH_COLUMN, $column_offset);
		}
		//set num rows
		$this->num_rows = $res ? count($res) : 0;
		//return
		return $res ?: [];
	}

	public function get_results($query, $output_type = NULL) {
		//set vars
		$res = NULL;
		$params = [];
		//has params?
		if(is_array($output_type)) {
			$params = $output_type;
			$output_type = NULL;
		}
		//run query
		if($s = $this->query($query, $params)) {
			$res = $s->fetchAll(\PDO::FETCH_OBJ);
		}
		//set num rows
		$this->num_rows = $res ? count($res) : 0;
		//return
		return $res ?: [];
	}

	#[\ReturnTypeWillChange]
	public function prepare($statement, $options = NULL) {
		//format options?
		if(is_string($options) || is_numeric($options)) {
			$options = func_get_args();
			array_shift($options);
		}
		//needs preparing?
		if(!is_object($statement)) {
			//standardise placeholder format
			$statement = preg_replace("/(%[sdf])(\s|\"|\'|\)|\,|$)/i", "?$2", $statement);
			//call parent
			$statement = parent::prepare($statement);
		}
		//cache params?
		if($statement && is_array($options)) {
			$statement->params = array_merge($statement->params, $options);
		}
		//return
		return $statement;
	}

	#[\ReturnTypeWillChange]
	public function query($query, $fetchMode = NULL, ...$fetchModeArgs) {
		//set vars
		$time = 0;
		$res = false;
		$params = is_array($fetchMode) ? $fetchMode : [];
		$s = is_object($query) ? $query : $this->prepare($query, $params);
		//execute?
		if(is_object($s)) {
			//merge params
			$params = $s->params;
			//convert params to values?
			if(strpos($s->queryString, '?') !== false && strpos($s->queryString, ':') === false) {
				$params = array_values($params);
			}
			//json encode params
			foreach($params as $k => $v) {
				if(is_array($v)) {
					$params[$k] = json_encode($v);
				}
			}
			//execute
			try {
				$time = microtime(true);
				$s->execute($params);
				$time = microtime(true) - $time;
			} catch(\PDOException $e) {
				$error = new DbException($e);
				$error->debug = [ 'Query' => $s->queryString, 'Params' => $params ];
				throw $error;
			}
			//log query
			$this->num_queries++;
			$this->queries[] = [ $s->queryString, $time, $params ];
			//update vars
			$this->num_rows = 0;
			$this->rows_affected = $s->rowCount();
			$this->insert_id = $this->lastInsertId();
		}
		//return
		return $s;
	}

	public function insert($table, array $data, $format = NULL) {
		$table = $this->table($table);
		//set vars
		$params = [];
		$fieldsSql = $this->arr2fields($data);
		$valuesSql = $this->arr2params($data, $params);		
		//create sql
		$sql = "INSERT INTO `$table` ($fieldsSql) VALUES ($valuesSql)";
		//execute query
		$s = $this->query($sql, $params);
		//return
		return $s ? $this->rows_affected : false;
	}

	public function replace($table, array $data, $format = NULL) {
		$table = $this->table($table);
		//set vars
		$params = [];
		$fieldsSql = $this->arr2fields($data);
		$valuesSql = $this->arr2params($data, $params);
		//create sql
		$sql = "REPLACE INTO `$table` ($fieldsSql) VALUES ($valuesSql)";
		//execute query
		$s = $this->query($sql, $params);
		//return
		return $s ? $this->rows_affected : false;
	}

	public function upsert($table, array $data, $format = NULL) {
		$table = $this->table($table);
		if(!$data) {
			return false;
		}

		$formats = is_array($format) ? array_values($format) : [];
		$defaultFormat = is_string($format) ? $format : '%s';
		$fields = [];
		$placeholders = [];

		foreach(array_keys($data) as $index => $field) {
			$fields[] = "`{$field}`";
			$placeholders[] = $formats[$index] ?? $defaultFormat;
		}

		$fieldsSql = implode(', ', $fields);
		$valuesSql = implode(', ', $placeholders);
		$updateSql = implode(', ', array_map(function($field) {
			return "{$field} = VALUES({$field})";
		}, $fields));

		$sql = "INSERT INTO `{$table}` ({$fieldsSql}) VALUES ({$valuesSql}) ON DUPLICATE KEY UPDATE {$updateSql}";
		$sql = $this->prepare($sql, array_values($data));
		$result = $this->query($sql);

		return $result !== false ? $this->rows_affected : false;
	}

	public function update($table, array $data, array $where, $format = NULL, $where_format = NULL) {
		$table = $this->table($table);
		//set vars
		$params = [];
		$setSql = $this->arr2where($data, ', ', $params);
		$whereSql = $this->arr2where($where, ' AND ', $params);
		//create sql
		$sql = "UPDATE `$table` SET $setSql WHERE $whereSql";
		//execute query
		$s = $this->query($sql, $params);
		//return
		return $s ? $this->rows_affected : false;
	}

	public function delete($table, array $where, $where_format = NULL) {
		$table = $this->table($table);
		//set vars
		$params = [];
		$whereSql = $this->arr2where($where, ' AND ', $params);
		//create sql
		$sql = "DELETE FROM `$table` WHERE $whereSql";
		//execute query
		$s = $this->query($sql, $params);
		//return
		return $s ? $this->rows_affected : false;
	}

	public function transaction(callable $callback) {
		$outermost = $this->transaction_depth === 0;
		if($outermost) {
			$this->transaction_rollback = false;
			$this->transaction_error = null;
			$this->after_transaction = [ 'commit' => [], 'rollback' => [] ];
			if($this->query('START TRANSACTION') === false) {
				throw new \RuntimeException('Could not start database transaction');
			}
		}

		$this->transaction_depth++;
		try {
			$result = $callback();
		} catch(\Throwable $e) {
			$this->transaction_rollback = true;
			if(!$this->transaction_error) {
				$this->transaction_error = $e;
			}
			$this->transaction_depth--;

			if($outermost) {
				$error = $this->transaction_error ?: $e;
				$this->rollbackTransaction();
				$this->finishTransaction('rollback');
				throw $error;
			}

			throw $e;
		}
		$this->transaction_depth--;

		if(!$outermost) {
			return $result;
		}

		if($this->transaction_rollback) {
			$error = $this->transaction_error ?: new \RuntimeException('Database transaction was marked for rollback');
			$this->rollbackTransaction();
			$this->finishTransaction('rollback');
			throw $error;
		}

		try {
			$committed = $this->query('COMMIT');
		} catch(\Throwable $e) {
			$this->rollbackTransaction();
			$this->finishTransaction('rollback');
			throw $e;
		}
		if($committed === false) {
			$this->rollbackTransaction();
			$this->finishTransaction('rollback');
			throw new \RuntimeException('Could not commit database transaction');
		}

		$this->finishTransaction('commit');

		return $result;
	}

	public function afterTransaction($mode, callable $callback) {
		$mode = strtolower((string) $mode);
		if(!in_array($mode, [ 'commit', 'rollback' ], true)) {
			throw new \InvalidArgumentException('Invalid transaction outcome: ' . $mode);
		}

		if($this->transaction_depth > 0) {
			$this->after_transaction[$mode][] = $callback;
			return;
		}

		if($mode === 'commit') {
			$this->runAfterTransaction($mode, $callback);
		}
	}

	public function transactionActive() {
		return $this->transaction_depth > 0;
	}

	protected function rollbackTransaction() {
		try {
			$this->query('ROLLBACK');
		} catch(\Throwable $e) {
			error_log('[Prototypr Db] rollback failed: ' . $e->getMessage());
		}
	}

	protected function resetTransaction() {
		$this->transaction_depth = 0;
		$this->transaction_rollback = false;
		$this->transaction_error = null;
		$this->after_transaction = [];
	}

	protected function finishTransaction($mode) {
		$callbacks = $this->after_transaction[$mode] ?? [];
		if($mode === 'rollback') {
			$callbacks = array_reverse($callbacks);
		}
		$this->resetTransaction();
		foreach($callbacks as $callback) {
			$this->runAfterTransaction($mode, $callback);
		}
	}

	protected function runAfterTransaction($mode, callable $callback) {
		try {
			$callback();
		} catch(\Throwable $e) {
			error_log('[Prototypr Db] afterTransaction ' . $mode . ' callback failed: ' . $e->getMessage());
		}
	}

	protected function arr2fields(array $data) {
		//set vars
		$sql = [];
		//loop through array
		foreach($data as $k => $v) {
			$p = is_numeric($k) ? $v : $k;
			$sql[] = "`$p`";
		}
		//return
		return implode(', ', $sql);
	}

	protected function arr2params(array $data, array &$params = []) {
		//set vars
		$sql = [];
		//loop through array
		foreach($data as $k => $v) {
			$sql[] = ":$k";
			$params[$k] = $v;
		}
		//return
		return implode(', ', $sql);
	}

	protected function arr2where(array $data, $sep, array &$params = []) {
		//set vars
		$sql = [];
		//loop through array
		foreach($data as $k => $v) {
			$p = is_numeric($k) ? '?' : ':' . $k;
			$sql[] = "`$k` = $p";
			$params[$k] = $v;
		}
		//create string
		$sql = implode($sep, $sql);
		//set default?
		if(!$sql && strpos($sep, 'AND') !== false) {
			$sql = "1=1";
		}
		//return
		return $sql;
	}

}