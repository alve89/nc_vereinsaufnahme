<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use RuntimeException;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Service\AdmissionConfigurationValidator;
use OCA\Vereinsaufnahme\Service\GroupMappingService;
use OCA\Vereinsbuchhaltung\Db\ContributionGroup;
use OCA\Vereinsbuchhaltung\Service\ContributionGroupService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdmissionConfigurationValidatorTest extends TestCase {

    private function createFixture(
        array $options = [],
        array $mocks = []
    ): array {

        $types = [
            'config' => IConfig::class,
            'groups' => ContributionGroupService::class,
            'mapping' => GroupMappingService::class,
            'time' => ITimeFactory::class,
        ];

        $f = [];

        foreach ($types as $key => $type) {
            $f[$key] = in_array($key, $mocks, true)
                ? $this->createMock($type)
                : $this->createStub($type);
        }

        $membershipType = $options['membershipType'] ?? 'active';
        $groupId = $membershipType === 'passive' ? 2 : 1;
        $amount = $membershipType === 'passive' ? 500 : 2000;
        $interval = $membershipType === 'passive' ? 12 : 1;

        $a = new Application();
        $a->setId(7);
        $a->setMembershipType($membershipType);
        $a->setJoinedAt('2026-12-03');

        if (isset($options['modifyApplication'])) {
            $options['modifyApplication']($a);
        }

        $plan = array_replace([
            'contributionGroupId' => $groupId,
            'monthlyAmountCents' => $amount,
            'intervalMonths' => $interval,
            'contributionStart' => '2027-01-01',
            'nextcloudGroup' => 'Gesangstalente',
        ], $options['planChanges'] ?? []);

        foreach ($options['planRemovals'] ?? [] as $key) {
            unset($plan[$key]);
        }

        $group = new ContributionGroup();
        $group->setId($groupId);
        $group->setName('Aktives Mitglied');
        $group->setIsActive(true);
        $group->setMinMonthlyAmountCents($amount);
        $group->setDefaultMonthlyAmountCents($amount);
        $group->setDefaultInterval($interval);
        $group->setAllowedIntervalsArray([1, 12]);

        if (isset($options['modifyGroup'])) {
            $options['modifyGroup']($group);
        }

        $f['config']->method('getAppValue')
            ->willReturnCallback(
                static function ($app, $key, $default = '')
                    use ($options) {
                    return match ($key) {
                        'contribution_group_active' =>
                            $options['activeGroup'] ?? '1',
                        'contribution_group_passive' =>
                            $options['passiveGroup'] ?? '2',
                        default => $default,
                    };
                }
            );

        $f['groups']->method('find')
            ->willReturn($group);

        $now = $options['now'] ?? '2026-12-03T12:00:00+01:00';

        $f['time']->method('getDateTime')
            ->willReturnCallback(
                static fn (
                    string $time = 'now',
                    ?\DateTimeZone $timezone = null
                ) => (new \DateTime($now))->setTimezone(
                    $timezone ?? new \DateTimeZone('UTC')
                )
            );

        $f['application'] = $a;
        $f['plan'] = $plan;
        $f['group'] = $group;

        $f['validator'] = new AdmissionConfigurationValidator(
            $f['config'],
            $f['groups'],
            $f['mapping'],
            $f['time']
        );

        return $f;
    }

    private function validate(array $f): void {
        $f['validator']->validateBeforeCreation(
            $f['application'],
            $f['plan']
        );
    }

    public function testValidConfiguration(): void {

        $f = $this->createFixture([], ['groups', 'mapping']);

        $f['groups']->expects(self::once())
            ->method('find')
            ->with(1);

        $f['mapping']->expects(self::once())
            ->method('assertUsableGroup')
            ->with('Gesangstalente');

        $this->validate($f);
    }

    public function testPassiveMembership(): void {

        $f = $this->createFixture(
            ['membershipType' => 'passive'],
            ['groups']
        );

        $f['groups']->expects(self::once())
            ->method('find')
            ->with(2);

        $this->validate($f);
    }

    public function testValidPlanDoesNotUseConfiguration(): void {

        $f = $this->createFixture(
            [
                'now' => '2030-01-01T12:00:00+01:00',
                'activeGroup' => '2',
            ],
            ['groups', 'mapping', 'config', 'time']
        );

        $f['config']->expects(self::never())
            ->method('getAppValue');

        $f['groups']->expects(self::never())
            ->method('find');

        $f['mapping']->expects(self::never())
            ->method('assertUsableGroup');

        $f['time']->expects(self::never())
            ->method('getDateTime');

        $f['validator']->validatePlan(
            $f['application'],
            $f['plan']
        );
    }

    #[DataProvider('invalidPlanFields')]
    public function testInvalidPlanField(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            ['planChanges' => [$field => $value]],
            ['groups']
        );

        $f['groups']->expects(self::never())
            ->method('find');

        $this->expectException(DomainException::class);

        $f['validator']->validatePlan(
            $f['application'],
            $f['plan']
        );
    }

    #[DataProvider('invalidPlanFields')]
    public function testInvalidPlanFieldBeforeCreation(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            ['planChanges' => [$field => $value]],
            ['groups']
        );

        $f['groups']->expects(self::never())
            ->method('find');

        $this->expectException(DomainException::class);

        $this->validate($f);
    }

    public static function invalidPlanFields(): array {
        return [
            ['contributionGroupId', null],
            ['contributionGroupId', 0],
            ['contributionGroupId', -1],
            ['contributionGroupId', '1'],
            ['monthlyAmountCents', null],
            ['monthlyAmountCents', -1],
            ['monthlyAmountCents', '2000'],
            ['monthlyAmountCents', 2000.5],
            ['intervalMonths', null],
            ['intervalMonths', 0],
            ['intervalMonths', 5],
            ['intervalMonths', '1'],
            ['contributionStart', null],
            ['contributionStart', '2026-12-01'],
            ['contributionStart', '2027-02-01'],
            ['contributionStart', '2027-1-1'],
        ];
    }

    #[DataProvider('missingPlanFields')]
    public function testMissingPlanField(string $field): void {

        $f = $this->createFixture(['planRemovals' => [$field]]);

        $this->expectException(DomainException::class);

        $f['validator']->validatePlan(
            $f['application'],
            $f['plan']
        );
    }

    public static function missingPlanFields(): array {
        return [
            ['contributionGroupId'],
            ['monthlyAmountCents'],
            ['intervalMonths'],
            ['contributionStart'],
        ];
    }

    #[DataProvider('invalidJoinedAtValues')]
    public function testInvalidJoinedAt(?string $joinedAt): void {

        $f = $this->createFixture([
            'modifyApplication' =>
                static function ($a) use ($joinedAt) {
                    $a->setJoinedAt($joinedAt);
                },
        ]);

        $this->expectException(DomainException::class);

        $f['validator']->validatePlan(
            $f['application'],
            $f['plan']
        );
    }

    public static function invalidJoinedAtValues(): array {
        return [
            [null],
            [''],
            ['2026-13-01'],
            ['2026-02-30'],
            ['03.12.2026'],
            ['2026-12-03 00:00:00'],
        ];
    }

    public function testJoinedAtEndOfMonth(): void {

        $f = $this->createFixture([
            'modifyApplication' => static function ($a) {
                $a->setJoinedAt('2026-01-31');
            },
            'planChanges' => ['contributionStart' => '2026-02-01'],
            'now' => '2026-01-31T12:00:00+01:00',
        ]);

        $this->validate($f);

        self::assertTrue(true);
    }

    #[DataProvider('pastContributionStarts')]
    public function testContributionStartInPast(string $now): void {

        $f = $this->createFixture(
            ['now' => $now],
            ['groups', 'mapping']
        );

        $f['groups']->expects(self::never())
            ->method('find');

        $f['mapping']->expects(self::never())
            ->method('assertUsableGroup');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Vergangenheit');

        $this->validate($f);
    }

    public static function pastContributionStarts(): array {
        return [
            'next day' => ['2027-01-02T00:00:00+01:00'],
            'next day in Berlin, still start day in UTC' =>
                ['2027-01-01T23:30:00+00:00'],
            'months later' => ['2027-03-15T12:00:00+01:00'],
        ];
    }

    #[DataProvider('acceptedContributionStarts')]
    public function testContributionStartAccepted(string $now): void {

        $f = $this->createFixture(['now' => $now]);

        $this->validate($f);

        self::assertTrue(true);
    }

    public static function acceptedContributionStarts(): array {
        return [
            'decision day' => ['2026-12-03T12:00:00+01:00'],
            'start day begins in Berlin' =>
                ['2027-01-01T00:00:00+01:00'],
            'start day in Berlin, previous day in UTC' =>
                ['2026-12-31T23:30:00+00:00'],
            'end of start day' => ['2027-01-01T23:59:59+01:00'],
        ];
    }

    #[DataProvider('changedGroupConfigurations')]
    public function testChangedGroupConfiguration(
        array $options
    ): void {

        $f = $this->createFixture($options, ['groups', 'mapping']);

        $f['groups']->expects(self::never())
            ->method('find');

        $f['mapping']->expects(self::never())
            ->method('assertUsableGroup');

        $this->expectException(DomainException::class);

        $this->validate($f);
    }

    public static function changedGroupConfigurations(): array {
        return [
            [['activeGroup' => '2']],
            [['activeGroup' => '']],
            [['activeGroup' => '0']],
            [['activeGroup' => 'invalid']],
            [['activeGroup' => '01']],
            [['activeGroup' => ' 1']],
            [['membershipType' => 'passive', 'passiveGroup' => '1']],
            [['membershipType' => 'passive', 'passiveGroup' => '']],
        ];
    }

    #[DataProvider('unknownMembershipTypes')]
    public function testUnknownMembershipType(?string $type): void {

        $f = $this->createFixture(
            [
                'modifyApplication' =>
                    static function ($a) use ($type) {
                        $a->setMembershipType($type);
                    },
            ],
            ['groups']
        );

        $f['groups']->expects(self::never())
            ->method('find');

        $this->expectException(DomainException::class);

        $this->validate($f);
    }

    public static function unknownMembershipTypes(): array {
        return [[null], [''], ['honorary'], ['Active']];
    }

    #[DataProvider('incompatibleGroups')]
    public function testIncompatibleGroup(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            [
                'modifyGroup' =>
                    static function ($g) use ($field, $value) {
                        $g->{'set' . $field}($value);
                    },
            ],
            ['mapping']
        );

        $f['mapping']->expects(self::never())
            ->method('assertUsableGroup');

        $this->expectException(DomainException::class);

        $this->validate($f);
    }

    public static function incompatibleGroups(): array {
        return [
            ['Id', 2],
            ['IsActive', false],
            ['MinMonthlyAmountCents', 2001],
            ['AllowedIntervalsArray', [12]],
            ['AllowedIntervalsArray', []],
        ];
    }

    #[DataProvider('changedGroupDefaults')]
    public function testChangedGroupDefaultsKeepFrozenPlan(
        string $field,
        mixed $value
    ): void {

        $f = $this->createFixture(
            [
                'modifyGroup' =>
                    static function ($g) use ($field, $value) {
                        $g->{'set' . $field}($value);
                    },
            ],
            ['mapping']
        );

        $f['mapping']->expects(self::once())
            ->method('assertUsableGroup');

        $this->validate($f);
    }

    public static function changedGroupDefaults(): array {
        return [
            ['DefaultMonthlyAmountCents', 2500],
            ['DefaultInterval', 12],
            ['MinMonthlyAmountCents', 1500],
            ['Name', 'Umbenannt'],
            ['AllowedIntervalsArray', [1, 3, 12]],
        ];
    }

    #[DataProvider('invalidNextcloudGroups')]
    public function testInvalidPlannedNextcloudGroup(
        mixed $value,
        bool $remove = false
    ): void {

        $f = $this->createFixture(
            $remove
                ? ['planRemovals' => ['nextcloudGroup']]
                : ['planChanges' => ['nextcloudGroup' => $value]],
            ['mapping']
        );

        $f['mapping']->expects(self::never())
            ->method('assertUsableGroup');

        $this->expectException(DomainException::class);

        $this->validate($f);
    }

    public static function invalidNextcloudGroups(): array {
        return [
            'missing' => [null, true],
            'null' => [null],
            'empty' => [''],
            'whitespace' => ['   '],
            'integer' => [5],
            'array' => [['Gesangstalente']],
        ];
    }

    public function testUnusableNextcloudGroup(): void {

        $f = $this->createFixture([], ['mapping']);

        $f['mapping']->expects(self::once())
            ->method('assertUsableGroup')
            ->with('Gesangstalente')
            ->willThrowException(
                new RuntimeException('Group missing')
            );

        $this->expectException(RuntimeException::class);

        $this->validate($f);
    }

    public function testChangedMappingUsesFrozenGroup(): void {

        $f = $this->createFixture(
            ['planChanges' => ['nextcloudGroup' => 'Passive']],
            ['mapping']
        );

        $f['mapping']->expects(self::once())
            ->method('assertUsableGroup')
            ->with('Passive');

        $f['mapping']->expects(self::never())
            ->method('resolveGroup');

        $this->validate($f);
    }

    public function testGroupLookupFailure(): void {

        $f = $this->createFixture([], ['groups', 'mapping']);

        $f['groups']->expects(self::once())
            ->method('find')
            ->willThrowException(
                new RuntimeException('Lookup failed')
            );

        $f['mapping']->expects(self::never())
            ->method('assertUsableGroup');

        $this->expectException(RuntimeException::class);

        $this->validate($f);
    }

    public function testRepeatedValidationIsStable(): void {

        $f = $this->createFixture([], ['groups']);

        $f['groups']->expects(self::exactly(2))
            ->method('find');

        $this->validate($f);
        $this->validate($f);
    }
}
