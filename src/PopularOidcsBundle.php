<?php

declare(strict_types=1);

namespace Morfeditorial\PopularOidcs;

use Morfeditorial\PopularOidcs\IdentityProvider\OauthIdentityProvider;
use Morfeditorial\PopularOidcs\OAuth\OAuthClient;
use Morfeditorial\PopularOidcs\OAuth\ProviderConfiguration;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class PopularOidcsBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('providers')
                    ->useAttributeAsKey('name')
                    ->defaultValue([])
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('client_id')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('client_secret')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('authorization_endpoint')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('token_endpoint')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('userinfo_endpoint')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('scope')->defaultValue('openid email profile')->end()
                            ->scalarNode('label')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('icon')->isRequired()->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import('../config/services.yaml');

        foreach ($config['providers'] ?? [] as $name => $providerConfig) {
            $configDefinition = new Definition(ProviderConfiguration::class, [
                '$name' => (string) $name,
                '$clientId' => $providerConfig['client_id'],
                '$clientSecret' => $providerConfig['client_secret'],
                '$authorizationEndpoint' => $providerConfig['authorization_endpoint'],
                '$tokenEndpoint' => $providerConfig['token_endpoint'],
                '$userinfoEndpoint' => $providerConfig['userinfo_endpoint'],
                '$scope' => $providerConfig['scope'],
                '$label' => $providerConfig['label'],
                '$icon' => $providerConfig['icon'],
            ]);

            $builder->setDefinition('popular_oidcs.provider.'.$name.'.config', $configDefinition);

            $providerDefinition = new Definition(OauthIdentityProvider::class, [
                '$config' => new Reference('popular_oidcs.provider.'.$name.'.config'),
                '$client' => new Reference(OAuthClient::class),
                '$router' => new Reference('router'),
            ]);
            $providerDefinition->addTag('app.identity_provider');

            $builder->setDefinition('popular_oidcs.provider.'.$name, $providerDefinition);
        }
    }
}
