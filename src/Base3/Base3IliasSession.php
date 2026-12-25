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

use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\Session\AbstractSession;

/**
 * Class Base3IliasSession
 *
 * Adapter to use the active ILIAS session as BASE3 session backend.
 * BASE3 does not create, replace or destroy the ILIAS session.
 * After releasing the native session, a short resume pins its existing row
 * until the native save handler has finished writing. No separate storage.
 */
class Base3IliasSession extends AbstractSession {

	private const PREFIX = 'base3_';

	private bool $available = false;
	private bool $nativeResumeRejected = false;
	private bool $resumeTransaction = false;

	public function __construct(private readonly IDatabase $database) {
		$this->available = class_exists('ilSession');
		$this->isStarted = $this->available && session_status() === PHP_SESSION_ACTIVE;
	}

	/** @inheritDoc */
	public function getId(): string {
		return $this->nativeResumeRejected ? '' : parent::getId();
	}

	/** @inheritDoc */
	public function start(): bool {
		if(!$this->available || $this->nativeResumeRejected) return false;
		if($this->started()) return true;

		$id = parent::getId();
		if($id === '') {
			// Initial admission is owned by ILIAS. Never start a new session here.
			return session_status() === PHP_SESSION_ACTIVE && $this->startNativeSession();
		}
		if(session_status() !== PHP_SESSION_NONE || session_id() !== $id) {
			$this->nativeResumeRejected = true;
			return false;
		}

		// ILIAS 11's database handler does not hold a lock across read/write.
		// Lock the existing native row on the same host connection before resuming.
		// Native logout/deletion cannot interleave with this short resumed scope.
		$this->database->beginTransaction();
		$this->resumeTransaction = true;
		try {
			$row = $this->database->singleQuery("SELECT expires FROM usr_session WHERE session_id = '" . $this->database->escape($id) . "' FOR UPDATE");
			if($row === null || (int) ($row['expires'] ?? 0) < time() || !$this->startNativeSession() || (bool) \ilSession::get('_authsession_expired')) {
				$this->nativeResumeRejected = true;
				$this->abortResume();
				return false;
			}
			return true;
		} catch(\Throwable $error) {
			$this->nativeResumeRejected = true;
			$this->abortResume();
			// Native SQL exceptions can embed the session ID or serialized data.
			throw new \RuntimeException('Existing ILIAS session could not be opened.', (int) $error->getCode());
		}
	}

	/** @inheritDoc */
	protected function resumeIdentityBinding(): mixed {
		// Read freshly loaded native session fields, not the cached ilAuthSession
		// instance from request initialization. Names verified in ILIAS release_11.
		return [
			(int) \ilSession::get('_authsession_user_id'),
			(bool) \ilSession::get('_authsession_authenticated'),
			(bool) \ilSession::get('_authsession_expired')
		];
	}

	/** @inheritDoc */
	public function release(): bool {
		if($this->nativeResumeRejected) return false;
		if(!$this->available) return session_status() !== PHP_SESSION_ACTIVE;

		try {
			$saved = parent::release();
		} catch(\Throwable $error) {
			// A nested callback can be denied release while the session is active.
			// The enclosing scope still owns it; do not roll back its transaction.
			if($this->resumeTransaction && session_status() !== PHP_SESSION_ACTIVE) {
				$this->nativeResumeRejected = true;
				$this->abortResume();
			}
			if($error instanceof \ilDatabaseException || $error instanceof \PDOException) {
				throw new \RuntimeException('ILIAS session could not be saved.', (int) $error->getCode());
			}
			throw $error;
		}
		if(!$this->resumeTransaction) return $saved;
		if(!$saved) {
			$this->nativeResumeRejected = true;
			$this->abortResume();
			return false;
		}
		try {
			$this->database->commit();
			$this->resumeTransaction = false;
			return true;
		} catch(\Throwable $error) {
			$this->nativeResumeRejected = true;
			$this->abortResume();
			throw $error;
		}
	}

	/** @inheritDoc */
	public function withSession(callable $work): mixed {
		$alreadyStarted = $this->started();
		try {
			return parent::withSession($work);
		} catch(\Throwable $error) {
			// If opening/saving an acquired session failed, do not leave a native
			// transaction or a writeable PHP session behind. Nested scopes defer
			// cleanup to the scope which acquired the session.
			if(!$alreadyStarted && $this->resumeTransaction) {
				$this->nativeResumeRejected = true;
				$this->abortResume();
			}
			throw $error;
		}
	}

	private function abortResume(): void {
		if(session_status() === PHP_SESSION_ACTIVE) session_abort();
		$this->isStarted = false;
		if($this->resumeTransaction) {
			$this->resumeTransaction = false;
			$this->database->rollback();
		}
	}

	public function destroy(): bool {
		if(!$this->available || !$this->started()) return false;
		// The host session and its authentication stay intact.
		foreach(array_keys($_SESSION ?? []) as $key) {
			if(str_starts_with((string) $key, self::PREFIX)) {
				\ilSession::clear((string) $key);
			}
		}
		return true;
	}

	public function get(string $key, mixed $default = null): mixed {
		if (!$this->available || !$this->started()) {
			return $default;
		}

		$value = \ilSession::get($this->getSessionKey($key));

		return $value ?? $default;
	}

	public function set(string $key, mixed $value): void {
		if (!$this->available || !$this->started()) {
			return;
		}

		\ilSession::set($this->getSessionKey($key), $value);
	}

	public function has(string $key): bool {
		if (!$this->available || !$this->started()) {
			return false;
		}

		return \ilSession::has($this->getSessionKey($key));
	}

	public function remove(string $key): void {
		if (!$this->available || !$this->started()) {
			return;
		}

		\ilSession::clear($this->getSessionKey($key));
	}

	private function getSessionKey(string $key): string {
		return self::PREFIX . $key;
	}
}
