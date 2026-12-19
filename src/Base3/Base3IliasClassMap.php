<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of Base3Ilias for BASE3 Framework.
 *
 * Base3Ilias integrates BASE3 with the ILIAS learning platform.
 * It provides native identity, services, assets and lifecycle adapters.
 * Application modules use the shared BASE3 Foundation contracts.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 ***********************************************************************/


namespace Base3\Base3Ilias\Base3;

use Base3\Core\PluginClassMap;
use RuntimeException;

class Base3IliasClassMap extends PluginClassMap {

	protected function getScanTargets(): array {
		$targets = [];

		foreach (Base3IliasRuntime::getBase3Modules() as $name => $module) {
			$namespace = $module['namespace'] ?? null;
			if (!is_string($namespace) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $namespace)) {
				throw new RuntimeException('Invalid ILIAS module namespace: ' . $name);
			}

			$srcPath = Base3IliasRuntime::resolveBase3ModulePath($module) . DIRECTORY_SEPARATOR . 'src';
			if (!is_dir($srcPath)) continue;

			$targets[] = [
				'module' => $name,
				'basedir' => dirname($srcPath, 2),
				'app' => basename(dirname($srcPath)),
				'subdir' => 'src',
				'subns' => $namespace
			];
		}

		return $targets;
	}

}
