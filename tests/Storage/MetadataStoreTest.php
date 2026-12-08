<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Tests\Storage;

use AxolotlBucketLabs\GHRP\Storage\MetadataStore;
use PHPUnit\Framework\TestCase;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function random_bytes;
use function bin2hex;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

final class MetadataStoreTest extends TestCase{
	private string $directory;

	protected function setUp() : void{
		$this->directory = sys_get_temp_dir() . "/ghrp-store-" . bin2hex(random_bytes(6));
		mkdir($this->directory);
	}

	protected function tearDown() : void{
		foreach(glob($this->directory . "/*") ?: [] as $path){
			unlink($path);
		}
		rmdir($this->directory);
	}

	public function testMetadataPersistsAndReloadsByRepositoryWithoutSecrets() : void{
		$path = $this->directory . "/metadata.json";
		$store = new MetadataStore($path, "Owner/Packs");
		$entry = [
			"sha256" => str_repeat("a", 64),
			"size" => 99,
			"url" => "https://github.com/Owner/Packs/releases/download/tag/asset.zip",
			"tag" => "tag",
			"assetId" => 7,
			"releaseId" => 8,
			"downloadCount" => 25,
			"fingerprint" => ["path" => "C:/packs/asset.zip"],
			"assetName" => "asset.zip"
		];
		$store->set("PACK-ID", $entry);

		$loaded = new MetadataStore($path, "Owner/Packs");
		$loaded->load();
		self::assertSame($entry, $loaded->get("pack-id"));
		self::assertStringNotContainsString("token", (string) file_get_contents($path));

		$differentRepository = new MetadataStore($path, "Other/Packs");
		$differentRepository->load();
		self::assertSame([], $differentRepository->all());
	}

	public function testUnregisterRemovesOnlyLocalMapping() : void{
		$path = $this->directory . "/metadata.json";
		$store = new MetadataStore($path, "Owner/Packs");
		$store->set("pack-id", [
			"sha256" => str_repeat("b", 64), "size" => 1,
			"url" => "https://github.com/Owner/Packs/releases/download/tag/a.zip",
			"tag" => "tag", "assetId" => 1, "releaseId" => 1, "fingerprint" => [], "assetName" => "a.zip"
		]);
		$store->remove("pack-id");
		self::assertNull($store->get("pack-id"));
	}
}
