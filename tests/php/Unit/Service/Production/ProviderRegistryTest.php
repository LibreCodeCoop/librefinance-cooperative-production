<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Production;

use OCA\LibreFinanceCoopLibreCode\Tests\Fixtures\LibreCodeRevenueModel;
use OCA\LibreFinanceCooperativeProduction\Listener\ProductionProvidersListener;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContext;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionInput;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionOutcome;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\SettingsContribution;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerPolicy;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\WorkHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\CsvHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\ValuedEntriesModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProductionEntryService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProviderRegistry;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;

final class ProviderRegistryTest extends TestCase {
	/** A registry whose event registers these models (test double of the dispatcher). */
	public static function registry(ProductionModel ...$models): ProviderRegistry {
		return new ProviderRegistry(self::dispatcher(array_values($models)));
	}

	/**
	 * A registry whose event registers these hours sources.
	 *
	 * @param list<WorkHoursSource> $sources
	 */
	public static function withSources(array $sources): ProviderRegistry {
		return new ProviderRegistry(self::dispatcher([], sources: $sources));
	}

	/**
	 * A registry whose event registers these models, hours sources and settings screens.
	 *
	 * @param list<ProductionModel> $models
	 * @param list<WorkHoursSource> $sources
	 * @param list<SettingsContribution> $settings
	 */
	public static function withProviders(array $models, array $sources, array $settings): ProviderRegistry {
		return new ProviderRegistry(self::dispatcher($models, sources: $sources, settings: $settings));
	}

	/**
	 * @param list<ProductionModel> $models
	 * @param list<WorkHoursSource> $sources
	 * @param list<SettingsContribution> $settings
	 */
	private static function dispatcher(array $models, int &$dispatched = 0, array $sources = [],
		array $settings = []): IEventDispatcher {
		return new class($models, $dispatched, $sources, $settings) implements IEventDispatcher {
			/**
			 * @param list<ProductionModel> $models
			 * @param list<WorkHoursSource> $sources
			 * @param list<SettingsContribution> $settings
			 */
			public function __construct(private array $models, private int &$dispatched, private array $sources,
				private array $settings) {
			}

			public function dispatchTyped(Event $event): void {
				$this->dispatched++;
				if ($event instanceof RegisterProductionProvidersEvent) {
					foreach ($this->models as $model) {
						$event->registerModel($model);
					}
					foreach ($this->sources as $source) {
						$event->registerHoursSource($source);
					}
					foreach ($this->settings as $contribution) {
						$event->registerSettings($contribution);
					}
				}
			}
		};
	}

	public static function model(string $id, int $contract = ProductionModel::CONTRACT_VERSION): ProductionModel {
		return new class($id, $contract) implements ProductionModel {
			public function __construct(private string $id, private int $contract) {
			}

			public function id(): string {
				return $this->id;
			}

			public function contractVersion(): int {
				return $this->contract;
			}

			public function kernelVersion(): string {
				return 'synthetic-1';
			}

			public function assemble(ProductionContext $context, string $competence): ProductionInput {
				return new ProductionInput('2026-04', [], [], [], [], []);
			}

			public function calculate(ProductionContext $context, ProductionInput $input): ProductionOutcome {
				return new ProductionOutcome([]);
			}

			public function approvalDigest(ProductionContext $context, string $competence): ?string {
				return null;
			}

			public function assertApprovable(ProductionContext $context, int $runId): void {
			}
		};
	}

	public function testTheEventIsDispatchedOnceAndTheFirstRegistrationOfAnIdWins(): void {
		$dispatched = 0;
		$first = self::model('synthetic_model');
		$registry = new ProviderRegistry(self::dispatcher([$first, self::model('synthetic_model')], $dispatched));
		self::assertSame($first, $registry->model('synthetic_model'));
		self::assertNull($registry->model('other_model'));
		self::assertSame([], $registry->hoursSources());
		self::assertSame([], $registry->settingsContributions());
		self::assertSame(1, $dispatched);
	}

	public function testAModelOfAnotherContractIsNotOffered(): void {
		$registry = self::registry(self::model('future_model', ProductionModel::CONTRACT_VERSION + 1));
		self::assertNull($registry->model('future_model'));
	}

	public function testTheModulesOwnModelsWinOverAnotherAppsOfTheSameId(): void {
		$valued = self::valued();
		$registry = new ProviderRegistry(self::dispatcher([self::model('valued_entries')]), self::ownListener($valued));
		self::assertSame($valued, $registry->model('valued_entries'));
		self::assertSame(['valued_entries'], $registry->modelIds());
	}

