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

use Base3\CoreFoundation\Database\Base\AbstractDatabase;
use ilDBPdoInterface;

/**
 * Base3IliasDatabase
 *
 * Adapter that maps the BASE3 IDatabase interface to the ILIAS PDO database service (ilDBPdoInterface).
 *
 * Notes / limitations:
 * - ILIAS owns the shared PDO service. Only a proven lost connection may be
 *   reopened through that service before new work, never within a scope or transaction.
 *   disconnect() detaches this adapter without closing the host's connection.
 * - affectedRows() contains the result of the latest nonQuery() call.
 * - insertId() captures the native PDO insert ID immediately after manipulate(). The MySQL/MariaDB
 *   driver reports 0 for statements that do not produce an insert ID. No extra SQL is executed.
 * - Database exceptions are recorded for isError()/errorNumber()/errorMessage() and rethrown unchanged.
 * - ILIAS MySQL/MariaDB drivers disable the native transaction wrappers even for InnoDB.
 *   BASE3 uses transaction SQL on the same ILIAS-managed connection for transactional tables.
 * - Transactions are not nested. The server rejects an active transaction before START TRANSACTION.
 *   Only a transaction begun by this adapter may be committed or rolled back through it.
 * - Transaction callers must use transactional tables and must not issue implicit-commit statements
 *   or mix native transaction control with the adapter. Failures are exposed as exceptions.
 */
class Base3IliasDatabase extends AbstractDatabase {

	private const LOST_CONNECTION_CODES = [2006, 2013, 2055, 4031];
	private const PROBE_IDLE_SECONDS = 1.0;

	/**
	 * @var ilDBPdoInterface|null
	 */
	private ?ilDBPdoInterface $db = null;

	private int $lastAffectedRows = 0;
	private int|string $lastInsertId = 0;
	private ?\Throwable $lastError = null;
	private bool $transactionActive = false;
	private bool $attached = true;
	private bool $connectionLost = false;
	private float $lastActivity = 0.0;

	public function __construct() {
		global $DIC;

		if($DIC !== null && $DIC->database() !== null) {
			$this->db = $DIC->database();
			$this->lastActivity = hrtime(true) / 1e9;
		}
	}

	public function connect(): void {
		$this->clearError();

		try {
			$this->requireDb();
		} catch(\Throwable $error) {
			$this->rememberError($error);
			throw $error;
		}
	}

	public function connected(): bool {
		return $this->db !== null && $this->attached && !$this->connectionLost;
	}

	public function disconnect(): void {
		if($this->connectionScopeDepth > 0 || $this->transactionActive) {
			throw new \RuntimeException('Cannot detach a pinned ILIAS database connection.');
		}
		// The native connection remains owned by ILIAS.
		$this->attached = false;
	}

	/** @inheritDoc */
	public function withConnectionScope(callable $work): mixed {
		return $this->runConnectionScope($work);
	}

	public function beginTransaction(): void {
		$this->clearError();

		try {
			$this->requireDb();

			if($this->transactionActive) {
				throw new \RuntimeException('Nested BASE3 database transactions are not supported.');
			}

			// SET TRANSACTION without SESSION is rejected if the shared connection is already in
			// a transaction. START TRANSACTION alone would implicitly commit that transaction.
			// This sets only the access mode of the next transaction, not session defaults.
			$this->db->manipulate('SET TRANSACTION READ WRITE');
			$this->db->manipulate('START TRANSACTION');
			$this->transactionActive = true;
		} catch(\Throwable $error) {
			$this->rememberError($error);
			throw $error;
		}
	}

	public function commit(): void {
		$this->clearError();

		try {
			$this->requireDb(false);

			if(!$this->transactionActive) {
				throw new \RuntimeException('No BASE3 database transaction is active.');
			}

			$this->db->manipulate('COMMIT AND NO CHAIN NO RELEASE');
			$this->transactionActive = false;
		} catch(\Throwable $error) {
			$this->rememberError($error);
			throw $error;
		}
	}

	public function rollback(): void {
		$this->clearError();

		try {
			$this->requireDb(false);

			if(!$this->transactionActive) {
				throw new \RuntimeException('No BASE3 database transaction is active.');
			}

			$this->db->manipulate('ROLLBACK AND NO CHAIN NO RELEASE');
			$this->transactionActive = false;
		} catch(\Throwable $error) {
			$this->rememberError($error);
			// A proven lost connection no longer owns a server transaction.
			// This rollback still fails; only later independent work may reconnect.
			if($this->connectionLost) $this->transactionActive = false;
			throw $error;
		}
	}

	public function nonQuery(string $query): void {
		$this->resetStatementState();

		try {
			$this->requireDb();

			$this->lastAffectedRows = $this->db->manipulate($query);
			$this->lastInsertId = $this->db->getLastInsertId();
		} catch(\Throwable $error) {
			$this->rememberError($error);
			throw $error;
		}
	}

