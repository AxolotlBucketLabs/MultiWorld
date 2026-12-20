<?php

/**
 * MultiWorld - PocketMine plugin that manages worlds.
 * Copyright (C) 2018 - 2023  CzechPMDevs
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace czechpmdevs\multiworld\util;

use ErrorException;
use FilesystemIterator;
use InvalidArgumentException;
use pocketmine\Server;
use pocketmine\utils\AssumptionFailedError;
use pocketmine\world\format\io\data\BaseNbtWorldData;
use pocketmine\world\generator\GeneratorManager;
use pocketmine\world\generator\GeneratorManagerEntry;
use pocketmine\world\World;
use pocketmine\world\WorldException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use function array_filter;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function copy;
use function count;
use function file_exists;
use function is_dir;
use function is_link;
use function ltrim;
use function mkdir;
use function preg_match;
use function rename;
use function rmdir;
use function scandir;
use function str_ends_with;
use function strtolower;
use function strpbrk;
use function strlen;
use function substr;
use function trim;
use function unlink;

class WorldUtils {
	public static function isValidWorldName(string $name) : bool {
		if($name === "" || trim($name) !== $name || $name === "." || $name === ".." || strlen($name) > 128) {
			return false;
		}
		if(strpbrk($name, "/\\:*?\"<>|") !== false || preg_match('/[\x00-\x1F]/', $name) === 1 || preg_match('//u', $name) !== 1) {
			return false;
		}
		if(str_ends_with($name, ".") || str_ends_with($name, " ")) {
			return false;
		}
		return preg_match('/^(?:CON|PRN|AUX|NUL|CONIN\$|CONOUT\$|COM[1-9]|LPT[1-9])(?:\..*)?$/iD', $name) !== 1;
	}

	private static function assertValidWorldName(string $name) : void {
		if(!self::isValidWorldName($name)) {
			throw new InvalidArgumentException("Invalid world name.");
		}
	}

	public static function removeWorld(string $name): int {
		self::assertValidWorldName($name);

		if(Server::getInstance()->getWorldManager()->isWorldLoaded($name)) {
			$world = WorldUtils::getWorldByNameNonNull($name);
			if(count($world->getPlayers()) > 0) {
				foreach($world->getPlayers() as $player) {
					$player->teleport(WorldUtils::getDefaultWorldNonNull()->getSpawnLocation());
				}
			}

			Server::getInstance()->getWorldManager()->unloadWorld($world, true);
		}

		$removedFiles = 1;

		$worldPath = Server::getInstance()->getDataPath() . "/worlds/$name";
		if(is_link($worldPath)) {
			unlink($worldPath);
			return $removedFiles;
		}

		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($worldPath, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		/** @var SplFileInfo $fileInfo */
		foreach($files as $fileInfo) {
			$filePath = $fileInfo->getPathname();
			if($fileInfo->isLink() || $fileInfo->isFile()) {
				unlink($filePath);
			} else {
				rmdir($filePath);
			}

			++$removedFiles;
		}

		rmdir($worldPath);
		return $removedFiles;
	}

	/**
	 * WARNING: This method should be used only in the case, when it is assured,
	 * that the world is generated and loaded.
	 */
	public static function getWorldByNameNonNull(string $name): World {
		self::assertValidWorldName($name);

		$world = Server::getInstance()->getWorldManager()->getWorldByName($name);
		if($world === null) {
			throw new AssumptionFailedError("Required world \"$name\" is null");
		}

		return $world;
	}

	public static function getDefaultWorldNonNull(): World {
		$world = Server::getInstance()->getWorldManager()->getDefaultWorld();
		if($world === null) {
			throw new AssumptionFailedError("Default world is null");
		}

		return $world;
	}

	public static function renameWorld(string $oldName, string $newName): void {
		self::assertValidWorldName($oldName);
		self::assertValidWorldName($newName);

		WorldUtils::lazyUnloadWorld($oldName, true);

		$from = Server::getInstance()->getDataPath() . "/worlds/" . $oldName;
		$to = Server::getInstance()->getDataPath() . "/worlds/" . $newName;

		try {
			rename($from, $to);
		} catch(ErrorException $e) {
			throw new RuntimeException("Unable to rename world \"$oldName\" to \"$newName\": {$e->getMessage()}");
		}

		WorldUtils::lazyLoadWorld($newName);
		$newWorld = Server::getInstance()->getWorldManager()->getWorldByName($newName);
		if(!$newWorld instanceof World) {
			return;
		}

		$worldData = $newWorld->getProvider()->getWorldData();
		if(!$worldData instanceof BaseNbtWorldData) {
			return;
		}

		$worldData->getCompoundTag()->setString("LevelName", $newName);

		Server::getInstance()->getWorldManager()->unloadWorld($newWorld); // reloading the world
		WorldUtils::lazyLoadWorld($newName);
	}

	public static function duplicateWorld(string $worldName, string $duplicateName): void {
		self::assertValidWorldName($worldName);
		self::assertValidWorldName($duplicateName);

		if(!Server::getInstance()->getWorldManager()->isWorldGenerated($worldName)) {
			throw new AssumptionFailedError("World \"$worldName\" is not generated.");
		}

		$from = Server::getInstance()->getDataPath() . "/worlds/$worldName";
		$to = Server::getInstance()->getDataPath() . "/worlds/$duplicateName";
		if(file_exists($to) || is_link($to)) {
			throw new RuntimeException("A file or directory already exists for world \"$duplicateName\".");
		}
		$worldManager = Server::getInstance()->getWorldManager();
		$sourceWorld = $worldManager->getWorldByName($worldName);
		$wasLoaded = $sourceWorld instanceof World;
		if($sourceWorld instanceof World) {
			if(count($sourceWorld->getPlayers()) > 0 || $sourceWorld->getId() === $worldManager->getDefaultWorld()?->getId()) {
				throw new RuntimeException("World \"$worldName\" cannot be duplicated while it is in use.");
			}

			try {
				$sourceWorld->save();
				if(!$worldManager->unloadWorld($sourceWorld, true)) {
					throw new RuntimeException("Unable to unload source world \"$worldName\".");
				}
			} catch(\Throwable $exception) {
				throw new RuntimeException("Unable to prepare world \"$worldName\" for duplication.", 0, $exception);
			}
		}

		try {
			if(!mkdir($to)) {
				throw new RuntimeException("Unable to create destination directory for world \"$duplicateName\".");
			}

			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
			/** @var SplFileInfo $fileInfo */
			foreach($files as $fileInfo) {
				if($fileInfo->isLink()) {
					continue;
				}

				$sourcePath = $fileInfo->getPathname();
				$relativePath = ltrim(substr($sourcePath, strlen($from)), "/\\");
				$destinationPath = $to . DIRECTORY_SEPARATOR . $relativePath;
				if($fileInfo->isDir()) {
					if(!mkdir($destinationPath) && !is_dir($destinationPath)) {
						throw new RuntimeException("Unable to create a directory while duplicating world \"$worldName\".");
					}
				} elseif($fileInfo->isFile() && !copy($sourcePath, $destinationPath)) {
					throw new RuntimeException("Unable to copy a file while duplicating world \"$worldName\".");
				}
			}
		} catch(\Throwable $exception) {
			try {
				self::removeWorld($duplicateName);
			} catch(\Throwable) {
			}
			throw new RuntimeException("Unable to duplicate world \"$worldName\" to \"$duplicateName\".", 0, $exception);
		} finally {
			if($wasLoaded) {
				try {
					self::lazyLoadWorld($worldName);
				} catch(\Throwable $exception) {
					throw new RuntimeException("Unable to reload source world \"$worldName\" after duplication.", 0, $exception);
				}
			}
		}
	}

	/**
	 * @return bool Returns if the world was unloaded with the function.
	 * If it has already been unloaded before calling this function, returns FALSE!
	 */
	public static function lazyUnloadWorld(string $name, bool $force = false): bool {
		self::assertValidWorldName($name);

		if(($world = Server::getInstance()->getWorldManager()->getWorldByName($name)) !== null) {
			return Server::getInstance()->getWorldManager()->unloadWorld($world, $force);
		}
		return false;
	}

	/**
	 * @return bool Returns whether the world is loaded.
	 *
	 * @throws WorldException If the specified unloaded world could not be loaded.
	 */
	public static function lazyLoadWorld(string $name): bool {
		self::assertValidWorldName($name);

		try {
			if(!Server::getInstance()->getWorldManager()->isWorldLoaded($name))
				return Server::getInstance()->getWorldManager()->loadWorld($name, true);
		} catch(ErrorException $e) {
			throw new WorldException("Unable to access world file: {$e->getMessage()}");
		}

		return true;
	}

	/**
	 * @return string[] Returns all the levels on the server including
	 * unloaded ones
	 */
	public static function getAllWorlds(): array {
		$files = scandir(Server::getInstance()->getDataPath() . "/worlds/");
		if(!$files) {
			return [];
		}

		// This is not necessary in case only clean PocketMine without other plugins is used,
		// however, due to compatibility with plugins such as NativeDimensions it's required to keep this.
		$files = array_unique(array_merge(
			array_map(fn(World $world) => $world->getFolderName(), Server::getInstance()->getWorldManager()->getWorlds()),
			$files
		));

		return array_values(array_filter($files, function(string $fileName): bool {
			return WorldUtils::isValidWorldName($fileName) && Server::getInstance()->getWorldManager()->isWorldGenerated($fileName);
		}));
	}

	/**
	 * @return World|null Loads and returns world, if it is generated.
	 *
	 * @throws WorldException If the specified unloaded world could not be loaded.
	 */
	public static function getLoadedWorldByName(string $name): ?World {
		WorldUtils::lazyLoadWorld($name);

		return Server::getInstance()->getWorldManager()->getWorldByName($name);
	}

	/**
	 * @phpstan-return GeneratorManagerEntry|null
	 */
	public static function getGeneratorByName(string $name): ?GeneratorManagerEntry {
		$name = match(strtolower($name)) {
			// 'Vanilla' generators...
			"normal", "classic", "basic", "vanilla" => "vanilla_normal",
			"nether", "hell" => "vanilla_nether",
			"ender", "end" => "ender",
			"superflat", "flat" => "flat",
			// PocketMine generators
			"nether_old" => "nether",
			"normal_old" => "normal",
			// Custom generators
			"skyblock","sb" => "skyblock",
			"void", "empty", "emptyworld" => "void",
			// Other generators
			default => strtolower($name)
		};

		return GeneratorManager::getInstance()->getGenerator($name);
	}
}
