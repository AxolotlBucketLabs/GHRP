<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use RuntimeException;
use function array_is_list;
use function ceil;
use function count;
use function hash_init;
use function hash_update;
use function hash_final;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function parse_url;
use function random_int;
use function rawurlencode;
use function round;
use function sleep;
use function strtolower;
use function str_contains;
use function str_starts_with;
use function time;
use function usleep;
use const JSON_THROW_ON_ERROR;

final class GitHubReleasePublisher{
	private const API = "https://api.github.com";
	private const API_VERSION = "2026-03-10";
	private bool $repositoryValidated = false;
	private string $defaultBranch = "main";

	/** @param callable() : bool $shouldStop */
	public function __construct(
		private readonly string $owner,
		private readonly string $repository,
		private readonly string $token,
		private readonly HttpTransport $transport,
		private readonly int $maxRetries,
		private $shouldStop
	){}

	/** @param array<string, mixed> $pack
	 * @return array<string, mixed>
	 */
	public function synchronize(array $pack) : array{
		$packId = $pack["id"] ?? null;
		$packName = $pack["name"] ?? null;
		$packVersion = $pack["version"] ?? null;
		$path = $pack["path"] ?? null;
		$expectedSize = $pack["expectedSize"] ?? null;
		$fingerprint = $pack["fingerprint"] ?? null;
		if(!is_string($packId) || !is_string($packName) || !is_string($packVersion) || !is_string($path) || !is_int($expectedSize) || !is_array($fingerprint)){
			throw new RuntimeException("The registered resource pack synchronization request is incomplete.");
		}

		$snapshot = PackFileSnapshot::create($path, $this->stringKeyedMap($fingerprint), $expectedSize, $this->shouldStop);
		try{
			PackManifestValidator::validate($snapshot->temporaryPath, $packId, $packVersion);
			$this->validateRepository();
			$tag = AssetName::releaseTag($snapshot->sha256);
			$assetName = AssetName::forPack($snapshot->sourceFingerprint->path, $snapshot->sha256);
			$release = $this->getReleaseByTag($tag);
			$created = false;
			if($release === null){
				$createdRelease = $this->createDraft($tag);
				$release = $createdRelease["release"];
				$created = $createdRelease["created"];
			}

			$asset = $created ? null : $this->findVerifiedAsset($release, $tag, $snapshot->sha256, $snapshot->size, $assetName);
			if($asset === null){
				if(($release["draft"] ?? false) !== true){
					throw new RuntimeException("The content-addressed GitHub release exists but has no verifiable asset. It was left unchanged.");
				}
				$asset = $this->uploadIntoDraft($release, $tag, $snapshot, $assetName, $created);
			}

			if(!$snapshot->isSourceUnchanged()){
				throw new RuntimeException("The local resource pack changed during synchronization. Its URL was not enabled.");
			}
			if(($release["draft"] ?? false) === true){
				$release = $this->publishDraft($release);
				$asset = $this->findVerifiedAsset($release, $tag, $snapshot->sha256, $snapshot->size, $assetName);
				if($asset === null){
					throw new RuntimeException("The published GitHub release asset could not be verified.");
				}
			}

			return [
				"sha256" => $snapshot->sha256,
				"size" => $snapshot->size,
				"url" => $asset["browser_download_url"],
				"tag" => $tag,
				"assetId" => $asset["id"],
				"releaseId" => $release["id"],
				"downloadCount" => is_int($asset["download_count"] ?? null) ? $asset["download_count"] : 0,
				"fingerprint" => $snapshot->sourceFingerprint->toArray(),
				"assetName" => $asset["name"]
			];
		} finally{
			$snapshot->delete();
		}
	}

	private function validateRepository() : void{
		if($this->repositoryValidated){
			return;
		}
		$response = $this->requestJson("GET", $this->repoPath());
		if(($response["private"] ?? true) !== false){
			throw new RuntimeException("The resource pack hosting repository must be public.");
		}
		$permissions = $response["permissions"] ?? null;
		if(!is_array($permissions) || ($permissions["push"] ?? false) !== true){
			throw new RuntimeException("The GitHub token needs Contents read and write access to the hosting repository.");
		}
		$this->defaultBranch = is_string($response["default_branch"] ?? null) && $response["default_branch"] !== "" ? $response["default_branch"] : "main";
		$this->repositoryValidated = true;
	}