	public function scalarQuery(string $query): mixed {
		$this->resetStatementState();
		$stmt = null;
		$value = null;

		try {
			$this->requireDb();

			$stmt = $this->db->query($query);
			$row = $this->db->fetchAssoc($stmt);

			if($row) {
				$values = array_values($row);
				$value = $values[0] ?? null;
			}
		} catch(\Throwable $error) {
			$this->rememberError($error);
			throw $error;
		} finally {
			if($stmt !== null && $this->db !== null) {
				$this->db->free($stmt);
			}
		}

		return $value;
	}

	public function singleQuery(string $query): ?array {
		$this->resetStatementState();
		$stmt = null;
		$row = null;

		try {
			$this->requireDb();

			$stmt = $this->db->query($query);
			$row = $this->db->fetchAssoc($stmt);
		} catch(\Throwable $error) {
			$this->rememberError($error);
			throw $error;
		} finally {
			if($stmt !== null && $this->db !== null) {
				$this->db->free($stmt);
			}
		}

		return $row ?: null;
	}

	public function &listQuery(string $query): array {
		$this->resetStatementState();
		$stmt = null;
		$list = [];

		try {
			$this->requireDb();

			$stmt = $this->db->query($query);

			while($row = $this->db->fetchAssoc($stmt)) {
				$values = array_values($row);
				$list[] = $values[0] ?? null;
			}
		} catch(\Throwable $error) {
			$this->rememberError($error);
			throw $error;
		} finally {
			if($stmt !== null && $this->db !== null) {
				$this->db->free($stmt);
			}
		}

		return $list;
	}

	public function &multiQuery(string $query): array {
		$this->resetStatementState();
		$stmt = null;
		$rows = [];

		try {
			$this->requireDb();

			$stmt = $this->db->query($query);

			while($row = $this->db->fetchAssoc($stmt)) {
				$rows[] = $row;
			}
		} catch(\Throwable $error) {
			$this->rememberError($error);
			throw $error;
		} finally {
			if($stmt !== null && $this->db !== null) {
				$this->db->free($stmt);
			}
		}

		return $rows;
	}

	public function affectedRows(): int {
		return $this->lastAffectedRows;
	}

	public function insertId(): int|string {
		return $this->lastInsertId;
	}

	public function escape(string $str): string {
		// Escapes to a quoted-safe fragment; callers still add surrounding quotes themselves.
		$str = str_replace(
			["\\", "\x00", "\n", "\r", "'", '"', "\x1a"],
			["\\\\", "\\0", "\\n", "\\r", "\\'", '\\"', "\\Z"],
			$str
		);

		return $str;
	}

	public function isError(): bool {
		return $this->lastError !== null;
	}

	public function errorNumber(): int {
		return $this->lastError !== null ? (int)$this->lastError->getCode() : 0;
	}

	public function errorMessage(): string {
		return $this->lastError?->getMessage() ?? '';
	}

	private function resetStatementState(): void {
		$this->lastAffectedRows = 0;
		$this->lastInsertId = 0;
		$this->lastError = null;
	}

	private function clearError(): void {
		$this->lastError = null;
	}

	private function rememberError(\Throwable $error): void {
		$this->lastError = $error;
		if($this->isConnectionLoss($error)) $this->connectionLost = true;
	}

	private function isConnectionLoss(\Throwable $error): bool {
		// ILIAS wraps PDOException as ilDatabaseException, retaining the cause.
		for($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
			$code = (string) $cause->getCode();
			if(in_array((int) $code, self::LOST_CONNECTION_CODES, true) || str_starts_with($code, '08')) return true;
			if($cause instanceof \PDOException && in_array((int) ($cause->errorInfo[1] ?? 0), self::LOST_CONNECTION_CODES, true)) return true;
		}
		return false;
	}

	private function requireDb(bool $allowReconnect = true): void {
		if($this->db === null) {
			throw new \RuntimeException('ILIAS database service is not available (DIC/database is null).');
		}
		if(!$allowReconnect || $this->transactionActive || $this->connectionScopeDepth > 0) {
			if(!$this->connected()) throw new \RuntimeException('Pinned ILIAS database connection was lost.');
			$this->lastActivity = hrtime(true) / 1e9;
			return;
		}

		if(!$this->connectionLost && hrtime(true) / 1e9 - $this->lastActivity >= self::PROBE_IDLE_SECONDS) {
			try {
				// Probe only, never repeat an application statement.
				$stmt = $this->db->query('SELECT 1');
				$this->db->free($stmt);
			} catch(\Throwable $error) {
				if(!$this->isConnectionLoss($error)) throw $error;
				$this->connectionLost = true;
			}
		}
		if($this->connectionLost) {
			// Native connect() constructs and initializes PDO on the shared service.
			// The old connection is known lost; do not replace a healthy host handle.
			if($this->db->connect() !== true) throw new \RuntimeException('ILIAS database reconnection failed.');
			$this->connectionLost = false;
		}
		$this->attached = true;
		$this->lastActivity = hrtime(true) / 1e9;
	}
}
