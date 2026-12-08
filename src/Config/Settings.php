<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Config;

use InvalidArgumentException;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function preg_match;
use function strtolower;

final readonly class Settings{

	/**
	 * @param list<string> $resourcePacks
	 */
	private function __construct(
		public string $repository,
		public string $owner,
		public string $repositoryName,
		public string $token,
		public bool $publishingEnabled,
		public array $resourcePacks,
		public int $connectTimeout,
		public int $requestTimeout,
		public int $maxRetries
	){}

	/** @param array<string, mixed> $config */
	public static function fromConfig(array $config, ?callable $environment = null) : self{
		$github = $config["github"] ?? null;
		$network = $config["network"] ?? [];
		$resourcePacks = $config["resource-packs"] ?? [];
		if(!is_array($github) || !is_array($network) || !is_array($resourcePacks)){
			throw new InvalidArgumentException("The GitHub, network, and resource-packs settings must be maps or lists.");
		}

		$repository = $github["repository"] ?? null;
		if(!is_string($repository) || preg_match('/^[A-Za-z0-9-]+\/[A-Za-z0-9._-]+$/D', $repository) !== 1){
			throw new InvalidArgumentException("github.repository must use the OWNER/REPOSITORY format.");
		}
		[$owner, $repositoryName] = explode("/", $repository, 2);
		if($repositoryName === "." || $repositoryName === ".." || str_ends_with(strtolower($repositoryName), ".git")){
			throw new InvalidArgumentException("github.repository contains an invalid repository name.");
		}

		$token = $github["token"] ?? "";
		$tokenEnvironment = $github["token-env"] ?? "GHRP_GITHUB_TOKEN";
		if(!is_string($token) || !is_string($tokenEnvironment) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $tokenEnvironment) !== 1){
			throw new InvalidArgumentException("github.token and github.token-env must be strings with a valid environment variable name.");
		}
		if(strlen($token) > 4096 || str_contains($token, "\r") || str_contains($token, "\n")){
			throw new InvalidArgumentException("github.token is not a valid token value.");
		}
		$environment ??= static fn(string $name) : string|false => getenv($name);
		$environmentToken = $environment($tokenEnvironment);
		if(is_string($environmentToken) && $environmentToken !== ""){
			$token = $environmentToken;
		}
		if(strlen($token) > 4096 || str_contains($token, "\r") || str_contains($token, "\n")){
			throw new InvalidArgumentException("github.token is not a valid token value.");
		}

		$publishingEnabled = $config["publish-publicly"] ?? false;
		if(!is_bool($publishingEnabled)){
			throw new InvalidArgumentException("publish-publicly must be true or false.");
		}

		$normalizedPacks = [];
		foreach($resourcePacks as $pack){
			if(!is_string($pack) || $pack === "" || strlen($pack) > 255 || str_contains($pack, "/") || str_contains($pack, "\\") || $pack === "." || $pack === ".."){
				throw new InvalidArgumentException("resource-packs entries must be UUIDs or archive filenames, not paths.");
			}
			$normalizedPacks[] = $pack;
		}

		$connectTimeout = self::boundedInteger($network["connect-timeout"] ?? 10, "network.connect-timeout", 1, 60);
		$requestTimeout = self::boundedInteger($network["request-timeout"] ?? 120, "network.request-timeout", 5, 600);
		$maxRetries = self::boundedInteger($network["max-retries"] ?? 3, "network.max-retries", 0, 5);

		return new self($owner . "/" . $repositoryName, $owner, $repositoryName, $token, $publishingEnabled, $normalizedPacks, $connectTimeout, $requestTimeout, $maxRetries);
	}

	public function isReady() : bool{
		return $this->publishingEnabled && $this->token !== "";
	}

	public function selectsPack(string $packId, string $fileName) : bool{
		if($this->resourcePacks === []){
			return true;
		}
		foreach($this->resourcePacks as $selected){
			if(strcasecmp($selected, $packId) === 0 || strcasecmp($selected, $fileName) === 0){
				return true;
			}
		}
		return false;
	}

	private static function boundedInteger(mixed $value, string $name, int $minimum, int $maximum) : int{
		if(!is_int($value) || $value < $minimum || $value > $maximum){
			throw new InvalidArgumentException("$name must be an integer between $minimum and $maximum.");
		}
		return $value;
	}
}
