<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\Service\VotingRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Approved with the required yes votes, rejected as soon as they can no
 * longer be reached; the number must be a majority of at least three.
 */
final class VotingRuleTest extends TestCase {

    #[DataProvider('numbers')]
    public function testValidNumbers(int $voters, array $valid): void {

        foreach (range(0, $voters + 1) as $required) {
            self::assertSame(
                in_array($required, $valid, true),
                VotingRule::isValid($required, $voters),
                $required . ' of ' . $voters
            );
        }
    }

    public static function numbers(): array {
        return [
            'two voters: never' => [2, []],
            'three' => [3, [2, 3]],
            'four' => [4, [3, 4]],
            'five' => [5, [3, 4, 5]],
            'six' => [6, [4, 5, 6]],
        ];
    }

    public function testProblemTexts(): void {

        self::assertSame('Die Gruppe „Vorstand“ braucht mindestens 3 aktive Mitglieder.', VotingRule::problem(2, 2));
        self::assertSame(
            'Bei 4 Stimmberechtigten muss die Mindestzahl gleicher Stimmen zwischen 3 und 4 liegen.',
            VotingRule::problem(2, 4)
        );
        self::assertNull(VotingRule::problem(2, 3));
    }

    /** Every vote sequence: decided exactly when the rule says so. */
    #[DataProvider('boards')]
    public function testOutcomeOfAllVoteCounts(int $voters, int $required): void {

        for ($yes = 0; $yes <= $voters; $yes++) {
            for ($no = 0; $yes + $no <= $voters; $no++) {
                $expected = match (true) {
                    $yes >= $required => VotingRule::APPROVED,
                    $yes + ($voters - $yes - $no) < $required => VotingRule::REJECTED,
                    default => null,
                };
                self::assertSame($expected, VotingRule::outcome($yes, $no, $required, $voters), "$yes:$no");
            }
        }

        // When everyone has voted, it is always decided.
        for ($yes = 0; $yes <= $voters; $yes++) {
            self::assertNotNull(VotingRule::outcome($yes, $voters - $yes, $required, $voters));
        }
    }

    public static function boards(): array {
        return [[3, 2], [3, 3], [4, 3], [4, 4], [5, 3], [5, 5], [7, 4]];
    }

    public function testTieIsRejected(): void {
        self::assertSame(VotingRule::REJECTED, VotingRule::outcome(2, 2, 3, 4));
    }

    public function testTwoOfThreeAsBefore(): void {
        self::assertSame(VotingRule::APPROVED, VotingRule::outcome(2, 0, 2, 3));
        self::assertSame(VotingRule::REJECTED, VotingRule::outcome(0, 2, 2, 3));
        self::assertNull(VotingRule::outcome(1, 1, 2, 3));
    }

    #[DataProvider('voterLists')]
    public function testVoters(mixed $decoded, ?array $expected): void {
        self::assertSame($expected, VotingRule::voters($decoded));
    }

    public static function voterLists(): array {
        return [
            'three' => [['a', 'b', 'c'], ['a', 'b', 'c']],
            'five' => [['a', 'b', 'c', 'd', 'e'], ['a', 'b', 'c', 'd', 'e']],
            'two' => [['a', 'b'], null],
            'duplicate' => [['a', 'b', 'a'], null],
            'empty uid' => [['a', 'b', ''], null],
            'padded uid' => [['a', 'b', ' c'], null],
            'not a string' => [['a', 'b', 3], null],
            'not a list' => [['x' => 'a', 'y' => 'b', 'z' => 'c'], null],
            'null' => [null, null],
        ];
    }
}
