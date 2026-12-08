<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Api;

use AxolotlBucketLabs\GHRP\Main;
use pocketmine\resourcepacks\ResourcePack;
use function preg_match;
use function strtolower;

final readonly class GhrpApi{
	public function __construct(private Main $plugin){}

	/**
	 * Adds a pack that is already registered with Axolotl-PM to GHRP's synchronization set.
	 * Returns false when that pack UUID is not present in the server's current resource stack.
	 */
	public function registerResourcePack(ResourcePack $pack) : bool{
		return $this->plugin->registerResourcePack($pack);
	}

	/**
	 * Stops remote distribution for a pack without deleting its public GitHub release asset.
	 */
	public function unregisterResourcePack(string $packId) : void{
		$this->plugin->unregisterResourcePack($packId);
	}

	/**
	 * Queues a synchronization request and returns immediately. Passing null synchronizes all selected packs.
	 */
	public function requestSynchronization(?string $packId = null) : int{
		return $this->plugin->requestSynchronization($packId);
	}

	/**
	 * Returns the last known state for a pack or all pack states. No GitHub request is made.
	 *
	 * @return array<string, string>|string|null
	 */
	public function getSynchronizationStatus(?string $packId = null) : array|string|null{
		return $this->plugin->getSynchronizationStatus($packId);
	}

	/**
	 * Returns a URL only after the current server process has verified the remote asset for this pack.
	 */
	public function getVerifiedDownloadUrl(string $packId) : ?string{
		return $this->plugin->getVerifiedDownloadUrl($packId);
	}

	/**
	 * Sets the remote delivery preference for a player's UUID before the resource pack offer is sent.
	 * The preference is held in memory and is cleared when the player disconnects.
	 */
	public function setPlayerRemoteDeliveryEnabled(string $playerUuid, bool $enabled) : void{
		if(preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $playerUuid) !== 1){
			throw new \InvalidArgumentException("A player UUID is required.");
		}
		$this->plugin->setPlayerRemoteDeliveryEnabled(strtolower($playerUuid), $enabled);
	}
}
