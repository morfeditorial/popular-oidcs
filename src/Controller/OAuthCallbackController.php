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

final class OAuthCallbackController extends AbstractController
{
    public function __construct(
        private OAuthStateStorage $stateStorage,
        private EventDispatcherInterface $eventDispatcher,
        private IdentityProviderRegistry $registry,
        private Security $security,
    ) {
    }

    #[Route('/oauth/callback', name: 'popular_oidcs_callback')]
    public function callback(Request $request): Response
    {
        $code = $request->query->get('code');
        $state = $request->query->get('state');

        if (!$code || !$state) {
            $this->addFlash('error', 'Invalid OAuth response.');

            return $this->redirectToRoute('app_login');
        }

        $stateData = $this->stateStorage->get($state);

        if (null === $stateData || !empty($stateData['linking'])) {
            $this->addFlash('error', 'OAuth state expired or invalid.');

            return $this->redirectToRoute('app_login');
        }

        $providerName = (string) ($stateData['provider'] ?? '');
        if (!$this->registry->hasProvider($providerName)) {
            $this->addFlash('error', 'Unknown OAuth provider.');

            return $this->redirectToRoute('app_login');
        }

        $identityProvider = $this->registry->getProvider($providerName);
        if (!$identityProvider instanceof OauthIdentityProvider) {
            $this->addFlash('error', 'Unknown OAuth provider.');

            return $this->redirectToRoute('app_login');
        }

        $config = $identityProvider->getConfig();
        $client = $identityProvider->getClient();

        $redirectUri = $this->generateUrl('popular_oidcs_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);

        try {
            $tokenData = $client->exchangeCodeForToken($config, $code, $redirectUri);
            $accessToken = $tokenData['access_token'] ?? '';

            if (!$accessToken) {
                $this->addFlash('error', 'Failed to obtain access token.');

                return $this->redirectToRoute('app_login');
            }

            $userInfo = $client->fetchUserInfo($config, $accessToken);
            $assertion = $identityProvider->createAssertion($userInfo);

            $authEvent = new UserAuthenticatedEvent($assertion);
            $this->eventDispatcher->dispatch($authEvent);

            $user = $authEvent->getUser();
            if ($user) {
                $this->security->login($user, 'form_login', 'main');
                $this->addFlash('success', 'Successfully authenticated.');

                return $this->redirectToRoute('app_index');
            }

            $this->addFlash('error', 'Authentication failed.');

            return $this->redirectToRoute('app_login');
        } catch (\Throwable $e) {
            $this->addFlash('error', 'OAuth authentication failed: '.$e->getMessage());

            return $this->redirectToRoute('app_login');
        }
    }
}
