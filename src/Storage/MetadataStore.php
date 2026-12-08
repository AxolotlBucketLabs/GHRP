<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Storage;

use RuntimeException;
use function dirname;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function rename;
use function strtolower;
use function tempnam;
use function unlink;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;

final class MetadataStore{
	/** @var array<string, array<string, mixed>> */
	private array $packs = [];

	public function __construct(private readonly string $path, private readonly string $repository){}

	public function load() : void{
		$this->packs = [];
		if(!file_exists($this->path)){
			return;
		}
		$contents = file_get_contents($this->path);
		if($contents === false){
			throw new RuntimeException("Synchronization metadata could not be read.");
		}
		try{
			$data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
		}catch(\JsonException){
			throw new RuntimeException("Synchronization metadata contains invalid JSON.");
		}
		if(!is_array($data) || ($data["version"] ?? null) !== 1 || ($data["repository"] ?? null) !== $this->repository || !is_array($data["packs"] ?? null)){
			return;
		}
		foreach($data["packs"] as $packId => $entry){
			if(is_string($packId) && is_array($entry)){
				$map = self::stringKeyedMap($entry);
				if(self::isUsableEntry($map)){
					$this->packs[strtolower($packId)] = $map;
				}
			}
		}
	}

	/** @return array<string, array<string, mixed>> */
	public function all() : array{
		return $this->packs;
	}

	/** @return array<string, mixed>|null */
	public function get(string $packId) : ?array{
		return $this->packs[strtolower($packId)] ?? null;
	}

	/** @param array<string, mixed> $entry */
	public function set(string $packId, array $entry) : void{
		if(!self::isUsableEntry($entry)){
			throw new RuntimeException("The verified synchronization result is incomplete.");
		}
		$this->packs[strtolower($packId)] = $entry;
		$this->save();
	}

	public function remove(string $packId) : void{
		unset($this->packs[strtolower($packId)]);
		$this->save();
	}

	private function save() : void{
		$directory = dirname($this->path);
		if(!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)){
			throw new RuntimeException("Synchronization metadata directory could not be created.");
		}
		$temporaryPath = tempnam($directory, ".ghrp-");
		if($temporaryPath === false){
			throw new RuntimeException("A temporary metadata file could not be created.");
		}
		try{
			$encoded = json_encode(["version" => 1, "repository" => $this->repository, "packs" => $this->packs], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
			if(file_put_contents($temporaryPath, $encoded, LOCK_EX) !== strlen($encoded)){
				throw new RuntimeException("Synchronization metadata could not be written completely.");
			}
			if(!rename($temporaryPath, $this->path)){
				if(file_put_contents($this->path, $encoded, LOCK_EX) !== strlen($encoded)){
					throw new RuntimeException("Synchronization metadata could not be replaced.");
				}
				unlink($temporaryPath);
			}
		}catch(\Throwable $error){
			if(file_exists($temporaryPath)){
				unlink($temporaryPath);
			}
			throw $error;
		}
	}

	/** @param array<array-key, mixed> $values
	 * @return array<string, mixed>
	 */
	private static function stringKeyedMap(array $values) : array{
		$map = [];
		foreach($values as $key => $value){
			if(!is_string($key)){
				return [];
			}
			$map[$key] = $value;
		}
		return $map;
	}

	/** @param array<string, mixed> $entry */
	private static function isUsableEntry(array $entry) : bool{
		return isset($entry["sha256"], $entry["size"], $entry["url"], $entry["tag"], $entry["assetId"], $entry["releaseId"], $entry["fingerprint"]) &&
			is_string($entry["sha256"]) && preg_match('/^[a-f0-9]{64}$/D', $entry["sha256"]) === 1 &&
			is_int($entry["size"]) && $entry["size"] > 0 &&
			is_string($entry["url"]) && str_starts_with($entry["url"], "https://github.com/") &&
			is_string($entry["tag"]) && is_int($entry["assetId"]) && is_int($entry["releaseId"]) && is_array($entry["fingerprint"]);
	}
}
