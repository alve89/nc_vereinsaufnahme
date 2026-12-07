<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/template-functions.php';

/**
 * "Betrieb" and the two access sections at the top of the admin settings.
 */
final class SettingsTemplateTest extends TestCase {

    private function render(
        array $accessGroups = [],
        array $operation = [],
        array $bookkeeping = ['enabled' => true, 'groups' => []],
        array $retention = ['days' => null, 'due' => 0],
        array $testData = ['testMode' => false, 'plans' => []],
    ): string {

        $_ = [
            'defaultGroup' => 'Gesangstalente',
            'mappings' => [],
            'contributionGroups' => [],
            'nextcloudGroups' => [['id' => 'Gesangstalente', 'name' => 'Gesangstalente']],
            'allowedGroups' => ['Gesangstalente'],
            'saveUrl' => '/save',
            'operation' => $operation + [
                'automatic' => false,
                'testMode' => false,
                'boardNotifications' => true,
                'boardEmail' => false,
                'activeBoardMembers' => 3,
                'requiredVotes' => 2,
                'votingProblem' => null,
            ],
            'minBoardSize' => 3,
            'saveOperationUrl' => '/save-operation',
            'accessApps' => [
                ['app' => 'vereinsaufnahme', 'title' => 'Zugang zur App', 'enabled' => true, 'groups' => $accessGroups],
                ['app' => 'vereinsbuchhaltung', 'title' => 'Zugang zu Vereinsbuchhaltung'] + $bookkeeping,
            ],
            'allGroups' => [
                ['id' => 'admin', 'name' => 'admin'],
                ['id' => 'Chor', 'name' => 'Chor <neu>'],
                ['id' => 'Vorstand', 'name' => 'Vorstand'],
            ],
            'requiredAccessGroups' => ['admin', 'Vorstand'],
            'saveAccessUrl' => '/save-access',
            'retention' => $retention + ['min' => 3, 'max' => 365],
            'saveRetentionUrl' => '/save-retention',
            'testData' => $testData,
            'deleteTestDataUrl' => '/delete-test-data',
        ];

        ob_start();

        try {
            include dirname(__DIR__, 2) . '/templates/settings/admin.php';
        } finally {
            $html = ob_get_clean();
        }

        return $html;
    }

    private static function block(string $html, string $app): string {

        preg_match('~<div class="va-access va-settings-block"\s+data-app="' . $app . '".*?</div>~s', $html, $m);

        self::assertNotEmpty($m, 'access block for ' . $app);

        return $m[0];
    }

    private static function selected(string $block): array {

        preg_match('~<select class="va-access-groups".*?</select>~s', $block, $select);
        preg_match_all('~<option\s+value="([^"]+)"\s+selected~', $select[0], $m);

        return $m[1];
    }

    private static function checked(string $html, string $id): bool {
        return (bool)preg_match('~id="' . $id . '"\s+checked~', $html);
    }

    public function testSectionsAreAtTheTop(): void {

        $html = $this->render();

        $operation = strpos($html, '<h3>Betrieb</h3>');
        $app = strpos($html, 'Zugang zur App');
        $bookkeeping = strpos($html, 'Zugang zu Vereinsbuchhaltung');

        self::assertNotFalse($operation);
        self::assertLessThan($app, $operation);
        self::assertLessThan($bookkeeping, $app);
        self::assertLessThan(strpos($html, 'Erlaubte Zielgruppen'), $bookkeeping);
        self::assertStringContainsString('data-save-url="/save-operation"', $html);
        self::assertSame(2, substr_count($html, 'data-save-url="/save-access"'));
        self::assertSame(2, substr_count($html, 'data-required="admin,Vorstand"'));
        self::assertStringContainsString('Chor &lt;neu&gt;', $html);
    }

    public function testOpenAppPreselectsRequiredGroups(): void {

        $block = self::block($this->render(), 'vereinsaufnahme');

        self::assertDoesNotMatchRegularExpression('~class="va-access-restricted"\s+checked~', $block);
        self::assertSame(['admin', 'Vorstand'], self::selected($block));
    }

