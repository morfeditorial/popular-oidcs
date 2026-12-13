<?php

declare(strict_types=1);

namespace Morfeditorial\PopularOidcs\Controller;

use Morfeditorial\MachinimaCoreBundle\Service\IdentityProviderRegistry;
use Morfeditorial\PopularOidcs\IdentityProvider\OauthIdentityProvider;
use Morfeditorial\PopularOidcs\OAuth\OAuthStateStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class OAuthLoginController extends AbstractController
{
    public function __construct(
        private OAuthStateStorage $stateStorage,
        private IdentityProviderRegistry $registry,
    ) {
    }

    #[Route('/oauth/login/{provider}', name: 'popular_oidcs_login', requirements: ['provider' => '[a-z0-9_-]+'], priority: -10)]
    public function login(string $provider): RedirectResponse
    {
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
            linking: false,
        );

        $redirectUri = $this->generateUrl('popular_oidcs_callback', [], UrlGeneratorInterface::ABSOLUTE_URL);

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
}
