<?php

declare(strict_types=1);

namespace pocketmine\network\mcpe\protocol\types\resourcepacks;

final class ResourcePackInfoEntry{
	public function __construct(
		private string $packId,
		private string $version,
		private int $sizeBytes,
		private string $encryptionKey = "",
		private string $subPackName = "",
		private string $contentId = "",
		private bool $hasScripts = false,
		private bool $addonPack = false,
		private bool $rtxCapable = false,
		private string $cdnUrl = ""
	){}

	public function getPackId() : string{ return $this->packId; }
	public function getVersion() : string{ return $this->version; }
	public function getSizeBytes() : int{ return $this->sizeBytes; }
	public function getEncryptionKey() : string{ return $this->encryptionKey; }
	public function getSubPackName() : string{ return $this->subPackName; }
	public function getContentId() : string{ return $this->contentId; }
	public function hasScripts() : bool{ return $this->hasScripts; }
	public function isAddonPack() : bool{ return $this->addonPack; }
	public function isRtxCapable() : bool{ return $this->rtxCapable; }
	public function getCdnUrl() : string{ return $this->cdnUrl; }
}
