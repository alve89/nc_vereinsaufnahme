<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Tests\Unit;

use DomainException;
use RuntimeException;
use OCA\Vereinsaufnahme\Controller\PageController;
use OCA\Vereinsaufnahme\Controller\VotingController;
use OCA\Vereinsaufnahme\Db\Application;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\Vote;
use OCA\Vereinsaufnahme\Db\VoteMapper;
use OCA\Vereinsaufnahme\Service\CountryService;
use OCA\Vereinsaufnahme\Service\VotingService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Board pages (overview, detail, public form page) and voting through
 * the user interface.
 */
final class BoardPagesTest extends TestCase {

    private static function headers(TemplateResponse $response): array {
        return (new \ReflectionProperty(
            \OCP\AppFramework\Http\Response::class,
            'headers'
        ))->getValue($response);
    }

    private static function attributes(string $class, string $method): array {
        return array_map(
            static fn (\ReflectionAttribute $a) => $a->getName(),
            (new \ReflectionMethod($class, $method))->getAttributes()
        );
    }

    private static function vote(string $uid): Vote {
        $v = new Vote();
        $v->setApplicationId(7);
        $v->setVoterUid($uid);
        $v->setDecision('approve');

        return $v;
    }

    private function createPageController(array $options = []): PageController {

        $user = $this->createStub(IUser::class);
        $user->method('getUID')->willReturn($options['uid'] ?? 'vorstand.a');
        $user->method('isEnabled')->willReturn($options['enabled'] ?? true);

        $session = $this->createStub(IUserSession::class);
        $session->method('getUser')->willReturn(($options['loggedIn'] ?? true) ? $user : null);
        $session->method('getImpersonatingUserID')->willReturn($options['impersonator'] ?? null);

        $groups = $this->createStub(IGroupManager::class);
        $groups->method('isInGroup')->willReturnCallback(
            static fn (string $uid, string $gid) => $gid === 'Vorstand' && ($options['board'] ?? true)
        );
        $groups->method('isAdmin')->willReturn($options['admin'] ?? false);

        $config = $this->createStub(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, $default = '') => match ($key) {
                'test_mode' => $options['testMode'] ?? 'no',
                'automatic_admission_enabled' => $options['automatic'] ?? 'no',
                default => $default,
            }
        );

        $application = new Application();
        $application->setId(7);
        $application->setStatus($options['status'] ?? Application::STATUS_PENDING_VOTE);
        $application->setEligibleVoters($options['voters'] ?? '["vorstand.a","vorstand.b","vorstand.c"]');

        $applications = $this->createStub(ApplicationMapper::class);
        $applications->method('findAll')->willReturn([$application]);

        if ($options['notFound'] ?? false) {
            $applications->method('find')->willThrowException(new DoesNotExistException('none'));
        } else {
            $applications->method('find')->willReturn($application);
        }

        $votes = $this->createStub(VoteMapper::class);
        $votes->method('findByApplication')->willReturn($options['votes'] ?? []);

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRoute')->willReturnCallback(static fn (string $route) => '/' . $route);

        $users = $this->createStub(IUserManager::class);
        $users->method('getDisplayName')->willReturnCallback(
            static fn (string $uid): ?string => ($options['displayNames'] ?? [
                'vorstand.a' => 'Anna Vorstand',
                'vorstand.b' => 'Bernd Vorstand',
                'vorstand.c' => 'Clara Vorstand',
            ])[$uid] ?? null
        );

