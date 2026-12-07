<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\Service\GroupMappingService;
use OCA\Vereinsbuchhaltung\Db\ContributionGroup;
use OCA\Vereinsbuchhaltung\Service\ContributionGroupService;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GroupMappingServiceTest extends TestCase {

    private function createService(
        string $defaultGroup = 'Gesangstalente',
        string $mappings = '{}',
        array $existingGroups = ['Gesangstalente', 'Passive'],
        ?string $allowedGroups = null,
        array $searchGroups = []
    ): GroupMappingService {

        // null: all existing groups are selected as allowed, so the
        // remaining tests focus on mapping and deny-list behaviour.
        // '': nothing stored, the built-in default applies.
        $allowedGroups ??= json_encode($existingGroups);

        $config = $this->createStub(IConfig::class);

        $config->method('getAppValue')
            ->willReturnCallback(
                static fn ($app, $key, $default = '') =>
                    match ($key) {
                        'nextcloud_default_group' => $defaultGroup,
                        'nextcloud_group_mappings' => $mappings,
                        'nextcloud_allowed_groups' =>
                            $allowedGroups === '' ? $default : $allowedGroups,
                        default => $default,
                    }
            );

        $groupManager = $this->createStub(IGroupManager::class);

        $groupManager->method('groupExists')
            ->willReturnCallback(
                static fn ($gid) =>
                    in_array($gid, $existingGroups, true)
            );

        $groups = [];

        foreach ($searchGroups as $gid => $name) {
            $group = $this->createStub(IGroup::class);
            $group->method('getGID')->willReturn($gid);
            $group->method('getDisplayName')->willReturn($name);
            $groups[] = $group;
        }

        $groupManager->method('search')->willReturn($groups);

        $contributionGroup = new ContributionGroup();
        $contributionGroup->setId(1);

        $contributionGroups = $this->createStub(
            ContributionGroupService::class
        );

        $contributionGroups->method('find')
            ->willReturn($contributionGroup);

        return new GroupMappingService(
            $config,
            $groupManager,
            $contributionGroups
        );
    }

    public function testDefaultGroup(): void {
        $service = $this->createService();

        self::assertSame(
            'Gesangstalente',
            $service->getDefaultGroup()
        );

        self::assertSame(
            'Gesangstalente',
            $service->resolveGroup(1)
        );
    }

    public function testCustomMapping(): void {
        $service = $this->createService(
            'Gesangstalente',
            '{"1":"Passive"}'
        );

        self::assertSame('Passive', $service->resolveGroup(1));
    }

    public function testUnmappedContributionGroup(): void {
        $service = $this->createService(
            'Gesangstalente',
            '{"2":"Passive"}'
        );

        self::assertSame(
            'Gesangstalente',
            $service->resolveGroup(1)
        );
    }

    public function testChangedDefaultGroup(): void {
        $service = $this->createService('Passive');

        self::assertSame('Passive', $service->resolveGroup(1));
    }

    public function testMissingNextcloudGroup(): void {
        $service = $this->createService('NichtVorhanden');

        $this->expectException(\RuntimeException::class);

        $service->resolveGroup(1);
    }

    #[DataProvider('forbiddenGroups')]
    public function testForbiddenDefaultGroup(
        string $group
    ): void {

        $service = $this->createService(
            $group,
            '{}',
            [$group]
        );

        $this->expectException(\RuntimeException::class);

        $service->resolveGroup(1);
    }

    #[DataProvider('forbiddenGroups')]
    public function testForbiddenMapping(
        string $group
    ): void {

        $service = $this->createService(
            'Gesangstalente',
            json_encode(['1' => $group]),
            ['Gesangstalente', $group]
        );

        $this->expectException(\RuntimeException::class);

        $service->resolveGroup(1);
    }

    public static function forbiddenGroups(): array {
        return [
            ['admin'],
            ['ADMIN'],
            ['Vorstand'],
            ['vorstand'],
            ['Admin_Finanzwart'],
            ['Admin_Choreo'],
            ['Admin_Bass & Beyound'],
        ];
    }

    public function testInvalidJson(): void {
        $service = $this->createService(
            'Gesangstalente',
            '{invalid'
        );

        $this->expectException(\JsonException::class);

        $service->getMappings();
    }

    public function testInvalidMappingType(): void {
        $service = $this->createService(
            'Gesangstalente',
            '{"1":123}'
        );

        $this->expectException(\RuntimeException::class);

        $service->resolveGroup(1);
    }

    public function testEmptyMappings(): void {
        $service = $this->createService();

        self::assertSame([], $service->getMappings());
    }

    public function testUsableGroup(): void {
        $service = $this->createService();

        $service->assertUsableGroup('Passive');
        $service->assertUsableGroup('Gesangstalente');

        self::assertTrue(true);
    }

    public function testUsableGroupIgnoresConfiguration(): void {
        $service = $this->createService(
            'NichtVorhanden',
            '{invalid'
        );

        $service->assertUsableGroup('Passive');

        self::assertTrue(true);
    }

    #[DataProvider('unusableGroups')]
    public function testUnusableGroup(string $group): void {
        $service = $this->createService();

        $this->expectException(\RuntimeException::class);

        $service->assertUsableGroup($group);
    }

    public static function unusableGroups(): array {
        return [
            [''],
            ['   '],
            ['NichtVorhanden'],
            ['gesangstalente'],
        ];
    }

    #[DataProvider('forbiddenGroups')]
    public function testForbiddenUsableGroup(string $group): void {
        $service = $this->createService(
            'Gesangstalente',
            '{}',
            ['Gesangstalente', $group]
        );

        $this->expectException(\RuntimeException::class);

        $service->assertUsableGroup($group);
    }

    // ----- explicitly allowed target groups -----

    public function testDefaultAllowedGroupsWithoutConfiguration(): void {
        $service = $this->createService(
            'Gesangstalente',
            '{}',
            ['Gesangstalente', 'Passive'],
            ''
        );

        self::assertSame(['Gesangstalente'], $service->getAllowedGroups());
        self::assertSame('Gesangstalente', $service->resolveGroup(1));
    }

    public function testExistingGroupNotSelectedIsRejected(): void {
        $service = $this->createService(
            'Gesangstalente',
            '{}',
            ['Gesangstalente', 'Passive'],
            ''
        );

        $this->expectException(\RuntimeException::class);

        $service->assertUsableGroup('Passive');
    }

    #[DataProvider('unselectedTargets')]
    public function testUnselectedTargetIsNotResolved(
        string $default,
        string $mappings
    ): void {
        $service = $this->createService(
            $default,
            $mappings,
            ['Gesangstalente', 'Passive'],
            '["Gesangstalente"]'
        );

        $this->expectException(\RuntimeException::class);

        $service->resolveGroup(1);
    }

    public static function unselectedTargets(): array {
        return [
            'default not selected' => ['Passive', '{}'],
            'mapping not selected' => ['Gesangstalente', '{"1":"Passive"}'],
        ];
    }

    public function testSelectedGroupsAreAllowed(): void {
        $service = $this->createService(
            'Gesangstalente',
            '{"1":"Passive"}',
            ['Gesangstalente', 'Passive'],
            '["Passive","Gesangstalente","Passive"]'
        );

        self::assertSame(
            ['Passive', 'Gesangstalente'],
            $service->getAllowedGroups()
        );
        self::assertSame('Passive', $service->resolveGroup(1));
    }

    public function testAllowedGroupsAreCaseSensitive(): void {
        $service = $this->createService(
            'Gesangstalente',
            '{}',
            ['Gesangstalente'],
            '["gesangstalente"]'
        );

        $this->expectException(\RuntimeException::class);

        $service->resolveGroup(1);
    }

    #[DataProvider('forbiddenGroups')]
    public function testDenyListWinsOverSelection(string $group): void {
        $service = $this->createService(
            $group,
            '{}',
            [$group],
            json_encode([$group])
        );

        self::assertFalse($service->isSelectableGroup($group));

        $this->expectException(\RuntimeException::class);

        $service->resolveGroup(1);
    }

    public function testEmptySelectionAllowsNothing(): void {
        $service = $this->createService(
            'Gesangstalente',
            '{}',
            ['Gesangstalente'],
            '[]'
        );

        self::assertSame([], $service->getAllowedGroups());

        $this->expectException(\RuntimeException::class);

        $service->assertUsableGroup('Gesangstalente');
    }

    #[DataProvider('invalidAllowedConfigurations')]
    public function testInvalidAllowedConfiguration(
        string $raw,
        string $exception
    ): void {
        $service = $this->createService(
            'Gesangstalente',
            '{}',
            ['Gesangstalente'],
            $raw
        );

        $this->expectException($exception);

        $service->assertUsableGroup('Gesangstalente');
    }

    public static function invalidAllowedConfigurations(): array {
        return [
            'invalid json' => ['[invalid', \JsonException::class],
            'object' => ['{"a":"Gesangstalente"}', \RuntimeException::class],
            'string' => ['"Gesangstalente"', \RuntimeException::class],
            'number entry' => ['[1]', \RuntimeException::class],
            'empty entry' => ['["Gesangstalente",""]', \RuntimeException::class],
            'null entry' => ['[null]', \RuntimeException::class],
        ];
    }

    #[DataProvider('selectableGroups')]
    public function testIsSelectableGroup(string $group, bool $expected): void {
        self::assertSame(
            $expected,
            $this->createService()->isSelectableGroup($group)
        );
    }

    public static function selectableGroups(): array {
        return [
            ['Gesangstalente', true],
            ['Passive', true],
            ['Administratoren', true],
            ['', false],
            ['  ', false],
            ['admin', false],
            [' Admin ', false],
            ['VORSTAND', false],
            ['admin_kasse', false],
        ];
    }

    public function testSelectableGroupListExcludesPrivilegedGroups(): void {
        $service = $this->createService(
            'Gesangstalente',
            '{}',
            ['Gesangstalente'],
            '',
            [
                'admin' => 'Admin',
                'Vorstand' => 'Vorstand',
                'Admin_Kasse' => 'Kasse',
                'Passive' => 'passive Mitglieder',
                'Gesangstalente' => 'Gesangstalente',
            ]
        );

        self::assertSame(
            [
                ['id' => 'Gesangstalente', 'name' => 'Gesangstalente'],
                ['id' => 'Passive', 'name' => 'passive Mitglieder'],
            ],
            $service->getNextcloudGroups()
        );
    }
}
