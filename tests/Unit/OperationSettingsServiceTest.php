<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use OCA\Vereinsaufnahme\Service\OperationSettingsService;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Operating switches: automatic admission (only while board and required
 * votes fit together), test mode, board notifications, required votes.
 */
final class OperationSettingsServiceTest extends TestCase {

    /**
     * @param list<bool> $board enabled state of each board member
     */
    private function createFixture(array $values = [], ?array $board = [true, true, true]): array {

        $world = (object)['values' => $values, 'writes' => []];

        $config = $this->createStub(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static function (string $app, string $key, $default = '') use ($world) {
                return $app === 'vereinsaufnahme' && isset($world->values[$key]) ? $world->values[$key] : $default;
            }
        );
        $config->method('setAppValue')->willReturnCallback(
            static function (string $app, string $key, $value) use ($world): void {
                $world->writes[] = [$app, $key, $value];
                $world->values[$key] = $value;
            }
        );

        $groups = $this->createStub(IGroupManager::class);

        if ($board === null) {
            $groups->method('get')->willReturn(null);
        } else {
            $users = [];

            foreach ($board as $enabled) {
                $user = $this->createStub(IUser::class);
                $user->method('isEnabled')->willReturn($enabled);
                $users[] = $user;
            }

            $group = $this->createStub(IGroup::class);
            $group->method('getUsers')->willReturn($users);
            $groups->method('get')->willReturnCallback(
                static fn (string $gid) => $gid === 'Vorstand' ? $group : null
            );
        }

        return ['service' => new OperationSettingsService($config, $groups), 'world' => $world];
    }

    public function testReadsSwitches(): void {

        $f = $this->createFixture([
            'automatic_admission_enabled' => 'yes',
            'test_mode' => 'no',
            'board_notifications_enabled' => 'yes',
            'board_email_enabled' => 'anything',
        ]);

        self::assertSame(
            [
                'automatic' => true,
                'testMode' => false,
                'boardNotifications' => true,
                'boardEmail' => false,
                'activeBoardMembers' => 3,
                'requiredVotes' => 2,
                'votingProblem' => null,
            ],
            $f['service']->get()
        );
    }

    public function testUnsetSwitchesAreOff(): void {

        $values = $this->createFixture()['service']->get();

        self::assertFalse($values['automatic']);
        self::assertFalse($values['testMode']);
        self::assertFalse($values['boardNotifications']);
        self::assertFalse($values['boardEmail']);
    }

    public function testSavesAllSwitchesAutomaticLast(): void {

        $f = $this->createFixture();

        $f['service']->save(true, false, true, true);

        self::assertSame(
            [
                ['vereinsaufnahme', 'required_votes', '2'],
                ['vereinsaufnahme', 'test_mode', 'no'],
                ['vereinsaufnahme', 'board_notifications_enabled', 'yes'],
                ['vereinsaufnahme', 'board_email_enabled', 'yes'],
                ['vereinsaufnahme', 'automatic_admission_enabled', 'yes'],
            ],
            $f['world']->writes
        );
    }

    #[DataProvider('incompleteBoards')]
    public function testAutomaticNeedsBoardThatFitsTheRequiredVotes(?array $board, int $expectedCount): void {

        $f = $this->createFixture([], $board);

        self::assertSame($expectedCount, $f['service']->activeBoardMembers());

        try {
            $f['service']->save(true, false, true, false);
            self::fail('Expected DomainException');
        } catch (DomainException $e) {
            self::assertStringContainsString('Automatikmodus kann erst eingeschaltet werden', $e->getMessage());
        }

        // Nothing changed, not even the other switches.
        self::assertSame([], $f['world']->writes);
    }

    public static function incompleteBoards(): array {
        return [
            'two' => [[true, true], 2],
            'four, two votes are no majority' => [[true, true, true, true], 4],
            'one disabled' => [[true, true, false], 2],
            'no group' => [null, 0],
        ];
    }

    public function testLargerBoardWithMajority(): void {

        $f = $this->createFixture([], [true, true, true, true, true]);

        $f['service']->save(true, false, false, false, 3);

        self::assertSame('3', $f['world']->values['required_votes']);
        self::assertSame('yes', $f['world']->values['automatic_admission_enabled']);
        self::assertSame(3, $f['service']->requiredVotes());
        self::assertNull($f['service']->get()['votingProblem']);
    }

    #[DataProvider('invalidRequiredVotes')]
    public function testRequiredVotesMustBeAMajority(int $required, string $message): void {

        // Stored 3 of 5; changing it to a value that does not fit is refused.
        $f = $this->createFixture(['required_votes' => '3'], [true, true, true, true, true]);

        try {
            $f['service']->save(false, false, false, false, $required);
            self::fail('Expected DomainException');
        } catch (DomainException $e) {
            self::assertSame($message, $e->getMessage());
        }

        self::assertSame([], $f['world']->writes);
    }

    public static function invalidRequiredVotes(): array {
        $range = 'Bei 5 Stimmberechtigten muss die Mindestzahl gleicher Stimmen zwischen 3 und 5 liegen.';

        return [
            'minority' => [1, $range],
            'two of five' => [2, $range],
            'zero' => [0, $range],
            'more than the board' => [6, $range],
        ];
    }

    public function testStoredNumberIsReadSafely(): void {

        foreach (['' => 2, 'x' => 2, '0' => 2, '-1' => 2, '4' => 4] as $stored => $expected) {
            $f = $this->createFixture(['required_votes' => (string)$stored]);
            self::assertSame($expected, $f['service']->requiredVotes(), (string)$stored);
        }
    }

    public function testBoardShrankBelowTheNumber(): void {

        // Other switches stay changeable; the problem is reported.
        $f = $this->createFixture(['required_votes' => '3'], [true, true, true, false]);

        // 3 of 3 still fits.
        self::assertNull($f['service']->get()['votingProblem']);

        $f = $this->createFixture(['required_votes' => '3'], [true, true, false, false]);

        $f['service']->save(false, true, false, false);

        self::assertSame('yes', $f['world']->values['test_mode']);
        self::assertSame('3', $f['world']->values['required_votes']);
        self::assertSame(
            'Die Gruppe „Vorstand“ braucht mindestens 3 aktive Mitglieder.',
            $f['service']->get()['votingProblem']
        );
    }

    public function testAlreadyRunningAutomaticCanBeKept(): void {

        // Board changed while running: other switches stay changeable.
        $f = $this->createFixture(['automatic_admission_enabled' => 'yes'], [true, true]);

        $f['service']->save(true, false, false, false);

        self::assertSame('yes', $f['world']->values['automatic_admission_enabled']);
        self::assertSame('no', $f['world']->values['board_notifications_enabled']);
    }

    public function testSwitchingOffIsAlwaysPossible(): void {

        $f = $this->createFixture(['automatic_admission_enabled' => 'yes'], [true]);

        $f['service']->save(false, true, true, false);

        self::assertSame('no', $f['world']->values['automatic_admission_enabled']);
        self::assertSame('yes', $f['world']->values['test_mode']);
    }

    public function testOtherSwitchesWorkWhileOffWithIncompleteBoard(): void {

        // Before the real board is complete: test mode etc. stay changeable.
        $f = $this->createFixture([], [true, true]);

        $f['service']->save(false, true, true, true);

        self::assertSame('no', $f['world']->values['automatic_admission_enabled']);
        self::assertSame('yes', $f['world']->values['test_mode']);
        self::assertSame('yes', $f['world']->values['board_email_enabled']);
    }
}
