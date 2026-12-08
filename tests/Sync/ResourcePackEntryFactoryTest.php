<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Tests\Sync;

use AxolotlBucketLabs\GHRP\Sync\ResourcePackEntryFactory;
use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackInfoEntry;
use PHPUnit\Framework\TestCase;

final class ResourcePackEntryFactoryTest extends TestCase{
	public function testAddingCdnUrlPreservesResourcePackIdentityAndEncryptionMetadata() : void{
		$original = new ResourcePackInfoEntry("42c840ad-26be-4baf-8803-acf5310a8f48", "2.4.6", 456, "0123456789abcdef0123456789abcdef", "subpack", "content-id", true, true, false, "");
		$updated = ResourcePackEntryFactory::withDownloadUrl($original, "https://github.com/Owner/Packs/releases/download/tag/pack.zip");

		self::assertSame($original->getPackId(), $updated->getPackId());
		self::assertSame($original->getVersion(), $updated->getVersion());
		self::assertSame($original->getSizeBytes(), $updated->getSizeBytes());
		self::assertSame($original->getEncryptionKey(), $updated->getEncryptionKey());
		self::assertSame($original->getSubPackName(), $updated->getSubPackName());
		self::assertSame($original->getContentId(), $updated->getContentId());
		self::assertSame($original->hasScripts(), $updated->hasScripts());
		self::assertSame($original->isAddonPack(), $updated->isAddonPack());
		self::assertSame($original->isRtxCapable(), $updated->isRtxCapable());
		self::assertSame("https://github.com/Owner/Packs/releases/download/tag/pack.zip", $updated->getCdnUrl());
	}
}
