<?php

declare(strict_types=1);

namespace App\Contracts\Network;

interface HostResolverInterface
{
    /**
     * Every IPv4/IPv6 address the host resolves to. An IP literal resolves to itself.
     *
     * @return list<string> Empty when the host cannot be resolved.
     */
    public function resolve(string $host): array;
}
