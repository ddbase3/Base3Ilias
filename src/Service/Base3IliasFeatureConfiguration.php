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
final class Base3IliasFeatureConfiguration {

	public const SETTINGS_GROUP = 'base3_authorization_features';
	public const SETTINGS_NAME = 'catalog';

	public function __construct(private readonly ISettingsStore $store) {}

	/**
	 * Converts the historical persisted group-name grants into the same expression format
	 * used by groups and direct criteria. Only the versioned migration calls this operation.
	 * @return void
	 * @throws InvalidArgumentException On conflicting schemas or malformed previous grants
	 */
	public function migrateLegacy(): void {
		$data = $this->store->get(self::SETTINGS_GROUP, self::SETTINGS_NAME, []);
		if (!array_key_exists('grants', $data)) return;
		if (array_key_exists('rules', $data) || !is_array($data['grants'])) throw new InvalidArgumentException('Conflicting feature audience schemas.');
		$rules = [];
		foreach ($data['grants'] as $feature => $groups) {
			if (!is_string($feature) || !is_array($groups) || !array_is_list($groups)) throw new InvalidArgumentException('Invalid legacy feature groups.');
			$members = [];
			foreach ($groups as $group) {
				if (!is_string($group) || trim($group) === '') throw new InvalidArgumentException('Invalid legacy feature group name.');
				$members[] = ['group' => $group];
			}
			$rules[$feature] = $members !== [] ? ['any' => $members] : [];
		}
		$this->store->set(self::SETTINGS_GROUP, self::SETTINGS_NAME, ['rules' => $rules]);
		$this->store->save();
	}
}
