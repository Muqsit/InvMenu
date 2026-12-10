<?php

declare(strict_types=1);

namespace invmenu\test;

use Closure;
use muqsit\invmenu\InvMenuHandler;
use muqsit\invmenu\session\network\handler\ClosurePlayerNetworkHandler;
use muqsit\invmenu\session\network\NetworkStackLatencyEntry;
use pocketmine\plugin\PluginBase;
use pocketmine\YmlServerProperties;

final class TestPlugin extends PluginBase{

	protected function onEnable() : void{
		$cfg = $this->getServer()->getConfigGroup();
		$cfg->setConfigString("level-type", "void");
		$cfg->setConfigInt(YmlServerProperties::CHUNK_GENERATION_POPULATION_QUEUE_SIZE, PHP_INT_MAX);

		InvMenuHandler::register($this);

		InvMenuHandler::getPlayerManager()->network_handler_registry->registerDefault(new ClosurePlayerNetworkHandler(static function(Closure $then) : NetworkStackLatencyEntry{
			$timestamp = mt_rand();
			return new NetworkStackLatencyEntry($timestamp, $then, $timestamp * 1000000);
		}));
	}
}
