<?php

declare(strict_types=1);

namespace muqsit\invmenu;

use muqsit\invmenu\session\network\PlayerNetwork;
use muqsit\invmenu\session\PlayerManager;
use muqsit\invmenu\type\graphic\VirtualInvMenuGraphic;
use pocketmine\event\inventory\InventoryCloseEvent;
use pocketmine\event\inventory\InventoryTransactionEvent;
use pocketmine\event\Listener;
use pocketmine\event\server\DataPacketDecodeEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\inventory\transaction\action\SlotChangeAction;
use pocketmine\network\mcpe\InventoryManager;
use pocketmine\network\mcpe\protocol\ContainerClosePacket;
use pocketmine\network\mcpe\protocol\ItemStackRequestPacket;
use pocketmine\network\mcpe\protocol\ItemStackResponsePacket;
use pocketmine\network\mcpe\protocol\NetworkStackLatencyPacket;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerUIIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequestSlotInfo;
use pocketmine\network\mcpe\protocol\types\VirtualContainerCloseCause;
use pocketmine\network\mcpe\protocol\types\VirtualContainerCloseRequestKind;
use pocketmine\network\mcpe\protocol\VirtualContainerClosePacket;
use pocketmine\utils\Binary;
use ReflectionClass;
use ReflectionProperty;
use function count;
use function spl_object_id;

final class InvMenuEventHandler implements Listener{

	readonly private ReflectionProperty $_fcn_container_id;

	/** @var array<int, int> */
	private array $closing_vcs = [];
	
	public function __construct(
		readonly private PlayerManager $player_manager
	){
		$this->_fcn_container_id = new ReflectionProperty(FullContainerName::class, "containerId");
	}

	/**
	 * @param DataPacketDecodeEvent $event
	 * @priority NORMAL
	 * @handleCancelled
	 */
	public function onDataPacketDecode(DataPacketDecodeEvent $event) : void{
		static $packets = [
			NetworkStackLatencyPacket::NETWORK_ID => true,
			VirtualContainerClosePacket::NETWORK_ID => true
		];
		if(isset($packets[$event->getPacketId()])){
			$event->uncancel();
		}
	}

	/**
	 * @param DataPacketReceiveEvent $event
	 * @priority NORMAL
	 */
	public function onDataPacketReceive(DataPacketReceiveEvent $event) : void{
		$packet = $event->getPacket();
		if($packet instanceof VirtualContainerClosePacket){
			$event->cancel();
			if($packet->getKind() === VirtualContainerCloseRequestKind::CLOSED){
				$origin = $event->getOrigin();
				$id = $packet->getSessionId();
				$this->closing_vcs[spl_object_id($origin)] = $id;
				try{
					$origin->getInvManager()?->onClientRemoveWindow($id);
				}finally{
					unset($this->closing_vcs[spl_object_id($origin)]);
				}
			}
		}elseif($packet instanceof ItemStackRequestPacket){
			$player = $event->getOrigin()->getPlayer();
			if($player !== null && $this->player_manager->getNullable($player)?->current?->graphic instanceof VirtualInvMenuGraphic){
				foreach($packet->getRequests() as $request){
					foreach($request->getActions() as $action){
						static $_action_properties = [];
						$_properties = ($_action_properties[$action::class] ??= (new ReflectionClass($action))->getProperties());
						foreach($_properties as $property){
							$value = $property->getValue($action);
							if($value instanceof ItemStackRequestSlotInfo){
								$name = $value->getContainerName();
								if($name->getContainerId() === ContainerUIIds::VIRTUAL_CONTAINER){
									$this->_fcn_container_id->setValue($name, ContainerUIIds::LEVEL_ENTITY);
								}
							}
						}
					}
				}
			}
		}elseif($packet instanceof NetworkStackLatencyPacket){
			$player = $event->getOrigin()->getPlayer();
			if($player !== null){
				$this->player_manager->getNullable($player)?->network->notify($packet->timestamp);
			}
		}elseif($packet instanceof ContainerClosePacket){
			/**
			 * A /command that runs InvMenu::TYPE_HOPPER->send($p) will very likely fail v26.70 onwards due to the
			 * client's chat UI remaining open for slightly longer. Client sends server failure ACKs (albeit in a
			 * weird way) which we can use as a safe retry mechanism.
			 *
			 * @see InventoryManager::onClientRemoveWindow() notes this behaviour.
			 */
			if(
				!$packet->server &&
				Binary::signByte($packet->windowId) === ContainerIds::NONE &&
				($player = ($origin = $event->getOrigin())->getPlayer()) !== null &&
				($current = $this->player_manager->getNullable($player)?->current) !== null &&
				$current->window_id !== null &&
				($inventory = $current->menu->getInventory()) === $player->getCurrentWindow() &&
				($manager = $origin->getInvManager())?->getWindowId($inventory) === $current->window_id &&
				$current->retries --> 0
			){
				$event->cancel();
				foreach($current->open_packets as $open_packet){
					$origin->sendDataPacket($open_packet);
				}
				$manager->syncContents($inventory);
			}
		}
	}

