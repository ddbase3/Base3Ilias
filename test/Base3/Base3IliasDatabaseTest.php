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


namespace Base3\Base3Ilias\Test\Base3;

use Base3\Base3Ilias\Base3\Base3IliasDatabase;
use ilDBPdoInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;


require_once __DIR__ . '/Base3IliasDatabaseTestFixture1.php';
final class Base3IliasDatabaseTest extends TestCase {

	private bool $hadDic = false;
	private mixed $originalDic = null;

	protected function setUp(): void {
		parent::setUp();
		$this->hadDic = array_key_exists('DIC', $GLOBALS);
		$this->originalDic = $GLOBALS['DIC'] ?? null;
	}

	protected function tearDown(): void {
		if($this->hadDic) {
			$GLOBALS['DIC'] = $this->originalDic;
		} else {
			unset($GLOBALS['DIC']);
		}

		parent::tearDown();
	}

	public function testInsertUsesNativeIdWithoutExtraSql(): void {
		$sql = "INSERT INTO example_table (name) VALUES ('test')";
		$db = $this->createMock(ilDBPdoInterface::class);
		$db->expects(self::once())->method('manipulate')->with($sql)->willReturn(1);
		$db->expects(self::once())->method('getLastInsertId')->willReturn(123);
		$db->expects(self::never())->method('query');

		$adapter = $this->createAdapter($db);
		$adapter->nonQuery($sql);

		self::assertSame(1, $adapter->affectedRows());
		self::assertSame(123, $adapter->insertId());
		self::assertFalse($adapter->isError());
	}

	public function testSubsequentUpdateAndDeleteDoNotExposeStaleInsertId(): void {
		$db = $this->createMock(ilDBPdoInterface::class);
		$db->expects(self::exactly(3))->method('manipulate')->willReturnOnConsecutiveCalls(1, 2, 1);
		$db->expects(self::exactly(3))->method('getLastInsertId')->willReturnOnConsecutiveCalls(123, 0, 0);
		$db->expects(self::never())->method('query');

		$adapter = $this->createAdapter($db);
		$adapter->nonQuery("INSERT INTO example_table (name) VALUES ('test')");
		self::assertSame(123, $adapter->insertId());

		$adapter->nonQuery("UPDATE example_table SET name = 'updated'");
		self::assertSame(2, $adapter->affectedRows());
		self::assertSame(0, $adapter->insertId());

		$adapter->nonQuery('DELETE FROM example_table WHERE id = 123');
		self::assertSame(1, $adapter->affectedRows());
		self::assertSame(0, $adapter->insertId());
	}

	public function testFailedWriteResetsStatementStateAndRemembersError(): void {
		$error = new RuntimeException('Database write failed.', 1234);
		$db = $this->createMock(ilDBPdoInterface::class);
		$db->expects(self::once())->method('manipulate')->willThrowException($error);
		$db->expects(self::never())->method('getLastInsertId');
		$db->expects(self::never())->method('query');

		$adapter = $this->createAdapter($db);

		try {
			$adapter->nonQuery("INSERT INTO example_table (name) VALUES ('test')");
			self::fail('Expected a database exception.');
		} catch(RuntimeException $caught) {
			self::assertSame($error, $caught);
		}

		self::assertSame(0, $adapter->affectedRows());
		self::assertSame(0, $adapter->insertId());
		self::assertTrue($adapter->isError());
		self::assertSame(1234, $adapter->errorNumber());
		self::assertSame('Database write failed.', $adapter->errorMessage());
	}

	public function testTransactionUsesSqlOnTheSharedNativeConnection(): void {
		$sql = "INSERT INTO example_table (name) VALUES ('test')";
		$db = $this->createMock(ilDBPdoInterface::class);
		$db->expects(self::never())->method('beginTransaction');
		$db->expects(self::never())->method('commit');
		$db->expects(self::never())->method('rollback');
		$queries = [];
		$db->expects(self::exactly(7))->method('manipulate')->willReturnCallback(
			static function(string $query) use (&$queries, $sql): int {
				$queries[] = $query;
				return $query === $sql ? 1 : 0;
			}
		);
		$db->expects(self::once())->method('getLastInsertId')->willReturn(123);
		$adapter = $this->createAdapter($db);
		$adapter->beginTransaction();
		$adapter->nonQuery($sql);
		$adapter->commit();
		$adapter->beginTransaction();
		$adapter->rollback();

		self::assertSame([
			'SET TRANSACTION READ WRITE', 'START TRANSACTION', $sql,
			'COMMIT AND NO CHAIN NO RELEASE',
			'SET TRANSACTION READ WRITE', 'START TRANSACTION', 'ROLLBACK AND NO CHAIN NO RELEASE'
		], $queries);
		self::assertSame(1, $adapter->affectedRows());
		self::assertSame(123, $adapter->insertId());
		self::assertFalse($adapter->isError());
	}

