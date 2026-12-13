<?php

declare(strict_types=1);

namespace Morfeditorial\PopularOidcs\IdentityProvider;

use Morfeditorial\MachinimaCoreBundle\Contract\IdentityAssertion;
use Morfeditorial\MachinimaCoreBundle\Contract\IdentityProviderMetadataProvider;
use Morfeditorial\MachinimaCoreBundle\Contract\IdentityProviderPort;
use Morfeditorial\PopularOidcs\OAuth\OAuthClient;
use Morfeditorial\PopularOidcs\OAuth\ProviderConfiguration;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class OauthIdentityProvider implements IdentityProviderPort, IdentityProviderMetadataProvider
{
    public function __construct(
        private ProviderConfiguration $config,
        private OAuthClient $client,
        private UrlGeneratorInterface $router,
    ) {
    }

    public function getProviderName(): string
    {
        return $this->config->getName();
    }

    public function validateAssertion(string $rawAssertion): IdentityAssertion
    {
        throw new \RuntimeException('OAuth assertions are handled via callback, not direct validation.');
    }

    public function getMetadata(): array
    {
        return [
            'label' => $this->config->getLabel(),
            'icon' => $this->config->getIcon(),
            'login_url' => $this->router->generate('popular_oidcs_login', [
                'provider' => $this->getProviderName(),
            ]),
        ];
    }

    public function getConfig(): ProviderConfiguration
    {
        return $this->config;
    }

    public function getClient(): OAuthClient
    {
        return $this->client;
    }

    public function createAssertion(array $userInfo): IdentityAssertion
    {
        $providerSubjectId = (string) ($userInfo['sub'] ?? $userInfo['id'] ?? '');
        if ('' === $providerSubjectId) {
            throw new \RuntimeException('OAuth provider did not return a subject identifier.');
        }

        $displayName = $userInfo['name'] ?? $userInfo['login'] ?? null;
        $avatarUrl = $userInfo['picture'] ?? $userInfo['avatar_url'] ?? null;

        return new IdentityAssertion(
            providerName: $this->getProviderName(),
            providerSubjectId: $providerSubjectId,
            displayName: $displayName,
            avatarUrl: $avatarUrl,
            claims: $userInfo,
        );
    }
}
