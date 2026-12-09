# GHRP (GitHub Resource Packs)

GHRP is a standalone Axolotl-PM plugin that publishes registered Bedrock resource pack archives as assets on a configurable public GitHub Releases repository. After an asset has been verified, GHRP advertises its stable GitHub browser download URL in the Bedrock resource-pack offer. The Minecraft client downloads the archive from GitHub, so the pack transfer does not pass through the Minecraft server.

[![Tests](https://github.com/AxolotlBucketLabs/GHRP/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/AxolotlBucketLabs/GHRP/actions/workflows/tests.yml) [![Build PHAR](https://github.com/AxolotlBucketLabs/GHRP/actions/workflows/build.yml/badge.svg?branch=main)](https://github.com/AxolotlBucketLabs/GHRP/actions/workflows/build.yml) [![License](https://img.shields.io/github/license/AxolotlBucketLabs/GHRP)](LICENSE) [![Discord](https://img.shields.io/discord/1568295845374206052?label=Discord&logo=discord&logoColor=white&color=5865F2)](https://discord.gg/Pk4FrNvHnM)

GHRP does not compile packs. Axolotl-PM and plugins such as ResourcePackManager remain responsible for creating, registering, and stacking resource packs. GHRP discovers the resulting registered ZIP or MCPACK archives and handles publication and delivery.

## Compatibility

- GHRP declares API 5.0.0 as its minimum. Axolotl-PM accepts that minimum on newer API 5.x servers; API 6.x needs a compatibility review and manifest update.
- The supported Axolotl-PM runtime uses PHP 8.4 or newer.
- GHRP accepts standard ZIP and MCPACK archives with a Bedrock `manifest.json` that matches the registered pack UUID and version.
- The PHP runtime requires the `curl`, `hash`, `json`, and `zip` extensions.

The plugin manifest declares Axolotl-PM API 5.0.0 as its minimum. Axolotl-PM treats this as a minimum within API major 5, so newer 5.x servers are accepted without listing every minor version. The implementation is built and statically analyzed against Axolotl-PM 5.52.0 and was loaded on Axolotl-PM 5.51.3 during integration testing. API 5.0.0 itself and future API 5.x releases have not been integration-tested. API 6.x requires a compatibility review and a manifest update. GHRP uses DataPacketSendEvent and the CDN URL field on ResourcePackInfoEntry. It preserves the original pack UUID, version, size, encryption key, subpack name, content ID, and pack feature flags. GHRP does not require ResourcePackManager.

## How it differs from related projects

| Project | Pack handling | Main role |
| --- | --- | --- |
| [GHRP](https://github.com/AxolotlBucketLabs/GHRP) | Publishes registered archives to GitHub Releases in a configurable public repository. It verifies pack content with SHA-256 before advertising an asset URL. | Synchronizes and distributes packs through GitHub Releases. |
| [S3RP](https://github.com/Cosmoverse/S3RP) | Uploads resource packs to an S3-compatible bucket, such as Cloudflare R2, and serves them through its public URL. | Publishes packs to S3 storage. |
| [ResourcePackCdn](https://github.com/presentkim-pm/ResourcePackCdn) | Builds CDN URLs for registered packs in a configured directory. It does not upload or register the packs. | Connects existing pack files to a CDN URL. |
| [ResourcePackManager](https://github.com/AxolotlBucketLabs/ResourcePackManager) | Compiles and registers resource packs with the server. | Creates and manages packs. GHRP can publish its registered packs. |

GHRP is an independent implementation. It does not include code copied from those projects.

## Installation

1. Install Axolotl-PM API 5.x and PHP 8.4 or newer with the required extensions. GHRP declares API 5.0.0 as its minimum.
2. Download GHRP.phar from a GHRP project build artifact or release, or build it with the AxolotlBucketLabs DevTools workflow described below.
3. Put GHRP.phar in the server's plugins directory and start the server once to create plugins/GHRP/config.yml.
4. Configure a dedicated public hosting repository and a fine-grained GitHub token as described below.
5. Set publish-publicly: true only after you have confirmed that every selected pack may be published publicly.
6. Restart the server. GHRP discovers registered packs and synchronizes them in the background.

An empty resource-packs list selects every eligible registered pack. Use UUIDs or archive filenames to select packs explicitly.

## Hosting repository and token

Create a dedicated **public** repository for resource-pack releases. Keep the hosting repository separate from the GHRP source repository. Resource-pack release assets are publicly accessible to anyone with the URL, and repository visibility and releases must remain public for direct client downloads.

Create a fine-grained personal access token restricted to that repository, with **Contents: read and write** permission. Do not grant organization-wide or unrelated repository access. GHRP checks that the configured repository is public and that the token can write to it. Store the token in the server environment when possible:

```powershell
$env:GHRP_GITHUB_TOKEN = "github_pat_..."
```

On Linux, set GHRP_GITHUB_TOKEN in the service manager or process environment. The environment variable named by github.token-env takes precedence over github.token when it is set to a non-empty value. Avoid putting a real token in a checked-in config file or support logs.

GitHub Releases are intended for distributing project release assets. Use a dedicated repository, follow GitHub's current acceptable-use and product terms, and do not treat Releases as unlimited general-purpose object storage. API limits and download availability are controlled by GitHub and can change.

## Configuration

```yaml
github:
  repository: "OWNER/RESOURCE-PACKS"
  token: ""
  token-env: "GHRP_GITHUB_TOKEN"

# Explicit opt-in because published pack contents are public.
publish-publicly: false

# Empty means every eligible registered resource pack.
resource-packs: []

network:
  connect-timeout: 10
  request-timeout: 120
  max-retries: 3
```

The network values are bounded and validated. The default configuration disables publication until publish-publicly is explicitly enabled and a token is configured. Invalid configuration, a missing token, or an unavailable worker leaves normal server delivery enabled.

## Synchronization and release lifecycle

GHRP streams each local archive to a temporary snapshot while computing SHA-256. It checks the source file before and after the snapshot, verifies that the archive's manifest UUID and version still match the registered pack, and uploads the snapshot bytes rather than committing pack files to a Git branch.

Each content digest uses a `ghrp-sha256-<digest>` release tag. GHRP looks up that exact tag, paginates its assets, and reuses only an asset with the expected size and matching GitHub SHA-256 digest. If GitHub does not return a digest for an existing asset, GHRP downloads the public asset to a streaming verifier before reuse. Asset names are safe and contain the full content digest. The REST client sends GitHub API version `2026-03-10`.

When an asset needs to be created, GHRP creates a **draft** release, uploads the raw archive bytes through GitHub's release-asset upload endpoint, checks the resulting asset digest and size, then publishes the release. A retry can resume an incomplete draft. GHRP never replaces or deletes release assets or releases automatically. A published tag is left unchanged if the expected asset cannot be verified.

This content-addressed release strategy works with mutable and immutable release settings. Changed bytes get a new tag, while GHRP reuses verified existing content. Releases and old assets accumulate. Administrators can remove them after confirming that no clients depend on those URLs. GitHub API limits apply. GHRP uses exponential backoff with jitter for transient errors and honors rate-limit and `Retry-After` responses.

## Client delivery and fallback

GHRP adds a CDN URL only to a per-session resource-pack offer when all of these are true:

- GHRP has selected the pack for synchronization.
- The server process has verified the asset and its public browser download URL.
- The registered pack still matches the synchronized local file fingerprint.
- The pack has no synchronization failure or pending job.
- No plugin or player preference has disabled remote delivery.

Otherwise, GHRP leaves the packet entry untouched so Axolotl-PM uses its normal resource-pack transfer. GHRP does not wait for GitHub when a player connects and does not query GitHub once per login. If GitHub is unavailable before an asset has been verified in the current server process, normal server delivery is used.

After a client has received an offer with a GitHub URL and started downloading it, GHRP cannot change that already-sent offer into a server transfer. Transparent mid-download fallback is not supported by this plugin. Real-client redirect, range-request, RakNet, NetherNet, and encrypted-pack behavior should be verified with the manual procedure below before enabling remote delivery broadly.

Resource-pack encryption metadata is preserved in the offer. Encryption is not reliable DRM: clients that can decrypt a pack can access its contents, and publishing the archive makes the encrypted bytes public.

## Administration

The permission ghrp.command defaults to operators.

```sh
/ghrp status
/ghrp sync [PACK_UUID]
/ghrp stats
```

- `/ghrp status` reports local synchronization states.
- `/ghrp sync` queues selected packs for background synchronization.
- `/ghrp stats` displays the last download count returned by GitHub for verified assets. Counts may be stale until a successful sync.

The command handlers do not perform network requests or hash pack contents on the main thread.

## Plugin API

Retrieve the API from the plugin instance and request work without blocking:

```php
use AxolotlBucketLabs\GHRP\Main;
use pocketmine\resourcepacks\ResourcePack;

/** @var Main $ghrp */
$api = $ghrp->getApi();
$api->registerResourcePack($registeredPack); // Pack must already be in Axolotl-PM's resource stack.
$api->requestSynchronization($registeredPack->getPackId());
$status = $api->getSynchronizationStatus($registeredPack->getPackId());
$url = $api->getVerifiedDownloadUrl($registeredPack->getPackId());
$api->setPlayerRemoteDeliveryEnabled($player->getUniqueId()->toString(), false);
```

`registerResourcePack()` opts a registered pack into GHRP even when the config selects a different subset. `unregisterResourcePack()` disables its remote delivery and removes its local synchronization metadata, but does not delete public GitHub assets. Synchronization runs in a dedicated worker thread. Poll status or listen for completion and failure events. API calls do not wait for GitHub.

Listen for `AxolotlBucketLabs\GHRP\Event\PackSynchronizationEvent` to receive success or failure notifications on the main thread. A success event includes the pack UUID and verified download URL. A failure event includes a reason. Listen for `PlayerResourcePackCdnEvent` and cancel it to keep a specific player-pack offer on the server transfer path.

ResourcePackManager remains responsible for compilation and registration. For generated packs, compile and register the pack first, then call registerResourcePack() if you want to opt it in explicitly. Packs already selected by GHRP configuration are discovered automatically, including packs registered after startup.

## Build and development

GHRP uses the [AxolotlBucketLabs DevTools v4.1.3 reusable build workflow](https://github.com/AxolotlBucketLabs/DevTools/blob/ced366aefd00f3023100319bb69bc1d650a91ccc/.github/workflows/build-plugin.yml), pinned to [`ced366a`](https://github.com/AxolotlBucketLabs/DevTools/commit/ced366aefd00f3023100319bb69bc1d650a91ccc). It builds the plugin against Axolotl-PM 5.52.0 with PHP 8.4, runs PHPStan at the maximum level, builds and inspects a standalone PHAR, and uploads the PHAR as a workflow artifact. The workflow does not publish GHRP releases. The tests workflow runs on PHP 8.4 and 8.5.

For local tests:

```sh
composer install
composer validate --strict
composer check
```

The PHPUnit suite uses a queued mock HTTP transport. It does not need a GitHub token or publish assets. PHPStan is run in the DevTools workflow with the matching Axolotl-PM source checkout.

## Manual Bedrock verification

Use a disposable public hosting repository and a test pack whose contents may be published. Test at least one supported Bedrock client against a staging Axolotl-PM server before relying on GitHub delivery:

1. Start with `publish-publicly: false` and confirm normal server pack delivery works.
2. Enable publication, restart the server, and wait until `/ghrp status` reports the pack as synced.
3. Inspect the outbound `ResourcePacksInfoPacket` and confirm the CDN field contains a stable `https://github.com/<owner>/<repo>/releases/download/...` URL. Confirm that the UUID, version, size, encryption key, content ID, and flags match the server's original offer.
4. Connect a Bedrock client and confirm that it downloads the archive from GitHub over HTTPS. Verify that GitHub's redirect chain does not expose a GHRP token or require server-side proxying.
5. Check whether the client follows redirects or sends HTTP Range requests. Confirm that the full pack downloads correctly when the client uses a range request.
6. Repeat the test with RakNet and NetherNet transports where available, and with an encrypted test pack.
7. Cancel `PlayerResourcePackCdnEvent` for a test player. Confirm that the player's offer has no CDN URL and follows normal server delivery.
8. Disable GitHub access before a fresh server start. Confirm that GHRP omits the CDN URL and normal server delivery remains available.

GHRP's automated tests cover the packet-entry metadata copy and redirect validation, but they do not simulate a real Bedrock client or prove redirect, range, transport, or encryption behavior. Record the client/game build, server build, transport, and observed HTTP behavior when validating an upgrade.

## Troubleshooting

| Symptom | Checks |
| --- | --- |
| No packs are synchronized | Check publish-publicly, the token environment variable, github.repository, selected UUIDs or filenames, and /ghrp status. |
| GitHub returns 401 or 403 | Use a fine-grained token for the configured repository with Contents read/write, check token expiration, and check rate-limit headers. |
| GitHub returns 404 | Confirm the repository exists, is public, and the token can access it. |
| Upload is rejected | Check that the archive is a readable ZIP or MCPACK within GitHub's asset-size limit and contains a matching `manifest.json`. Inspect draft releases for incomplete uploads. |
| A pack uses server bandwidth | The pack may be pending, failed, unselected, changed since verification, or remote delivery may have been disabled for that player. Normal server fallback is expected in those cases. |
| A client fails after GitHub delivery starts | Confirm redirects, range behavior, supported HTTPS, and the asset URL from a real client. GHRP cannot switch an already-started transfer back to server delivery. |
| Old assets remain | GHRP preserves old published assets to avoid breaking existing URLs. Review and remove them manually only after checking they are no longer needed. |

## License

GHRP is distributed under the MIT License. See [LICENSE](LICENSE).

## Reference documentation

- Read the [GitHub Releases REST API documentation](https://docs.github.com/en/rest/releases/releases) for release operations.
- Read the [GitHub release assets REST API documentation](https://docs.github.com/en/rest/releases/assets) for asset uploads and metadata.
- Read [About releases](https://docs.github.com/en/repositories/releasing-projects-on-github/about-releases) for release behavior and limits.
- Read the [immutable releases documentation](https://docs.github.com/en/code-security/concepts/supply-chain-security/immutable-releases) for release immutability behavior.
- Review the [Axolotl-PM 5.52.0 source](https://github.com/axolotl-pm/PocketMine-MP/tree/5.52.0) for the supported protocol API.
