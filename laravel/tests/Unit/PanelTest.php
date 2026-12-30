<?php

use App\Domain\Identity\Panel;

test('F03 panel identifiers map to independent guards and cookie names', function () {
    expect(Panel::Platform->guard())->toBe('platform')->and(Panel::Workspace->guard())->toBe('web');
    expect(Panel::Platform->cookie())->not->toBe(Panel::Workspace->cookie());
    expect(Panel::Platform->broker())->not->toBe(Panel::Workspace->broker());
});
