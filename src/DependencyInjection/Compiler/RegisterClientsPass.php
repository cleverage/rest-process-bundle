<?php

declare(strict_types=1);

/*
 * This file is part of the CleverAge/RestProcessBundle package.
 *
 * Copyright (c) Clever-Age
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace CleverAge\RestProcessBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Registers the `cleverage.rest.client` tagged services in the client registry, in a service locator indexed by the
 * `code` attribute of the tag (lazy): a tagged service without `code` fails the container compilation.
 *
 * @internal
 */
class RegisterClientsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->has('cleverage_rest_process.registry.client')) {
            return;
        }
        $definition = $container->findDefinition('cleverage_rest_process.registry.client');

        $services = [];
        $ids = [];
        foreach ($container->findTaggedServiceIds('cleverage.rest.client') as $id => $tags) {
            $codes = [];
            foreach ($tags as $attributes) {
                if (!\is_array($attributes) || !isset($attributes['code'])) {
                    continue;
                }
                if (!\is_string($attributes['code']) || '' === $attributes['code']) {
                    throw new InvalidArgumentException(\sprintf('The "code" attribute of the "cleverage.rest.client" tag of the "%s" service must be a non-empty string.', $id));
                }
                $codes[] = $attributes['code'];
            }
            if ($container->getDefinition($id)->isAbstract()) {
                if ([] === $codes) {
                    // A parent definition, never instantiated: its children are registered with their own tags
                    continue;
                }
                throw new InvalidArgumentException(\sprintf('The "%s" REST client service is abstract, it cannot be registered with the code "%s": tag its child definitions instead.', $id, $codes[0]));
            }
            if ([] === $codes) {
                throw new InvalidArgumentException(\sprintf('The "%s" REST client service (%s) is tagged "cleverage.rest.client" without a "code" attribute: add the #[AsRestClient(code: \'...\')] attribute to its class or the "code" attribute to its tag ({ name: cleverage.rest.client, code: ... }), with the code returned by its getCode() method.', $id, $container->getDefinition($id)->getClass() ?? $id));
            }
            foreach (array_unique($codes) as $code) {
                if (isset($ids[$code])) {
                    throw new InvalidArgumentException(\sprintf('The REST client code "%s" is used by the "%s" and "%s" services.', $code, $ids[$code], $id));
                }
                $ids[$code] = $id;
                $services[$code] = new Reference($id);
            }
        }

        $definition->setArgument(0, ServiceLocatorTagPass::register($container, $services));
    }
}
