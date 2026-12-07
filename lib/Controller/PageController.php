<?php

declare(strict_types=1);

namespace OCA\Vereinsaufnahme\Controller;

use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\IRequest;
use OCP\IConfig;
use OCA\Vereinsaufnahme\Service\CountryService;
use OCA\Vereinsaufnahme\Db\ApplicationMapper;
use OCA\Vereinsaufnahme\Db\VoteMapper;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\IURLGenerator;

class PageController extends Controller {

    public function __construct(
        string $appName,
        IRequest $request,
        private IGroupManager $groupManager,
        private IUserSession $userSession,
        private IURLGenerator $urlGenerator,
        private IConfig $config,
        private ApplicationMapper $applicationMapper,
        private VoteMapper $voteMapper,
        private CountryService $countryService,
        private IUserManager $userManager
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse {

        $user = $this->userSession->getUser();

        if (
            $user === null ||
            !$user->isEnabled() ||
            !$this->groupManager->isInGroup(
                $user->getUID(),
                'Vorstand'
            )
        ) {

            $response = new TemplateResponse(
                'vereinsaufnahme',
                'forbidden'
            );

            $response->setStatus(
                Http::STATUS_FORBIDDEN
            );

            return $response;
        }

        $response = new TemplateResponse(
            'vereinsaufnahme',
            'index',
            [
                'applications' => $this->applicationMapper->findAll(),
                'testMode' => $this->config->getAppValue(
                    'vereinsaufnahme',
                    'test_mode',
                    'no'
                ) === 'yes',
                'urlGenerator' => $this->urlGenerator,
            ]
        );

        $response->addHeader('Cache-Control', 'no-store');

        return $response;
    }

    #[PublicPage]
    #[NoCSRFRequired]
    public function application(): TemplateResponse {

        $response = new TemplateResponse(
            'vereinsaufnahme',
            'application',
            [
                'countries' => $this->countryService->getCountries(),
                'defaultCountry' => CountryService::DEFAULT_COUNTRY,
                'testMode' => $this->config->getAppValue(
                    'vereinsaufnahme',
                    'test_mode',
                    'no'
                ) === 'yes',

                'submitUrl' => $this->urlGenerator
                    ->linkToRoute(
                        'vereinsaufnahme.application.submit'
                    ),
            ],
            'blank'
        );

        $response->addHeader(
            'Cache-Control',
            'no-store'
        );

        $response->addHeader(
            'Referrer-Policy',
            'no-referrer'
        );

        return $response;
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function detail(int $id): TemplateResponse {

        $user = $this->userSession->getUser();

        if (
            $user === null ||
            !$user->isEnabled() ||
            !$this->groupManager->isInGroup(
                $user->getUID(),
                'Vorstand'
            )
        ) {
            $response = new TemplateResponse(
                'vereinsaufnahme',
                'forbidden'
            );

            $response->setStatus(Http::STATUS_FORBIDDEN);

            return $response;
        }

        try {
            $application = $this->applicationMapper->find($id);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            $response = new TemplateResponse(
                'vereinsaufnahme',
                'not-found'
            );

            $response->setStatus(Http::STATUS_NOT_FOUND);

            return $response;
        }

        $votes = $this->voteMapper->findByApplication($id);

        $eligibleVoters = json_decode(
            $application->getEligibleVoters() ?? '[]',
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $uid = $user->getUID();

        $testMode = $this->config->getAppValue(
            'vereinsaufnahme',
            'test_mode',
            'no'
        ) === 'yes';

        $impersonating =
            $this->userSession->getImpersonatingUserID() !== null;

        $hasVoted = false;

        foreach ($votes as $vote) {
            if ($vote->getVoterUid() === $uid) {
                $hasVoted = true;
                break;
            }
        }

        $canVote =
            $application->getStatus() === 'pending_vote' &&
            is_array($eligibleVoters) &&
            in_array($uid, $eligibleVoters, true) &&
            !$hasVoted &&
            (!$impersonating || $testMode);

        $response = new TemplateResponse(
            'vereinsaufnahme',
            'detail',
            [
                'membershipApplication' => $application,
                'votes' => $votes,
                'eligibleVoters' => $eligibleVoters,
                'voterNames' => $this->displayNames(
                    is_array($eligibleVoters) ? $eligibleVoters : []
                ),
                'currentUid' => $uid,
                'hasVoted' => $hasVoted,
                'canVote' => $canVote,
                'testMode' => $testMode,
                'impersonating' => $impersonating,
                'canResetError' =>
                    !$impersonating &&
                    $this->groupManager->isAdmin($uid),
                'automaticAdmission' => $this->config->getAppValue(
                    'vereinsaufnahme',
                    'automatic_admission_enabled',
                    'no'
                ) === 'yes',
                'urlGenerator' => $this->urlGenerator,
            ]
        );

        $response->addHeader('Cache-Control', 'no-store');
        $response->addHeader('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * Display names of the board members; the user id if an account no
     * longer exists or has no display name.
     *
     * @param array<mixed> $uids
     * @return array<string, string>
     */
    private function displayNames(array $uids): array {

        $names = [];

        foreach ($uids as $uid) {
            if (!is_string($uid)) {
                continue;
            }

            $name = $this->userManager->getDisplayName($uid);

            $names[$uid] = $name !== null && trim($name) !== '' ? $name : $uid;
        }

        return $names;
    }
}
