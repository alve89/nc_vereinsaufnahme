<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\Vote;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/template-functions.php';

/**
 * Vote table of the detail page: board members by display name.
 */
final class DetailTemplateTest extends TestCase {

    private function render(array $voterNames, int $test = 0): string {

        $application = new Application();
        $application->setId(7);
        $application->setStatus(Application::STATUS_PENDING_VOTE);
        $application->setFirstName('Max');
        $application->setLastName('Muster');
        $application->setEmail('max@example.org');
        $application->setCreatedAt(1_800_000_000);
        $application->setEligibleVoters('["vorstand.a","vorstand.b","vorstand.c"]');
        $application->setTestApplication($test);

        $vote = new Vote();
        $vote->setApplicationId(7);
        $vote->setVoterUid('vorstand.b');
        $vote->setDecision('approve');
        $vote->setVotedAt(1_800_000_100);

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRoute')->willReturn('/route');

        $_ = [
            'membershipApplication' => $application,
            'votes' => [$vote],
            'eligibleVoters' => ['vorstand.a', 'vorstand.b', 'vorstand.c'],
            'voterNames' => $voterNames,
            'currentUid' => 'vorstand.a',
            'hasVoted' => false,
            'canVote' => false,
            'testMode' => false,
            'impersonating' => false,
            'canResetError' => false,
            'automaticAdmission' => false,
            'urlGenerator' => $urls,
            'requesttoken' => 'token',
        ];

        ob_start();

        try {
            include dirname(__DIR__, 2) . '/templates/detail.php';
        } finally {
            $html = ob_get_clean();
        }

        return $html;
    }

    private static function voterColumn(string $html): array {

        preg_match('~<table class="va-vote-table">.*?</table>~s', $html, $table);
        preg_match_all('~<tr>\s*<td>\s*(.*?)\s*</td>~s', $table[0], $m);

        return array_map(static fn (string $c) => trim(preg_replace('/\s+/', ' ', $c)), $m[1]);
    }

    public function testShowsDisplayNames(): void {

        $html = $this->render([
            'vorstand.a' => 'Anna Vorstand',
            'vorstand.b' => 'Bernd <Vorstand>',
            'vorstand.c' => 'Clara Vorstand',
        ]);

        self::assertSame(
            ['Anna Vorstand (Du)', 'Bernd &lt;Vorstand&gt;', 'Clara Vorstand'],
            self::voterColumn($html)
        );
        self::assertStringContainsString('Zugestimmt', $html);
    }

    public function testFallsBackToUserId(): void {

        self::assertSame(
            ['vorstand.a (Du)', 'vorstand.b', 'vorstand.c'],
            self::voterColumn($this->render([]))
        );
    }

    public function testTestApplicationIsMarked(): void {

        self::assertMatchesRegularExpression(
            '~<h1>\s*Mitgliedsantrag Nr\. 7\s*<span class="va-test-badge">Test</span>~',
            $this->render([], 1)
        );
        self::assertStringNotContainsString('va-test-badge', $this->render([], 0));
    }
}
