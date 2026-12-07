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

namespace CleverAge\RestProcessBundle\Tests\DependencyInjection;

use CleverAge\RestProcessBundle\Attribute\AsRestClient;
use CleverAge\RestProcessBundle\DependencyInjection\CleverAgeRestProcessExtension;
use CleverAge\RestProcessBundle\DependencyInjection\Configuration;
use CleverAge\RestProcessBundle\Registry\ClientRegistry;
use CleverAge\RestProcessBundle\Task\RequestTask;
use CleverAge\RestProcessBundle\Tests\Fixtures\AttributedClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\AttributeAutoconfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveChildDefinitionsPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(CleverAgeRestProcessExtension::class)]
#[CoversClass(Configuration::class)]
#[CoversClass(AsRestClient::class)]
class CleverAgeRestProcessExtensionTest extends TestCase
{
    public function testEveryServiceDefinitionFileIsLoaded(): void
    {
        $container = new ContainerBuilder();
        (new CleverAgeRestProcessExtension())->load([], $container);

        $files = glob(\dirname(__DIR__, 2).'/config/services/*.yaml');
        self::assertIsArray($files);
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $config = Yaml::parseFile($file, Yaml::PARSE_CUSTOM_TAGS);
            self::assertIsArray($config);
            if (!isset($config['services'])) {
                continue;
            }
            self::assertIsArray($config['services']);
            foreach (array_keys($config['services']) as $id) {
                if ('_defaults' === $id) {
                    continue;
                }
                if (str_ends_with((string) $id, '\\')) {
                    // Resource: at least one service registered under the namespace prefix
                    $registered = array_filter(
                        array_keys($container->getDefinitions()),
                        static fn (string $definitionId): bool => str_starts_with($definitionId, (string) $id)
                    );
                    self::assertNotEmpty($registered, \sprintf('No service registered for the "%s" resource of %s', $id, basename($file)));
                    continue;
                }
                self::assertTrue($container->has((string) $id), \sprintf('Service "%s" of %s is not registered', $id, basename($file)));
            }
        }
    }

    public function testServices(): void
    {
        $container = new ContainerBuilder();
        (new CleverAgeRestProcessExtension())->load([], $container);

        self::assertSame(ClientRegistry::class, $container->getDefinition('cleverage_rest_process.registry.client')->getClass());
        // Autowirable by its class name
        self::assertSame('cleverage_rest_process.registry.client', (string) $container->getAlias(ClientRegistry::class));

        // The class name is the service id
        $definition = $container->getDefinition(RequestTask::class);
        // Tasks are stateful: each process execution must get its own instance
        self::assertFalse($definition->isShared());
        self::assertEquals([new Reference('logger'), new Reference('cleverage_rest_process.registry.client')], $definition->getArguments());
        self::assertSame([['channel' => 'cleverage_process_task']], $definition->getTag('monolog.logger'));
        // Referenced by its code in the process configurations (task: <code>)
        self::assertSame([['code' => 'rest_request']], $definition->getTag('cleverage.task'));
        // Private: fetched through the task registry only
        self::assertFalse($definition->isPublic());
        self::assertFalse($definition->hasTag('container.private'));

        // The former id of the task, removed in 4.0
        self::assertSame([], array_filter(
            array_keys($container->getAliases()),
            static fn (string $id): bool => str_starts_with($id, 'cleverage_rest_process.')
        ));
    }

    public function testAsRestClientAttributeRegistersTheCode(): void
    {
        $container = new ContainerBuilder();
        (new CleverAgeRestProcessExtension())->load([], $container);
        $container->setDefinition('app.attributed', (new Definition(AttributedClient::class))->setAutoconfigured(true));

        (new AttributeAutoconfigurationPass())->process($container);
        (new ResolveInstanceofConditionalsPass())->process($container);
        (new ResolveChildDefinitionsPass())->process($container);

        self::assertSame([['code' => 'app_attributed']], $container->getDefinition('app.attributed')->getTag('cleverage.rest.client'));
    }

    public function testConfigurationKeysAreRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unrecognized option "foo" under "cleverage_rest_process"');

        (new CleverAgeRestProcessExtension())->load([[], ['foo' => true]], new ContainerBuilder());
    }

    public function testEmptyConfigurationIsAccepted(): void
    {
        $container = new ContainerBuilder();
        (new CleverAgeRestProcessExtension())->load([[], []], $container);

        self::assertTrue($container->hasDefinition(RequestTask::class));
    }

    public function testConfigurationHasNoOption(): void
    {
        $extension = new CleverAgeRestProcessExtension();
        self::assertSame('cleverage_rest_process', $extension->getAlias());
        $configuration = $extension->getConfiguration([], new ContainerBuilder());

        self::assertInstanceOf(Configuration::class, $configuration);
        self::assertSame('cleverage_rest_process', $configuration->getConfigTreeBuilder()->buildTree()->getName());
    }
}
