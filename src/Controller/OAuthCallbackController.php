<?php

declare(strict_types=1);

namespace Morfeditorial\PopularOidcs\Controller;

use Morfeditorial\MachinimaCoreBundle\Event\UserAuthenticatedEvent;
use Morfeditorial\MachinimaCoreBundle\Service\IdentityProviderRegistry;
use Morfeditorial\PopularOidcs\IdentityProvider\OauthIdentityProvider;
use Morfeditorial\PopularOidcs\OAuth\OAuthStateStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class OAuthCallbackController extends AbstractController
{
    public function __construct(
        private OAuthStateStorage $stateStorage,
        private EventDispatcherInterface $eventDispatcher,
        private IdentityProviderRegistry $registry,
        private Security $security,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route('/oauth/callback', name: 'popular_oidcs_callback')]
    public function callback(Request $request): Response
    {
        $code = $request->query->get('code');
        $state = $request->query->get('state');

        if (!$code || !$state) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.invalid_response'));

            return $this->redirectToRoute('app_login');
        }

        $stateData = $this->stateStorage->get($state);

        if (null === $stateData || !empty($stateData['linking'])) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.invalid_state'));

            return $this->redirectToRoute('app_login');
        }

        $providerName = (string) ($stateData['provider'] ?? '');
        if (!$this->registry->hasProvider($providerName)) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.unknown_provider'));

            return $this->redirectToRoute('app_login');
        }

        $identityProvider = $this->registry->getProvider($providerName);
        if (!$identityProvider instanceof OauthIdentityProvider) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.unknown_provider'));

            return $this->redirectToRoute('app_login');
        }

        $config = $identityProvider->getConfig();
        $client = $identityProvider->getClient();

        $redirectUri = $this->generateUrl('popular_oidcs_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);

        try {
            $tokenData = $client->exchangeCodeForToken($config, $code, $redirectUri);
            $accessToken = $tokenData['access_token'] ?? '';

            if (!$accessToken) {
                $this->addFlash('error', $this->translator->trans('popular_oidcs.token_failed'));

                return $this->redirectToRoute('app_login');
            }

            $userInfo = $client->fetchUserInfo($config, $accessToken);
            $assertion = $identityProvider->createAssertion($userInfo);

            $authEvent = new UserAuthenticatedEvent($assertion);
            $this->eventDispatcher->dispatch($authEvent);

            $user = $authEvent->getUser();
            if ($user) {
                $this->security->login($user, 'form_login', 'main');
                $this->addFlash('success', $this->translator->trans('popular_oidcs.auth_success'));

                return $this->redirectToRoute('app_index');
            }

            $this->addFlash('error', $this->translator->trans('popular_oidcs.auth_failed'));

            return $this->redirectToRoute('app_login');
        } catch (\Throwable $e) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.auth_failed_reason', [
                '%error%' => $e->getMessage(),
            ]));

            return $this->redirectToRoute('app_login');
        }
    }
}
