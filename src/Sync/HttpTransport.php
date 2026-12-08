<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

interface HttpTransport{
	/**
	 * @param array<string, string> $headers
	 * @param resource|string|null $body
	 * @param callable(string) : bool|null $onData Return false to stop consuming the response body.
	 */
	public function request(string $method, string $url, array $headers = [], mixed $body = null, ?int $bodySize = null, ?callable $onData = null) : HttpResponse;
}
