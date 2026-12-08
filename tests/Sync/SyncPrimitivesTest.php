<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Tests\Sync;

use AxolotlBucketLabs\GHRP\Api\PackRegistrationRegistry;
use AxolotlBucketLabs\GHRP\Sync\AssetName;
use AxolotlBucketLabs\GHRP\Sync\FileFingerprint;
use AxolotlBucketLabs\GHRP\Sync\GitHubUrl;
use AxolotlBucketLabs\GHRP\Sync\PackFileSnapshot;
use AxolotlBucketLabs\GHRP\Sync\PackManifestValidator;
use AxolotlBucketLabs\GHRP\Sync\RemoteDeliveryPolicy;
use AxolotlBucketLabs\GHRP\Tests\Support\PackFixture;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use function file_get_contents;
use function file_put_contents;
use function hash_file;

final class SyncPrimitivesTest extends TestCase{
	public function testSnapshotStreamsZipAndMcpackContentIntoSha256Identity() : void{
		foreach(["zip", "mcpack"] as $extension){
			$path = PackFixture::create($extension);
			$snapshot = PackFileSnapshot::create($path, FileFingerprint::capture($path)->toArray(), (int) filesize($path));
			try{
				self::assertSame(hash_file("sha256", $path), $snapshot->sha256);
				self::assertSame(file_get_contents($path), file_get_contents($snapshot->temporaryPath));
				self::assertSame($extension, $snapshot->extension);
			} finally{
				$snapshot->delete();
				PackFixture::remove($path);
			}
		}
	}

	public function testChangedResourcePackDoesNotUseAnOldFingerprint() : void{
		$path = PackFixture::create();
		$fingerprint = FileFingerprint::capture($path);
		$oldSize = $fingerprint->size;
		file_put_contents($path, "changed bytes");
		try{
			$this->expectException(RuntimeException::class);
			PackFileSnapshot::create($path, $fingerprint->toArray(), $oldSize);
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testArchiveManifestMustMatchRegisteredIdentity() : void{
		$path = PackFixture::create();
		try{
			PackManifestValidator::validate($path, PackFixture::PACK_ID, PackFixture::PACK_VERSION);
			$this->expectException(RuntimeException::class);
			PackManifestValidator::validate($path, "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa", PackFixture::PACK_VERSION);
		} finally{
			PackFixture::remove($path);
		}
	}

	public function testAssetNamesAreContentOnlySafeAndIncludeTheFullDigest() : void{
		$hash = str_repeat("a", 64);
		self::assertSame("ghrp-$hash.zip", AssetName::forPack("/resource packs/My Server Pack.zip", $hash));
		self::assertSame("ghrp-sha256-$hash", AssetName::releaseTag($hash));
		self::assertSame("ghrp-$hash.zip", AssetName::forPack("Pack.mcpack", $hash));
	}

	public function testStableBrowserUrlIsValidatedAndRedirectHostsAreRestricted() : void{
		$url = "https://github.com/Owner/Packs/releases/download/ghrp-sha256-test/pack%20one.zip";
		self::assertTrue(GitHubUrl::isBrowserDownload($url, "owner", "packs", "ghrp-sha256-test", "pack one.zip"));
		self::assertFalse(GitHubUrl::isBrowserDownload("https://release-assets.githubusercontent.com/signed?token=secret", "Owner", "Packs", "tag", "asset.zip"));
		self::assertTrue(GitHubUrl::isAllowedAssetRedirect("https://release-assets.githubusercontent.com/asset?sig=private"));
		self::assertFalse(GitHubUrl::isAllowedAssetRedirect("http://release-assets.githubusercontent.com/asset"));
		self::assertFalse(GitHubUrl::isAllowedAssetRedirect("https://example.com/asset"));
	}

	public function testRuntimeRegistrationAndUnregistrationOnlyAffectTheLocalDistributionSet() : void{
		$registry = new PackRegistrationRegistry();
		self::assertFalse($registry->allows("pack-id", false));
		self::assertTrue($registry->allows("pack-id", true));
		$registry->register("PACK-ID");
		self::assertTrue($registry->allows("pack-id", false));
		$registry->unregister("pack-id");
		self::assertFalse($registry->allows("pack-id", true));
		$registry->register("pack-id");
		self::assertTrue($registry->allows("pack-id", false));
	}

	public function testFallbackKeepsUnverifiedPendingAndDisabledPlayersOnServerDelivery() : void{
		$url = "https://github.com/Owner/Packs/releases/download/tag/pack.zip";
		self::assertTrue(RemoteDeliveryPolicy::shouldAdvertise($url, "synced", true));
		self::assertFalse(RemoteDeliveryPolicy::shouldAdvertise(null, "synced", true));
		self::assertFalse(RemoteDeliveryPolicy::shouldAdvertise($url, "queued", true));
		self::assertFalse(RemoteDeliveryPolicy::shouldAdvertise($url, "failed", true));
		self::assertFalse(RemoteDeliveryPolicy::shouldAdvertise($url, "synced", false));
		self::assertFalse(RemoteDeliveryPolicy::shouldAdvertise("http://github.com/asset", "synced", true));
	}
}
