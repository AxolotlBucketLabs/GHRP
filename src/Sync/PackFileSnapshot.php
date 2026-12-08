<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use RuntimeException;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function hash_final;
use function hash_file;
use function hash_init;
use function hash_update;
use function is_resource;
use function pathinfo;
use function tempnam;
use const PATHINFO_EXTENSION;

final readonly class PackFileSnapshot{
	private function __construct(
		public string $temporaryPath,
		public string $sha256,
		public int $size,
		public string $extension,
		public FileFingerprint $sourceFingerprint
	){}

	/** @param array<string, mixed> $expectedFingerprint */
	public static function create(string $path, array $expectedFingerprint, int $expectedSize, ?callable $shouldStop = null) : self{
		$expected = FileFingerprint::fromArray($expectedFingerprint);
		$before = FileFingerprint::capture($path);
		if(!$before->matches($expected) || $before->size !== $expectedSize){
			throw new RuntimeException("The resource pack changed before synchronization started.");
		}
		if($expectedSize < 1 || $expectedSize >= 2_147_483_648){
			throw new RuntimeException("GitHub release assets must be larger than zero and smaller than 2 GiB.");
		}
		$extension = strtolower(pathinfo($before->path, PATHINFO_EXTENSION));
		if(!in_array($extension, ["zip", "mcpack"], true)){
			throw new RuntimeException("Only ZIP and MCPACK resource packs can be synchronized.");
		}

		$input = fopen($before->path, "rb");
		if($input === false){
			throw new RuntimeException("The resource pack file could not be opened.");
		}
		$temporaryPath = tempnam(sys_get_temp_dir(), "ghrp-");
		if($temporaryPath === false){
			fclose($input);
			throw new RuntimeException("A temporary resource pack snapshot could not be created.");
		}
		$output = fopen($temporaryPath, "wb");
		if($output === false){
			fclose($input);
			unlink($temporaryPath);
			throw new RuntimeException("A temporary resource pack snapshot could not be opened.");
		}

		$hash = hash_init("sha256");
		$copiedBytes = 0;
		try{
			$inputStatBefore = fstat($input);
			while(!feof($input)){
				if($shouldStop !== null && $shouldStop()){
					throw new RuntimeException("Resource pack synchronization was stopped.");
				}
				$chunk = fread($input, 1024 * 1024);
				if($chunk === false){
					throw new RuntimeException("The resource pack could not be read completely.");
				}
				if($chunk === ""){
					continue;
				}
				$offset = 0;
				while($offset < strlen($chunk)){
					$written = fwrite($output, substr($chunk, $offset));
					if($written === false || $written === 0){
						throw new RuntimeException("The resource pack snapshot could not be written completely.");
					}
					$offset += $written;
				}
				hash_update($hash, $chunk);
				$copiedBytes += strlen($chunk);
			}
			fflush($output);
			$inputStatAfter = fstat($input);
		} catch(\Throwable $error){
			fclose($input);
			fclose($output);
			unlink($temporaryPath);
			throw $error;
		}
		fclose($input);
		fclose($output);

		$after = FileFingerprint::capture($path);
		if($inputStatBefore === false || $inputStatAfter === false || !$before->matches($after) || $copiedBytes !== $before->size || $inputStatBefore["size"] !== $inputStatAfter["size"] || $inputStatBefore["mtime"] !== $inputStatAfter["mtime"] || $inputStatBefore["ctime"] !== $inputStatAfter["ctime"]){
			unlink($temporaryPath);
			throw new RuntimeException("The resource pack changed while its snapshot was being created.");
		}

		return new self($temporaryPath, hash_final($hash), $copiedBytes, $extension, $after);
	}

	public function isSourceUnchanged() : bool{
		try{
			$before = FileFingerprint::capture($this->sourceFingerprint->path);
			if(!$this->sourceFingerprint->matches($before)){
				return false;
			}
			$sourceHash = hash_file("sha256", $this->sourceFingerprint->path);
			$after = FileFingerprint::capture($this->sourceFingerprint->path);
			return is_string($sourceHash) && $sourceHash === $this->sha256 && $before->matches($after);
		}catch(RuntimeException){
			return false;
		}
	}

	public function delete() : void{
		if(is_file($this->temporaryPath)){
			unlink($this->temporaryPath);
		}
	}
}