        return new PageController(
            'vereinsaufnahme',
            $this->createStub(IRequest::class),
            $groups,
            $session,
            $urls,
            $config,
            $applications,
            $votes,
            new CountryService(),
            $users
        );
    }

    // ----- overview -----

    public function testBoardSeesOverview(): void {

        $response = $this->createPageController(['testMode' => 'yes'])->index();

        self::assertSame(200, $response->getStatus());
        self::assertSame('index', $response->getTemplateName());
        self::assertCount(1, $response->getParams()['applications']);
        self::assertTrue($response->getParams()['testMode']);
        self::assertArrayNotHasKey('requesttoken', $response->getParams());
        self::assertSame('no-store', self::headers($response)['Cache-Control']);
    }

    #[DataProvider('outsiders')]
    public function testOutsiderGetsNoOverview(array $options): void {

        $response = $this->createPageController($options)->index();

        self::assertSame(403, $response->getStatus());
        self::assertSame('forbidden', $response->getTemplateName());
        self::assertArrayNotHasKey('applications', $response->getParams());
    }

    public static function outsiders(): array {
        return [
            'not logged in' => [['loggedIn' => false]],
            'not board' => [['board' => false]],
            'admin only' => [['board' => false, 'admin' => true]],
            'disabled' => [['enabled' => false]],
        ];
    }

    // ----- detail -----

    public function testEligibleBoardMemberCanVote(): void {

        $response = $this->createPageController()->detail(7);
        $params = $response->getParams();

        self::assertSame(200, $response->getStatus());
        self::assertSame('detail', $response->getTemplateName());
        self::assertSame(7, $params['membershipApplication']->getId());
        self::assertTrue($params['canVote']);
        self::assertFalse($params['hasVoted']);
        self::assertFalse($params['canResetError']);
        self::assertFalse($params['automaticAdmission']);
        self::assertSame('vorstand.a', $params['currentUid']);
        self::assertArrayNotHasKey('requesttoken', $params);
        self::assertSame('no-store', self::headers($response)['Cache-Control']);
        self::assertSame('no-referrer', self::headers($response)['Referrer-Policy']);
    }

    #[DataProvider('noVoteCases')]
    public function testCannotVote(array $options): void {

        $params = $this->createPageController($options)->detail(7)->getParams();

        self::assertFalse($params['canVote']);
    }

    public static function noVoteCases(): array {
        return [
            'already voted' => [['votes' => [self::vote('vorstand.b'), self::vote('vorstand.a')]]],
            'not eligible' => [['uid' => 'vorstand.d']],
            'no voter list' => [['voters' => 'null']],
            'vote closed' => [['status' => Application::STATUS_APPROVED]],
            'still unverified' => [['status' => Application::STATUS_PENDING_VERIFICATION]],
            'impersonated' => [['impersonator' => 'admin']],
        ];
    }

    public function testBoardMembersAreShownByName(): void {

        $params = $this->createPageController()->detail(7)->getParams();

        self::assertSame(
            ['vorstand.a' => 'Anna Vorstand', 'vorstand.b' => 'Bernd Vorstand', 'vorstand.c' => 'Clara Vorstand'],
            $params['voterNames']
        );
    }

    public function testMissingNameFallsBackToUserId(): void {

        $params = $this->createPageController([
            'displayNames' => ['vorstand.a' => 'Anna Vorstand', 'vorstand.b' => '  '],
        ])->detail(7)->getParams();

        self::assertSame(
            ['vorstand.a' => 'Anna Vorstand', 'vorstand.b' => 'vorstand.b', 'vorstand.c' => 'vorstand.c'],
            $params['voterNames']
        );
    }

    public function testOtherVotesDoNotCount(): void {

        $params = $this->createPageController(['votes' => [self::vote('vorstand.b')]])
            ->detail(7)->getParams();

        self::assertFalse($params['hasVoted']);
        self::assertTrue($params['canVote']);
    }

    public function testImpersonationOnlyVotesInTestMode(): void {

        $params = $this->createPageController(['impersonator' => 'admin', 'testMode' => 'yes'])
            ->detail(7)->getParams();

        self::assertTrue($params['canVote']);
        self::assertTrue($params['impersonating']);
    }

    #[DataProvider('resetRights')]
    public function testOnlyRealAdminsCanReleaseStops(array $options, bool $expected): void {

        $params = $this->createPageController($options)->detail(7)->getParams();

        self::assertSame($expected, $params['canResetError']);
    }

    public static function resetRights(): array {
        return [
            'admin' => [['admin' => true], true],
            'board only' => [['admin' => false], false],
            'impersonated admin' => [['admin' => true, 'impersonator' => 'x'], false],
        ];
    }

    public function testAutomaticAdmissionFlag(): void {

        self::assertTrue(
            $this->createPageController(['automatic' => 'yes'])->detail(7)->getParams()['automaticAdmission']
        );
        self::assertFalse(
            $this->createPageController(['automatic' => 'true'])->detail(7)->getParams()['automaticAdmission']
        );
    }

    #[DataProvider('detailOutsiders')]
    public function testOutsiderGetsNoDetail(array $options): void {

        $response = $this->createPageController($options)->detail(7);

        self::assertSame(403, $response->getStatus());
        self::assertArrayNotHasKey('membershipApplication', $response->getParams());
    }

    public static function detailOutsiders(): array {
        return self::outsiders();
    }

    public function testUnknownApplication(): void {

        $response = $this->createPageController(['notFound' => true])->detail(99);

        self::assertSame(404, $response->getStatus());
        self::assertSame('not-found', $response->getTemplateName());
    }

    // ----- public form page -----

    public function testApplicationFormShowsTestMode(): void {

        $params = $this->createPageController(['loggedIn' => false, 'testMode' => 'yes'])->application()->getParams();

        self::assertTrue($params['testMode']);
    }

    public function testApplicationFormPage(): void {

        $response = $this->createPageController(['loggedIn' => false])->application();
        $params = $response->getParams();

        self::assertSame('application', $response->getTemplateName());
        self::assertSame('blank', $response->getRenderAs());
        self::assertSame('DE', $params['defaultCountry']);
        self::assertArrayHasKey('DE', $params['countries']);
        self::assertSame('/vereinsaufnahme.application.submit', $params['submitUrl']);
        self::assertFalse($params['testMode']);
        self::assertArrayNotHasKey('requesttoken', $params);
        self::assertSame('no-store', self::headers($response)['Cache-Control']);
        self::assertSame('no-referrer', self::headers($response)['Referrer-Policy']);
    }

    public function testPageAccessAttributes(): void {

        self::assertContains(PublicPage::class, self::attributes(PageController::class, 'application'));

        foreach (['index', 'detail'] as $method) {
            $attributes = self::attributes(PageController::class, $method);

            self::assertNotContains(PublicPage::class, $attributes);
            self::assertContains(NoAdminRequired::class, $attributes);
        }
    }

    // ----- voting -----

    private function createVotingController(array $options = []): array {

        $world = (object)['votes' => [], 'logs' => []];

        $voting = $this->createStub(VotingService::class);
        $voting->method('castVote')->willReturnCallback(
            static function (int $id, string $decision) use ($world, $options): Application {
                $world->votes[] = [$id, $decision];

                if (isset($options['fails'])) {
                    throw $options['fails'];
                }

                return new Application();
            }
        );

        $urls = $this->createStub(IURLGenerator::class);
        $urls->method('linkToRoute')->willReturnCallback(
            static fn (string $route, array $params = []) => '/' . $route . '?' . http_build_query($params)
        );

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string $message, array $context = []) use ($world): void {
                $world->logs[] = [$message, $context];
            }
        );

        return [
            'controller' => new VotingController(
                'vereinsaufnahme',
                $this->createStub(IRequest::class),
                $voting,
                $urls,
                $logger
            ),
            'world' => $world,
        ];
    }

    public function testVoteRedirectsToDetail(): void {

        $f = $this->createVotingController();

        $response = $f['controller']->vote(7, 'approve', '1');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/vereinsaufnahme.page.detail?id=7', $response->getRedirectURL());
        self::assertSame([[7, 'approve']], $f['world']->votes);
    }

    #[DataProvider('unconfirmed')]
    public function testUnconfirmedVoteIsNotCast(string $confirm): void {

        $f = $this->createVotingController();

        $response = $f['controller']->vote(7, 'approve', $confirm);

        self::assertSame(400, $response->getStatus());
        self::assertSame([], $f['world']->votes);
    }

    public static function unconfirmed(): array {
        return [[''], ['0'], ['true'], ['yes']];
    }

    public function testRejectedVoteShowsReason(): void {

        $f = $this->createVotingController(['fails' => new DomainException('Du hast bereits verbindlich abgestimmt.')]);

        $response = $f['controller']->vote(7, 'approve', '1');

        self::assertInstanceOf(DataResponse::class, $response);
        self::assertSame(409, $response->getStatus());
        self::assertSame('Du hast bereits verbindlich abgestimmt.', $response->getData()['error']);
        self::assertSame([], $f['world']->logs);
    }

    public function testTechnicalFailureIsHidden(): void {

        $f = $this->createVotingController(['fails' => new RuntimeException('SQLSTATE deadlock')]);

        $response = $f['controller']->vote(7, 'approve', '1');

        self::assertSame(500, $response->getStatus());
        self::assertSame('Die Stimme konnte nicht verarbeitet werden.', $response->getData()['error']);
        self::assertSame(RuntimeException::class, $f['world']->logs[0][1]['exceptionClass']);
        self::assertStringNotContainsString('SQLSTATE', json_encode($f['world']->logs));
    }

    public function testVotingNeedsLoginAndRequestToken(): void {

        $attributes = self::attributes(VotingController::class, 'vote');

        self::assertContains(NoAdminRequired::class, $attributes);
        self::assertNotContains(PublicPage::class, $attributes);
        self::assertNotContains(NoCSRFRequired::class, $attributes);
    }
}
