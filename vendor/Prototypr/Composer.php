<?php

namespace Prototypr;

class Composer {

	protected $packages;
	protected $isProduction = true;
	protected $retryAfter = 600; //seconds to wait after a failed sync before trying again

	protected $baseDir;
	protected $localPharPath = '%composer_dir%/composer.phar';
	protected $remotePharPath = 'https://getcomposer.org/composer.phar';
	protected $composerClass = 'Composer\Console\Application';

	protected $env = [
		'COMPOSER_VENDOR_DIR' => '%base_dir%/vendor',
		'COMPOSER_HOME' => '%vendor_dir%/composer',
		'COMPOSER_BIN_DIR' => '%composer_dir%/bin',
		'COMPOSER_CACHE_DIR' => '%composer_dir%/cache',
		'COMPOSER' => '%base_dir%/composer.json',
		'COMPOSER_PROCESS_TIMEOUT' => '',
		'COMPOSER_DISCARD_CHANGES' => '',
		'COMPOSER_NO_INTERACTION' => '',
	];

	protected $productionArgs = [
		'install' => [ '--no-dev', '--prefer-dist', '--optimize-autoloader' ],
		'update' => [ '--no-dev', '--prefer-dist', '--optimize-autoloader' ],
		'dump-autoload' => [ '--no-dev', '--optimize' ],
		'create-project' => [ '--prefer-dist' ],
	];

	public function __construct(array $opts=[], $merge=true) {
		//set opts
		foreach($opts as $k => $v) {
			//property exists?
			if(property_exists($this, $k)) {
				//is array?
				if(!$merge || !is_array($this->$k) || !is_array($v)) {
					$this->$k = $v;
					continue;
				}
				//loop through array
				foreach($v as $a => $b) {
					$this->$k[$a] = $b;
				}
			}
		}
		//disable detect unicode
		ini_set('detect_unicode', 0);
		//set base dir?
		if(!$this->baseDir) {
			//get current dir
			$dir = str_replace('\\', '/', __DIR__);
			//use vendor path?
			if(strpos($dir, '/vendor/') !== false) {
				$this->baseDir = explode('/vendor/', $dir)[0];
			} else {
				$this->baseDir = '.';
			}
		}
		//standardise env vars
		foreach($this->env as $k => $v) {
			//replace keys
			$this->env[$k] = str_replace([ '%base_dir%', '%vendor_dir%', '%composer_dir%', '\\' ], [ $this->baseDir, $this->env['COMPOSER_VENDOR_DIR'], $this->env['COMPOSER_HOME'], '/' ], $v);
			//set value?
			if($this->env[$k]) {
				putenv($k . "=" . $this->env[$k]);
			}
		}
		//standardise local path
		$this->localPharPath = str_replace([ '%base_dir%', '%vendor_dir%', '%composer_dir%', '\\' ], [ $this->baseDir, $this->env['COMPOSER_VENDOR_DIR'], $this->env['COMPOSER_HOME'], '/' ], $this->localPharPath);
	}

	public function sync(array $opts=[]) {
		//set opts
		$opts = array_merge([
			'dir' => '',
			'clear' => false,
			'force' => false,
		], $opts);
		//get composer file
		$composerFile = $this->env['COMPOSER'];
		$composerFileTime = is_file($composerFile) ? filemtime($composerFile) : 0;
		//composer exists?
		if(!$composerFileTime) {
			return null;
		}
		//get autoload file
		$this->incAutoloader();
		//get lock file
		$lockFile = str_replace('.json', '.lock', $composerFile);
		$lockFileTime = is_file($lockFile) ? filemtime($lockFile) : 0;
		//has latest lock file?
		if(!$opts['force'] && $lockFileTime >= $composerFileTime) {
			return null;
		}
		//failed recently? Wait before trying again, so an outage does not turn into
		//a Composer run on every request
		$failedFile = $this->env['COMPOSER_HOME'] . '/sync-failed';
		if(!$opts['force'] && is_file($failedFile) && (time() - filemtime($failedFile)) < $this->retryAfter) {
			return null;
		}
		try {
			//run update
			$res = $this->updateDeps();
			//move to dir?
			if($opts['dir']) {
				$this->moveDeps($opts['dir']);
			}
			//clear cache?
			if($opts['clear']) {
				$this->clearCache();
			}
		} catch(\Throwable $e) {
			//An exception is still a failed sync. Record the same backoff marker as
			//a non-zero Composer result, then preserve the original failure.
			if(is_dir($this->env['COMPOSER_HOME'])) {
				touch($failedFile);
			}
			throw $e;
		}
		//touch lock, but only after a run that worked. Touching it after a failure created an
		//empty lock: sync() then never retried, and requirePackage() found no packages listed
		//and ran "composer require" on every request instead.
		if(!empty($res['success'])) {
			touch($lockFile);
			if(is_file($failedFile)) {
				unlink($failedFile);
			}
		} else if(is_dir($this->env['COMPOSER_HOME'])) {
			touch($failedFile);
		}
		//return
		return $res;
	}

