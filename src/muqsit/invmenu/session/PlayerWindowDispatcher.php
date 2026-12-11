<?php

declare(strict_types=1);

namespace muqsit\invmenu\session;

use Closure;
use muqsit\invmenu\InvMenu;
use muqsit\invmenu\InvMenuHandler;
use muqsit\invmenu\session\network\PlayerNetwork;
use pocketmine\block\inventory\BlockInventory;
use pocketmine\inventory\Inventory;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;

final class PlayerWindowDispatcher{

	private ?Closure $task_handler = null;
	private ?Closure $container_open_callback = null;

	/** @var list<Closure(bool) : void> */
	private array $callbacks = [];

	public ?bool $result = null;

	/** @var array{InvMenu, string|null, Closure|null}|null */
	public ?array $after_finalization = null;

	public function __construct(
		readonly public PlayerSession $session,
		readonly public InvMenuInfo $info
	){}

	public function start() : void{
		$this->info->graphic->send($this->session->player, $this->info->graphic_name);
		$this->session->network->waitUntil(PlayerNetwork::DELAY_TYPE_OPERATION, $this->info->graphic->getAnimationDuration(), function(bool $success) : void{
			if($this->result !== null){
				return;
			}
			$inventory = $this->info->menu->getInventory();
			$success = $success && $this->registerContainerOpenCallbacks();
			$success = $success && $this->info->graphic->sendInventory($this->session->player, $inventory);
			if($success){
				$this->session->current = $this->info;
			}else{
				$this->setResult(false);
			}
		});
	}

	private function registerContainerOpenCallbacks() : bool{
		$translator = $this->info->graphic->getNetworkTranslator();
		$callbacks = $this->session->player->getNetworkSession()->getInvManager()?->getContainerOpenCallbacks();
		if($translator === null || $callbacks === null){
			return false;
		}
		$previous = $callbacks->toArray();
		$this->container_open_callback = function(int $window_id, Inventory $inventory) use($translator, $callbacks, $previous) : ?array{
			if($inventory !== $this->info->menu->getInventory()){
				return null;
			}

			$this->info->window_id = $this->session->player->getNetworkSession()->getInvManager()?->getWindowId($inventory);
			$callbacks->remove($this->container_open_callback);
			$this->container_open_callback = null;

			$packets = null;
			foreach($previous as $callback){
				$packets = $callback($window_id, $inventory);
				if($packets !== null){
					break;
				}
			}

			$packets ??= [ContainerOpenPacket::blockInv($window_id, WindowTypes::CONTAINER, $inventory instanceof BlockInventory ?
				BlockPosition::fromVector3($inventory->getHolder()) :
				new BlockPosition(0, 0, 0)
			)];

			foreach($packets as $index => $packet){
				if($packet instanceof ContainerOpenPacket){
					$packets[$index] = $translator->translate($this->session, $this->info, $packet);
				}
			}

			// finish after InventoryManager sends open packet and registers inventory
			$this->task_handler = InvMenuHandler::defer(fn() => $this->setResult($this->session->player->isConnected() && $this->session->current === $this->info));
			return $packets;
		};
		// Take priority over other container open callbacks.
		// PocketMine's default container open callback disallows any BlockInventory
		// from having a custom callback
		$callbacks->clear();
		$callbacks->add($this->container_open_callback, ...$previous);
		return true;
	}

	public function setResult(bool $result) : void{
		if($this->result !== null){
			return;
		}
		$this->result = $result;
		if($this->task_handler !== null){
			($this->task_handler)();
			$this->task_handler = null;
		}
		$player = $this->session->player;
		if($this->container_open_callback !== null){
			$player->getNetworkSession()->getInvManager()?->getContainerOpenCallbacks()->remove($this->container_open_callback);
			$this->container_open_callback = null;
		}
		if(!$result){
			if($this->session->current === $this->info){
				$this->session->current = null;
				if($player->getCurrentWindow() === $this->info->menu->getInventory()){
					$player->removeCurrentWindow();
				}
			}
			if($player->isConnected()){
				$this->info->graphic->remove($player);
			}
		}
		foreach($this->callbacks as $callback){
			$callback($result);
		}
		$this->callbacks = [];
		$this->session->dispatcher = null;
		if($this->after_finalization !== null){
			[$menu, $name, $callback] = $this->after_finalization;
			$this->after_finalization = null;
			if($player->isConnected()){
				$menu->send($player, $name, $callback);
			}elseif($callback !== null){
				$callback(false);
			}
		}
	}

	/**
	 * @param Closure(bool) : void $callback
	 */
	public function addCallback(Closure $callback) : void{
		if($this->result !== null){
			$callback($this->result);
		}else{
			$this->callbacks[] = $callback;
		}
	}

	public function finalize() : void{
		$this->setResult(false);
	}

	public function then(InvMenu $menu, ?string $name, ?Closure $callback) : void{
		if($this->after_finalization !== null && $this->after_finalization[2] !== null){
			$this->after_finalization[2](false);
		}
		$this->after_finalization = [$menu, $name, $callback];
	}
}
