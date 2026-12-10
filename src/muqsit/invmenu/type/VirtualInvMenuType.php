<?php

declare(strict_types=1);

namespace muqsit\invmenu\type;

use muqsit\invmenu\inventory\InvMenuInventory;
use muqsit\invmenu\InvMenu;
use muqsit\invmenu\type\graphic\InvMenuGraphic;
use muqsit\invmenu\type\graphic\VirtualInvMenuGraphic;
use pocketmine\inventory\Inventory;
use pocketmine\player\Player;

final class VirtualInvMenuType implements InvMenuType{

	public function __construct(
		readonly public int $size
	){}

	public function createGraphic(InvMenu $menu, Player $player) : ?InvMenuGraphic{
		return new VirtualInvMenuGraphic($menu->getName() ?? "Inventory", $this->size);
	}

	public function createInventory() : Inventory{
		return new InvMenuInventory($this->size);
	}
}