# InvMenu
![CI](https://github.com/Muqsit/InvMenu/actions/workflows/ci.yml/badge.svg?branch=master)
![Coverage](https://img.shields.io/endpoint?url=https://gist.githubusercontent.com/Muqsit/73db18108f8f74cb639a5d00a4e2f35c/raw/invmenu.json)

Create and manage virtual inventories in PocketMine-MP.

## Installation and setup
Download the compiled .phar file from [releases](https://github.com/Muqsit/InvMenu/releases) and place it in your
`virions/` folder. Read [installation](https://github.com/Muqsit/InvMenu/wiki/Installation) and
[using in a plugin](https://github.com/Muqsit/InvMenu/wiki/Using-InvMenu-in-a-plugin) for a more elaborate guide on how
to setup InvMenu library. Applications, examples, tutorials and featured projects using InvMenu can be found in the
[wiki](https://github.com/Muqsit/InvMenu/wiki/InvMenu-v4.0).

> [!NOTE]
> You must register `InvMenuHandler` before using InvMenu.
> ```php
> // in class MyPlugin extends PluginBase:
> protected function onEnable() : void{
> 	if(!InvMenuHandler::isRegistered()){
> 		InvMenuHandler::register($this);
> 	}
> }

## Quick start
Use `InvMenu::create(InvMenu::TYPE_CHEST)->send($player);` to display a 27-slot chest inventory menu to a player.

`InvMenu::create($identifier)` creates an InvMenu instance. `$identifier` may be an identifier of a registered
`InvMenuType` object. InvMenu comes with 3 pre-registered inventory types of different sizes:
- `InvMenu::TYPE_HOPPER` - a 5-slot hopper inventory
- `InvMenu::TYPE_CHEST` - a 27-slot normal chest inventory
- `InvMenu::TYPE_DOUBLE_CHEST` - a 54-slot double chest inventory

```php
$menu = InvMenu::create(InvMenu::TYPE_CHEST);
$inventory = $menu->getInventory();
```

As `$inventory` implements [PocketMine's Inventory interface](https://github.com/pmmp/PocketMine-MP/blob/stable/src/inventory/Inventory.php), you get to use all the fancy PocketMine inventory
API methods.
```php
$menu->getInventory()->setContents([
	VanillaItems::DIAMOND_SWORD(),
	VanillaItems::DIAMOND_PICKAXE()
]);
$menu->getInventory()->addItem(VanillaItems::DIAMOND_AXE());
$menu->getInventory()->setItem(3, VanillaItems::GOLD_INGOT());
```
To send a player a menu, use:
```php
/** @var Player $player */
$menu->send($player);
```
> [!TIP]
> One `InvMenu` may be sent to multiple players—even 2 players in **different worlds**. Everyone views and edits the
> same inventory as if it were one chest.
> ```php
> $menu = InvMenu::create(InvMenu::TYPE_CHEST);
> $menu->send($player1);
> $menu->send($player2);
> ```

## Set a custom name
There are two approaches to name an InvMenu. You may either specify a global name (see method A), or set a name at the
time you send the menu (see method B).
```php
$menu->setName("Custom Name"); // method A
$menu->send($player, "Greetings, " . $player->getName()); // method B
```
Method B takes priority over Method A.

## Verify whether a menu was sent successfully
`InvMenu::send()` is not guaranteed to succeed. A failure can arise from a plugin cancelling InventoryOpenEvent, player
disconnect, or the player refusing the request (e.g., because they are in pause menu). Use the `$callback` parameter to
verify whether a menu was opened.
```php
$menu->send($player, callback: function(bool $success) : void{
	if($success){
		// player is viewing the menu
	}
});
```

## Control movement of items
InvMenu comes with a listener to control movement of items in inventory. A listener is a callback with the following
signature:
```php
/**
 * @param InvMenuTransaction $transaction
 *
 * Return $transaction->continue() to continue the transaction.
 * Return $transaction->discard() to cancel the transaction.
 * @return InvMenuTransactionResult
 */
Closure(InvMenuTransaction $transaction) : InvMenuTransactionResult;
```
- `InvMenuTransaction::getPlayer()` returns the `Player` that triggered the transaction.
- `InvMenuTransaction::getItemClicked()` returns the `Item` the player clicked in the menu. You may also use
  `InvMenuTransaction::getOut()`.
- `InvMenuTransaction::getItemClickedWith()` returns the `Item` the player had in their hand when clicking an item. You
  may also use `InvMenuTransaction::getIn()`.
- `InvMenuTransaction::getAction()` returns `SlotChangeAction` - you can get the slot that the player clicked in the menu.
- `InvMenuTransaction::getTransaction()` returns the complete `InventoryTransaction` holding all the above information.
```php
$menu->setListener(function(InvMenuTransaction $transaction) : InvMenuTransactionResult{
	$player = $transaction->getPlayer();
	$itemClicked = $transaction->getItemClicked();
	$itemClickedWith = $transaction->getItemClickedWith();
	$action = $transaction->getAction();
	$txn = $transaction->getTransaction();
	return $transaction->continue();
});
```
The listener below does not allow players to take apples out of the menu:
```php
$menu->setListener(function(InvMenuTransaction $transaction) : InvMenuTransactionResult{
	if($transaction->getItemClicked()->getTypeId() === ItemTypeIds::APPLE){
		$player->sendToastNotification("Action not allowed.", "You cannot take apples out of that inventory.");
		return $transaction->discard();
	}
	return $transaction->continue();
});
```

There are two methods you may use to prevent players from editing the menu. Either create a listener that `discard()`s
the transaction, or use the `InvMenu::readonly()` listener wrapper.
```php
$menu->setListener(function(InvMenuTransaction $transaction) : InvMenuTransactionResult{
	return $transaction->discard();
});

$menu->setListener(InvMenu::readonly()); // equivalent shorthand of the above

// you can also pass a callback in InvMenu::readonly()
$menu->setListener(InvMenu::readonly(function(DeterministicInvMenuTransaction $transaction) : void{
	// do something
}));
```
Alternatively, you may choose to write your own `InventoryTransactionEvent` listener that works on transactions on
`$menu->getInventory()`. However, an InvMenu listener is enough to fulfil most tasks.

## Execute a task post-transaction
Few actions are not conveniently possible when a player is viewing an inventory, such as sending a form—a player cannot
view a form while viewing an inventory. Close the menu and utilize `InvMenuTransactionResult::then()` callback instead.
```php
$menu->setListener(function(InvMenuTransaction $transaction) : InvMenuTransactionResult{
	$transaction->getPlayer()->removeCurrentWindow();
	return $transaction->discard()->then(function(Player $player) : void{
		$player->sendForm(new Form());
	});
});

// or if you are using InvMenu::readonly():
$menu->setListener(InvMenu::readonly(function(DeterministicInvMenuTransaction $transaction) : void{
	$transaction->getPlayer()->removeCurrentWindow();
	$transaction->then(function(Player $player) : void{
		$player->sendForm(new Form());
	});
}));
```

## Monitor menu close events
An inventory close callback runs when a player closes the menu. An inventory close callback takes the following
signature:
```php
/**
 * @param Player $player the player that closed the menu
 * @param Inventory $inventory the inventory of the menu
 */
Closure(Player $player, Inventory $inventory) : void;
```
```php
$menu->setInventoryCloseListener(function(Player $player, Inventory $inventory) : void{
	$player->sendMessage("You are no longer viewing the menu.");
});
```
The inventory close listener is fired during both—server-initiated requests (i.e., `$player->removeCurrentWindow()`) and
when the player closes the inventory from their end.

## Advanced usage: Register a custom InvMenuType for tile-backed blocks
> [!IMPORTANT]
> PocketMine does not register a dispenser block. As of PocketMine v5, the task of registering missing vanilla blocks is
> excessively laborious and hence beyond the scope of this guide. [pmmp/RegisterBlocksDemoPM5](https://github.com/pmmp/RegisterBlocksDemoPM5)
> has a nice guide on how to achieve this. **Still overwhelmed?** I wrote a [drag-n-drop example plugin](https://gist.github.com/Muqsit/8884e0f75b317c332a56e01740bbfe98)
> that does all of it and registers a `/dispenser` command. With DevTools plugin installed, simply copy the code and
> paste it in a new "DispenserInvMenuPlugin.php" file in your server's plugin folder.

InvMenu does not provide a 9-slot dispenser inventory. But you can achieve that by registering a dispenser InvMenuType.
You'll need to specify inventory size, block actor identifier (tile identifier), and the window type (network property) for
the creation of the graphic (block) and inventory parts.
```php
public const TYPE_DISPENSER = "myplugin:dispenser";

protected function onEnable() : void{
	InvMenuHandler::getTypeRegistry()->register(self::TYPE_DISPENSER, InvMenuTypeBuilders::BLOCK_ACTOR_FIXED()
		->setBlock(ExtraVanillaBlocks::DISPENSER())
		->setSize(9)
		->setBlockActorId("Dispenser")
		->setNetworkWindowType(WindowTypes::DISPENSER)
	->build());
}
```
Sweet! Now you can create a dispenser menu using:
```php
$menu = InvMenu::create(self::TYPE_DISPENSER);
```

## Advanced usage: Create an arbitrary-sized InvMenu inventory
InvMenu offers a `VirtualInvMenuType` that has a saner setup than tile-backed inventories. To register and send an
18-slot InvMenu inventory:
```php
public const TYPE_18SLOT = "myplugin:18slot_menu";

protected function onEnable() : void{
	InvMenuHandler::getTypeRegistry()->register(self::TYPE_18SLOT, new VirtualInvMenuType(size: 18));
}
```
```php
$menu = InvMenu::create(self::TYPE_18SLOT);
```

In fact, registering a type is entirely optional. You can build arbitrary sized inventories on-the-fly by constructing
an InvMenu directly:
```php
$size = 18;
$menu = new InvMenu(new VirtualInvMenuType($size));
$menu->send($sender);
```

## Conrtributors
<a href="https://github.com/Muqsit/InvMenu/graphs/contributors">
  <img src="https://contrib.rocks/image?repo=Muqsit/InvMenu" />
</a>
