<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use function str_starts_with;

final class RemoteDeliveryPolicy{
	public static function shouldAdvertise(?string $url, string $state, bool $playerEnabled) : bool{
		return $url !== null && str_starts_with($url, "https://github.com/") && $state === "synced" && $playerEnabled;
	}
}