	/** @return array<string, mixed>|null */
	private function getReleaseByTag(string $tag) : ?array{
		try{
			return $this->stringKeyedMap($this->requestJson("GET", $this->repoPath() . "/releases/tags/" . rawurlencode($tag)));
		}catch(GitHubApiException $error){
			if($error->statusCode === 404){
				return $this->findReleaseByTagInReleasePages($tag);
			}
			throw $error;
		}
	}

	/** @return array<string, mixed>|null */
	private function findReleaseByTagInReleasePages(string $tag) : ?array{
		$matchingReleases = [];
		$page = 1;
		while($page <= 100){
			$records = $this->requestJson("GET", $this->repoPath() . "/releases?per_page=100&page=" . $page);
			if(!array_is_list($records)){
				throw new RuntimeException("GitHub returned an invalid release list.");
			}
			foreach($records as $record){
				if(!is_array($record) || array_is_list($record)){
					continue;
				}
				$release = $this->stringKeyedMap($record);
				if(($release["tag_name"] ?? null) === $tag){
					$matchingReleases[] = $release;
				}
			}
			if(count($records) < 100){
				break;
			}
			++$page;
		}
		if($page > 100 && count($records) === 100){
			throw new RuntimeException("The hosting repository contains too many releases to inspect safely.");
		}
		if($matchingReleases === []){
			return null;
		}
		foreach($matchingReleases as $release){
			if(($release["draft"] ?? false) !== true){
				return $release;
			}
		}
		if(count($matchingReleases) === 1){
			return $matchingReleases[0];
		}
		$sha256 = str_starts_with($tag, "ghrp-sha256-") ? substr($tag, strlen("ghrp-sha256-")) : null;
		if(is_string($sha256) && preg_match('/^[a-f0-9]{64}$/D', $sha256) === 1){
			foreach($matchingReleases as $release){
				$releaseId = $release["id"] ?? null;
				if(!is_int($releaseId)){
					continue;
				}
				foreach($this->listAssets($releaseId) as $asset){
					if(($asset["state"] ?? "uploaded") === "uploaded" && ($asset["digest"] ?? null) === "sha256:" . $sha256){
						return $release;
					}
				}
			}
		}
		return $matchingReleases[0];
	}

	/** @return array{release: array<string, mixed>, created: bool} */
	private function createDraft(string $tag) : array{
		try{
			return ["release" => $this->stringKeyedMap($this->requestJson("POST", $this->repoPath() . "/releases", [
				"tag_name" => $tag,
				"target_commitish" => $this->defaultBranch,
				"name" => "GHRP pack " . substr($tag, -12),
				"body" => "Content-addressed resource pack archive managed by GHRP.",
				"draft" => true,
				"prerelease" => false
			])), "created" => true];
		}catch(GitHubApiException $error){
			if($error->statusCode === 422){
				$existing = $this->getReleaseByTag($tag);
				if($existing !== null){
					return ["release" => $existing, "created" => false];
				}
			}
			throw $error;
		}
	}

	/** @param array<string, mixed> $release
	 * @return array<string, mixed>|null
	 */
	private function findVerifiedAsset(array $release, string $tag, string $sha256, int $size, string $assetName) : ?array{
		$releaseId = $release["id"] ?? null;
		if(!is_int($releaseId)){
			throw new RuntimeException("GitHub returned a release without a numeric ID.");
		}
		$assets = $this->listAssets($releaseId);
		if(($release["draft"] ?? false) === true){
			return $this->findVerifiedDraftAssetInRecords($assets, $assetName, $sha256, $size);
		}
		return $this->findVerifiedAssetInRecords($assets, $tag, $sha256, $size);
	}