	public function installDeps(array $args=[]) {
		return $this->cmd('install', $args);
	}

	public function updateDeps(array $args=[]) {
		return $this->cmd('update', $args);
	}

	public function moveDeps($destDir) {
		//loop through packages
		foreach($this->getPackages() as $name => $dir) {
			//paths found?
			if(!$paths = glob($dir . '/src/*', GLOB_ONLYDIR)) {
				continue;
			}
			//loop through paths
			foreach($paths as $path) {
				$pathName = str_replace(dirname($path) . '/', '', $path);
				rename($path, $destDir . '/' . $pathName);
			}
			//up one?
			if(strpos($name, '/') !== false) {
				$dir = dirname($dir);
			}
			//delete dir
			$this->rmDir($dir);
		}
	}

	public function createProject($package=null, $path=null, $version=null) {
		//set path?
		if($package && !$path) {
			$path = explode('/', $package);
			$path = $path[0];
		}
		//execute
		return $this->cmd('create-project', [ $package, $path, $version ]);
	}

	public function archiveProject($format=null, $toDir=null) {
		//set args
		$format = '--format=' . ($format ? $format : 'zip');
		$toDir = '--dir=' . ($toDir ? $toDir : '.');
		//execute
		return $this->cmd('archive', [ $format, $toDir ]);
	}

	public function getPackages() {
		//check now?
		if($this->packages === null) {
			//set vars
			$this->packages = [];
			$lockFile = str_replace('.json', '.lock', $this->env['COMPOSER']);
			//get json
			$json = is_file($lockFile) ? file_get_contents($lockFile) : '';
			$json = $json ? json_decode($json, true) : '';
			//has data?
			if($json) {
				//add package names
				foreach($json['packages'] as $p) {
					$this->packages[$p['name']] = $this->env['COMPOSER_VENDOR_DIR'] . '/' . $p['name'];
				}
			}
		}
		//return
		return $this->packages;
	}

	public function requirePackage($package, array $args=[]) {
		//get packages
		$packages = $this->getPackages();
		//already installed?
		if(isset($packages[$package])) {
			return true;
		}
		//add to cache
		$this->packages[$package] = $this->env['COMPOSER_VENDOR_DIR'] . '/' . $package;
		//format args
		array_unshift($args, $package);
		//return
		return $this->cmd('require', $args);
	}

	public function findPackage($package, $nameOnly=false) {
		//set args
		$args = [ $package ];
		//name only search?
		if($nameOnly) {
			$args[] = '--only-name';
		}
		//execute
		return $this->cmd('search', $args);
	}

	public function showPackage($package=null, $version=null, $installedOnly=false) {
		//set args
		$args = [ $package, $version ];
		//installed only?
		if($installedOnly) {
			$args[] = '--installed';
		}
		//execute
		return $this->cmd('show', $args);
	}

	public function validateJson() {
		return $this->cmd('validate');
	}

	public function buildAutoloader($optimize=false) {
		//set args
		$args = $optimize ? [ '--optimize' ] : [];
		//execute
		return $this->cmd('dump-autoload', $args);
	}

	public function findLocalChanges($verbose=true) {
		//set args
		$args = $verbose ? [ '--verbose' ] : [];
		//execute
		return $this->cmd('status', $args);
	}

	public function updateComposer($rollback=false) {
		//set args
		$args = $rollback ? [ '--rollback' ] : [];
		//execute
		return $this->cmd('self-update', $args);
	}

	public function clearCache() {
		return $this->rmDir($this->env['COMPOSER_CACHE_DIR']);
	}

