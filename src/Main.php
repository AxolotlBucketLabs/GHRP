<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP;

use AxolotlBucketLabs\GHRP\Api\GhrpApi;
use AxolotlBucketLabs\GHRP\Api\PackRegistrationRegistry;
use AxolotlBucketLabs\GHRP\Config\Settings;
use AxolotlBucketLabs\GHRP\Event\PlayerResourcePackCdnEvent;
use AxolotlBucketLabs\GHRP\Event\PackSynchronizationEvent;
use AxolotlBucketLabs\GHRP\Storage\MetadataStore;
use AxolotlBucketLabs\GHRP\Sync\AssetName;
use AxolotlBucketLabs\GHRP\Sync\FileFingerprint;
use AxolotlBucketLabs\GHRP\Sync\GitHubUrl;
use AxolotlBucketLabs\GHRP\Sync\ResourcePackEntryFactory;
use AxolotlBucketLabs\GHRP\Sync\RemoteDeliveryPolicy;
use AxolotlBucketLabs\GHRP\Sync\SynchronizationWorker;
use AxolotlBucketLabs\GHRP\Task\SynchronizationTickTask;
use JsonException;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\protocol\ResourcePacksInfoPacket;
use pocketmine\network\mcpe\protocol\types\resourcepacks\ResourcePackInfoEntry;
use pocketmine\player\PlayerInfo;
use pocketmine\plugin\PluginBase;
use pocketmine\resourcepacks\ResourcePack;
use pmmp\thread\ThreadSafeArray;
use Throwable;
use function array_values;
use function basename;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function preg_match;
use function strtolower;
use function time;
use function usort;
use const JSON_THROW_ON_ERROR;

final class Main extends PluginBase implements Listener{
	private ?Settings $settings = null;
	private ?MetadataStore $metadata = null;
	private ?SynchronizationWorker $worker = null;
	private ?GhrpApi $api = null;
	private ThreadSafeArray $jobQueue;
	private ThreadSafeArray $resultQueue;
	private PackRegistrationRegistry $registrationRegistry;
	/** @var array<string, string> */
	private array $states = [];
	/** @var array<string, true> */
	private array $queued = [];
	/** @var array<string, FileFingerprint> */
	private array $verifiedThisRun = [];
	/** @var array<string, array{fingerprint: string, retryAt: int, failures: int}> */
	private array $retrySchedule = [];
	/** @var array<string, true> */
	private array $remoteDeliveryDisabled = [];
	private int $ticks = 0;

	protected function onEnable() : void{
		$this->saveDefaultConfig();
		$this->jobQueue = new ThreadSafeArray();
		$this->resultQueue = new ThreadSafeArray();
		$this->registrationRegistry = new PackRegistrationRegistry();
		$this->api = new GhrpApi($this);

		try{
			$this->settings = Settings::fromConfig($this->stringKeyedMap($this->getConfig()->getAll()));
			$this->metadata = new MetadataStore($this->getDataFolder() . "metadata.json", $this->settings->repository);
			$this->metadata->load();
		}catch(Throwable $error){
			$this->getLogger()->error("GHRP configuration or synchronization metadata is invalid. Remote delivery remains disabled.");
			$this->getLogger()->debug($error->getMessage());
		}

		if($this->settings?->isReady() === true && $this->metadata !== null){
			$this->worker = new SynchronizationWorker(
				$this->jobQueue,
				$this->resultQueue,
				$this->settings->owner,
				$this->settings->repositoryName,
				$this->settings->token,
				$this->settings->connectTimeout,
				$this->settings->requestTimeout,
				$this->settings->maxRetries
			);
			if(!$this->worker->start()){
				$this->getLogger()->error("The GHRP synchronization thread could not be started. Local resource pack delivery remains enabled.");
				$this->worker = null;
			}
		}elseif($this->settings !== null){
			$this->getLogger()->info("GitHub publication is disabled or no token is configured. Resource packs will use normal server delivery.");
		}

		$this->getServer()->getPluginManager()->registerEvents($this, $this);
		$this->getScheduler()->scheduleRepeatingTask(new SynchronizationTickTask($this), 10);
		$this->discoverPacks();
	}

	protected function onDisable() : void{
		$this->worker?->requestStop();
	}

	public function getApi() : GhrpApi{
		return $this->api ?? throw new \LogicException("The GHRP API is not initialized.");
	}

