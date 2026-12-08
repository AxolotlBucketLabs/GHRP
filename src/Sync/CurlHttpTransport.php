<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use RuntimeException;
use function curl_close;
use function curl_errno;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_setopt_array;
use function fclose;
use function fread;
use function is_resource;
use function strlen;
use function strtolower;
use const CURLINFO_RESPONSE_CODE;
use const CURLOPT_CONNECTTIMEOUT;
use const CURLOPT_CUSTOMREQUEST;
use const CURLOPT_FOLLOWLOCATION;
use const CURLOPT_HEADERFUNCTION;
use const CURLOPT_HTTPHEADER;
use const CURLOPT_NOPROGRESS;
use const CURLOPT_POSTFIELDS;
use const CURLOPT_INFILESIZE;
use const CURLOPT_READFUNCTION;
use const CURLOPT_RETURNTRANSFER;
use const CURLOPT_SSL_VERIFYHOST;
use const CURLOPT_SSL_VERIFYPEER;
use const CURLOPT_TIMEOUT;
use const CURLOPT_UPLOAD;
use const CURLOPT_URL;
use const CURLOPT_USERAGENT;
use const CURLOPT_XFERINFOFUNCTION;
use const CURLOPT_WRITEFUNCTION;

final class CurlHttpTransport implements HttpTransport{
	/** @param callable() : bool $shouldStop */
	public function __construct(private readonly int $connectTimeout, private readonly int $requestTimeout, private $shouldStop){}

	/** @param array<string, string> $headers
	 * @param resource|string|null $body
	 * @param callable(string) : bool|null $onData
	 */
	public function request(string $method, string $url, array $headers = [], mixed $body = null, ?int $bodySize = null, ?callable $onData = null) : HttpResponse{
		$parts = parse_url($url);
		if($parts === false || strtolower($parts["scheme"] ?? "") !== "https" || isset($parts["user"]) || isset($parts["pass"])){
			throw new RuntimeException("The GitHub request URL is invalid.");
		}
		$handle = curl_init($url);
		if($handle === false){
			throw new RuntimeException("A GitHub HTTPS request could not be initialized.");
		}

		$responseHeaders = [];
		$responseBody = "";
		$readFailed = false;
		$responseStatus = 0;
		$options = [
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
			CURLOPT_TIMEOUT => $this->requestTimeout,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_USERAGENT => "GHRP/0.1.0 (+https://github.com/AxolotlBucketLabs/GHRP)",
			CURLOPT_HTTPHEADER => self::formatHeaders($headers),
			CURLOPT_HEADERFUNCTION => static function(\CurlHandle $handle, string $line) use (&$responseHeaders, &$responseStatus) : int{
				$length = strlen($line);
				if(preg_match('/^HTTP\/\S+\s+([0-9]{3})/i', $line, $matches) === 1){
					$responseStatus = (int) $matches[1];
					$responseHeaders = [];
					return $length;
				}
				$separator = strpos($line, ":");
				if($separator !== false){
					$name = strtolower(trim(substr($line, 0, $separator)));
					$value = trim(substr($line, $separator + 1));
					$responseHeaders[$name] = isset($responseHeaders[$name]) ? $responseHeaders[$name] . ", " . $value : $value;
				}
				return $length;
			},
			CURLOPT_WRITEFUNCTION => static function(\CurlHandle $handle, string $chunk) use (&$responseBody, $onData, &$readFailed, &$responseStatus) : int{
				if($onData !== null){
					if($responseStatus < 200 || $responseStatus >= 300){
						return strlen($chunk);
					}
					try{
						return $onData($chunk) ? strlen($chunk) : 0;
					}catch(\Throwable){
						$readFailed = true;
						return 0;
					}
				}
				if(strlen($responseBody) + strlen($chunk) > 2 * 1024 * 1024){
					$readFailed = true;
					return 0;
				}
				$responseBody .= $chunk;
				return strlen($chunk);
			},
			CURLOPT_NOPROGRESS => false,
			CURLOPT_XFERINFOFUNCTION => fn(\CurlHandle $handle, float $downloadSize, float $downloaded, float $uploadSize, float $uploaded) : int => ($this->shouldStop)() ? 1 : 0
		];

		$method = strtoupper($method);
		if($method === ""){
			curl_close($handle);
			throw new RuntimeException("The GitHub request method is invalid.");
		}
		if($body !== null){
			if(is_resource($body)){
				if($bodySize === null || $bodySize < 0){
					curl_close($handle);
					fclose($body);
					throw new RuntimeException("The streamed upload size is invalid.");
				}
				$options[CURLOPT_UPLOAD] = true;
				$options[CURLOPT_CUSTOMREQUEST] = $method;
				$options[CURLOPT_INFILESIZE] = $bodySize;
				/** @param resource $stream */
				$options[CURLOPT_READFUNCTION] = function(\CurlHandle $handle, $stream, int $length) use ($body) : string{
					if(($this->shouldStop)()){
						return "";
					}
					if($length < 1){
						return "";
					}
					$chunk = fread($body, $length);
					return $chunk === false ? "" : $chunk;
				};
			}elseif(is_string($body)){
				$options[CURLOPT_CUSTOMREQUEST] = $method;
				$options[CURLOPT_POSTFIELDS] = $body;
			}else{
				throw new RuntimeException("The GitHub request body has an unsupported type.");
			}
		}else{
			$options[CURLOPT_CUSTOMREQUEST] = $method;
		}

		try{
			if(!curl_setopt_array($handle, $options)){
				throw new RuntimeException("GitHub HTTP request settings could not be applied.");
			}
			$result = curl_exec($handle);
			if($result === false){
				if(($this->shouldStop)()){
					throw new RuntimeException("GitHub synchronization was stopped.");
				}
				if($readFailed){
					throw new RuntimeException("The GitHub response could not be processed safely.");
				}
				throw new TransientHttpException("The GitHub HTTPS request failed with cURL error " . curl_errno($handle) . ".");
			}
			$status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
			return new HttpResponse($status, $responseHeaders, $responseBody);
		} finally{
			curl_close($handle);
			if(is_resource($body)){
				fclose($body);
			}
		}
	}

	/** @param array<string, string> $headers
	 * @return list<string>
	 */
	private static function formatHeaders(array $headers) : array{
		$formatted = [];
		foreach($headers as $name => $value){
			$formatted[] = $name . ": " . $value;
		}
		return $formatted;
	}
}
