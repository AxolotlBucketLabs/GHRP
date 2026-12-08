<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Api;

use function strtolower;

final class PackRegistrationRegistry{
	/** @var array<string, true> */
	private array $explicitlyRegistered = [];
	/** @var array<string, true> */
	private array $excluded = [];

	public function register(string $packId) : void{
		$key = strtolower($packId);
		$this->explicitlyRegistered[$key] = true;
		unset($this->excluded[$key]);
	}

	public function unregister(string $packId) : void{
		$key = strtolower($packId);
		unset($this->explicitlyRegistered[$key]);
		$this->excluded[$key] = true;
	}

	public function allows(string $packId, bool $selectedByConfiguration) : bool{
		$key = strtolower($packId);
		return !isset($this->excluded[$key]) && ($selectedByConfiguration || isset($this->explicitlyRegistered[$key]));
	}

	public function isExcluded(string $packId) : bool{
		return isset($this->excluded[strtolower($packId)]);
	}

	public function clear(string $packId) : void{
		$key = strtolower($packId);
		unset($this->explicitlyRegistered[$key], $this->excluded[$key]);
	}
}
