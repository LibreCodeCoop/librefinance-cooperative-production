<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Production;

use OCA\LibreFinanceCooperativeProduction\Listener\ProductionProvidersListener;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionContext;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionInput;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionOutcome;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\RevenueDistributionModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\ValuedEntriesModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProductionEntryService;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProviderRegistry;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;

final class ProviderRegistryTest extends TestCase {
	/** A registry whose event registers these models (test double of the dispatcher). */
	public static function registry(ProductionModel ...$models): ProviderRegistry {
		return new ProviderRegistry(self::dispatcher($models));
	}

	/** @param list<ProductionModel> $models */
	private static function dispatcher(array $models, int &$dispatched = 0): IEventDispatcher {
		return new class($models, $dispatched) implements IEventDispatcher {
			/** @param list<ProductionModel> $models */
			public function __construct(private array $models, private int &$dispatched) {
			}

			public function dispatchTyped(Event $event): void {
				$this->dispatched++;
				if ($event instanceof RegisterProductionProvidersEvent) {
					foreach ($this->models as $model) {
						$event->registerModel($model);
					}
				}
			}
		};
	}

	private static function model(string $id, int $contract = ProductionModel::CONTRACT_VERSION): ProductionModel {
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
		$valued = new ValuedEntriesModel((new \ReflectionClass(ProductionEntryService::class))->newInstanceWithoutConstructor());
		$revenue = (new \ReflectionClass(RevenueDistributionModel::class))->newInstanceWithoutConstructor();
		$foreign = self::model('revenue_distribution');
		$registry = new ProviderRegistry(self::dispatcher([$foreign, self::model('valued_entries')]),
			new ProductionProvidersListener($revenue, $valued));
		self::assertSame($revenue, $registry->model('revenue_distribution'));
		self::assertSame($valued, $registry->model('valued_entries'));
	}

	public function testTheAppRegistersItsOwnModels(): void {
		$revenue = (new \ReflectionClass(RevenueDistributionModel::class))->newInstanceWithoutConstructor();
		$valued = new ValuedEntriesModel((new \ReflectionClass(ProductionEntryService::class))->newInstanceWithoutConstructor());
		$event = new RegisterProductionProvidersEvent();
		(new ProductionProvidersListener($revenue, $valued))->handle($event);
		self::assertSame(['revenue_distribution' => $revenue, 'valued_entries' => $valued], $event->models());
		self::assertSame(['lfcp-kernel-1', 'lfcp-valued-1'], [$revenue->kernelVersion(), $valued->kernelVersion()]);
		self::assertSame([ProductionModel::CONTRACT_VERSION, ProductionModel::CONTRACT_VERSION],
			[$revenue->contractVersion(), $valued->contractVersion()]);
	}
}
