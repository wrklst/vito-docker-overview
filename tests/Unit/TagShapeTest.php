<?php

use App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates\ImageReference;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates\TagShape;

test('version tags are told from other tags', function (string $tag, ?array $shape): void {
    expect(TagShape::parse($tag))->toBe($shape);
})->with([
    ['v4.20.3', ['prefix' => 'v', 'numbers' => [4, 20, 3], 'suffix' => '']],
    ['2.7.1', ['prefix' => '', 'numbers' => [2, 7, 1], 'suffix' => '']],
    ['18', ['prefix' => '', 'numbers' => [18], 'suffix' => '']],
    ['8-alpine', ['prefix' => '', 'numbers' => [8], 'suffix' => '-alpine']],
    ['v6.2.0-arm', ['prefix' => 'v', 'numbers' => [6, 2, 0], 'suffix' => '-arm']],
    ['1.27-alpine3.22', ['prefix' => '', 'numbers' => [1, 27], 'suffix' => '-alpine3.22']],
    ['latest', null],
    ['stable', null],
    ['main', null],
    ['alpine', null],
    ['sha-3f2a1bc', null],
    ['2026-12-01', null],
    ['v', null],
    ['1.2.3.4.5', null],
    ['', null],
]);

test('newer tags have the same prefix, the same suffix and as many numbers', function (string $current, array $newer): void {
    $tags = [
        'latest', 'stable', 'main', 'sha-3f2a1bc',
        'v4.20.2', 'v4.20.3', 'v4.20.4', 'v4.21.0', 'v4.21.0-rc1', 'v4.21', 'v5', '4.21.0', 'v4.22.0-arm',
        '2.7.0', '2.7.1', '2.7.2', '2.10.0', '2.8', '3', '3.0.0-alpine',
        '17', '18', '19', '18.1', '19.0', '19-alpine', '20241105',
        '7-alpine', '8-alpine', '8.2-alpine', '9-alpine', '9', '9-bookworm',
        'v6.1.9-arm', 'v6.2.0-arm', 'v6.2.1-arm', 'v6.3.0-arm', 'v6.3.0', 'v6.3.0-amd64', 'v7.0.0-arm',
    ];

    expect(TagShape::newer($current, $tags))->toBe($newer);
})->with([
    'three numbers with a v' => ['v4.20.3', ['v6.3.0', 'v4.21.0', 'v4.20.4']],
    'three numbers' => ['2.7.1', ['4.21.0', '2.10.0', '2.7.2']],
    'a bare major: only higher majors, and no dates' => ['18', ['19']],
    'a major with a suffix' => ['8-alpine', ['19-alpine', '9-alpine']],
    'a version with a suffix' => ['v6.2.0-arm', ['v7.0.0-arm', 'v6.3.0-arm', 'v6.2.1-arm']],
    'nothing newer' => ['v7.0.0-arm', []],
    'not a version' => ['latest', []],
]);

test('the newest version is compared by number, not by letter', function (): void {
    expect(TagShape::newer('1.9.0', ['1.10.0', '1.9.1', '1.9.0', '1.8.9', '1.100.0'])[0])->toBe('1.100.0')
        ->and(TagShape::newer('v6.2.0-arm', ['v6.10.0-arm', 'v6.9.0-arm']))->toBe(['v6.10.0-arm', 'v6.9.0-arm'])
        ->and(TagShape::hint('8-alpine'))->toBe('-alpine')
        ->and(TagShape::hint('18'))->toBeNull();
});

test('an image name is read the way docker reads it', function (string $image, string $registry, string $repository, ?string $tag): void {
    expect(ImageReference::parse($image))
        ->registry->toBe($registry)
        ->repository->toBe($repository)
        ->tag->toBe($tag);
})->with([
    ['redis:8-alpine', 'docker.io', 'library/redis', '8-alpine'],
    ['postgres', 'docker.io', 'library/postgres', 'latest'],
    ['example/helpdesk:v6.2.0-arm', 'docker.io', 'example/helpdesk', 'v6.2.0-arm'],
    ['docker.io/library/redis:8', 'docker.io', 'library/redis', '8'],
    ['index.docker.io/example/app:1', 'docker.io', 'example/app', '1'],
    ['ghcr.io/example/calendar:v4.20.3', 'ghcr.io', 'example/calendar', 'v4.20.3'],
    ['registry.example.test:5000/team/app:2.7.1', 'registry.example.test:5000', 'team/app', '2.7.1'],
    ['localhost:5000/app', 'localhost:5000', 'app', 'latest'],
    ['redis@sha256:'.'3333333333333333333333333333333333333333333333333333333333333333', 'docker.io', 'library/redis', null],
]);

test('what is not an image name is not read as one', function (string $image): void {
    expect(ImageReference::parse($image))->toBeNull();
})->with([
    [''],
    ['sha256:'.'3333333333333333333333333333333333333333333333333333333333333333'],
    ['3333333333333333333333333333333333333333333333333333333333333333'],
    ['redis:8; reboot'],
    ['Redis'],
    ['redis:$(id)'],
]);

test('a digest docker recorded counts for the repository it was pulled from', function (): void {
    $digest = 'sha256:'.str_repeat('3', 64);
    $redis = ImageReference::parse('redis:8-alpine');

    expect($redis->digestIn("redis@{$digest}"))->toBe($digest)
        ->and($redis->digestIn("docker.io/library/redis@{$digest}"))->toBe($digest)
        ->and($redis->digestIn("example/redis@{$digest}"))->toBeNull()
        ->and($redis->digestIn("ghcr.io/library/redis@{$digest}"))->toBeNull()
        ->and($redis->name())->toBe('redis')
        ->and(ImageReference::parse('ghcr.io/example/calendar:v4.20.3')->name())->toBe('ghcr.io/example/calendar');
});

test('vito only asks registries that are public', function (string $host, bool $public): void {
    expect(ImageReference::isPublicHost($host))->toBe($public);
})->with([
    ['docker.io', true],
    ['ghcr.io', true],
    ['registry.gitlab.com', true],
    ['quay.io:443', true],
    ['localhost', false],
    ['localhost:5000', false],
    ['registry', false],
    ['127.0.0.1:5000', false],
    ['10.0.0.5', false],
    ['[::1]:5000', false],
    ['registry.internal', false],
    ['registry.local:5000', false],
    ['169.254.169.254', false],
]);