    public function testRestrictedAppShowsItsGroups(): void {

        $block = self::block($this->render(['admin', 'Chor', 'Vorstand']), 'vereinsaufnahme');

        self::assertMatchesRegularExpression('~class="va-access-restricted"\s+checked~', $block);
        self::assertSame(['admin', 'Chor', 'Vorstand'], self::selected($block));
    }

    public function testVereinsbuchhaltungHasItsOwnGroups(): void {

        $html = $this->render(['admin', 'Vorstand'], [], ['enabled' => true, 'groups' => ['admin', 'Chor', 'Vorstand']]);

        $block = self::block($html, 'vereinsbuchhaltung');

        self::assertMatchesRegularExpression('~class="va-access-restricted"\s+checked~', $block);
        self::assertSame(['admin', 'Chor', 'Vorstand'], self::selected($block));
        self::assertStringContainsString('Self-Service', $block);
        self::assertStringContainsString('„Gesangstalente“', $block);
        self::assertSame(['admin', 'Vorstand'], self::selected(self::block($html, 'vereinsaufnahme')));
    }

    public function testDisabledVereinsbuchhaltungOffersNoChange(): void {

        $block = self::block($this->render([], [], ['enabled' => false, 'groups' => []]), 'vereinsbuchhaltung');

        self::assertStringContainsString('Die App ist nicht aktiviert.', $block);
        self::assertStringNotContainsString('<select', $block);
        self::assertStringNotContainsString('va-save-access', $block);
    }

    public function testOperationSwitchesShowStoredState(): void {

        $html = $this->render([], [
            'automatic' => true,
            'testMode' => true,
            'boardNotifications' => false,
            'boardEmail' => true,
        ]);

        self::assertTrue(self::checked($html, 'va-op-automatic'));
        self::assertTrue(self::checked($html, 'va-op-test-mode'));
        self::assertFalse(self::checked($html, 'va-op-board-notifications'));
        self::assertTrue(self::checked($html, 'va-op-board-email'));
        self::assertStringContainsString('Automatikmodus aktiviert', $html);
        self::assertStringContainsString('Der Testmodus ist an', $html);
    }

    public function testCompleteBoardAllowsSwitchingOn(): void {

        $html = $this->render();

        self::assertFalse(self::checked($html, 'va-op-automatic'));
        self::assertDoesNotMatchRegularExpression('~id="va-op-automatic"\s+disabled~', $html);
        self::assertStringContainsString('class="va-ok"', $html);
        self::assertStringNotContainsString('Der Testmodus ist an', $html);
    }

    public function testIncompleteBoardBlocksSwitchingOn(): void {

        $html = $this->render([], [
            'activeBoardMembers' => 2,
            'votingProblem' => 'Die Gruppe „Vorstand“ braucht mindestens 3 aktive Mitglieder.',
        ]);

        self::assertMatchesRegularExpression('~id="va-op-automatic"\s+disabled~', $html);
        self::assertStringContainsString('braucht mindestens 3 aktive Mitglieder', $html);
        self::assertStringNotContainsString('class="va-ok"', $html);
    }

    public function testRunningAutomaticStaysSwitchableOffWithIncompleteBoard(): void {

        $problem = 'Bei 4 Stimmberechtigten muss die Mindestzahl gleicher Stimmen zwischen 3 und 4 liegen.';
        $html = $this->render([], ['automatic' => true, 'activeBoardMembers' => 4, 'votingProblem' => $problem]);

        self::assertTrue(self::checked($html, 'va-op-automatic'));
        self::assertDoesNotMatchRegularExpression('~id="va-op-automatic"[^>]*disabled~', $html);
        self::assertStringContainsString($problem, $html);
    }

    public function testRequiredVotesFieldOffersTheMajorities(): void {

        $html = $this->render([], ['activeBoardMembers' => 5, 'requiredVotes' => 3]);

        preg_match('~<input type="number"\s+id="va-op-required-votes".*?>~s', $html, $m);
        self::assertNotEmpty($m);
        self::assertStringContainsString('min="3"', $m[0]);
        self::assertStringContainsString('max="5"', $m[0]);
        self::assertStringContainsString('value="3"', $m[0]);
        self::assertStringContainsString('entschieden wird mit', $html);
    }

    // ----- retention period -----

