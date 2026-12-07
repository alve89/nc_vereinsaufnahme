<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use OCA\Vereinsaufnahme\Db\Application;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/template-functions.php';

/**
 * Overview list: every entry opens its application.
 */
final class OverviewTemplateTest extends TestCase {

    private function application(int $id, string $first, string $last, string $status): Application {

        $a = new Application();
        $a->setId($id);
        $a->setFirstName($first);
        $a->setLastName($last);
        $a->setEmail('person' . $id . '@example.org');
        $a->setMembershipType('passive');
        $a->setCreatedAt(1764748800);
        $a->setStatus($status);
        $a->setProcessingAttempts(0);

        return $a;
    }

    private function render(bool $testMode, array $applications): string {

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRoute')->willReturnCallback(
            static fn (string $route, array $params = []) =>
                '/' . $route . ($params === [] ? '' : '?' . http_build_query($params))
        );

        $_ = [
            'applications' => $applications,
            'testMode' => $testMode,
            'urlGenerator' => $urls,
            'requesttoken' => 'token',
        ];

        ob_start();

        try {
            include dirname(__DIR__, 2) . '/templates/index.php';
        } finally {
            $html = ob_get_clean();
        }

        return $html;
    }

    public function testEveryEntryLinksToItsApplication(): void {

        $html = $this->render(false, [
            $this->application(7, 'Peter', 'Meier', Application::STATUS_APPROVED),
            $this->application(13, 'Testa', 'Aufnahme', Application::STATUS_COMPLETED),
        ]);

        self::assertSame(2, substr_count($html, 'class="va-row-link"'));
        self::assertSame(2, substr_count($html, '<tr class="va-row">'));
        self::assertStringContainsString('href="/vereinsaufnahme.page.detail?id=7"', $html);
        self::assertStringContainsString('href="/vereinsaufnahme.page.detail?id=13"', $html);
        self::assertMatchesRegularExpression(
            '~href="/vereinsaufnahme\.page\.detail\?id=7"[^>]*>\s*Peter Meier\s*</a>~',
            $html
        );
    }

    public function testNamesAreEscaped(): void {

        $html = $this->render(false, [
            $this->application(8, '<script>alert(1)</script>', '"Quote"', Application::STATUS_PENDING_VOTE),
        ]);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('&quot;Quote&quot;', $html);
    }

    public function testDeleteFormStaysAvailableInTestMode(): void {

        $html = $this->render(true, [
            $this->application(9, 'Neu', 'Antrag', Application::STATUS_PENDING_VOTE),
            $this->application(7, 'Peter', 'Meier', Application::STATUS_APPROVED),
        ]);

        self::assertSame(1, substr_count($html, 'class="va-delete-form"'));
        self::assertStringContainsString('/vereinsaufnahme.management.delete?id=9', $html);
        self::assertSame(2, substr_count($html, 'class="va-row-link"'));
    }

    public function testEmptyList(): void {

        $html = $this->render(false, []);

        self::assertStringContainsString('Es liegen keine Mitgliedsanträge vor.', $html);
        self::assertStringNotContainsString('va-row-link', $html);
    }

    public function testOnlyTestApplicationsAreMarked(): void {

        $test = $this->application(15, 'Testa', 'Antrag', Application::STATUS_PENDING_VOTE);
        $test->setTestApplication(1);
        $real = $this->application(16, 'Echte', 'Person', Application::STATUS_PENDING_VOTE);
        $real->setTestApplication(0);

        $html = $this->render(false, [$test, $real]);

        self::assertSame(1, substr_count($html, 'class="va-test-badge"'));
        self::assertMatchesRegularExpression('~Testa Antrag\s*</a>\s*<span class="va-test-badge">Test</span>~', $html);
        self::assertDoesNotMatchRegularExpression('~Echte Person\s*</a>\s*<span class="va-test-badge">~', $html);
    }
}
