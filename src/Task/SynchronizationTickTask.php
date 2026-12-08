<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Task;

use AxolotlBucketLabs\GHRP\Main;
use pocketmine\scheduler\Task;

final class SynchronizationTickTask extends Task{
	public function __construct(private readonly Main $plugin){}

	public function onRun() : void{
		$this->plugin->tick();
	}
}
