<?php

declare(strict_types=1);

namespace Morfeditorial\PopularOidcs\Controller;

use Morfeditorial\MachinimaCoreBundle\Entity\User;
use Morfeditorial\MachinimaCoreBundle\Entity\UserIdentity;
use Morfeditorial\MachinimaCoreBundle\Service\IdentityProviderRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Morfeditorial\PopularOidcs\IdentityProvider\OauthIdentityProvider;
use Morfeditorial\PopularOidcs\OAuth\OAuthStateStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class OAuthLinkController extends AbstractController
{
    public function __construct(
        private OAuthStateStorage $stateStorage,
        private EntityManagerInterface $entityManager,
        private IdentityProviderRegistry $registry,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route('/oauth/link/{provider}', name: 'popular_oidcs_link', requirements: ['provider' => '[a-z0-9_-]+'], priority: -10)]
    public function link(string $provider): RedirectResponse
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.login_required_for_link'));

            return $this->redirectToRoute('app_login');
        }

        if (!$this->registry->hasProvider($provider)) {
            throw $this->createNotFoundException(sprintf('OAuth provider "%s" not found.', $provider));
        }

        $identityProvider = $this->registry->getProvider($provider);
        if (!$identityProvider instanceof OauthIdentityProvider) {
            throw $this->createNotFoundException(sprintf('Provider "%s" is not an OAuth provider.', $provider));
        }

        $config = $identityProvider->getConfig();

        $state = $this->stateStorage->generate(
            providerName: $provider,
            linking: true,
            userId: (int) $user->getId(),
        );

        $redirectUri = $this->generateUrl('popular_oidcs_link_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $authUrl = $config->getAuthorizationEndpoint().'?'
            .http_build_query([
                'client_id' => $config->getClientId(),
                'redirect_uri' => $redirectUri,
                'response_type' => 'code',
                'scope' => $config->getScope(),
                'state' => $state,
            ]);

        return new RedirectResponse($authUrl);
    }

    #[Route('/oauth/link/callback', name: 'popular_oidcs_link_callback', priority: 10)]
    public function linkCallback(Request $request): Response
    {
        $code = $request->query->get('code');
        $state = $request->query->get('state');

        if (!$code || !$state) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.invalid_response'));

            return $this->redirectToRoute('app_profile_linked_accounts');
        }

        $stateData = $this->stateStorage->get($state);

        if (null === $stateData || !$stateData['linking']) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.invalid_state'));

            return $this->redirectToRoute('app_profile_linked_accounts');
        }

        $providerName = (string) ($stateData['provider'] ?? '');
        if (!$this->registry->hasProvider($providerName)) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.unknown_provider'));

            return $this->redirectToRoute('app_profile_linked_accounts');
        }

        $identityProvider = $this->registry->getProvider($providerName);
        if (!$identityProvider instanceof OauthIdentityProvider) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.unknown_provider'));

            return $this->redirectToRoute('app_profile_linked_accounts');
        }

        $userId = (int) ($stateData['user_id'] ?? 0);
        $currentUser = $this->getUser();
        if (!$currentUser instanceof User || (int) $currentUser->getId() !== $userId) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.login_required_for_link'));

            return $this->redirectToRoute('app_login');
        }

        $config = $identityProvider->getConfig();
        $client = $identityProvider->getClient();

        $redirectUri = $this->generateUrl('popular_oidcs_link_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);

        try {
            $tokenData = $client->exchangeCodeForToken($config, $code, $redirectUri);
            $accessToken = $tokenData['access_token'] ?? '';

            if (!$accessToken) {
                $this->addFlash('error', $this->translator->trans('popular_oidcs.token_failed'));

                return $this->redirectToRoute('app_profile_linked_accounts');
            }

            $userInfo = $client->fetchUserInfo($config, $accessToken);
            $assertion = $identityProvider->createAssertion($userInfo);

            $existingIdentity = $this->entityManager->getRepository(UserIdentity::class)->findOneBy([
                'providerName' => $assertion->getProviderName(),
                'providerId' => $assertion->getProviderSubjectId(),
            ]);

            if (null !== $existingIdentity && (int) $existingIdentity->getUser()?->getId() !== $userId) {
                $this->addFlash('error', $this->translator->trans('popular_oidcs.already_linked_other_user'));

                return $this->redirectToRoute('app_profile_linked_accounts');
            }

            if (null === $existingIdentity) {
                $user = $this->entityManager->getRepository(User::class)->find($userId);

                if (null === $user) {
                    $this->addFlash('error', $this->translator->trans('popular_oidcs.user_not_found'));

                    return $this->redirectToRoute('app_profile_linked_accounts');
                }

                $identity = new UserIdentity();
                $identity->setUser($user);
                $identity->setProviderName($assertion->getProviderName());
                $identity->setProviderId($assertion->getProviderSubjectId());
                $identity->setProviderData($assertion->getClaims());
                $this->entityManager->persist($identity);
                $this->entityManager->flush();
            }

            $this->addFlash('success', $this->translator->trans('popular_oidcs.link_success'));

            return $this->redirectToRoute('app_profile_linked_accounts');
        } catch (\Throwable $e) {
            $this->addFlash('error', $this->translator->trans('popular_oidcs.link_failed_reason', [
                '%error%' => $e->getMessage(),
            ]));

            return $this->redirectToRoute('app_profile_linked_accounts');
        }
    }
}