	public function tick() : void{
		++$this->ticks;
		$this->collectResults();
		if($this->ticks % 200 === 0){
			$this->discoverPacks();
		}
	}

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
		if(strtolower($command->getName()) !== "ghrp"){
			return false;
		}
		if(!$sender->hasPermission("ghrp.command")){
			$sender->sendMessage("You do not have permission to use this command.");
			return true;
		}
		$subcommand = strtolower((string) ($args[0] ?? "status"));
		switch($subcommand){
			case "status":
				$this->sendStatus($sender);
				return true;
			case "sync":
				$count = $this->requestSynchronization(isset($args[1]) ? (string) $args[1] : null);
				$sender->sendMessage("Queued $count resource pack synchronization job(s).");
				return true;
			case "stats":
				$this->sendStats($sender);
				return true;
			default:
				$sender->sendMessage("Usage: /ghrp <status|sync [PACK_UUID]|stats>");
				return true;
		}
	}

	/** @priority HIGHEST */
	public function onDataPacketSend(DataPacketSendEvent $event) : void{
		$targets = $event->getTargets();
		if($event->isCancelled() || count($targets) !== 1){
			return;
		}
		$target = array_values($targets)[0];
		$playerInfo = $target->getPlayerInfo();
		if($playerInfo === null || isset($this->remoteDeliveryDisabled[strtolower($playerInfo->getUuid()->toString())])){
			return;
		}
		$packets = $event->getPackets();
		foreach($packets as $packet){
			if(!$packet instanceof ResourcePacksInfoPacket){
				continue;
			}
			$entries = [];
			foreach($packet->resourcePackEntries as $entry){
				$packId = $entry->getPackId()->toString();
				$url = $this->getVerifiedDownloadUrl($packId);
				$pack = $this->findRegisteredPack($packId);
				$playerEnabled = !isset($this->remoteDeliveryDisabled[strtolower($playerInfo->getUuid()->toString())]);
				if($url === null || $pack === null || !RemoteDeliveryPolicy::shouldAdvertise($url, $this->states[strtolower($packId)] ?? "", $playerEnabled)){
					$entries[] = $entry;
					continue;
				}

				$decision = new PlayerResourcePackCdnEvent($playerInfo, $pack, $url);
				$decision->call();
				if($decision->isCancelled()){
					$entries[] = $entry;
					continue;
				}
				$entries[] = ResourcePackEntryFactory::withDownloadUrl($entry, $url);
			}
			$packet->resourcePackEntries = $entries;
		}
		$event->setPackets($packets);
	}

	public function onPlayerQuit(PlayerQuitEvent $event) : void{
		unset($this->remoteDeliveryDisabled[strtolower($event->getPlayer()->getUniqueId()->toString())]);
	}

	public function registerResourcePack(ResourcePack $pack) : bool{
		$registeredPack = $this->findRegisteredPack($pack->getPackId());
		if($registeredPack === null){
			return false;
		}
		$id = strtolower($pack->getPackId());
		$this->registrationRegistry->register($id);
		$this->retrySchedule[$id] = ["fingerprint" => "", "retryAt" => 0, "failures" => 0];
		$this->requestSynchronization($id);
		return true;
	}

	public function unregisterResourcePack(string $packId) : void{
		$id = strtolower($packId);
		$this->registrationRegistry->unregister($id);
		unset($this->verifiedThisRun[$id]);
		$this->states[$id] = "disabled";
		$this->metadata?->remove($id);
	}

	public function requestSynchronization(?string $packId = null) : int{
		if($this->worker === null || $this->settings === null || !$this->settings->isReady()){
			return 0;
		}
		if($packId !== null){
			$pack = $this->findRegisteredPack($packId);
			return $pack === null ? 0 : (int) $this->queuePack($pack, true);
		}
		return $this->discoverPacks(true);
	}

	/** @return array<string, string>|string|null */
	public function getSynchronizationStatus(?string $packId = null) : array|string|null{
		if($packId !== null){
			return $this->states[strtolower($packId)] ?? null;
		}
		return $this->states;
	}

	public function getVerifiedDownloadUrl(string $packId) : ?string{
		$id = strtolower($packId);
		if($this->settings === null || $this->metadata === null || $this->worker === null || $this->registrationRegistry->isExcluded($id) || ($this->states[$id] ?? "") !== "synced"){
			return null;
		}
		$entry = $this->metadata->get($id);
		$pack = $this->findRegisteredPack($id);
		if($entry === null || $pack === null || !is_string($entry["url"] ?? null) || !is_string($entry["tag"] ?? null) || !is_string($entry["assetName"] ?? null) || !is_array($entry["fingerprint"] ?? null)){
			return null;
		}
		try{
			$currentFingerprint = FileFingerprint::capture($this->getPackPath($pack));
			$syncedFingerprint = FileFingerprint::fromArray($this->stringKeyedMap($entry["fingerprint"]));
			GitHubUrl::validateBrowserDownload($entry["url"], $this->settings->owner, $this->settings->repositoryName, $entry["tag"], $entry["assetName"]);
		}catch(Throwable){
			$this->ensurePackScheduled($id);
			return null;
		}
		if(!$currentFingerprint->matches($syncedFingerprint) || !isset($this->verifiedThisRun[$id]) || !$this->verifiedThisRun[$id]->matches($currentFingerprint)){
			$this->ensurePackScheduled($id);
			return null;
		}
		return $entry["url"];
	}

	public function setPlayerRemoteDeliveryEnabled(string $playerUuid, bool $enabled) : void{
		$id = strtolower($playerUuid);
		if($enabled){
			unset($this->remoteDeliveryDisabled[$id]);
		}else{
			$this->remoteDeliveryDisabled[$id] = true;
		}
	}

	private function discoverPacks(bool $force = false) : int{
		$queued = 0;
		foreach($this->getServer()->getResourcePackManager()->getResourceStack() as $pack){
			if($this->queuePack($pack, $force)){
				++$queued;
			}
		}
		return $queued;
	}

	private function queuePack(ResourcePack $pack, bool $force) : bool{
		if($this->worker === null || $this->settings === null || $this->metadata === null){
			return false;
		}
		$id = strtolower($pack->getPackId());
		try{
			$path = $this->getPackPath($pack);
			$fingerprint = FileFingerprint::capture($path);
		}catch(Throwable $error){
			$this->states[$id] = "unavailable";
			$this->getLogger()->warning("A registered resource pack cannot be synchronized because its archive path is unavailable.");
			$this->getLogger()->debug($error->getMessage());
			return false;
		}
		if(!$this->registrationRegistry->allows($id, $this->settings->selectsPack($id, basename($path)))){
			$this->states[$id] = "disabled";
			return false;
		}
		if(isset($this->queued[$id])){
			return false;
		}
		if(!$force && isset($this->verifiedThisRun[$id]) && $this->verifiedThisRun[$id]->matches($fingerprint)){
			$this->states[$id] = "synced";
			return false;
		}
		$fingerprintKey = json_encode($fingerprint->toArray(), JSON_THROW_ON_ERROR);
		$schedule = $this->retrySchedule[$id] ?? null;
		if(!$force && $schedule !== null && $schedule["fingerprint"] === $fingerprintKey && $schedule["retryAt"] > time()){
			return false;
		}
		try{
			$job = json_encode([
				"id" => $pack->getPackId(),
				"name" => $pack->getPackName(),
				"version" => $pack->getPackVersion(),
				"path" => $path,
				"expectedSize" => $pack->getPackSize(),
				"fingerprint" => $fingerprint->toArray()
			], JSON_THROW_ON_ERROR);
		}catch(JsonException $error){
			$this->states[$id] = "failed";
			$this->getLogger()->warning("The resource pack synchronization request could not be encoded.");
			$this->getLogger()->debug($error->getMessage());
			return false;
		}
		if(count($this->queued) >= 1000){
			$this->states[$id] = "unavailable";
			return false;
		}
		$this->worker->enqueue($job);
		$this->queued[$id] = true;
		$this->states[$id] = "queued";
		$failures = $schedule !== null && $schedule["fingerprint"] === $fingerprintKey ? $schedule["failures"] : 0;
		$this->retrySchedule[$id] = ["fingerprint" => $fingerprintKey, "retryAt" => 0, "failures" => $failures];
		return true;
	}

	private function collectResults() : void{
		if($this->worker === null || $this->metadata === null){
			return;
		}
		foreach($this->worker->drainResults() as $encoded){
			try{
				$result = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
			}catch(JsonException){
				$this->getLogger()->warning("A GHRP synchronization result could not be read.");
				continue;
			}
			if(!is_array($result) || !is_string($result["id"] ?? null)){
				continue;
			}
			$id = strtolower($result["id"]);
			unset($this->queued[$id]);
			if(($result["success"] ?? false) === true && is_array($result["metadata"] ?? null)){
				try{
					$metadata = $this->stringKeyedMap($result["metadata"]);
					$fingerprint = $metadata["fingerprint"] ?? null;
					$downloadUrl = $metadata["url"] ?? null;
					if(!is_array($fingerprint) || !is_string($downloadUrl)){
						throw new \RuntimeException("The synchronization worker returned incomplete metadata.");
					}
					$fingerprint = $this->stringKeyedMap($fingerprint);
					$metadata["fingerprint"] = $fingerprint;
					$this->metadata->set($id, $metadata);
					$this->verifiedThisRun[$id] = FileFingerprint::fromArray($fingerprint);
					$this->states[$id] = "synced";
					$this->retrySchedule[$id] = ["fingerprint" => json_encode($fingerprint, JSON_THROW_ON_ERROR), "retryAt" => 0, "failures" => 0];
					(new PackSynchronizationEvent($result["id"], true, $downloadUrl, null))->call();
					$this->getLogger()->info("Verified GitHub resource pack " . $id . " for direct client downloads.");
				}catch(Throwable $error){
					unset($this->verifiedThisRun[$id]);
					$this->states[$id] = "failed";
					(new PackSynchronizationEvent($result["id"], false, null, $error->getMessage()))->call();
					$this->getLogger()->warning("Verified pack metadata could not be saved. Local server delivery remains enabled.");
					$this->getLogger()->debug($error->getMessage());
				}
				continue;
			}
			$message = is_string($result["message"] ?? null) ? $result["message"] : "Synchronization failed.";
			$this->states[$id] = "failed";
			$previous = $this->retrySchedule[$id] ?? ["fingerprint" => "", "retryAt" => 0, "failures" => 0];
			$failures = min($previous["failures"] + 1, 8);
			$this->retrySchedule[$id] = ["fingerprint" => $previous["fingerprint"], "retryAt" => time() + min(600, 15 * (2 ** $failures)), "failures" => $failures];
			unset($this->verifiedThisRun[$id]);
			(new PackSynchronizationEvent($result["id"], false, null, $message))->call();
			$this->getLogger()->warning("Resource pack " . $id . " was not synchronized. Local server delivery remains enabled.");
			$this->getLogger()->debug($message);
		}
	}

	private function findRegisteredPack(string $packId) : ?ResourcePack{
		foreach($this->getServer()->getResourcePackManager()->getResourceStack() as $pack){
			if(strcasecmp($pack->getPackId(), $packId) === 0){
				return $pack;
			}
		}
		return null;
	}

	private function ensurePackScheduled(string $packId) : void{
		$pack = $this->findRegisteredPack($packId);
		if($pack !== null){
			$this->queuePack($pack, false);
		}
	}

	private function getPackPath(ResourcePack $pack) : string{
		if(!method_exists($pack, "getPath")){
			throw new \RuntimeException("This resource pack implementation does not expose its archive path.");
		}
		$path = call_user_func([$pack, "getPath"]);
		if(!is_string($path)){
			throw new \RuntimeException("This resource pack implementation returned an invalid archive path.");
		}
		return $path;
	}

	/** @param array<array-key, mixed> $values
	 * @return array<string, mixed>
	 */
	private function stringKeyedMap(array $values) : array{
		$map = [];
		foreach($values as $key => $value){
			if(!is_string($key)){
				throw new \RuntimeException("A GHRP configuration or metadata map contains a non-string key.");
			}
			$map[$key] = $value;
		}
		return $map;
	}

	private function sendStatus(CommandSender $sender) : void{
		$counts = [];
		foreach($this->states as $state){
			$counts[$state] = ($counts[$state] ?? 0) + 1;
		}
		$summary = [];
		foreach($counts as $state => $count){
			$summary[] = "$state=$count";
		}
		$sender->sendMessage("GHRP synchronization status: " . ($summary === [] ? "no eligible packs discovered" : implode(", ", $summary)) . ".");
	}

	private function sendStats(CommandSender $sender) : void{
		$entries = $this->metadata?->all() ?? [];
		if($entries === []){
			$sender->sendMessage("GHRP has no verified release asset download counts yet.");
			return;
		}
		$downloadCount = 0;
		foreach($entries as $entry){
			$downloadCount += is_int($entry["downloadCount"] ?? null) ? $entry["downloadCount"] : 0;
		}
		$sender->sendMessage("GitHub reported $downloadCount total release asset downloads at the last successful synchronization.");
	}
}
