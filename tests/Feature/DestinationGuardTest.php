<?php

use App\Security\BlockedDestinationException;
use App\Security\DestinationGuard;
use App\Security\HostResolver;
use App\Security\SystemHostResolver;
use App\Security\UnresolvableDestinationException;
use Tests\Support\FakeHostResolver;

function guard(): DestinationGuard
{
    return app(DestinationGuard::class);
}

it('pins a public host to the addresses it was vetted against', function () {
    $this->hosts->answer('hooks.example.com', ['93.184.215.14', '2606:4700::1111']);

    expect(guard()->vet('https://hooks.example.com/in'))
        ->toBe(['curl' => [CURLOPT_RESOLVE => ['hooks.example.com:443:93.184.215.14,[2606:4700::1111]']]]);
});

it('pins to the scheme default or explicit port', function () {
    expect(guard()->vet('http://hooks.example.com/in')['curl'][CURLOPT_RESOLVE])
        ->toBe(['hooks.example.com:80:'.FakeHostResolver::PUBLIC_ADDRESS]);
    expect(guard()->vet('https://hooks.example.com:8443/in')['curl'][CURLOPT_RESOLVE])
        ->toBe(['hooks.example.com:8443:'.FakeHostResolver::PUBLIC_ADDRESS]);
});

it('blocks a host that resolves to a private address', function () {
    $this->hosts->answer('internal.example.com', ['10.0.0.5']);

    guard()->vet('https://internal.example.com/hook');
})->throws(BlockedDestinationException::class, 'resolves to 10.0.0.5');

it('blocks a host when any of its addresses is not public', function () {
    $this->hosts->answer('mixed.example.com', ['93.184.215.14', '169.254.169.254']);

    guard()->vet('https://mixed.example.com/hook');
})->throws(BlockedDestinationException::class, '169.254.169.254');

it('blocks private ip literals without resolving them', function (string $url) {
    expect(fn () => guard()->vet($url))->toThrow(BlockedDestinationException::class);
    expect($this->hosts->lookups)->toBe([]);
})->with([
    'http://127.0.0.1:8080/hook',
    'http://169.254.169.254/latest/meta-data/',
    'http://[::1]/hook',
    'http://[fd00::1]:9000/hook',
]);

it('lets a public ip literal through with nothing to pin', function () {
    expect(guard()->vet('https://93.184.215.14/hook'))->toBe([]);
});

it('fails closed when the host does not resolve', function () {
    $this->hosts->answer('nowhere.invalid', []);

    guard()->vet('https://nowhere.invalid/hook');
})->throws(UnresolvableDestinationException::class);

it('does nothing when private networks are allowed', function () {
    config(['hook_relay.allow_private_networks' => true]);
    $this->hosts->answer('internal.example.com', ['10.0.0.5']);

    expect(guard()->vet('http://127.0.0.1:8080/hook'))->toBe([]);
    expect(guard()->vet('https://internal.example.com/hook'))->toBe([]);
    expect($this->hosts->lookups)->toBe([]);
});

it('blocks localhost through the system resolver', function () {
    $this->app->instance(HostResolver::class, new SystemHostResolver);

    guard()->vet('http://localhost:8000/hook');
})->throws(BlockedDestinationException::class);

it('blocks a host that is not written in plain ascii without resolving it', function (string $url) {
    // The HTTP client turns an internationalised name into punycode and
    // percent-decodes the host before its own lookup, so it would connect by a
    // name other than the one vetted here and the pin would not apply.
    expect(fn () => guard()->vet($url))->toThrow(BlockedDestinationException::class, 'plain ASCII');
    expect($this->hosts->lookups)->toBe([]);
})->with([
    'internationalised name' => 'https://bücher.example/hook',
    'fullwidth letters' => 'https://ｅｘａｍｐｌｅ.com/hook',
    'percent-encoded name' => 'https://%6cocalhost/hook',
]);

it('vets punycode and underscore host names as usual', function () {
    expect(guard()->vet('https://xn--bcher-kva.example/hook')['curl'][CURLOPT_RESOLVE])
        ->toBe(['xn--bcher-kva.example:443:'.FakeHostResolver::PUBLIC_ADDRESS]);
    expect(guard()->vet('https://my_hooks.example.com/in')['curl'][CURLOPT_RESOLVE])
        ->toBe(['my_hooks.example.com:443:'.FakeHostResolver::PUBLIC_ADDRESS]);
});
