<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use RuntimeException;
use function parse_url;
use function rawurlencode;
use function array_slice;
use function count;
use function explode;
use function in_array;
use function is_string;
use function strcasecmp;
use function strtolower;

final class GitHubUrl{
	public static function isBrowserDownload(string $url, string $owner, string $repository, string $tag, string $assetName) : bool{
		$parts = parse_url($url);
		if($parts === false || strtolower($parts["scheme"] ?? "") !== "https" || strtolower($parts["host"] ?? "") !== "github.com" || isset($parts["user"]) || isset($parts["pass"]) || (isset($parts["port"]) && $parts["port"] !== 443) || isset($parts["query"]) || isset($parts["fragment"])){
			return false;
		}
		$expectedPath = "/" . rawurlencode($owner) . "/" . rawurlencode($repository) . "/releases/download/" . rawurlencode($tag) . "/" . rawurlencode($assetName);
		$path = $parts["path"] ?? null;
		if(!is_string($path)){
			return false;
		}
		$pathParts = explode("/", $path);
		$expectedParts = explode("/", $expectedPath);
		if(count($pathParts) !== count($expectedParts)){
			return false;
		}
		return strcasecmp($pathParts[1], $expectedParts[1]) === 0 && strcasecmp($pathParts[2], $expectedParts[2]) === 0 && array_slice($pathParts, 3) === array_slice($expectedParts, 3);
	}

	public static function validateBrowserDownload(string $url, string $owner, string $repository, string $tag, string $assetName) : void{
		if(!self::isBrowserDownload($url, $owner, $repository, $tag, $assetName)){
			throw new RuntimeException("GitHub returned an unexpected public release asset URL.");
		}
	}

	public static function isAllowedAssetRedirect(string $url) : bool{
		$parts = parse_url($url);
		if($parts === false || strtolower($parts["scheme"] ?? "") !== "https" || isset($parts["user"]) || isset($parts["pass"]) || (isset($parts["port"]) && $parts["port"] !== 443)){
			return false;
		}
		return in_array(strtolower($parts["host"] ?? ""), ["github.com", "release-assets.githubusercontent.com", "objects.githubusercontent.com"], true);
	}
}
