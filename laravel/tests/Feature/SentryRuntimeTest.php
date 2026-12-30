<?php

use Illuminate\Support\Facades\Log;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\Scope;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

test('the fixture reporter submits a minimal error event through the Sentry SDK', function () {
    config(['sentry.dsn' => 'http://fixture@127.0.0.1/1']);
    Log::spy();
    $transport = new class implements TransportInterface
    {
        public array $events = [];

        public function send(Event $event): Result
        {
            $this->events[] = $event;

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    };
    $client = ClientBuilder::create([
        'dsn' => config('sentry.dsn'),
        'before_send' => config('sentry.before_send'),
        'default_integrations' => false,
    ])->setTransport($transport)->getClient();
    $previous = SentrySdk::setCurrentHub(new Hub($client));
    SentrySdk::getCurrentHub()->configureScope(function (Scope $scope): void {
        $scope->setUser(['email' => 'fixture@example.test']);
        $scope->setExtra('fixture', 'private fixture metadata');
        $scope->setTag('fixture', 'private fixture tag');
    });

    try {
        $this->artisan('foundation:sentry-smoke')->assertSuccessful();
    } finally {
        SentrySdk::setCurrentHub($previous);
    }

    expect($transport->events)->toHaveCount(1);
    $event = $transport->events[0];
    expect($event->getMessage())->toBe('Atelier BOQ fixture runtime error');
    expect($event->getEnvironment())->toBe('development-fixtures');
    expect($event->getTags())->toBe(['runtime.exception_type' => 'RuntimeException']);
    expect($event->getUser())->toBeNull();
    expect($event->getServerName())->toBeNull();
    expect($event->getRequest())->toBeEmpty();
    expect($event->getExtra())->toBeEmpty();
    expect($event->getContexts())->toBeEmpty();
    expect($event->getBreadcrumbs())->toBeEmpty();
    expect($event->getExceptions())->toBeEmpty();
});

test('the Sentry smoke command is disabled outside the testing environment', function () {
    $this->app->instance('env', 'production');
    config(['sentry.dsn' => 'http://fixture@127.0.0.1/1']);

    $this->artisan('foundation:sentry-smoke')
        ->expectsOutput('An isolated testing environment with a development Sentry DSN is required.')
        ->assertFailed();
});
