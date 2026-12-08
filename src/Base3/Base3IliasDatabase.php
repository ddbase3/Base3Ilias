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
use ilDBPdoInterface;

/**
 * Base3IliasDatabase
 *
 * Adapter that maps the BASE3 IDatabase interface to the ILIAS PDO database service (ilDBPdoInterface).
 *
 * Notes / limitations:
 * - ILIAS manages the database connection lifecycle via DIC; connect() validates availability and
 *   disconnect() is a no-op.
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
class Base3IliasDatabase implements IDatabase {

	/**
	 * @var ilDBPdoInterface|null
	 */
	private ?ilDBPdoInterface $db = null;

	private int $lastAffectedRows = 0;
	private int|string $lastInsertId = 0;
	private ?\Throwable $lastError = null;
	private bool $transactionActive = false;

	public function __construct() {
		global $DIC;

		if($DIC !== null && $DIC->database() !== null) {
			$this->db = $DIC->database();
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
		return $this->db !== null;
	}

	public function disconnect(): void {
		// ILIAS manages the DB connection lifecycle via DIC.
		// Closing the shared connection here would affect the complete request.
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
			$this->requireDb();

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
			$this->requireDb();

			if(!$this->transactionActive) {
				throw new \RuntimeException('No BASE3 database transaction is active.');
			}

			$this->db->manipulate('ROLLBACK AND NO CHAIN NO RELEASE');
			$this->transactionActive = false;
		} catch(\Throwable $error) {
			$this->rememberError($error);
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
	}

	private function requireDb(): void {
		if($this->db === null) {
			throw new \RuntimeException('ILIAS database service is not available (DIC/database is null).');
		}
	}
}
