<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Event;

use pocketmine\event\Cancellable;
use pocketmine\event\CancellableTrait;
use pocketmine\event\Event;
use pocketmine\player\PlayerInfo;
use pocketmine\resourcepacks\ResourcePack;

/**
 * Called before GHRP adds a verified GitHub URL to a player's resource pack offer.
 * Cancel the event to keep this pack on Axolotl-PM's normal server transfer path.
 */
final class PlayerResourcePackCdnEvent extends Event implements Cancellable{
	use CancellableTrait;

	public function __construct(
		private readonly PlayerInfo $playerInfo,
		private readonly ResourcePack $resourcePack,
		private readonly string $downloadUrl
	){}

	public function getPlayerInfo() : PlayerInfo{
		return $this->playerInfo;
	}

	public function getResourcePack() : ResourcePack{
		return $this->resourcePack;
	}

	public function getDownloadUrl() : string{
		return $this->downloadUrl;
	}
}
