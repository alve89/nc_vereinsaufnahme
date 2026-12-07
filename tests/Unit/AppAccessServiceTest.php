<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use OCA\Vereinsaufnahme\Service\AppAccessService;
use OCP\App\IAppManager;
use OCP\IGroup;
use OCP\IGroupManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Access to this app and to vereinsbuchhaltung through Nextcloud's own
 * "limit to groups" setting.
 */
final class AppAccessServiceTest extends TestCase {

    private function createFixture(array $restriction = [], array $restrictions = [], array $disabled = []): array {

        $world = (object)['calls' => []];

        $groups = [];

        foreach (['admin' => 'Admins', 'Vorstand' => 'Vorstand', 'Passive' => 'passive Mitglieder', 'Chor' => 'Chor'] as $gid => $name) {
            $group = $this->createStub(IGroup::class);
            $group->method('getGID')->willReturn($gid);
            $group->method('getDisplayName')->willReturn($name);
            $groups[$gid] = $group;
        }

        $groupManager = $this->createStub(IGroupManager::class);
        $groupManager->method('get')->willReturnCallback(static fn (string $gid) => $groups[$gid] ?? null);
        $groupManager->method('search')->willReturn(array_values($groups));

        $appManager = $this->createStub(IAppManager::class);
        $appManager->method('getAppRestriction')->willReturnCallback(
            static function (string $app) use ($restriction, $restrictions): array {
                return $app === 'vereinsaufnahme' ? $restriction : ($restrictions[$app] ?? ['wrong app']);
            }
        );
        $appManager->method('isEnabledForAnyone')->willReturnCallback(
            static fn (string $app) => !in_array($app, $disabled, true)
        );
        $appManager->method('enableApp')->willReturnCallback(
            static function (string $app) use ($world): void {
                $world->calls[] = ['enableApp', $app];
            }
        );
        $appManager->method('enableAppForGroups')->willReturnCallback(
            static function (string $app, array $groups) use ($world): void {
                $world->calls[] = [
                    'enableAppForGroups',
                    $app,
                    array_map(static fn (IGroup $g) => $g->getGID(), $groups),
                ];
            }
        );

        return ['service' => new AppAccessService($appManager, $groupManager), 'world' => $world];
    }

    public function testReadsNextcloudRestriction(): void {

        self::assertSame([], $this->createFixture()['service']->getRestriction());
        self::assertSame(
            ['admin', 'Vorstand'],
            $this->createFixture(['admin', 'Vorstand'])['service']->getRestriction()
        );
    }

    public function testListsAllGroupsSortedByName(): void {

        self::assertSame(
            [
                ['id' => 'admin', 'name' => 'Admins'],
                ['id' => 'Chor', 'name' => 'Chor'],
                ['id' => 'Passive', 'name' => 'passive Mitglieder'],
                ['id' => 'Vorstand', 'name' => 'Vorstand'],
            ],
            $this->createFixture()['service']->getGroups()
        );
    }

    public function testRestrictToGroups(): void {

        $f = $this->createFixture();

        $f['service']->setRestriction(true, ['Vorstand', 'admin', 'Chor', 'Chor']);

        self::assertSame(
            [['enableAppForGroups', 'vereinsaufnahme', ['Vorstand', 'admin', 'Chor']]],
            $f['world']->calls
        );
    }

    public function testOpenForEveryone(): void {

        $f = $this->createFixture(['admin', 'Vorstand']);

        // Groups are ignored when not restricted.
        $f['service']->setRestriction(false, ['Chor']);

        self::assertSame([['enableApp', 'vereinsaufnahme']], $f['world']->calls);
    }

    #[DataProvider('invalid')]
    public function testInvalidRestrictionChangesNothing(array $groups, string $message): void {

        $f = $this->createFixture();

        try {
            $f['service']->setRestriction(true, $groups);
            self::fail('Expected DomainException');
        } catch (DomainException $e) {
            self::assertSame($message, $e->getMessage());
        }

        self::assertSame([], $f['world']->calls);
    }

    public static function invalid(): array {

        $required = 'Die Gruppen „admin“ und „Vorstand“ müssen Zugang behalten.';

        return [
            'empty' => [[], $required],
            'without board' => [['admin', 'Chor'], $required],
            'without admin' => [['Vorstand', 'Chor'], $required],
            'unknown group' => [['admin', 'Vorstand', 'Gibtsnicht'], 'Unbekannte Gruppe: Gibtsnicht'],
            'no string' => [['admin', 'Vorstand', 5], 'Ungültige Gruppe.'],
            'empty string' => [['admin', 'Vorstand', ''], 'Ungültige Gruppe.'],
        ];
    }

    public function testManagesVereinsbuchhaltung(): void {

        $f = $this->createFixture([], ['vereinsbuchhaltung' => ['admin', 'Vorstand', 'Chor']]);

        self::assertSame(['admin', 'Vorstand', 'Chor'], $f['service']->getRestriction('vereinsbuchhaltung'));
        self::assertTrue($f['service']->isEnabled('vereinsbuchhaltung'));

        $f['service']->setRestriction(true, ['admin', 'Vorstand', 'Passive'], 'vereinsbuchhaltung');
        $f['service']->setRestriction(false, [], 'vereinsbuchhaltung');

        self::assertSame(
            [
                ['enableAppForGroups', 'vereinsbuchhaltung', ['admin', 'Vorstand', 'Passive']],
                ['enableApp', 'vereinsbuchhaltung'],
            ],
            $f['world']->calls
        );
    }

    public function testRequiredGroupsAlsoForVereinsbuchhaltung(): void {

        $f = $this->createFixture();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Die Gruppen „admin“ und „Vorstand“ müssen Zugang behalten.');

        try {
            $f['service']->setRestriction(true, ['admin', 'Chor'], 'vereinsbuchhaltung');
        } finally {
            self::assertSame([], $f['world']->calls);
        }
    }

    #[DataProvider('otherApps')]
    public function testRejectsOtherApps(string $method, array $args): void {

        $f = $this->createFixture();

        try {
            $f['service']->$method(...$args);
            self::fail('Expected DomainException');
        } catch (DomainException $e) {
            self::assertSame('Unbekannte App.', $e->getMessage());
        }

        self::assertSame([], $f['world']->calls);
    }

    public static function otherApps(): array {
        return [
            'read core app' => ['getRestriction', ['files']],
            'enabled state' => ['isEnabled', ['settings']],
            'open other app' => ['setRestriction', [false, [], 'files']],
            'restrict other app' => ['setRestriction', [true, ['admin', 'Vorstand'], 'dlhgshows']],
            'empty id' => ['setRestriction', [false, [], '']],
        ];
    }

    public function testNeverEnablesADisabledApp(): void {

        $f = $this->createFixture([], [], ['vereinsbuchhaltung']);

        self::assertFalse($f['service']->isEnabled('vereinsbuchhaltung'));

        foreach ([[false, []], [true, ['admin', 'Vorstand']]] as [$restricted, $groups]) {
            try {
                $f['service']->setRestriction($restricted, $groups, 'vereinsbuchhaltung');
                self::fail('Expected DomainException');
            } catch (DomainException $e) {
                self::assertSame('Die App ist nicht aktiviert: vereinsbuchhaltung', $e->getMessage());
            }
        }

        self::assertSame([], $f['world']->calls);
    }
}
