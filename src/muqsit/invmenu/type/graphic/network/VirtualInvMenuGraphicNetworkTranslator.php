<?php

declare(strict_types=1);

namespace muqsit\invmenu\type\graphic\network;

use muqsit\invmenu\session\InvMenuInfo;
use muqsit\invmenu\session\PlayerSession;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\VirtualContainerOpenPacket;
use function array_fill;

final class VirtualInvMenuGraphicNetworkTranslator implements InvMenuGraphicNetworkTranslator{

	public function __construct(
		readonly public string $title,
		readonly public int $size
	){}

	public function translate(PlayerSession $session, InvMenuInfo $current, ContainerOpenPacket $packet) : VirtualContainerOpenPacket{
		$slots = array_fill(0, $this->size, new ItemStackWrapper(0, ItemStack::null()));
		return VirtualContainerOpenPacket::create($packet->windowId, $packet->windowId, $current->graphic_name ?? $this->title, $slots);
	}
}