<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Tests\Support;

use AxolotlBucketLabs\GHRP\Sync\FileFingerprint;
use RuntimeException;
use ZipArchive;
use function file_get_contents;
use function filesize;
use function json_encode;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function bin2hex;
use function random_bytes;
use const JSON_THROW_ON_ERROR;

final class PackFixture{
	public const PACK_ID = "42c840ad-26be-4baf-8803-acf5310a8f48";
	public const PACK_VERSION = "1.2.3";

	public static function create(string $extension = "zip", string $assetText = "test asset") : string{
		$path = tempnam(sys_get_temp_dir(), "ghrp-test-");
		if($path === false){
			throw new RuntimeException("A test archive path could not be created.");
		}
		unlink($path);
		$path .= "." . $extension;
		$archive = new ZipArchive();
		if($archive->open($path, ZipArchive::CREATE) !== true){
			throw new RuntimeException("A test archive could not be opened.");
		}
		$archive->addFromString("manifest.json", json_encode([
			"format_version" => 2,
			"header" => ["name" => "GHRP test pack", "description" => "Test", "uuid" => self::PACK_ID, "version" => [1, 2, 3]],
			"modules" => [["type" => "resources", "uuid" => "c3cbd0a5-0038-4a7f-bf67-c168ec9310d8", "version" => [1, 2, 3]]]
		], JSON_THROW_ON_ERROR));
		$archive->addFromString("textures/ghrp-test.txt", $assetText);
		$archive->close();
		return $path;
	}

	public static function job(string $path) : array{
		return [
			"id" => self::PACK_ID,
			"name" => "GHRP test pack",
			"version" => self::PACK_VERSION,
			"path" => $path,
			"expectedSize" => filesize($path),
			"fingerprint" => FileFingerprint::capture($path)->toArray()
		];
	}

	public static function remove(string $path) : void{
		if(is_file($path)){
			unlink($path);
		}
	}
}
