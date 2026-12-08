<?php

use App\Security\DestinationGuard;

it('accepts globally routable addresses', function (string $address) {
    expect(DestinationGuard::isPublicAddress($address))->toBeTrue();
})->with([
    '8.8.8.8',
    '93.184.215.14',
    '2606:4700::1111',
    '64:ff9b::808:808',      // NAT64 of 8.8.8.8
    '2002:808:808::1',       // 6to4 of 8.8.8.8
]);

it('rejects private, loopback, link-local and other non-public addresses', function (string $address) {
    expect(DestinationGuard::isPublicAddress($address))->toBeFalse();
})->with([
    'loopback' => '127.0.0.1',
    'loopback range' => '127.8.9.10',
    'unspecified' => '0.0.0.0',
    'rfc1918 10/8' => '10.1.2.3',
    'rfc1918 172.16/12' => '172.31.255.255',
    'rfc1918 192.168/16' => '192.168.1.1',
    'cloud metadata' => '169.254.169.254',
    'carrier-grade nat' => '100.64.0.1',
    'benchmarking' => '198.18.0.1',
    'documentation' => '192.0.2.1',
    'multicast' => '224.0.0.1',
    'broadcast' => '255.255.255.255',
    'ipv6 loopback' => '::1',
    'ipv6 unspecified' => '::',
    'ipv6 link-local' => 'fe80::1',
    'ipv6 unique local' => 'fd00::1',
    'ipv6 multicast' => 'ff02::1',
    'ipv4-mapped loopback' => '::ffff:127.0.0.1',
    'nat64 of loopback' => '64:ff9b::7f00:1',
    '6to4 of private' => '2002:a00:1::1',
    'ipv4-compatible loopback, hex form' => '::7f00:1',
    'ipv4-compatible private, hex form' => '::a00:1',
    'ipv4-compatible public' => '::8.8.8.8',
    'ipv4-translated loopback' => '::ffff:0:7f00:1',
    'ipv6 site-local' => 'fec0::1',
    'not an address' => 'example.com',
]);