    private static function retentionInput(string $html): string {

        preg_match('~<input type="number"\s+id="va-retention-days".*?>~s', $html, $m);

        self::assertNotEmpty($m);

        return $m[0];
    }

    public function testRetentionOffShowsEmptyField(): void {

        $html = $this->render();

        $input = self::retentionInput($html);

        self::assertStringContainsString('value=""', $input);
        self::assertStringContainsString('min="3"', $input);
        self::assertStringContainsString('max="365"', $input);
        self::assertStringContainsString('placeholder="nie"', $input);
        self::assertStringNotContainsString('Beim nächsten Lauf betroffen', $html);
        self::assertStringContainsString('data-save-url="/save-retention"', $html);
    }

    #[DataProvider('dueCounts')]
    public function testRetentionOnShowsDaysAndDueCount(int $due, string $text): void {

        $html = $this->render([], [], ['enabled' => true, 'groups' => []], ['days' => 7, 'due' => $due]);

        self::assertStringContainsString('value="7"', self::retentionInput($html));
        self::assertMatchesRegularExpression('~Beim nächsten Lauf betroffen:\s+' . $text . '\.~', $html);
    }

    public static function dueCounts(): array {
        return [
            'none' => [0, '0\s+Anträge'],
            'one' => [1, '1\s+Antrag'],
            'several' => [12, '12\s+Anträge'],
        ];
    }

    public function testRetentionSectionComesAfterAccess(): void {

        $html = $this->render();

        $retention = strpos($html, '<h3>Datenschutz</h3>');

        self::assertNotFalse($retention);
        self::assertLessThan($retention, strpos($html, 'Zugang zu Vereinsbuchhaltung'));
        self::assertLessThan(strpos($html, 'Erlaubte Zielgruppen'), $retention);
    }

    private static function testDataBlock(string $html): string {

        preg_match('~<div id="va-test-data".*?<span id="va-test-data-message"~s', $html, $m);

        self::assertNotEmpty($m, 'test data block');

        return $m[0];
    }

    private static function testPlans(): array {
        return [
            ['id' => 15, 'memberId' => 3, 'account' => 'testa', 'blocked' => null],
            ['id' => 16, 'memberId' => null, 'account' => null, 'blocked' => null],
            ['id' => 17, 'memberId' => null, 'account' => null, 'blocked' => 'Das Mitglied hat <ein> SEPA-Mandat.'],
        ];
    }

    public function testTestDataCanBeDeletedInTestMode(): void {

        $block = self::testDataBlock($this->render(testData: ['testMode' => true, 'plans' => self::testPlans()]));

        self::assertStringContainsString('data-delete-url="/delete-test-data"', $block);
        self::assertMatchesRegularExpression('~Betroffen:\s*2 Test-Anträge,\s*1 Mitglieder,\s*1 Konten\.~', $block);
        self::assertMatchesRegularExpression('~Antrag Nr\. 17 wird\s+übersprungen: Das Mitglied hat &lt;ein&gt; SEPA-Mandat\.~', $block);
        self::assertMatchesRegularExpression('~<input type="checkbox"\s+id="va-test-data-confirm"\s*>~', $block);
        // The button stays locked until the confirmation is ticked.
        self::assertMatchesRegularExpression('~id="va-delete-test-data"[^>]*disabled>~', $block);
        self::assertStringNotContainsString('Der Testmodus ist aus', $block);
    }

    public function testTestDataLockedOutsideTestMode(): void {

        $block = self::testDataBlock($this->render(testData: ['testMode' => false, 'plans' => self::testPlans()]));

        self::assertStringContainsString('Der Testmodus ist aus, das Löschen ist gesperrt.', $block);
        self::assertMatchesRegularExpression('~id="va-test-data-confirm"\s*disabled>~', $block);
    }

    public function testNothingToDeleteLocksConfirmation(): void {

        $block = self::testDataBlock($this->render(testData: ['testMode' => true, 'plans' => [self::testPlans()[2]]]));

        self::assertMatchesRegularExpression('~Betroffen:\s*0 Test-Anträge,\s*0 Mitglieder,\s*0 Konten\.~', $block);
        self::assertMatchesRegularExpression('~id="va-test-data-confirm"\s*disabled>~', $block);
    }
}
