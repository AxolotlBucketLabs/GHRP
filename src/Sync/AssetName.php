<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use InvalidArgumentException;
use function in_array;
use function preg_match;
use function pathinfo;
use function strtolower;

final class AssetName{
	public static function forPack(string $path, string $sha256) : string{
		if(preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1){
			throw new InvalidArgumentException("A lowercase SHA-256 digest is required for asset naming.");
		}
		$extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
		if(!in_array($extension, ["zip", "mcpack"], true)){
			throw new InvalidArgumentException("The resource pack filename must use ZIP or MCPACK.");
		}
		return "ghrp-" . $sha256 . ".zip";
	}

	public static function releaseTag(string $sha256) : string{
		if(preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1){
			throw new InvalidArgumentException("A lowercase SHA-256 digest is required for release tagging.");
		}
		return "ghrp-sha256-" . $sha256;
	}
}