	/**
	 * @param DataPacketSendEvent $event
	 * @priority HIGHEST
	 */
	public function onDataPacketSend(DataPacketSendEvent $event) : void{
		$packets = $event->getPackets();
		foreach($packets as $index => $packet){
			if($packet instanceof ItemStackResponsePacket){
				$targets = $event->getTargets();
				if(count($targets) !== 1){
					break;
				}
				$player = $targets[array_key_first($targets)]->getPlayer();
				if($player === null){
					continue;
				}
				if(!($this->player_manager->getNullable($player)?->current?->graphic instanceof VirtualInvMenuGraphic)){
					continue;
				}
				foreach($packet->getResponses() as $response){
					foreach($response->getContainerInfos() ?? [] as $info){
						$name = $info->getContainerName();
						if($name->getContainerId() === ContainerUIIds::LEVEL_ENTITY){
							$this->_fcn_container_id->setValue($name, ContainerUIIds::VIRTUAL_CONTAINER);
						}
					}
				}
			}elseif($packet instanceof ContainerClosePacket){
				$targets = $event->getTargets();
				if(count($targets) !== 1){
					break;
				}
				$target = $targets[array_key_first($targets)];
				if(
					$packet->server && /* initiated by server */
					($player = $target->getPlayer()) !== null &&
					($current = $this->player_manager->getNullable($player)?->current)?->graphic instanceof VirtualInvMenuGraphic &&
					$packet->windowId === $current->window_id
				){
					$packets[$index] = VirtualContainerClosePacket::create($packet->windowId, VirtualContainerCloseRequestKind::REQUEST, VirtualContainerCloseCause::SERVER_REQUESTED);
					$event->setPackets($packets);
					continue;
				}
				if(!isset($this->closing_vcs[$id = spl_object_id($target)]) || $this->closing_vcs[$id] !== $packet->windowId){
					continue;
				}
				$packets[$index] = VirtualContainerClosePacket::create($packet->windowId, VirtualContainerCloseRequestKind::CONFIRMED, VirtualContainerCloseCause::UNKNOWN);
				$event->setPackets($packets);
			}
		}
	}

	/**
	 * @param InventoryCloseEvent $event
	 * @priority MONITOR
	 */
	public function onInventoryClose(InventoryCloseEvent $event) : void{
		$player = $event->getPlayer();
		$session = $this->player_manager->getNullable($player);
		if($session === null){
			return;
		}

		$current = $session->current;
		if($current === null || $event->getInventory() !== $current->menu->getInventory()){
			$session->network->wait(PlayerNetwork::DELAY_TYPE_ANIMATION_WAIT, static fn($success) => false);
			return;
		}
		if($session->dispatcher !== null && $session->dispatcher->result === null && $session->dispatcher->info === $current){
			$session->network->wait(PlayerNetwork::DELAY_TYPE_ANIMATION_WAIT, static fn($success) => false);
			$session->dispatcher->finalize();
			return;
		}
		$current->graphic->remove($player);
		$session->current = null;
		$session->network->wait(PlayerNetwork::DELAY_TYPE_ANIMATION_WAIT, static fn($success) => false);
		$current->menu->onClose($player);
	}

	/**
	 * @param InventoryTransactionEvent $event
	 * @priority NORMAL
	 */
	public function onInventoryTransaction(InventoryTransactionEvent $event) : void{
		$transaction = $event->getTransaction();
		$player = $transaction->getSource();

		$player_instance = $this->player_manager->get($player);

		// cancel transaction if menu is still being sent
		if($player_instance->dispatcher !== null && $player_instance->dispatcher->result === null){
			$inventory = $player_instance->dispatcher->info->menu->getInventory();
			foreach($transaction->getActions() as $action){
				if($action instanceof SlotChangeAction && $action->getInventory() === $inventory){
					$event->cancel();
					return;
				}
			}
		}

		$current = $player_instance->current;
		if($current === null){
			return;
		}

		$inventory = $current->menu->getInventory();
		$network_stack_callbacks = [];
		foreach($transaction->getActions() as $action){
			if(!($action instanceof SlotChangeAction) || $action->getInventory() !== $inventory){
				continue;
			}

			$result = $current->menu->handleInventoryTransaction($player, $action->getSourceItem(), $action->getTargetItem(), $action, $transaction);
			$network_stack_callback = $result->post_transaction_callback;
			if($network_stack_callback !== null){
				$network_stack_callbacks[] = $network_stack_callback;
			}
			if($result->cancelled){
				$event->cancel();
				break;
			}
		}

		if(count($network_stack_callbacks) > 0){
			$player_instance->network->wait(PlayerNetwork::DELAY_TYPE_ANIMATION_WAIT, static function(bool $success) use($player, $network_stack_callbacks) : bool{
				if($success){
					foreach($network_stack_callbacks as $callback){
						$callback($player);
					}
				}
				return false;
			});
		}
	}
}
