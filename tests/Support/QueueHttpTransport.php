<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Tests\Support;

use AxolotlBucketLabs\GHRP\Sync\HttpResponse;
use AxolotlBucketLabs\GHRP\Sync\HttpTransport;
use RuntimeException;
use function array_shift;
use function fclose;
use function is_callable;
use function is_resource;
use function stream_get_contents;

final class QueueHttpTransport implements HttpTransport{
	/** @var list<HttpResponse|callable(string, string, array<string, string>, mixed, ?int): HttpResponse> */
	private array $responses = [];
	/** @var list<array{method: string, url: string, headers: array<string, string>, body: mixed, bodySize: ?int}> */
	public array $requests = [];

	public function queue(HttpResponse|callable $response) : void{
		$this->responses[] = $response;
	}

	public function request(string $method, string $url, array $headers = [], mixed $body = null, ?int $bodySize = null, ?callable $onData = null) : HttpResponse{
		$bodyData = $body;
		if(is_resource($body)){
			$bodyData = stream_get_contents($body);
			fclose($body);
		}
		$this->requests[] = ["method" => $method, "url" => $url, "headers" => $headers, "body" => $bodyData, "bodySize" => $bodySize];
		$response = array_shift($this->responses);
		if($response === null){
			throw new RuntimeException("The fake HTTP response queue is empty for $method $url.");
		}
		if(is_callable($response)){
			$response = $response($method, $url, $headers, $bodyData, $bodySize);
		}
		if($onData !== null && $response->status >= 200 && $response->status < 300 && !$onData($response->body)){
			throw new RuntimeException("The fake response consumer rejected its body.");
		}
		return $response;
	}
}
