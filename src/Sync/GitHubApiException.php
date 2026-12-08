<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use RuntimeException;

final class GitHubApiException extends RuntimeException{
	public function __construct(public readonly int $statusCode, string $message){
		parent::__construct($message);
	}
}
