<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Tests\Config;

use AxolotlBucketLabs\GHRP\Config\Settings;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase{
	public function testEnvironmentTokenTakesPrecedenceAndEmptyFiltersSelectAll() : void{
		$settings = Settings::fromConfig([
			"github" => ["repository" => "AxolotlBucketLabs/Packs", "token" => "config-secret", "token-env" => "GHRP_TOKEN"],
			"publish-publicly" => true,
			"resource-packs" => [],
			"network" => []
		], static fn(string $name) : string => $name === "GHRP_TOKEN" ? "environment-secret" : "");

		self::assertSame("environment-secret", $settings->token);
		self::assertTrue($settings->isReady());
		self::assertTrue($settings->selectsPack("pack-id", "Everything.zip"));
		self::assertSame(10, $settings->connectTimeout);
		self::assertSame(120, $settings->requestTimeout);
	}

	public function testConfigurationTokenIsUsedWhenEnvironmentValueIsEmpty() : void{
		$settings = Settings::fromConfig([
			"github" => ["repository" => "Owner/Pack", "token" => "configured", "token-env" => "TOKEN"],
			"publish-publicly" => true,
			"resource-packs" => [],
			"network" => []
		], static fn() : string => "");

		self::assertSame("configured", $settings->token);
	}

	public function testSelectionMatchesOnlyConfiguredUuidOrArchiveName() : void{
		$settings = Settings::fromConfig([
			"github" => ["repository" => "Owner/Pack"],
			"publish-publicly" => false,
			"resource-packs" => ["42c840ad-26be-4baf-8803-acf5310a8f48", "textures.zip"],
			"network" => []
		], static fn() : false => false);

		self::assertTrue($settings->selectsPack("42C840AD-26BE-4BAF-8803-ACF5310A8F48", "other.zip"));
		self::assertTrue($settings->selectsPack("other-id", "Textures.ZIP"));
		self::assertFalse($settings->selectsPack("other-id", "other.zip"));
		self::assertFalse($settings->isReady());
	}

	public function testInvalidRepositoryTokenAndTimeoutAreRejected() : void{
		$this->expectException(InvalidArgumentException::class);
		Settings::fromConfig(["github" => ["repository" => "owner/repo/extra"]], static fn() : false => false);
	}

	public function testEnvironmentTokenWithLineBreakIsRejected() : void{
		$this->expectException(InvalidArgumentException::class);
		Settings::fromConfig([
			"github" => ["repository" => "owner/repo", "token" => "", "token-env" => "TOKEN"],
			"publish-publicly" => true,
			"resource-packs" => [],
			"network" => []
		], static fn() : string => "bad\ntoken");
	}

	public function testNetworkTimeoutBoundsAreValidated() : void{
		$this->expectException(InvalidArgumentException::class);
		Settings::fromConfig([
			"github" => ["repository" => "owner/repo"],
			"publish-publicly" => true,
			"resource-packs" => [],
			"network" => ["connect-timeout" => 0]
		], static fn() : false => false);
	}
}
