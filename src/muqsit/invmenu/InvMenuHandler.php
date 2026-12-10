<?php

declare(strict_types=1);

namespace muqsit\invmenu;

use Closure;
use InvalidArgumentException;
use LogicException;
use muqsit\invmenu\session\PlayerManager;
use muqsit\invmenu\type\InvMenuTypeRegistry;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\snooze\SleeperNotifier;

final class InvMenuHandler{

	private static ?Plugin $registrant = null;
	private static InvMenuTypeRegistry $type_registry;
	private static PlayerManager $player_manager;
	private static SleeperNotifier $eot_notifier;

	/** @var array<int, Closure() : void> */
	private static array $eot_callbacks = [];

	public static function register(Plugin $plugin) : void{
		!self::isRegistered() || throw new InvalidArgumentException("{$plugin->getName()} attempted to register " . self::class . " twice.");
		self::$registrant = $plugin;
		self::$type_registry = new InvMenuTypeRegistry();
		self::$player_manager = new PlayerManager(self::getRegistrant());
		$server = Server::getInstance();
		$server->getPluginManager()->registerEvents(new InvMenuEventHandler(self::getPlayerManager()), $plugin);
		$sleeper = $server->getTickSleeper();
		$entry = $sleeper->addNotifier(static function() : void{
			$callbacks = self::$eot_callbacks;
			self::$eot_callbacks = [];
			foreach($callbacks as $callback){
				$callback();
			}
		});
		self::$eot_notifier = $entry->createNotifier();
	}

	/**
	 * @var Closure() : void $callback
	 * @return Closure() : void
	 */
	public static function defer(Closure $callback) : Closure{
		static $index = 0;
		$id = $index++;
		$wakeup = self::$eot_callbacks === [];
		self::$eot_callbacks[$id] = $callback;
		if($wakeup){
			self::$eot_notifier->wakeupSleeper();
		}
		return static function() use($id) : void{ unset(self::$eot_callbacks[$id]); };
	}

	public static function isRegistered() : bool{
		return self::$registrant instanceof Plugin;
	}

	public static function getRegistrant() : Plugin{
		return self::$registrant ?? throw new LogicException("Cannot obtain registrant before registration");
	}

	public static function getTypeRegistry() : InvMenuTypeRegistry{
		return self::$type_registry;
	}

	public static function getPlayerManager() : PlayerManager{
		return self::$player_manager;
	}
}