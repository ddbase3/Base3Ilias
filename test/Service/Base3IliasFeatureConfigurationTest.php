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


namespace Base3\Base3Ilias\Test\Service;

use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Authorization\Api\IFeature;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use Base3\Core\Usermanager\UserCriterionEvaluator;
use Base3\Base3Ilias\Service\Base3IliasFeatureConfiguration;
use Base3\Core\Usermanager\AudienceCatalog;
use Base3\CoreFoundation\Usermanager\Api\IGroup;
use Base3\Core\Usermanager\Definition\Base3AuthenticatedGroup;
use Base3\Core\Usermanager\Criterion\Base3AuthenticatedCriterion;
use PHPUnit\Framework\TestCase;


require_once __DIR__ . '/Base3IliasFeatureConfigurationTestFixture1.php';
final class Base3IliasFeatureConfigurationTest extends TestCase {

	public function testEmptyHostOverrideNeverRestoresCodeDefaults(): void {
		$feature = $this->feature();
		$store = $this->createMock(ISettingsStore::class);
		$store->method('get')->willReturn(['rules' => ['testauthorizationfeature' => []]]);
		self::assertSame([], $this->configuration($store)->getFeatureAudience($feature));
	}

	public function testSingleDatasetStoresCriteriaAndGroups(): void {
		$store = $this->createMock(ISettingsStore::class);
		$rules = ['testauthorizationfeature' => ['any' => [
			['group' => 'authenticated'],
			['criterion' => 'base3useridcriterion', 'config' => ['user_ids' => [42]]]
		]]];
		$map = $this->createMock(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturnCallback(fn(string $interface): array => match ($interface) {
			IFeature::class => [$this->feature()],
			IGroup::class => [new Base3AuthenticatedGroup()],
			default => []
		});
		$map->method('getInstanceByInterfaceName')->willReturnCallback(static fn($api, $name) => match ($name) {
			'base3useridcriterion' => new \Base3\Core\Usermanager\Criterion\Base3UserIdCriterion(),
			'base3authenticatedcriterion' => new Base3AuthenticatedCriterion(),
			default => null
		});
		$store->expects(self::once())->method('set')->with('base3_authorization_features', 'catalog', ['rules' => $rules]);
		$store->expects(self::once())->method('save');
		$this->configuration($store, $map)->replaceFeatures($rules);
	}

	public function testLegacyGrantsAreConvertedOnlyByMigration(): void {
		$store = $this->createMock(ISettingsStore::class);
		$store->method('get')->willReturn(['grants' => ['testauthorizationfeature' => ['authenticated', 'development'], 'blocked' => []]]);
		$store->expects(self::once())->method('set')->with('base3_authorization_features', 'catalog', [
			'rules' => [
				'testauthorizationfeature' => ['any' => [['group' => 'authenticated'], ['group' => 'development']]],
				'blocked' => []
			]
		]);
		$store->expects(self::once())->method('save');
		(new Base3IliasFeatureConfiguration($store))->migrateLegacy();
	}

	public function testNoImplicitRuntimeLegacyRead(): void {
		$store = $this->createMock(ISettingsStore::class);
		$store->method('get')->willReturn(['grants' => ['testauthorizationfeature' => ['authenticated']]]);
		$this->expectException(\RuntimeException::class);
		$this->configuration($store)->getFeatureAudience($this->feature());
	}

	public function testUnknownFeatureGroupCannotBeSaved(): void {
		$store = $this->createMock(ISettingsStore::class);
		$store->expects(self::never())->method('set');
		$this->expectException(\InvalidArgumentException::class);
		$this->configuration($store)->replaceFeatures(['testauthorizationfeature' => ['group' => 'missing']]);
	}


	public function testAbsentOverrideUsesFeatureDefaultAudience(): void {
		$store = $this->createMock(ISettingsStore::class);
		$store->method('get')->willReturn([]);
		self::assertSame(['group' => 'authenticated'], $this->configuration($store)->getFeatureAudience($this->feature()));
	}

	public function testExplicitOverrideIsReadAtEachEvaluation(): void {
		$store = $this->createMock(ISettingsStore::class);
		$store->expects(self::exactly(2))->method('get')->with('base3_authorization_features', 'catalog', [])
			->willReturn(['rules' => ['testauthorizationfeature' => ['group' => 'presentation']]]);
		$config = $this->configuration($store);
		self::assertSame(['group' => 'presentation'], $config->getFeatureAudience($this->feature()));
		self::assertSame(['group' => 'presentation'], $config->getFeatureAudience($this->feature()));
	}

	public function testSavingEmptyAudienceOverridesCodeDefaultImmediately(): void {
		$store = $this->createMock(ISettingsStore::class);
		$dataset = [];
		$store->method('get')->willReturnCallback(static function(string $group) use (&$dataset): array { return $group === 'base3_authorization_features' ? $dataset : []; });
		$store->expects(self::once())->method('set')->with('base3_authorization_features', 'catalog', ['rules' => ['testauthorizationfeature' => []]])->willReturnCallback(static function(string $group, string $name, array $value) use (&$dataset): void { $dataset = $value; });
		$store->expects(self::once())->method('save');
		$config = $this->configuration($store);
		$config->replaceFeatures(['testauthorizationfeature' => []]);
		self::assertSame([], $config->getFeatureAudience($this->feature()));
	}

	public function testRejectedFeatureDefinitionsCannotBePersisted(): void {
		foreach ([
			[7 => []],
			['' => []],
			['feature' => 'invalid'],
			['feature' => ['group' => 'missing']],
			['feature' => ['criterion' => 'unknowncriterion', 'config' => []]]
		] as $rules) {
			$store = $this->createMock(ISettingsStore::class);
			$store->expects(self::never())->method('set');
			$store->expects(self::never())->method('save');
			try {
				$this->configuration($store)->replaceFeatures($rules);
				self::fail('Invalid feature rules must be rejected before persistence.');
			} catch (\InvalidArgumentException $error) {
				self::assertNotSame('', $error->getMessage());
			}
		}
	}

	public function testMigrationDoesNothingWithoutLegacyGrants(): void {
		$store = $this->createMock(ISettingsStore::class);
		$store->method('get')->willReturn(['rules' => ['testauthorizationfeature' => []]]);
		$store->expects(self::never())->method('set');
		$store->expects(self::never())->method('save');
		(new Base3IliasFeatureConfiguration($store))->migrateLegacy();
	}

	public function testMigrationRejectsConflictingAndMalformedGrantsBeforeWriting(): void {
		foreach ([
			['grants' => [], 'rules' => []],
			['grants' => 'invalid'],
			['grants' => [4 => []]],
			['grants' => ['feature' => 'invalid']],
			['grants' => ['feature' => ['group' => true]]],
			['grants' => ['feature' => [' ']]],
			['grants' => ['feature' => ['named' => 'authenticated']]]
		] as $dataset) {
			$store = $this->createMock(ISettingsStore::class);
			$store->method('get')->willReturn($dataset);
			$store->expects(self::never())->method('set');
			$store->expects(self::never())->method('save');
			try {
				(new Base3IliasFeatureConfiguration($store))->migrateLegacy();
				self::fail('Invalid legacy audience settings must not be migrated.');
			} catch (\InvalidArgumentException $error) {
				self::assertNotSame('', $error->getMessage());
			}
		}
	}

	public function testLegacyMigrationIsVisibleToSharedCatalog(): void {
		$dataset = ['rules' => ['testauthorizationfeature' => ['group' => 'authenticated']]];
		$store = $this->createMock(ISettingsStore::class);
		$store->method('get')->willReturnCallback(static function() use (&$dataset): array { return $dataset; });
		$store->method('set')->willReturnCallback(static function(string $group, string $name, array $value) use (&$dataset): void { $dataset = $value; });
		$store->expects(self::once())->method('save');
		$config = $this->configuration($store);
		self::assertSame(['group' => 'authenticated'], $config->getFeatureAudience($this->feature()));
		$dataset = ['grants' => ['testauthorizationfeature' => ['presentation']]];
		(new Base3IliasFeatureConfiguration($store))->migrateLegacy();
		self::assertSame(['any' => [['group' => 'presentation']]], $config->getFeatureAudience($this->feature()));
	}

	public function testMalformedStoredAudienceCatalogIsRejected(): void {
		foreach ([
			['rules' => 'invalid'],
			['rules' => [['group' => 'authenticated']]],
			['rules' => [4 => []]],
			['rules' => ['testauthorizationfeature' => 'invalid']]
		] as $dataset) {
			$store = $this->createMock(ISettingsStore::class);
			$store->method('get')->willReturn($dataset);
			try {
				$this->configuration($store)->getFeatureAudience($this->feature());
				self::fail('Malformed feature settings must not be used.');
			} catch (\InvalidArgumentException $error) {
				self::assertNotSame('', $error->getMessage());
			}
		}
	}

	public function testGroupReferenceFallsBackToCodeDefault(): void {
		$store = $this->createMock(ISettingsStore::class);
		$store->method('get')->willReturn([]);
		$map = $this->createMock(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([new \stdClass(), $this->feature()]);
		$config = $this->configuration($store, $map);
		self::assertTrue($config->referencesGroup('authenticated'));
		self::assertFalse($config->referencesGroup('presentation'));
	}

	public function testGroupReferenceFindsNestedAnyAllAndNotLeaves(): void {
		$store = $this->createMock(ISettingsStore::class);
		$store->method('get')->willReturn(['rules' => ['testauthorizationfeature' => [
			'all' => [
				['group' => 'presentation'],
				['not' => ['any' => [['group' => 'blocked'], ['group' => 'suspended']]]]
			]
		]]]);
		$map = $this->createMock(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([$this->feature()]);
		$config = $this->configuration($store, $map);
		foreach (['presentation', 'blocked', 'suspended'] as $name) self::assertTrue($config->referencesGroup($name));
		self::assertFalse($config->referencesGroup('authenticated'));
	}

	public function testEmptyOverrideRemovesReferencesFromCodeDefault(): void {
		$store = $this->createMock(ISettingsStore::class);
		$store->method('get')->willReturn(['rules' => ['testauthorizationfeature' => []]]);
		$map = $this->createMock(IClassMap::class);
		$map->method('getInstancesByInterface')->willReturn([$this->feature()]);
		self::assertFalse($this->configuration($store, $map)->referencesGroup('authenticated'));
	}

	private function configuration(ISettingsStore $store, ?IClassMap $map = null ): AudienceCatalog {
		if ($map === null) {
			$map = $this->createMock(IClassMap::class);
			$map->method('getInstancesByInterface')->willReturnCallback(fn(string $interface): array => match ($interface) {
				IFeature::class => [$this->feature()],
				IGroup::class => [new Base3AuthenticatedGroup()],
				default => []
			});
			$map->method('getInstanceByInterfaceName')->willReturnCallback(static fn(string $api, string $name) => $name === 'base3authenticatedcriterion' ? new Base3AuthenticatedCriterion() : null);
		}
		return new AudienceCatalog($store, $map, new UserCriterionEvaluator($map), 'base3ilias', 'groups', 'base3_authorization_features', 'catalog', ['managed', 'code']);
	}

	private function feature(): IFeature {
		return new Base3IliasFeatureConfigurationTestFixture1();
	}
}