	/** @param list<array<string, mixed>> $records
	 * @return array<string, mixed>|null
	 */
	private function findVerifiedDraftAssetInRecords(array $records, string $assetName, string $sha256, int $size) : ?array{
		foreach($records as $asset){
			if(($asset["name"] ?? null) !== $assetName){
				continue;
			}
			if(($asset["state"] ?? "uploaded") !== "uploaded"){
				throw new RuntimeException("The content-addressed release asset upload is still incomplete. Retry synchronization later.");
			}
			if(!is_int($asset["id"] ?? null) || ($asset["size"] ?? null) !== $size || ($asset["digest"] ?? null) !== "sha256:" . $sha256){
				throw new RuntimeException("The content-addressed draft asset could not be verified and was left unchanged.");
			}
			return $asset;
		}
		return null;
	}

	/** @param list<array<string, mixed>> $records
	 * @return array<string, mixed>|null
	 */
	private function findVerifiedAssetInRecords(array $records, string $tag, string $sha256, int $size) : ?array{
		foreach($records as $asset){
			if(($asset["state"] ?? "uploaded") !== "uploaded" || !is_int($asset["id"] ?? null) || !is_int($asset["size"] ?? null) || $asset["size"] !== $size || !is_string($asset["name"] ?? null) || !is_string($asset["browser_download_url"] ?? null)){
				continue;
			}
			if(!$this->assetMatches($asset, $tag, $sha256)){
				continue;
			}
			return $asset;
		}
		return null;
	}

	/** @param array<string, mixed> $asset */
	private function assetMatches(array $asset, string $tag, string $sha256) : bool{
		$name = $asset["name"] ?? null;
		$url = $asset["browser_download_url"] ?? null;
		$size = $asset["size"] ?? null;
		if(!is_string($name) || !is_string($url) || !is_int($size)){
			return false;
		}
		GitHubUrl::validateBrowserDownload($url, $this->owner, $this->repository, $tag, $name);
		$digest = $asset["digest"] ?? null;
		if(is_string($digest)){
			return $digest === "sha256:" . $sha256;
		}
		return $this->verifyPublicAsset($url, $sha256, $size);
	}

	/** @return list<array<string, mixed>> */
	private function listAssets(int $releaseId) : array{
		$assets = [];
		$page = 1;
		while($page <= 100){
			$records = $this->requestJson("GET", $this->repoPath() . "/releases/" . $releaseId . "/assets?per_page=100&page=" . $page);
			if(!array_is_list($records)){
				throw new RuntimeException("GitHub returned an invalid release asset list.");
			}
			foreach($records as $record){
				if(is_array($record) && !array_is_list($record)){
					$assets[] = $this->stringKeyedMap($record);
				}
			}
			if(count($records) < 100){
				return $assets;
			}
			++$page;
		}
		throw new RuntimeException("The release contains too many asset pages to inspect safely.");
	}

	/** @param array<string, mixed> $release
	 * @return array<string, mixed>
	 */
	private function uploadIntoDraft(array $release, string $tag, PackFileSnapshot $snapshot, string $baseName, bool $newlyCreated) : array{
		$releaseId = $release["id"] ?? null;
		$uploadUrlTemplate = $release["upload_url"] ?? null;
		if(!is_int($releaseId) || !is_string($uploadUrlTemplate)){
			throw new RuntimeException("GitHub returned an incomplete draft release.");
		}
		if(!$newlyCreated){
			$assets = $this->listAssets($releaseId);
			$existingAsset = $this->findVerifiedDraftAssetInRecords($assets, $baseName, $snapshot->sha256, $snapshot->size);
			if($existingAsset !== null){
				return $existingAsset;
			}
		}
		$uploaded = $this->uploadAsset($uploadUrlTemplate, $releaseId, $baseName, $snapshot);
		if($uploaded->status === 422){
			$assets = $this->listAssets($releaseId);
			$matching = $this->findVerifiedDraftAssetInRecords($assets, $baseName, $snapshot->sha256, $snapshot->size);
			if($matching !== null){
				return $matching;
			}
			throw new GitHubApiException(422, "GitHub rejected the release asset because that filename already exists but could not be verified.");
		}
		if($uploaded->status !== 201){
			throw new GitHubApiException($uploaded->status, "GitHub did not accept the resource pack asset upload.");
		}
		try{
			$uploadedAsset = json_decode($uploaded->body, true, 512, JSON_THROW_ON_ERROR);
		}catch(\JsonException){
			throw new RuntimeException("GitHub returned a malformed uploaded asset response.");
		}
		if(!is_array($uploadedAsset) || array_is_list($uploadedAsset)){
			throw new RuntimeException("GitHub returned an invalid uploaded asset response.");
		}
		$verifiedAsset = $this->findVerifiedDraftAssetInRecords([$this->stringKeyedMap($uploadedAsset)], $baseName, $snapshot->sha256, $snapshot->size);
		if($verifiedAsset === null){
			throw new RuntimeException("The uploaded GitHub release asset could not be verified.");
		}
		return $verifiedAsset;
	}