	public function testNestedTransactionDoesNotStartOrCommitAnotherTransaction(): void {
		$db = $this->createMock(ilDBPdoInterface::class);
		$queries = [];
		$db->expects(self::exactly(3))->method('manipulate')->willReturnCallback(
			static function(string $query) use (&$queries): int {
				$queries[] = $query;
				return 0;
			}
		);
		$adapter = $this->createAdapter($db);
		$adapter->beginTransaction();
		try {
			$adapter->beginTransaction();
			self::fail('Nested transaction accepted.');
		} catch(RuntimeException $error) {
			self::assertTrue($adapter->isError());
		}
		$adapter->rollback();
		self::assertSame([
			'SET TRANSACTION READ WRITE', 'START TRANSACTION', 'ROLLBACK AND NO CHAIN NO RELEASE'
		], $queries);
	}

	public function testExistingHostTransactionIsNotCommittedOrRolledBack(): void {
		$error = new RuntimeException('Transaction characteristics cannot be changed while a transaction is in progress.', 1568);
		$db = $this->createMock(ilDBPdoInterface::class);
		$db->expects(self::once())->method('manipulate')->with('SET TRANSACTION READ WRITE')->willThrowException($error);
		$adapter = $this->createAdapter($db);
		try {
			$adapter->beginTransaction();
			self::fail('Existing host transaction was accepted.');
		} catch(RuntimeException $caught) {
			self::assertSame($error, $caught);
			self::assertSame(1568, $adapter->errorNumber());
		}
		foreach(['commit', 'rollback'] as $method) {
			try {
				$adapter->$method();
				self::fail('Foreign transaction completion was accepted.');
			} catch(RuntimeException $caught) {
				self::assertSame('No BASE3 database transaction is active.', $caught->getMessage());
			}
		}
	}

	public function testFailedCommitKeepsRollbackAvailable(): void {
		$error = new RuntimeException('Commit failed.', 1213);
		$db = $this->createMock(ilDBPdoInterface::class);
		$queries = [];
		$db->expects(self::exactly(4))->method('manipulate')->willReturnCallback(
			static function(string $query) use (&$queries, $error): int {
				$queries[] = $query;
				if($query === 'COMMIT AND NO CHAIN NO RELEASE') throw $error;
				return 0;
			}
		);
		$adapter = $this->createAdapter($db);
		$adapter->beginTransaction();
		try {
			$adapter->commit();
			self::fail('Failed commit was accepted.');
		} catch(RuntimeException $caught) {
			self::assertSame($error, $caught);
			self::assertSame(1213, $adapter->errorNumber());
		}
		$adapter->rollback();
		self::assertSame([
			'SET TRANSACTION READ WRITE', 'START TRANSACTION',
			'COMMIT AND NO CHAIN NO RELEASE', 'ROLLBACK AND NO CHAIN NO RELEASE'
		], $queries);
		self::assertFalse($adapter->isError());
	}

	public function testFailedStartDoesNotClaimTransaction(): void {
		$error = new RuntimeException('START failed.', 1205);
		$db = $this->createMock(ilDBPdoInterface::class);
		$db->expects(self::exactly(2))->method('manipulate')->willReturnCallback(
			static function(string $query) use ($error): int {
				if($query === 'START TRANSACTION') throw $error;
				self::assertSame('SET TRANSACTION READ WRITE', $query);
				return 0;
			}
		);
		$adapter = $this->createAdapter($db);
		try {
			$adapter->beginTransaction();
			self::fail('Failed START was accepted.');
		} catch(RuntimeException $caught) {
			self::assertSame($error, $caught);
		}
		$this->expectExceptionMessage('No BASE3 database transaction is active.');
		$adapter->rollback();
	}

	public function testFailedRollbackKeepsTransactionOwnership(): void {
		$error = new RuntimeException('Rollback failed.', 1213);
		$db = $this->createMock(ilDBPdoInterface::class);
		$queries = [];
		$db->expects(self::exactly(4))->method('manipulate')->willReturnCallback(
			static function(string $query) use (&$queries, $error): int {
				$queries[] = $query;
				if(count($queries) === 3) throw $error;
				return 0;
			}
		);
		$adapter = $this->createAdapter($db);
		$adapter->beginTransaction();
		try {
			$adapter->rollback();
			self::fail('Failed rollback was accepted.');
		} catch(RuntimeException $caught) {
			self::assertSame($error, $caught);
			self::assertSame(1213, $adapter->errorNumber());
		}
		try {
			$adapter->beginTransaction();
			self::fail('A new transaction was started after a failed rollback.');
		} catch(RuntimeException $caught) {
			self::assertSame('Nested BASE3 database transactions are not supported.', $caught->getMessage());
		}
		$adapter->rollback();
		self::assertSame([
			'SET TRANSACTION READ WRITE', 'START TRANSACTION',
			'ROLLBACK AND NO CHAIN NO RELEASE', 'ROLLBACK AND NO CHAIN NO RELEASE'
		], $queries);
		self::assertFalse($adapter->isError());
	}


