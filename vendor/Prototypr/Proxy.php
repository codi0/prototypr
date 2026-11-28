<?php

namespace Prototypr;

class Proxy {

	use ExtendTrait;

	protected $__target;
	protected $__kernel;

	public function __construct($target, $kernel=null) {
		$this->__target = $target;
		$this->__kernel = $kernel ?: prototypr();
	}

	public function __isset($property) {
		//input vars
		$input = [
			'target' => $this->__target(),
			'action' => 'isset',
			'property' => $property,
		];
		//call proxy event
		$output = $this->__event($input);
		//reset vars
		foreach($output as $k => $v) {
			$$k = $v;
		}
		if(array_key_exists($property, $this->__propPublic)
			&& ($this->__callDepth || $this->__propPublic[$property])) {
			return isset($this->__props[$property]);
		}
		return isset($target->$property);
	}

	public function __unset($property) {
		//input vars
		$input = [
			'target' => $this->__target(),
			'action' => 'unset',
			'property' => $property,
		];
		//call proxy event
		$output = $this->__event($input);
		//reset vars
		foreach($output as $k => $v) {
			$$k = $v;
		}
		if(array_key_exists($property, $this->__propPublic)
			&& ($this->__callDepth || $this->__propPublic[$property])) {
			unset($this->__props[$property]);
			return;
		}
		if(isset($target->$property)) {
			unset($target->$property);
		}
	}

	public function &__get($property) {
		//input vars
		$input = [
			'target' => $this->__target(),
			'action' => 'get',
			'property' => $property,
		];
		//call proxy event
		$output = $this->__event($input);
		//reset vars
		foreach($output as $k => $v) {
			$$k = $v;
		}
		if(array_key_exists($property, $this->__propPublic)
			&& $this->__callDepth) {
			return $this->__props[$property];
		}
		if(property_exists($target, $property)) {
			//Keep reference semantics for an ordinary public property, but do not
			//try to return an unset/inaccessible target property by reference. In
			//that case PHP dispatches the target's __get(), and taking a reference
			//to that by-value result raises "Indirect modification of overloaded
			//property ... has no effect" on the first lazy-model property read.
			$ref = new \ReflectionProperty($target, $property);
			if(!$ref->isPublic() || !$ref->isInitialized($target)) {
				$value = $target->$property;
				return $value;
			}
			return $target->$property;
		}
		if(array_key_exists($property, $this->__propPublic)
			&& $this->__propPublic[$property]) {
			return $this->__props[$property];
		}
		//not found
		throw new \Exception("Property $property not found");
	}

	public function __set($property, $value) {
		//input vars
		$input = [
			'target' => $this->__target(),
			'action' => 'set',
			'property' => $property,
			'value' => $value,
		];
		//call proxy event
		$output = $this->__event($input);
		//reset vars
		foreach($output as $k => $v) {
			$$k = $v;
		}
		if(array_key_exists($property, $this->__propPublic)
			&& ($this->__callDepth || $this->__propPublic[$property])) {
			$this->__props[$property] = $value;
			return;
		}
		$target->$property = $value;
	}

	public function __call($method, array $args) {
		//input vars
		$input = [
			'target' => $this->__target(),
			'action' => 'call',
			'method' => $method,
			'args' => $args,
			'callback' => $this->__extendCallback($method),
		];
		//call proxy event
		$output = $this->__event($input);
		//reset vars
		foreach($output as $k => $v) {
			$$k = $v;
		}
		//use callback as target?
		if($callback && (!$target || $target === $input['target'])) {
			$target = $callback;
		}
		//has target?
		if($target) {
			//is closure?
			if($target instanceof \Closure) {
				return $target(...$args);
			} else {
				return $target->$method(...$args);
			}
		}
		//not found
		throw new \Exception("Method $method not found");
	}

	//Has the target been loaded yet? False while it is still the closure that would load it.
	public function __resolved() {
		return !($this->__target instanceof \Closure);
	}

	public function __target() {
		//is closure?
		if($this->__target instanceof \Closure) {
			$closure = $this->__target;
			$this->__target = $closure();
		}
		//is object?
		if(!is_object($this->__target)) {
			throw new \Exception("Proxy target must be an object");
		}
		//return
		return $this->__target;
	}

	private function __event(array $args) {
		//check required keys
		foreach([ 'target', 'action' ] as $k) {
			if(!isset($args[$k]) || !$args[$k]) {
				throw new \Exception("Proxy event must include $k");
			}
		}
		//call event?
		if($this->__kernel) {
			//execute event
			$res = $this->__kernel->event('proxy.call', $args);
			//update vars?
			if($res && is_array($res)) {
				//loop through vars
				foreach($res as $k => $v) {
					if(isset($args[$k])) {
						$args[$k] = $v;
					}
				}
			}
		}
		//return
		return $args;
	}

}