	private function uploadAsset(string $uploadUrlTemplate, int $releaseId, string $assetName, PackFileSnapshot $snapshot) : HttpResponse{
		$uploadUrl = preg_replace('/\{\?name,label\}$/D', "", $uploadUrlTemplate);
		if(!is_string($uploadUrl)){
			throw new RuntimeException("GitHub returned an invalid release asset upload destination.");
		}
		$parts = parse_url($uploadUrl);
		$expectedPath = "/repos/" . rawurlencode($this->owner) . "/" . rawurlencode($this->repository) . "/releases/" . $releaseId . "/assets";
		if($parts === false || strtolower($parts["scheme"] ?? "") !== "https" || strtolower($parts["host"] ?? "") !== "uploads.github.com" || isset($parts["user"]) || isset($parts["pass"]) || isset($parts["port"]) && $parts["port"] !== 443 || isset($parts["query"]) || isset($parts["fragment"]) || ($parts["path"] ?? null) !== $expectedPath){
			throw new RuntimeException("GitHub returned an unsafe release asset upload destination.");
		}
		$path = $parts["path"];
		$path .= "?name=" . rawurlencode($assetName);
		$headers = $this->apiHeaders();
		$headers["Content-Type"] = "application/octet-stream";
		$headers["Content-Length"] = (string) $snapshot->size;
		$headers["Expect"] = "";
		return $this->requestWithRetry("POST", "https://uploads.github.com" . $path, $headers, null, $snapshot->size, fn() => fopen($snapshot->temporaryPath, "rb"));
	}

	/** @param array<string, mixed> $release
	 * @return array<string, mixed>
	 */
	private function publishDraft(array $release) : array{
		$releaseId = $release["id"] ?? null;
		if(!is_int($releaseId)){
			throw new RuntimeException("GitHub returned a release without a numeric ID.");
		}
		$published = $this->stringKeyedMap($this->requestJson("PATCH", $this->repoPath() . "/releases/" . $releaseId, ["draft" => false]));
		if(($published["id"] ?? null) !== $releaseId || ($published["draft"] ?? true) !== false){
			throw new RuntimeException("GitHub did not confirm that the resource pack release was published.");
		}
		return $published;
	}

	private function verifyPublicAsset(string $url, string $sha256, int $size) : bool{
		if(!GitHubUrl::isAllowedAssetRedirect($url)){
			return false;
		}
		$hash = hash_init("sha256");
		$received = 0;
		for($redirects = 0; $redirects <= 5; ++$redirects){
			$response = $this->transport->request("GET", $url, ["Accept" => "application/octet-stream"] , null, null, static function(string $chunk) use ($hash, &$received, $size) : bool{
				$received += strlen($chunk);
				if($received > $size){
					return false;
				}
				hash_update($hash, $chunk);
				return true;
			});
			if(in_array($response->status, [301, 302, 303, 307, 308], true)){
				$location = $response->header("location");
				if($location === null || !GitHubUrl::isAllowedAssetRedirect($location)){
					return false;
				}
				$url = $location;
				continue;
			}
			return $response->status === 200 && $received === $size && hash_final($hash) === $sha256;
		}
		return false;
	}

