<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => Redis::connection()->flushdb())
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
*/

/**
 * A recorded response body from resources/fixtures, e.g. responseFixture('upstream/incident-creator.legacy').
 *
 * @return array<string, mixed>
 */
function responseFixture(string $path): array
{
    return json_decode(file_get_contents(resource_path("fixtures/{$path}.json")), true, flags: JSON_THROW_ON_ERROR);
}
