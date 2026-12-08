<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Event;

use pocketmine\event\Event;

/** Fired on the main thread after a queued pack synchronization succeeds or fails. */
final class PackSynchronizationEvent extends Event{
	public function __construct(
		private readonly string $packId,
		private readonly bool $successful,
		private readonly ?string $downloadUrl,
		private readonly ?string $failureReason
	){}

	public function getPackId() : string{
		return $this->packId;
	}

	public function isSuccessful() : bool{
		return $this->successful;
	}

	public function getDownloadUrl() : ?string{
		return $this->downloadUrl;
	}

	public function getFailureReason() : ?string{
		return $this->failureReason;
	}
}