	/** @param array<string, mixed>|null $payload
	 * @return array<array-key, mixed>
	 */
	private function requestJson(string $method, string $path, ?array $payload = null, bool $authenticated = true) : array{
		$headers = $authenticated ? $this->apiHeaders() : ["Accept" => "application/vnd.github+json", "X-GitHub-Api-Version" => self::API_VERSION];
		if($payload !== null){
			$headers["Content-Type"] = "application/json";
		}
		$response = $this->requestWithRetry($method, self::API . $path, $headers, $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
		if($response->status < 200 || $response->status >= 300){
			$requestPath = parse_url($path, PHP_URL_PATH);
			$displayPath = is_string($requestPath) ? $requestPath : "/";
			throw new GitHubApiException($response->status, strtoupper($method) . " " . $displayPath . " returned HTTP " . $response->status . ".");
		}
		try{
			$data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
		}catch(\JsonException){
			throw new RuntimeException("GitHub returned a malformed API response.");
		}
		if(!is_array($data)){
			throw new RuntimeException("GitHub returned an unexpected API response shape.");
		}
		return $data;
	}

	/** @param array<array-key, mixed> $value
	 * @return array<string, mixed>
	 */
	private function stringKeyedMap(array $value) : array{
		$map = [];
		foreach($value as $key => $item){
			if(!is_string($key)){
				throw new RuntimeException("GitHub returned an invalid object response.");
			}
			$map[$key] = $item;
		}
		return $map;
	}

	/** @param array<string, string> $headers
	 * @param resource|string|null $body
	 * @param (callable(): (resource|false))|null $bodyFactory
	 */
	private function requestWithRetry(string $method, string $url, array $headers, mixed $body = null, ?int $bodySize = null, ?callable $bodyFactory = null) : HttpResponse{
		for($attempt = 0; ; ++$attempt){
			if(($this->shouldStop)()){
				throw new RuntimeException("GitHub synchronization was stopped.");
			}
			try{
				if($bodyFactory !== null){
					$requestBody = $bodyFactory();
					if(!is_resource($requestBody)){
						throw new RuntimeException("The local resource pack snapshot could not be reopened for upload.");
					}
				}else{
					$requestBody = $body;
				}
				$response = $this->transport->request($method, $url, $headers, $requestBody, $bodySize);
			}catch(TransientHttpException $error){
				if($attempt >= $this->maxRetries){
					throw $error;
				}
				$this->waitForRetry(0, $attempt);
				continue;
			}
			$retryAfter = self::retryDelay($response);
			if($attempt < $this->maxRetries && self::isRetryable($response, $retryAfter)){
				$this->waitForRetry($retryAfter, $attempt);
				continue;
			}
			return $response;
		}
	}

	private function waitForRetry(int $retryAfter, int $attempt) : void{
		$delayMilliseconds = max($retryAfter * 1000, (1 << $attempt) * 1000 + random_int(0, 500));
		$remaining = $delayMilliseconds * 1000;
		while($remaining > 0){
			if(($this->shouldStop)()){
				throw new RuntimeException("GitHub synchronization was stopped.");
			}
			$chunk = min($remaining, 100000);
			usleep($chunk);
			$remaining -= $chunk;
		}
	}

	private static function isRetryable(HttpResponse $response, int $retryAfter) : bool{
		if($response->status === 429 || $response->status >= 500 || $retryAfter > 0){
			return true;
		}
		if($response->status !== 403){
			return false;
		}
		$remaining = $response->header("x-ratelimit-remaining");
		if($remaining === "0"){
			return true;
		}
		return str_contains(strtolower($response->body), "secondary rate limit") || str_contains(strtolower($response->body), "abuse detection");
	}

	private static function retryDelay(HttpResponse $response) : int{
		$header = $response->header("retry-after");
		if($header !== null && preg_match('/^[0-9]+$/D', $header) === 1){
			return (int) $header;
		}
		if($response->header("x-ratelimit-remaining") === "0"){
			$reset = $response->header("x-ratelimit-reset");
			if($reset !== null && preg_match('/^[0-9]+$/D', $reset) === 1){
				return max(0, (int) $reset - time());
			}
			return 60;
		}
		if($response->status === 403 && (str_contains(strtolower($response->body), "secondary rate limit") || str_contains(strtolower($response->body), "abuse detection"))){
			return 60;
		}
		return 0;
	}

	/** @return array<string, string> */
	private function apiHeaders() : array{
		return [
			"Accept" => "application/vnd.github+json",
			"Authorization" => "Bearer " . $this->token,
			"X-GitHub-Api-Version" => self::API_VERSION
		];
	}

	private function repoPath() : string{
		return "/repos/" . rawurlencode($this->owner) . "/" . rawurlencode($this->repository);
	}
}