	public function cmd($cmd, array $args=[]) {
		//set vars
		$cmd = str_replace('_', '-', trim($cmd));
		$args = $this->formatArgs($args, $cmd);
		$tmpArgv = isset($GLOBALS['argv']) ? $GLOBALS['argv'] : [];
		//store current limits
		$ia = ignore_user_abort();
		$ml = ini_get('memory_limit');
		$tl = ini_get('max_execution_time');
		//update limits
		ignore_user_abort(true);
		ini_set('memory_limit', '512M');
		ini_set('max_execution_time', 0);
		try {
			//create dir?
			if(!is_dir($this->env['COMPOSER_HOME'])) {
				mkdir($this->env['COMPOSER_HOME'], 0755, true);
			}
			//init composer?
			if(!class_exists($this->composerClass)) {
				$this->initDownload();
				$this->initBootstrap();
			}
			//update argv
			//built as a list, not joined and split on spaces: an install path containing a space
			//was cut in two and Composer read the second half as the command name
			$GLOBALS['argv'] = $_SERVER['argv'] = array_merge([ $this->localPharPath, $cmd ], array_values(array_filter($args, function($arg) {
				return $arg !== null && $arg !== '';
			})));
			$GLOBALS['argc'] = $_SERVER['argc'] = count($_SERVER['argv']);
			//start composer app
			$app = new $this->composerClass;
			//no exit allowed
			$app->setAutoExit(false);
			//run app
			$code = $app->run();
			//include autoloader
			$this->incAutoloader();
			//return
			return [
				'cmd' => $cmd,
				'args' => $args,
				'code' => (int) $code,
				'success' => empty($code),
			];
		} finally {
			//Composer temporarily owns process-wide CLI/runtime state. Restore it on
			//success and on every Throwable so the host request is not contaminated.
			$GLOBALS['argv'] = $_SERVER['argv'] = $tmpArgv;
			$GLOBALS['argc'] = $_SERVER['argc'] = count($tmpArgv);
			ignore_user_abort($ia);
			ini_set('memory_limit', $ml);
			ini_set('max_execution_time', $tl);
		}
	}

	protected function initDownload() {
		//already downloaded?
		if(is_file($this->localPharPath)) {
			return;
		}
		//can download?
		if($data = file_get_contents($this->remotePharPath)) {
			//get dir
			$dir = dirname($this->localPharPath);
			//create dir?
			if($dir && !is_dir($dir)) {
				mkdir($dir, 0755, true);
			}
			//create file
			file_put_contents($this->localPharPath, $data, LOCK_EX);
		}
	}

	protected function initBootstrap() {
		//load bootstrap file?
		if(!class_exists($this->composerClass)) {
			require_once('phar://' . $this->localPharPath . '/src/bootstrap.php');
		}
	}

	protected function incAutoloader() {
		//get file path
		$file = $this->env['COMPOSER_VENDOR_DIR'] . '/autoload.php';
		//file exists?
		if(file_exists($file)) {
			require_once($file);
		}	
	}

	protected function formatArgs(array $args, $cmd=null) {
		//add production args?
		if($cmd && $this->isProduction && isset($this->productionArgs[$cmd])) {
			//loop through array
			foreach($this->productionArgs[$cmd] as $a) {
				$args[] = $a;
			}
		}
		//clean args
		return array_map(function($str) {
			return trim(preg_replace('/\s+/', ' ', $str));
		}, $args);
	}

	protected function rmDir($dir) {
		//dir exists?
		if(!is_dir($dir)) {
			return true;
		}
		//create iterator
		$iterator = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
		//loop through array
		foreach(new \RecursiveIteratorIterator($iterator, \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
			if($file->isDir()) {
				rmdir($file->getPathname());
			} else {
				unlink($file->getPathname());
			}
		}
		//return
		return (bool) rmdir($dir);
	}

	protected function fnEnabled($fn) {
		//set vars
		$disabled = [];
		//loop through ini get keys
		foreach([ 'disable_functions', 'suhosin.executor.func.blacklist' ] as $k) {
			//loop through functions
			foreach(explode(',', ini_get($k)) as $f) {
				if($f = trim($f)) {
					$disabled[] = $f;
				}
			}
		}
		//return
		return function_exists($fn) && !in_array($fn, $disabled);
	}

}