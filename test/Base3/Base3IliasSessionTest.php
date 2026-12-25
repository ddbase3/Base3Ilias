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

use Base3\Base3Ilias\Base3\Base3IliasSession;
use Base3\CoreFoundation\Database\Api\IDatabase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;

final class Base3IliasSessionTest extends TestCase {

	public function testHostSessionIsNotStartedOrReplacedByBase3(): void {
		$session = new Base3IliasSession($this->createMock(IDatabase::class));
		self::assertSame(class_exists('ilSession') && session_status() === PHP_SESSION_ACTIVE, $session->started());
		self::assertSame($session->started(), $session->start());
		self::assertSame($session->started() ? session_id() : '', $session->getId());
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testReleasedSessionCanBeScopedAndPreservesHostData(): void {
		$path = $this->openNativeTestSession();
		try {
			$db = $this->createMock(IDatabase::class);
			$db->expects(self::exactly(3))->method('beginTransaction');
			$db->expects(self::exactly(3))->method('singleQuery')->willReturn(['expires' => time() + 300]);
			$db->expects(self::exactly(3))->method('commit');
			$db->expects(self::never())->method('rollback');
			$db->method('escape')->willReturnCallback(static fn(string $id): string => $id);
			$session = new Base3IliasSession($db);
			$id = $session->getId();
			$session->set('counter', 1);
			self::assertTrue($session->release());
			self::assertFalse($session->started());
			self::assertSame($id, $session->getId());
			self::assertSame(null, $session->get('counter'));
			self::assertSame(2, $session->withSession(function() use ($session): int {
				self::assertSame(1, $session->get('counter'));
				try {
					$session->release();
					self::fail('An active nested session scope was released.');
				} catch(\RuntimeException $error) {
					self::assertStringContainsString('active scope', $error->getMessage());
				}
				return $session->withSession(function() use ($session): int {
					$session->set('counter', 2);
					return $session->get('counter');
				});
			}));
			self::assertFalse($session->started());
			try {
				$session->withSession(function() use ($session): void {
					$session->set('counter', 3);
					throw new \LogicException('callback failed');
				});
				self::fail('Callback failure was swallowed.');
			} catch(\LogicException $error) {
				self::assertSame('callback failed', $error->getMessage());
			}
			$session->withSession(function() use ($session, $id): void {
				self::assertSame($id, $session->getId());
				self::assertSame(3, $session->get('counter'));
				self::assertTrue($session->destroy());
				self::assertFalse($session->has('counter'));
				self::assertSame('native value', \ilSession::get('host_value'));
				self::assertSame(42, \ilSession::get('_authsession_user_id'));
			});
			self::assertFalse($session->started());
		} finally {
			$this->removeNativeTestSession($path);
		}
	}

	public static function invalidNativeRows(): array {
		return ['deleted' => [null], 'expired' => [['expires' => 1]]];
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[DataProvider('invalidNativeRows')]
	public function testDeletedOrExpiredNativeSessionIsNotRecreated(?array $row): void {
		$path = $this->openNativeTestSession();
		try {
			$db = $this->createMock(IDatabase::class);
			$db->expects(self::once())->method('beginTransaction');
			$db->expects(self::once())->method('singleQuery')->willReturn($row);
			$db->expects(self::once())->method('rollback');
			$db->expects(self::never())->method('commit');
			$session = new Base3IliasSession($db);
			self::assertTrue($session->release());
			self::assertFalse($session->start());
			self::assertSame('', $session->getId());
			self::assertFalse($session->started());
			self::assertFalse($session->start());
		} finally {
			$this->removeNativeTestSession($path);
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testChangedNativeIdentityRejectsCallbackWithoutWriting(): void {
		$path = $this->openNativeTestSession();
		try {
			$db = $this->createMock(IDatabase::class);
			$db->expects(self::once())->method('beginTransaction');
			$db->expects(self::once())->method('singleQuery')->willReturn(['expires' => time() + 300]);
			$db->expects(self::once())->method('rollback');
			$db->expects(self::never())->method('commit');
			$session = new Base3IliasSession($db);
			self::assertTrue($session->release());
			self::assertTrue(session_start());
			\ilSession::set('_authsession_user_id', 99);
			self::assertTrue(session_write_close());
			try {
				$session->withSession(static function(): void {
					self::fail('Callback ran with a changed identity.');
				});
				self::fail('Changed identity accepted.');
			} catch(\RuntimeException $error) {
				self::assertStringContainsString('session', $error->getMessage());
			}
			self::assertSame('', $session->getId());
			self::assertFalse($session->started());
			self::assertTrue(session_start());
			self::assertSame(99, \ilSession::get('_authsession_user_id'));
			session_abort();
		} finally {
			$this->removeNativeTestSession($path);
		}
	}

	private function openNativeTestSession(): string {
		if(!class_exists('ilSession')) self::markTestSkipped('Native ILIAS session class required.');
		if(session_status() === PHP_SESSION_ACTIVE) self::markTestSkipped('An unrelated host session is active.');
		$path = sys_get_temp_dir() . '/base3-ilias-session-' . bin2hex(random_bytes(12));
		self::assertTrue(mkdir($path, 0700));
		// Native ilSession's key API over an isolated PHP file handler. The
		// existing ILIAS database row is mocked; no real user session is touched.
		ini_set('session.save_handler', 'files');
		ini_set('session.save_path', $path);
		ini_set('session.use_cookies', '0');
		ini_set('session.cache_limiter', '');
		session_id('');
		self::assertTrue(session_start());
		\ilSession::set('_authsession_user_id', 42);
		\ilSession::set('_authsession_authenticated', true);
		\ilSession::set('_authsession_expired', 0);
		\ilSession::set('host_value', 'native value');
		return $path;
	}

	private function removeNativeTestSession(string $path): void {
		if(session_status() === PHP_SESSION_ACTIVE) session_abort();
		foreach(glob($path . '/sess_*') ?: [] as $file) unlink($file);
		rmdir($path);
	}
}
