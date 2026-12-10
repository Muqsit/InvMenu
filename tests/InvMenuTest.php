<?php

declare(strict_types=1);

namespace invmenu\test;

use Generator;
use Golem\Golem;
use Golem\TestCase;
use muqsit\invmenu\InvMenu;
use muqsit\invmenu\transaction\DeterministicInvMenuTransaction;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\inventory\InventoryOpenEvent;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;

final class InvMenuTest extends TestCase{

	// #74, #120: selecting an item can close one menu and open another.
	public function testNavigateBetweenMenus() : Generator{
		$golem = yield $this->golem();
		$first = InvMenu::create(InvMenu::TYPE_HOPPER);
		$second = InvMenu::create(InvMenu::TYPE_DOUBLE_CHEST);
		$button = VanillaItems::COMPASS();
		$reward = VanillaItems::DIAMOND()->setCount(3);
		$first->getInventory()->setItem(0, $button);
		$second->getInventory()->setItem(53, $reward);
		$result = null;
		$first->setListener(InvMenu::readonly(static function(DeterministicInvMenuTransaction $transaction) use($second, &$result) : void{
			$transaction->then(static function(Player $player) use($second, &$result) : void{
				$second->send($player, callback: static function(bool $success) use(&$result) : void{ $result = $success; });
			});
		}));
		yield from $this->open($first, $golem);
		$id = $this->windowId($golem);
		$this->assertFalse($golem->clickSlot(0));
		yield $this->waitUntil(fn() => $golem->window() !== $first->getInventory(), description: "first menu closing");
		$this->acknowledgeClose($golem, $id);
		yield $this->waitUntil(static function() use(&$result) : bool{ return $result !== null; }, description: "second menu opening");
		$this->assertTrue($result);
		$this->assertSame($second->getInventory(), $golem->window());
		$this->assertTrue($first->getInventory()->getItem(0)->equalsExact($button));
		$this->assertTrue($golem->clickSlot(53));
		$this->assertTrue($second->getInventory()->getItem(53)->isNull());
		$this->close($golem);
		$this->assertTrue($golem->player()->getInventory()->contains($reward));
	}

	// #205: the close listener can reopen the same menu without a delayed task.
	public function testReopenFromCloseListener() : Generator{
		$golem = yield $this->golem();
		$menu = InvMenu::create(InvMenu::TYPE_CHEST);
		$item = VanillaItems::APPLE();
		$menu->getInventory()->setItem(0, $item);
		$results = [];
		$menu->setInventoryCloseListener(static function(Player $player, Inventory $inventory) use($menu, &$results) : void{
			$menu->setInventoryCloseListener(null);
			$menu->send($player, callback: static function(bool $success) use(&$results) : void{ $results[] = $success; });
		});
		yield from $this->open($menu, $golem);
		$this->close($golem);
		yield $this->waitUntil(static function() use(&$results) : bool{ return $results !== []; }, description: "menu reopened by close listener");
		$this->assertSame([true], $results);
		$this->assertSame($menu->getInventory(), $golem->window());
		$this->assertTrue($golem->clickSlot(0));
		$this->assertTrue($golem->player()->getCursorInventory()->getItem(0)->equalsExact($item));
	}

	// v4.7.2: unsuccessful sends must not invoke the inventory close listener.
	public function testRejectedOpenCanBeRetried() : Generator{
		$golem = yield $this->golem();
		$menu = InvMenu::create(InvMenu::TYPE_CHEST);
		$closed = 0;
		$menu->setInventoryCloseListener(static function(Player $player, Inventory $inventory) use(&$closed) : void{ ++$closed; });
		$listener = $this->server()->getPluginManager()->registerEvent(InventoryOpenEvent::class, static function(InventoryOpenEvent $event) use($menu) : void{
			if($event->getInventory() === $menu->getInventory()){
				$event->cancel();
			}
		}, EventPriority::NORMAL, $this->plugin());
		try{
			yield from $this->open($menu, $golem, false);
			$this->assertSame(0, $closed);
			$this->assertNull($golem->window());
		}finally{
			HandlerListManager::global()->unregisterAll($listener);
		}
		yield from $this->open($menu, $golem);
		$this->close($golem);
		$this->assertSame(1, $closed);
	}

