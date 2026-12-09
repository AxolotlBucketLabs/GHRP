<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Tests\Sync;

use AxolotlBucketLabs\GHRP\Sync\AssetName;
use AxolotlBucketLabs\GHRP\Sync\FileFingerprint;
use AxolotlBucketLabs\GHRP\Sync\GitHubApiException;
use AxolotlBucketLabs\GHRP\Sync\GitHubReleasePublisher;
use AxolotlBucketLabs\GHRP\Sync\HttpResponse;
use AxolotlBucketLabs\GHRP\Sync\PackFileSnapshot;
use AxolotlBucketLabs\GHRP\Tests\Support\PackFixture;
use AxolotlBucketLabs\GHRP\Tests\Support\QueueHttpTransport;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use function array_filter;
use function array_map;
use function count;
use function file_get_contents;
use function file_put_contents;
use function hash_file;
use function json_encode;
use function str_repeat;
use const JSON_THROW_ON_ERROR;

final class GitHubReleasePublisherTest extends TestCase{
	private const OWNER = "Owner";
	private const REPOSITORY = "Packs";
	private const TOKEN = "github_pat_test_secret";

	public function testVerifiedExistingAssetIsReusedWithoutUploading() : void{
		$path = PackFixture::create();
		try{
			$hash = hash_file("sha256", $path);
			$tag = AssetName::releaseTag($hash);
			$asset = $this->asset(42, $path, $hash, (int) filesize($path), $tag, 73);
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(200, $this->repositoryResponse()));
			$transport->queue($this->response(200, ["id" => 9, "draft" => false, "immutable" => true, "upload_url" => "https://uploads.github.com/repos/Owner/Packs/releases/9/assets{?name,label}"]));
			$transport->queue($this->response(200, [$asset]));

			$result = $this->publisher($transport)->synchronize(PackFixture::job($path));

			self::assertSame($hash, $result["sha256"]);
			self::assertSame(73, $result["downloadCount"]);
			self::assertSame($asset["browser_download_url"], $result["url"]);
			self::assertSame(3, count($transport->requests));
			self::assertSame([], array_filter($transport->requests, static fn(array $request) : bool => $request["method"] === "POST"));
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testChangedPackCreatesDraftUploadsRawBytesVerifiesAndPublishes() : void{
		$path = PackFixture::create("zip", "changed archive bytes");
		try{
			$job = PackFixture::job($path);
			$hash = hash_file("sha256", $path);
			$tag = AssetName::releaseTag($hash);
			$name = AssetName::forPack($path, $hash);
			$asset = $this->asset(45, $path, $hash, (int) filesize($path), $tag);
			$draftAsset = $asset;
			$draftAsset["browser_download_url"] = "https://github.com/Owner/Packs/releases/download/untagged-draft/" . $name;
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(200, $this->repositoryResponse()));
			$transport->queue($this->response(404, ["message" => "Not Found"]));
			$transport->queue($this->response(200, []));
			$transport->queue($this->response(201, ["id" => 15, "draft" => true, "upload_url" => "https://uploads.github.com/repos/Owner/Packs/releases/15/assets{?name,label}"]));
			$transport->queue($this->response(201, $draftAsset));
			$transport->queue($this->response(200, ["id" => 15, "draft" => false]));
			$transport->queue($this->response(200, [$asset]));

			$result = $this->publisher($transport)->synchronize($job);

			$uploadRequests = array_values(array_filter($transport->requests, static fn(array $request) : bool => str_contains($request["url"], "uploads.github.com")));
			self::assertCount(1, $uploadRequests);
			self::assertSame("POST", $uploadRequests[0]["method"]);
			self::assertSame(file_get_contents($path), $uploadRequests[0]["body"]);
			self::assertSame((string) filesize($path), $uploadRequests[0]["headers"]["Content-Length"]);
			self::assertStringContainsString($hash, $tag . $name . $result["url"]);
			$assetListRequests = array_values(array_filter($transport->requests, static fn(array $request) : bool => str_contains($request["url"], "/assets?per_page=100&page=")));
			self::assertCount(1, $assetListRequests);
			self::assertArrayHasKey("Authorization", $assetListRequests[0]["headers"]);
			$releaseCreation = array_values(array_filter($transport->requests, static fn(array $request) : bool => $request["method"] === "POST" && str_contains($request["url"], "/releases")))[0];
			self::assertSame(true, json_decode($releaseCreation["body"], true, 512, JSON_THROW_ON_ERROR)["draft"]);
			self::assertSame("PATCH", $transport->requests[count($transport->requests) - 2]["method"]);
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testDraftReleaseHiddenFromTagEndpointIsFoundByPaginatedReleaseList() : void{
		$path = PackFixture::create();
		try{
			$hash = hash_file("sha256", $path);
			$tag = AssetName::releaseTag($hash);
			$asset = $this->asset(46, $path, $hash, (int) filesize($path), $tag);
			$firstPage = [];
			for($index = 0; $index < 100; ++$index){
				$firstPage[] = ["id" => $index + 100, "tag_name" => "unrelated-$index"];
			}
			$draftWithoutAsset = ["id" => 16, "draft" => true, "tag_name" => $tag, "upload_url" => "https://uploads.github.com/repos/Owner/Packs/releases/16/assets{?name,label}"];
			$draftWithAsset = ["id" => 17, "draft" => true, "tag_name" => $tag, "upload_url" => "https://uploads.github.com/repos/Owner/Packs/releases/17/assets{?name,label}"];
			$draftAsset = $asset;
			$draftAsset["browser_download_url"] = "https://github.com/Owner/Packs/releases/download/untagged-draft/" . $asset["name"];
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(200, $this->repositoryResponse()));
			$transport->queue($this->response(404, ["message" => "Not Found"]));
			$transport->queue($this->response(200, $firstPage));
			$transport->queue($this->response(200, [$draftWithoutAsset, $draftWithAsset]));
			$transport->queue($this->response(200, []));
			$transport->queue($this->response(200, [$draftAsset]));
			$transport->queue($this->response(200, [$draftAsset]));
			$transport->queue($this->response(200, ["id" => 17, "draft" => false]));
			$transport->queue($this->response(200, [$asset]));

			$result = $this->publisher($transport)->synchronize(PackFixture::job($path));

			self::assertSame($asset["browser_download_url"], $result["url"]);
			self::assertSame(17, $result["releaseId"]);
			self::assertSame([], array_filter($transport->requests, static fn(array $request) : bool => $request["method"] === "POST" && $request["url"] === "https://api.github.com/repos/Owner/Packs/releases"));
			$releasePages = array_values(array_filter($transport->requests, static fn(array $request) : bool => str_contains($request["url"], "/releases?per_page=100&page=")));
			self::assertCount(2, $releasePages);
			self::assertStringEndsWith("page=2", $releasePages[1]["url"]);
			$assetListRequests = array_values(array_filter($transport->requests, static fn(array $request) : bool => str_contains($request["url"], "/assets?per_page=100&page=")));
			self::assertArrayHasKey("Authorization", $assetListRequests[0]["headers"]);
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testAConcurrentUploadConflictReusesTheAssetInsteadOfUploadingTwice() : void{
		$path = PackFixture::create();
		try{
			$job = PackFixture::job($path);
			$hash = hash_file("sha256", $path);
			$tag = AssetName::releaseTag($hash);
			$asset = $this->asset(51, $path, $hash, (int) filesize($path), $tag);
			$draftAsset = $asset;
			$draftAsset["browser_download_url"] = "https://github.com/Owner/Packs/releases/download/untagged-draft/" . $asset["name"];
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(200, $this->repositoryResponse()));
			$transport->queue($this->response(200, ["id" => 25, "draft" => true, "upload_url" => "https://uploads.github.com/repos/Owner/Packs/releases/25/assets{?name,label}"]));
			$transport->queue($this->response(200, []));
			$transport->queue($this->response(200, []));
			$transport->queue($this->response(422, ["message" => "already_exists"]));
			$transport->queue($this->response(200, [$draftAsset]));
			$transport->queue($this->response(200, ["id" => 25, "draft" => false]));
			$transport->queue($this->response(200, [$asset]));

			$result = $this->publisher($transport)->synchronize($job);

			self::assertSame($asset["browser_download_url"], $result["url"]);
			self::assertCount(1, array_filter($transport->requests, static fn(array $request) : bool => $request["method"] === "POST" && str_contains($request["url"], "uploads.github.com")));
			self::assertSame([], array_filter($transport->requests, static fn(array $request) : bool => $request["method"] === "DELETE"));
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testAssetPaginationFindsAVerifiedAssetOnTheNextPage() : void{
		$path = PackFixture::create();
		try{
			$hash = hash_file("sha256", $path);
			$tag = AssetName::releaseTag($hash);
			$firstPage = [];
			for($index = 0; $index < 100; ++$index){
				$firstPage[] = ["id" => $index + 1, "name" => "unrelated-$index.zip", "size" => 1];
			}
			$asset = $this->asset(101, $path, $hash, (int) filesize($path), $tag);
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(200, $this->repositoryResponse()));
			$transport->queue($this->response(200, ["id" => 2, "draft" => false]));
			$transport->queue($this->response(200, $firstPage));
			$transport->queue($this->response(200, [$asset]));

			$result = $this->publisher($transport)->synchronize(PackFixture::job($path));

			self::assertSame($asset["browser_download_url"], $result["url"]);
			$assetPages = array_values(array_filter($transport->requests, static fn(array $request) : bool => str_contains($request["url"], "/assets?per_page=100&page=")));
			self::assertCount(2, $assetPages);
			self::assertStringEndsWith("page=2", $assetPages[1]["url"]);
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testMissingRemoteDigestIsVerifiedWithoutForwardingCredentialsOrSavingRedirectUrl() : void{
		$path = PackFixture::create();
		try{
			$hash = hash_file("sha256", $path);
			$tag = AssetName::releaseTag($hash);
			$asset = $this->asset(87, $path, $hash, (int) filesize($path), $tag);
			unset($asset["digest"]);
			$signedUrl = "https://release-assets.githubusercontent.com/file?token=temporary-secret";
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(200, $this->repositoryResponse()));
			$transport->queue($this->response(200, ["id" => 2, "draft" => false]));
			$transport->queue($this->response(200, [$asset]));
			$transport->queue($this->response(302, "", ["location" => $signedUrl]));
			$transport->queue($this->response(200, file_get_contents($path)));

			$result = $this->publisher($transport)->synchronize(PackFixture::job($path));

			self::assertSame($asset["browser_download_url"], $result["url"]);
			self::assertStringNotContainsString("temporary-secret", $result["url"]);
			$publicRequests = array_values(array_filter($transport->requests, static fn(array $request) : bool => str_contains($request["url"], "release-assets.githubusercontent.com") || str_contains($request["url"], "github.com/Owner/Packs/releases/download")));
			self::assertCount(2, $publicRequests);
			foreach($publicRequests as $request){
				self::assertArrayNotHasKey("Authorization", $request["headers"]);
			}
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testIncompletePublishedReleaseIsLeftUnchanged() : void{
		$path = PackFixture::create();
		try{
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(200, $this->repositoryResponse()));
			$transport->queue($this->response(200, ["id" => 14, "draft" => false]));
			$transport->queue($this->response(200, []));
			try{
				$this->publisher($transport)->synchronize(PackFixture::job($path));
				self::fail("A published release without a verified asset must not be changed.");
			}catch(RuntimeException $error){
				self::assertStringContainsString("left unchanged", $error->getMessage());
			}
			self::assertSame([], array_filter($transport->requests, static fn(array $request) : bool => in_array($request["method"], ["POST", "PATCH", "DELETE"], true)));
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testRateLimitResponseIsRetriedAndUploadFailureIsReported() : void{
		$path = PackFixture::create();
		try{
			$hash = hash_file("sha256", $path);
			$tag = AssetName::releaseTag($hash);
			$asset = $this->asset(28, $path, $hash, (int) filesize($path), $tag);
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(429, ["message" => "rate limit"], ["retry-after" => "0"]));
			$transport->queue($this->response(200, $this->repositoryResponse()));
			$transport->queue($this->response(200, ["id" => 8, "draft" => false]));
			$transport->queue($this->response(200, [$asset]));
			$this->publisher($transport, 1)->synchronize(PackFixture::job($path));
			$repoReads = array_filter($transport->requests, static fn(array $request) : bool => $request["method"] === "GET" && str_ends_with($request["url"], "/repos/Owner/Packs"));
			self::assertCount(2, $repoReads);
		} finally{
			PackFixture::remove($path);
		}

		$path = PackFixture::create();
		try{
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(200, $this->repositoryResponse()));
			$transport->queue($this->response(404, ["message" => "Not Found"]));
			$transport->queue($this->response(200, []));
			$transport->queue($this->response(201, ["id" => 20, "draft" => true, "upload_url" => "https://uploads.github.com/repos/Owner/Packs/releases/20/assets{?name,label}"]));
			$transport->queue($this->response(500, ["message" => "upstream failure"]));
			try{
				$this->publisher($transport)->synchronize(PackFixture::job($path));
				self::fail("The failed upload should not produce a verified result.");
			}catch(GitHubApiException $error){
				self::assertSame(500, $error->statusCode);
			}
			self::assertSame([], array_filter($transport->requests, static fn(array $request) : bool => in_array($request["method"], ["PATCH", "DELETE"], true)));
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testLocalPackMutationDuringUploadPreventsPublishing() : void{
		$path = PackFixture::create();
		try{
			$job = PackFixture::job($path);
			$originalContent = file_get_contents($path);
			self::assertIsString($originalContent);
			$originalModifiedAt = (int) filemtime($path);
			$hash = hash_file("sha256", $path);
			$tag = AssetName::releaseTag($hash);
			$asset = $this->asset(52, $path, $hash, (int) filesize($path), $tag);
			$draftAsset = $asset;
			$draftAsset["browser_download_url"] = "https://github.com/Owner/Packs/releases/download/untagged-draft/" . $asset["name"];
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(200, $this->repositoryResponse()));
			$transport->queue($this->response(404, ["message" => "Not Found"]));
			$transport->queue($this->response(200, []));
			$transport->queue($this->response(201, ["id" => 19, "draft" => true, "upload_url" => "https://uploads.github.com/repos/Owner/Packs/releases/19/assets{?name,label}"]));
			$mutationRan = false;
			$transport->queue(function(string $method, string $url) use ($path, $originalContent, $originalModifiedAt, $draftAsset, &$mutationRan) : HttpResponse{
				$mutationRan = true;
				file_put_contents($path, str_repeat("x", strlen($originalContent)));
				touch($path, $originalModifiedAt);
				return $this->response(201, $draftAsset);
			});

			$this->expectException(RuntimeException::class);
			try{
				$this->publisher($transport)->synchronize($job);
			} finally{
				self::assertTrue($mutationRan);
				self::assertCount(1, array_filter($transport->requests, static fn(array $request) : bool => str_contains($request["url"], "uploads.github.com")));
				self::assertSame([], array_filter($transport->requests, static fn(array $request) : bool => $request["method"] === "PATCH"));
				PackFixture::remove($path);
			}
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testApiErrorsDoNotReflectTheGitHubToken() : void{
		$path = PackFixture::create();
		try{
			$transport = new QueueHttpTransport();
			$transport->queue($this->response(401, ["message" => self::TOKEN]));
			try{
				$this->publisher($transport)->synchronize(PackFixture::job($path));
				self::fail("Invalid credentials must fail synchronization.");
			}catch(GitHubApiException $error){
				self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
			}
			self::assertSame("Bearer " . self::TOKEN, $transport->requests[0]["headers"]["Authorization"]);
		} finally{
			PackFixture::remove($path);
		}
	}

	private function publisher(QueueHttpTransport $transport, int $retries = 0) : GitHubReleasePublisher{
		return new GitHubReleasePublisher(self::OWNER, self::REPOSITORY, self::TOKEN, $transport, $retries, static fn() : bool => false);
	}

	private function repositoryResponse() : array{
		return ["private" => false, "default_branch" => "main", "permissions" => ["push" => true]];
	}

	private function asset(int $id, string $path, string $hash, int $size, string $tag, int $downloads = 0) : array{
		$name = AssetName::forPack($path, $hash);
		return [
			"id" => $id,
			"name" => $name,
			"size" => $size,
			"digest" => "sha256:" . $hash,
			"browser_download_url" => "https://github.com/Owner/Packs/releases/download/" . $tag . "/" . rawurlencode($name),
			"download_count" => $downloads,
			"state" => "uploaded"
		];
	}

	private function response(int $status, array|string $body, array $headers = []) : HttpResponse{
		return new HttpResponse($status, $headers, is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));
	}
}
