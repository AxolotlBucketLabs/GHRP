<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use RuntimeException;
use function clearstatcache;
use function is_file;
use function realpath;
use function stat;

final readonly class FileFingerprint{
	private function __construct(
		public string $path,
		public int $size,
		public int $modifiedAt,
		public int $changedAt,
		public int $device,
		public int $inode
	){}

	public static function capture(string $path) : self{
		clearstatcache(true, $path);
		$resolvedPath = realpath($path);
		if($resolvedPath === false || !is_file($resolvedPath)){
			throw new RuntimeException("The registered resource pack file is not available.");
		}
		$fileStat = stat($resolvedPath);
		if($fileStat === false){
			throw new RuntimeException("The registered resource pack file cannot be inspected.");
		}
		return new self($resolvedPath, $fileStat["size"], $fileStat["mtime"], $fileStat["ctime"], $fileStat["dev"], $fileStat["ino"]);
	}

	/** @return array{path: string, size: int, modifiedAt: int, changedAt: int, device: int, inode: int} */
	public function toArray() : array{
		return ["path" => $this->path, "size" => $this->size, "modifiedAt" => $this->modifiedAt, "changedAt" => $this->changedAt, "device" => $this->device, "inode" => $this->inode];
	}

	/** @param array<string, mixed> $value */
	public static function fromArray(array $value) : self{
		foreach(["path", "size", "modifiedAt", "changedAt", "device", "inode"] as $key){
			if(!isset($value[$key]) || !is_string($value[$key]) && !is_int($value[$key])){
				throw new RuntimeException("A stored resource pack fingerprint is malformed.");
			}
		}
		if(!is_string($value["path"]) || !is_int($value["size"]) || !is_int($value["modifiedAt"]) || !is_int($value["changedAt"]) || !is_int($value["device"]) || !is_int($value["inode"])){
			throw new RuntimeException("A stored resource pack fingerprint has invalid field types.");
		}
		return new self($value["path"], $value["size"], $value["modifiedAt"], $value["changedAt"], $value["device"], $value["inode"]);
	}

	public function matches(self $other) : bool{
		return $this->path === $other->path && $this->size === $other->size && $this->modifiedAt === $other->modifiedAt && $this->changedAt === $other->changedAt && $this->device === $other->device && $this->inode === $other->inode;
	}
}