	public function testTheAppRegistersItsOwnModelAndSource(): void {
		$valued = self::valued();
		$event = new RegisterProductionProvidersEvent();
		self::ownListener($valued)->handle($event);
		self::assertSame(['valued_entries' => $valued], $event->models());
		self::assertSame(['csv'], array_keys($event->hoursSources()));
		self::assertSame('lfcp-valued-1', $valued->kernelVersion());
		self::assertSame(ProductionModel::CONTRACT_VERSION, $valued->contractVersion());
	}

	public function testRevenueDistributionComesOnlyFromTheLibreCodeApp(): void {
		require_once dirname(__DIR__, 3) . '/Fixtures/LibreCodeRevenueModel.php';
		$librecode = new LibreCodeRevenueModel();
		// Another app's model of the id is ignored whether it registers before or after the LibreCode app's.
		foreach ([[self::model('revenue_distribution'), $librecode], [$librecode, self::model('revenue_distribution')]] as $models) {
			$registry = new ProviderRegistry(self::dispatcher($models), self::ownListener(self::valued()));
			self::assertSame($librecode, $registry->model('revenue_distribution'));
		}
		// Without the LibreCode app nothing provides it: the workspace's runs block.
		$registry = new ProviderRegistry(self::dispatcher([self::model('revenue_distribution')]), self::ownListener(self::valued()));
		self::assertNull($registry->model('revenue_distribution'));
		self::assertSame(['valued_entries'], $registry->modelIds());
	}

	public function testAnOwnedModelIdIsAcceptedOnlyFromItsOwners(): void {
		$event = new RegisterProductionProvidersEvent(['synthetic_model' => ['OCA\\LibreFinanceCoopLibreCode\\']]);
		$event->registerModel(self::model('synthetic_model'));
		$event->registerModel(self::model('open_model'));
		self::assertSame(['open_model'], array_keys($event->models()));
	}

	public static function source(string $id): WorkHoursSource {
		return new class($id) implements WorkHoursSource {
			public function __construct(private string $id) {
			}

			public function id(): string {
				return $this->id;
			}

			public function fetch(int $spaceId, string $competence, array $options): array {
				return ['hours' => [], 'skipped' => 0, 'contracts' => null, 'errors' => []];
			}
		};
	}

	public function testOnlyHoursSourcesWithAStorableIdAreOffered(): void {
		$ok = self::source('synth_8c');
		$registry = self::withSources([$ok, self::source('too_long_9'), self::source('Bad-Id'), self::source('')]);
		self::assertSame(['synth_8c' => $ok], $registry->hoursSources());
		self::assertSame($ok, $registry->hoursSource('synth_8c'));
		self::assertNull($registry->hoursSource('too_long_9'));
		self::assertNull($registry->hoursSource('csv'));
	}

	public function testTheModulesCsvSourceWinsAndKimaiComesFromTheConnector(): void {
		$listener = self::ownListener(self::valued());
		$foreign = self::source('kimai');
		$foreignCsv = self::source('csv');
		$registry = new ProviderRegistry(self::dispatcher([], sources: [$foreign, $foreignCsv]), $listener);
		self::assertSame(['csv', 'kimai'], array_keys($registry->hoursSources()));
		self::assertNotSame($foreignCsv, $registry->hoursSource('csv'));
		self::assertInstanceOf(CsvHoursSource::class, $registry->hoursSource('csv'));
		self::assertSame($foreign, $registry->hoursSource('kimai'));
		// Without the connector there is no kimai source.
		self::assertNull((new ProviderRegistry(self::dispatcher([]), $listener))->hoursSource('kimai'));
	}

	public function testTheTimeTrackerPolicyIsTheFirstRegistered(): void {
		$policy = static fn (string $id): TimeTrackerPolicy => new class($id) implements TimeTrackerPolicy {
			public function __construct(private string $id) {
			}

			public function id(): string {
				return $this->id;
			}

			public function apply(int $spaceId, string $competence, array $entries, \Closure $project, \Closure $customer,
				bool $contracted, array $internal): array {
				return ['entries' => [], 'dropped' => count($entries), 'contracts' => null];
			}
		};
		$event = new RegisterProductionProvidersEvent();
		self::assertNull($event->timeTrackerPolicy());
		$first = $policy('first');
		$event->registerTimeTrackerPolicy($first);
		$event->registerTimeTrackerPolicy($policy('second'));
		self::assertSame($first, $event->timeTrackerPolicy());
		self::assertNull(self::registry()->timeTrackerPolicy());
	}

	private static function valued(): ValuedEntriesModel {
		return new ValuedEntriesModel((new \ReflectionClass(ProductionEntryService::class))->newInstanceWithoutConstructor());
	}

	private static function ownListener(ValuedEntriesModel $valued): ProductionProvidersListener {
		return new ProductionProvidersListener($valued,
			(new \ReflectionClass(CsvHoursSource::class))->newInstanceWithoutConstructor());
	}
}
