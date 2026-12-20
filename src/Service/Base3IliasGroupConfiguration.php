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


namespace Base3\Base3Ilias\Service;

use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use InvalidArgumentException;

/** Historical migration dependency. Runtime audience configuration belongs to Core. */
final class Base3IliasGroupConfiguration {

	public const SETTINGS_GROUP = 'base3ilias';
	public const SETTINGS_NAME = 'groups';

	public function __construct(private readonly ISettingsStore $store) {}

	/**
	 * Converts the previous ILIAS user/role ID membership assignments into criterion expressions.
	 * Invoked exclusively from the immutable migration step, not from a permission check.
	 * @return void
	 * @throws InvalidArgumentException On an ambiguous mixed source schema
	 */
	public function migrateLegacy(): void {
		$settings = $this->store->get(self::SETTINGS_GROUP, self::SETTINGS_NAME, []);
		if (!array_key_exists('assignments', $settings)) return;
		if (array_key_exists('criteria', $settings)) throw new InvalidArgumentException('Group settings contain conflicting schemas.');
		$criteria = [];
		foreach ((array)$settings['assignments'] as $name => $entry) {
			if (!is_array($entry)) continue;
			$items = [];
			$userIds = $this->positiveIds($entry['user_ids'] ?? []);
			$roleIds = $this->positiveIds($entry['role_ids'] ?? []);
			if ($userIds !== []) $items[] = ['criterion' => 'base3useridcriterion', 'config' => ['user_ids' => $userIds]];
			if ($roleIds !== []) $items[] = ['criterion' => 'base3iliasrolecriterion', 'config' => ['role_ids' => $roleIds]];
			$criteria[$name] = $items !== [] ? ['any' => $items] : [];
		}
		$converted = ['criteria' => $criteria, 'default_group' => trim((string)($settings['default_group'] ?? ''))];
		$this->store->set(self::SETTINGS_GROUP, self::SETTINGS_NAME, $converted);
		$this->store->save();
	}

	/* Private methods */

	private function positiveIds(mixed $value): array {
		if (!is_array($value)) return [];
		$ids = [];
		foreach ($value as $id) if (is_numeric($id) && (int)$id > 0) $ids[] = (int)$id;
		$ids = array_values(array_unique($ids));
		sort($ids);
		return $ids;
	}
}
