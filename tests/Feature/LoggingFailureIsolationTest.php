<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Monolog\LogRecord;
use Ranetrace\Laravel\Services\RanetraceBatchBuffer;

/**
 * The Monolog handler sits in the host application's Log::*() call path, so the
 * package's Core Rule is that it must NEVER throw back into the caller. These
 * tests deliberately do NOT fake the bus: the capture runs inline (queue
 * disabled → dispatchSync), so a failure mid-capture surfaces through the
 * handler's own try/catch, exactly the path being guarded.
 */
beforeEach(function (): void {
    config([
        'ranetrace.enabled' => true,
        'ranetrace.logging.enabled' => true,
        'ranetrace.logging.queue' => false,
        'logging.channels.ranetrace' => [
            'driver' => 'ranetrace',
            'level' => 'debug',
        ],
    ]);
});

test('the handler never throws into the host when capture fails', function (): void {
    // Simulate the cache backend dying mid-capture: the buffer write the job
    // performs blows up. dispatchSync propagates that exception straight back
    // into the handler, so this exercises the real try/catch.
    $this->mock(RanetraceBatchBuffer::class, function ($mock): void {
        $mock->shouldReceive('addItem')
            ->once()
            ->andThrow(new RuntimeException('cache backend exploded'));
    });

    // The host's Log::error() call must return normally. If the handler's
    // try/catch were removed, this exception would escape and fail the test.
    expectNoThrow(fn () => Log::channel('ranetrace')->error('trigger a capture failure'));
});

test('an object in the context that cannot be serialized does not throw into the host', function (bool $isEnabled): void {
    config(['ranetrace.logging.enabled' => $isEnabled]);
    $context = ['order' => new class implements JsonSerializable
    {
        public function jsonSerialize(): never
        {
            throw new RuntimeException('host object broke');
        }
    }];

    expectNoThrow(fn () => Log::channel('ranetrace')->error('order failed', $context));

    expect(app(RanetraceBatchBuffer::class)->count('logs'))->toBe($isEnabled ? 1 : 0);
})->with(['logging on' => true, 'logging off' => false]);

test('a processor on the handler that throws costs the record, not the host\'s log call', function (): void {
    $logger = Log::channel('ranetrace');
    $logger->getLogger()->getHandlers()[0]->pushProcessor(fn (LogRecord $record): never => throw new RuntimeException('processor broke'));

    expectNoThrow(fn () => $logger->error('trigger a processor failure'));

    expect(app(RanetraceBatchBuffer::class)->count('logs'))->toBe(0);
});
