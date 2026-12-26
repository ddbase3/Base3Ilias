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

use Base3\CoreFoundation\Accesscontrol\AbstractAuth;

class Base3IliasAuth extends AbstractAuth {

	public function __construct(private readonly \ilAuthSession $ilAuthSession) {}

	// Implementation of IBase

	public static function getName(): string {
		return "base3iliasauth";
	}

	// Implementation of IAuthentication

	public function login(?array $credentials = null) {
		// BASE3 must never substitute the native session for explicit credentials.
		if ($credentials !== null) return null;

		$userId = $this->ilAuthSession->getUserId();
		return $userId == 13 ? null : $userId;
	}
}

