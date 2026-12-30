<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

test('F02 health command checks configured services', function () {
    $this->artisan('foundation:health')->expectsOutputToContain('verified')->assertSuccessful();
});

test('F02 pruning preserves live lock ownership and pending jobs', function () {
    $lock = Cache::lock('atelier:testing:platform:prune-check', 60);
    expect($lock->get())->toBeTrue();
    $before = DB::table('jobs')->count();
    $this->artisan('foundation:prune')->assertSuccessful();
    expect($lock->isOwnedByCurrentProcess())->toBeTrue()->and(DB::table('jobs')->count())->toBe($before);
    $lock->release();
});
