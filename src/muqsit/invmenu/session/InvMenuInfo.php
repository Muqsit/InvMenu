<?php

declare(strict_types=1);

namespace muqsit\invmenu\session;

use muqsit\invmenu\InvMenu;
use muqsit\invmenu\type\graphic\InvMenuGraphic;
use pocketmine\network\mcpe\protocol\ClientboundPacket;

final class InvMenuInfo{

	public ?int $window_id = null;
	public int $retries = 3;

	/** @var list<ClientboundPacket> */
	public array $open_packets = [];

	public function __construct(
		readonly public InvMenu $menu,
		readonly public InvMenuGraphic $graphic,
		readonly public ?string $graphic_name
	){}
}