	// #260 and f7f1bebe: queued sends must settle once, even when replaced.
	public function testRapidMenuReplacement() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$first = InvMenu::create(InvMenu::TYPE_CHEST);
		$skipped = InvMenu::create(InvMenu::TYPE_HOPPER);
		$last = InvMenu::create(InvMenu::TYPE_DOUBLE_CHEST);
		$results = [];
		$id = null;
		$first->send($player, callback: function(bool $success) use(&$results, &$id, $golem) : void{
			$results[] = ["first", $success];
			if($success){
				$id = $this->windowId($golem);
			}
		});
		$skipped->send($player, callback: static function(bool $success) use(&$results) : void{ $results[] = ["skipped", $success]; });
		$last->send($player, callback: static function(bool $success) use(&$results) : void{ $results[] = ["last", $success]; });
		yield $this->waitUntil(function() use(&$id, $golem, $first) : bool{ return $id !== null && $golem->window() !== $first->getInventory(); }, description: "superseded menu closing");
		$this->acknowledgeClose($golem, $id);
		yield $this->waitUntil(static function() use(&$results) : bool{ return count($results) >= 3; }, description: "queued sends completing");
		sort($results);
		$this->assertSame([["first", true], ["last", true], ["skipped", false]], $results);
		$this->assertSame($last->getInventory(), $golem->window());
		$this->assertCount(0, $skipped->getInventory()->getViewers());
		$this->assertCount(0, $first->getInventory()->getViewers());
	}

	// #260: a successful send callback may send another menu immediately.
	public function testSendFromSendCallback() : Generator{
		$golem = yield $this->golem();
		$first = InvMenu::create(InvMenu::TYPE_CHEST);
		$second = InvMenu::create(InvMenu::TYPE_HOPPER);
		$results = [];
		$id = null;
		$first->send($golem->player(), callback: function(bool $success) use($golem, $second, &$results, &$id) : void{
			$results[] = $success;
			if($success){
				$id = $this->windowId($golem);
				$second->send($golem->player(), callback: static function(bool $success) use(&$results) : void{ $results[] = $success; });
			}
		});
		yield $this->waitUntil(function() use(&$id, $golem, $first) : bool{ return $id !== null && $golem->window() !== $first->getInventory(); }, description: "first menu closing");
		$this->acknowledgeClose($golem, $id);
		yield $this->waitUntil(static function() use(&$results) : bool{ return count($results) >= 2; }, description: "nested send completing");
		$this->assertSame([true, true], $results);
		$this->assertSame($second->getInventory(), $golem->window());
	}

	// 5e8483c4: a menu that does not finish opening must not fire its close listener.
	public function testDisconnectBeforeReplacementOpens() : Generator{
		$golem = yield $this->golem();
		$first = InvMenu::create(InvMenu::TYPE_CHEST);
		$second = InvMenu::create(InvMenu::TYPE_DOUBLE_CHEST);
		$closed = [];
		$first->setInventoryCloseListener(static function(Player $player, Inventory $inventory) use(&$closed) : void{ $closed[] = $inventory; });
		$second->setInventoryCloseListener(static function(Player $player, Inventory $inventory) use(&$closed) : void{ $closed[] = $inventory; });
		yield from $this->open($first, $golem);
		$results = [];
		// Do not acknowledge the first window's closure: the second cannot open on the client yet.
		$second->send($golem->player(), callback: static function(bool $success) use(&$results) : void{ $results[] = $success; });
		$golem->quit();
		$this->assertSame([false], $results);
		$this->assertSame([$first->getInventory()], $closed);
		$this->assertCount(0, $second->getInventory()->getViewers());
	}

	// #154, #48: disconnecting a viewer must not break the menu for other viewers.
	public function testDisconnectWithSharedMenu() : Generator{
		[$first, $second] = yield $this->golems(2);
		$menu = InvMenu::create(InvMenu::TYPE_DOUBLE_CHEST);
		$item = VanillaItems::EMERALD()->setCount(2);
		$menu->getInventory()->setItem(53, $item);
		$closed = [];
		$menu->setInventoryCloseListener(static function(Player $player, Inventory $inventory) use(&$closed) : void{ $closed[] = $player; });
		yield from $this->open($menu, $first);
		yield from $this->open($menu, $second);
		$this->assertTrue($first->clickSlot(53));
		$this->assertFalse($second->clickSlot(53));
		$this->assertTrue($first->clickSlot(0));
		$first->quit();
		$this->assertSame([$first->player()], $closed);
		$this->assertSame($menu->getInventory(), $second->window());
		$this->assertTrue($second->clickSlot(0));
		$this->assertTrue($second->player()->getCursorInventory()->getItem(0)->equalsExact($item));
		$this->close($second);
		$this->assertSame([$first->player(), $second->player()], $closed);
		$this->assertCount(0, $menu->getInventory()->getViewers());
	}

	// #214: destroyed menus must detach from the custom inventory.
	public function testCustomInventoryReleasedAfterMenuDestruction() : Generator{
		$golem = yield $this->golem();
		$backing = new SimpleInventory(27);
		$item = VanillaItems::GOLD_INGOT();
		$backing->setItem(0, $item);
		$menu = InvMenu::create(InvMenu::TYPE_CHEST, $backing);
		$old = $menu->getInventory();
		yield from $this->open($menu, $golem);
		$this->assertTrue($golem->clickSlot(0));
		$this->assertTrue($golem->clickSlot(1));
		$this->assertTrue($backing->getItem(0)->isNull());
		$this->assertTrue($backing->getItem(1)->equalsExact($item));
		$this->close($golem);
		unset($menu);
		$backing->clearAll();
		$this->assertTrue($old->getItem(1)->equalsExact($item));
		$old->setItem(2, $item);
		$this->assertTrue($backing->getItem(2)->isNull());
	}

	private function open(InvMenu $menu, Golem $golem, bool $expected = true) : Generator{
		$result = null;
		$menu->send($golem->player(), callback: static function(bool $success) use(&$result) : void{ $result = $success; });
		yield $this->waitUntil(static function() use(&$result) : bool{ return $result !== null; }, description: "menu dispatch");
		$this->assertSame($expected, $result);
		if($expected){
			$this->assertSame($menu->getInventory(), $golem->window());
		}
	}

	private function windowId(Golem $golem) : int{
		return $golem->player()->getNetworkSession()->getInvManager()->getWindowId($golem->window()) ?? throw new \LogicException("No registered window");
	}

	private function close(Golem $golem) : void{
		$this->acknowledgeClose($golem, $this->windowId($golem));
	}

	// Golem does not simulate the client's close acknowledgement. Use the server boundary, independent of the packet format.
	private function acknowledgeClose(Golem $golem, int $id) : void{
		$golem->player()->getNetworkSession()->getInvManager()->onClientRemoveWindow($id);
	}
}
