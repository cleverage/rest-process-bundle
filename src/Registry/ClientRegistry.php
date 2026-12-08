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

namespace CleverAge\RestProcessBundle\Registry;

use CleverAge\RestProcessBundle\Client\ClientInterface;
use CleverAge\RestProcessBundle\Exception\MissingClientException;
use CleverAge\RestProcessBundle\Exception\UnexpectedValueException;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Holds the REST clients, indexed by code.
 *
 * The client services are fetched lazily from a service locator indexed by code (`code` attribute of the
 * `cleverage.rest.client` tag, or `#[AsRestClient]`, see RegisterClientsPass): a client is only instantiated when it
 * is used.
 */
final class ClientRegistry
{
    /**
     * Clients already fetched from the locator.
     *
     * @var array<string, ClientInterface>
     */
    private array $clients = [];

    /**
     * @param ServiceProviderInterface<mixed> $locator Client services, checked when fetched
     */
    public function __construct(
        private readonly ServiceProviderInterface $locator,
    ) {
    }

    /**
     * Instantiates every client of the locator.
     *
     * @return array<string, ClientInterface>
     */
    public function getClients(): array
    {
        foreach (array_keys($this->locator->getProvidedServices()) as $code) {
            $this->getClient((string) $code);
        }

        return $this->clients;
    }

    /**
     * @throws MissingClientException
     */
    public function getClient(string $code): ClientInterface
    {
        if (isset($this->clients[$code])) {
            return $this->clients[$code];
        }
        if (!$this->locator->has($code)) {
            throw MissingClientException::create($code);
        }

        $client = $this->locator->get($code);
        if (!$client instanceof ClientInterface) {
            throw new UnexpectedValueException(\sprintf('The service of the REST client "%s" must implement "%s".', $code, ClientInterface::class));
        }
        if ($code !== $client->getCode()) {
            throw new UnexpectedValueException(\sprintf('The REST client "%s" is registered with the code "%s" but its getCode() method returns "%s": both must be the same.', $client::class, $code, $client->getCode()));
        }

        return $this->clients[$code] = $client;
    }

    public function hasClient(string $code): bool
    {
        return isset($this->clients[$code]) || $this->locator->has($code);
    }
}
