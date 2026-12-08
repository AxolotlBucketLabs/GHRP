<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackInfoEntry;

final class ResourcePackEntryFactory{
	public static function withDownloadUrl(ResourcePackInfoEntry $entry, string $url) : ResourcePackInfoEntry{
		return new ResourcePackInfoEntry(
			$entry->getPackId(),
			$entry->getVersion(),
			$entry->getSizeBytes(),
			$entry->getEncryptionKey(),
			$entry->getSubPackName(),
			$entry->getContentId(),
			$entry->hasScripts(),
			$entry->isAddonPack(),
			$entry->isRtxCapable(),
			$url
		);
	}
}