	public function testNestedConnectionScopesReuseNativeConnectionAndRejectDisconnect(): void {
		$db = $this->createMock(ilDBPdoInterface::class);
		$db->expects(self::never())->method('connect');
		$db->expects(self::once())->method('manipulate')->willReturn(1);
		$db->expects(self::once())->method('getLastInsertId')->willReturn(0);
		$adapter = $this->createAdapter($db);
		$result = $adapter->withConnectionScope(function() use ($adapter): string {
			try {
				$adapter->disconnect();
				self::fail('Scoped connection was detached.');
			} catch(RuntimeException $error) {
				self::assertStringContainsString('pinned', $error->getMessage());
			}
			return $adapter->withConnectionScope(function() use ($adapter): string {
				$adapter->nonQuery('UPDATE example_table SET name = name');
				return 'done';
			});
		});
		self::assertSame('done', $result);
		$adapter->disconnect();
		self::assertFalse($adapter->connected());
		$adapter->connect();
		self::assertTrue($adapter->connected());
	}

	public function testLostConnectionIsNeverReopenedInsideScopeOrWritesReplayed(): void {
		$lost = new \PDOException('Native connection lost.', 2006);
		$wrapped = new RuntimeException('Native PDO query failed.', 0, $lost);
		$db = $this->createMock(ilDBPdoInterface::class);
		$db->expects(self::once())->method('manipulate')->willThrowException($wrapped);
		$db->expects(self::once())->method('connect')->willReturn(true);
		$adapter = $this->createAdapter($db);
		try {
			$adapter->withConnectionScope(function() use ($adapter, $wrapped): void {
				try {
					$adapter->nonQuery('UPDATE example_table SET name = name');
					self::fail('A failed statement was accepted.');
				} catch(RuntimeException $error) {
					self::assertSame($wrapped, $error);
				}
				self::assertFalse($adapter->connected());
				try {
					$adapter->connect();
					self::fail('A scoped connection was reopened.');
				} catch(RuntimeException $error) {
					self::assertStringContainsString('Pinned', $error->getMessage());
				}
			});
			self::fail('Lost scope returned success.');
		} catch(RuntimeException $error) {
			self::assertStringContainsString('Scoped database connection was lost', $error->getMessage());
		}
		$adapter->connect();
		self::assertTrue($adapter->connected());
	}

	public function testIdleProbeReconnectsBeforeDispatchingNewWork(): void {
		$db = $this->createMock(ilDBPdoInterface::class);
		$db->expects(self::once())->method('query')->with('SELECT 1')->willThrowException(new \PDOException('Connection lost.', 2006));
		$db->expects(self::once())->method('connect')->willReturn(true);
		$db->expects(self::once())->method('manipulate')->with('UPDATE example_table SET name = name')->willReturn(1);
		$db->expects(self::once())->method('getLastInsertId')->willReturn(0);
		$adapter = $this->createAdapter($db);
		(new \ReflectionProperty(Base3IliasDatabase::class, 'lastActivity'))->setValue($adapter, 0.0);
		$adapter->nonQuery('UPDATE example_table SET name = name');
		self::assertSame(1, $adapter->affectedRows());
		self::assertFalse($adapter->isError());
	}

	public function testLostTransactionCannotCommitOrRollbackOnReplacementConnection(): void {
		$db = $this->createMock(ilDBPdoInterface::class);
		$db->expects(self::exactly(3))->method('manipulate')->willReturnCallback(
			static function(string $sql): int {
				if($sql === 'UPDATE example_table SET name = name') throw new \PDOException('Connection lost.', 2013);
				self::assertContains($sql, ['SET TRANSACTION READ WRITE', 'START TRANSACTION']);
				return 0;
			}
		);
		$db->expects(self::once())->method('connect')->willReturn(true);
		$adapter = $this->createAdapter($db);
		$adapter->beginTransaction();
		try {
			$adapter->nonQuery('UPDATE example_table SET name = name');
			self::fail('Lost write was accepted.');
		} catch(\PDOException) {
			self::assertFalse($adapter->connected());
		}
		foreach(['commit', 'rollback'] as $method) {
			try {
				$adapter->$method();
				self::fail('Transaction completion on a lost connection was accepted.');
			} catch(RuntimeException $error) {
				self::assertStringContainsString('Pinned', $error->getMessage());
			}
		}
		$adapter->connect();
		self::assertTrue($adapter->connected());
	}

	private function createAdapter(ilDBPdoInterface $db): Base3IliasDatabase {
		$GLOBALS['DIC'] = new Base3IliasDatabaseTestFixture1($db);

		return new Base3IliasDatabase();
	}
}
