<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use JsonException;
use pmmp\thread\ThreadSafeArray;
use pocketmine\thread\Thread;
use pocketmine\thread\ThreadManager;
use Throwable;
use function count;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use const JSON_THROW_ON_ERROR;

final class SynchronizationWorker extends Thread{
	/** @var ThreadSafeArray<int, string> */
	private ThreadSafeArray $jobs;
	/** @var ThreadSafeArray<int, string> */
	private ThreadSafeArray $results;

	/** @param ThreadSafeArray<int, string> $jobs
	 * @param ThreadSafeArray<int, string> $results
	 */
	public function __construct(
		ThreadSafeArray $jobs,
		ThreadSafeArray $results,
		private string $owner,
		private string $repository,
		private string $token,
		private int $connectTimeout,
		private int $requestTimeout,
		private int $maxRetries
	){
		$this->jobs = $jobs;
		$this->results = $results;
	}

	public function enqueue(string $job) : void{
		$this->jobs->synchronized(function() use ($job) : void{
			$this->jobs[] = $job;
			$this->jobs->notify();
		});
	}

	public function requestStop() : void{
		$this->isKilled = true;
		$this->jobs->synchronized(fn() => $this->jobs->notify());
	}

	/** @return list<string> */
	public function drainResults() : array{
		$results = [];
		$this->results->synchronized(function() use (&$results) : void{
			while(count($this->results) > 0){
				$result = $this->results->shift();
				if(is_string($result)){
					$results[] = $result;
				}
			}
		});
		return $results;
	}

	protected function onRun() : void{
		try{
			$transport = new CurlHttpTransport($this->connectTimeout, $this->requestTimeout, fn() : bool => $this->isKilled);
			$publisher = new GitHubReleasePublisher($this->owner, $this->repository, $this->token, $transport, $this->maxRetries, fn() : bool => $this->isKilled);
			while(!$this->isKilled){
				$job = $this->jobs->synchronized(function() : ?string{
					while(count($this->jobs) === 0 && !$this->isKilled){
						$this->jobs->wait();
					}
					if($this->isKilled){
						return null;
					}
					$value = $this->jobs->shift();
					return is_string($value) ? $value : null;
				});
				if(!is_string($job)){
					continue;
				}
				$this->runJob($publisher, $job);
			}
		} finally{
			ThreadManager::getInstance()->remove($this);
		}
	}

	private function runJob(GitHubReleasePublisher $publisher, string $encodedJob) : void{
		$id = "";
		try{
			$decodedJob = json_decode($encodedJob, true, 512, JSON_THROW_ON_ERROR);
			if(!is_array($decodedJob)){
				throw new JsonException("Synchronization job data is malformed.");
			}
			$job = self::stringKeyedMap($decodedJob);
			if(!is_string($job["id"] ?? null)){
				throw new JsonException("Synchronization job data is malformed.");
			}
			$id = $job["id"];
			$metadata = $publisher->synchronize($job);
			$result = ["id" => $id, "success" => true, "metadata" => $metadata];
		}catch(Throwable $error){
			$result = ["id" => $id, "success" => false, "message" => $error->getMessage()];
		}
		$this->results->synchronized(function() use ($result) : void{
			$this->results[] = json_encode($result, JSON_THROW_ON_ERROR);
			$this->results->notify();
		});
	}

	/** @param array<array-key, mixed> $values
	 * @return array<string, mixed>
	 */
	private static function stringKeyedMap(array $values) : array{
		$map = [];
		foreach($values as $key => $value){
			if(!is_string($key)){
				throw new JsonException("Synchronization job data is malformed.");
			}
			$map[$key] = $value;
		}
		return $map;
	}
}
