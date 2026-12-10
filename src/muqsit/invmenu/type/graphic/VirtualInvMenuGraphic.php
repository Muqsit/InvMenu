<?php

declare(strict_types=1);

namespace muqsit\invmenu\type\graphic;

use muqsit\invmenu\type\graphic\network\VirtualInvMenuGraphicNetworkTranslator;
use pocketmine\inventory\Inventory;
use pocketmine\player\Player;

final class VirtualInvMenuGraphic implements InvMenuGraphic{

	public function __construct(
		readonly public string $title,
		readonly public int $size
	){}

	public function send(Player $player, ?string $name) : void{
		// virtual container does not need to send a graphic component ;)
	}

	public function sendInventory(Player $player, Inventory $inventory) : bool{
		return $player->setCurrentWindow($inventory);
	}

	public function remove(Player $player) : void{
		// virtual container does not need to remove a graphic component either hehe
	}

	public function getNetworkTranslator() : VirtualInvMenuGraphicNetworkTranslator{
		return new VirtualInvMenuGraphicNetworkTranslator($this->title, $this->size);
	}

	public function getAnimationDuration() : int{
		return 0;
	}
}