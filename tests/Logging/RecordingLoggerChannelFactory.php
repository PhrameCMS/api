<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Logging;

use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;

final class RecordingLoggerChannelFactory implements LoggerChannelFactoryInterface
{
    /** @var array<string, list<array{level: string, message: string, context: array<string, mixed>}>> */
    private array $records = [];

    /** @var array<string, LoggerInterface> */
    private array $channels = [];

    public function channel(string $channel): LoggerInterface
    {
        if (!isset($this->channels[$channel])) {
            $recorder = $this;
            $this->channels[$channel] = new class ($channel, $recorder) extends AbstractLogger {
                public function __construct(
                    private readonly string $channel,
                    private readonly RecordingLoggerChannelFactory $recorder,
                ) {}

                /**
                 * @param array<mixed> $context
                 */
                public function log($level, string|Stringable $message, array $context = []): void
                {
                    /** @var array<string, mixed> $normalizedContext */
                    $normalizedContext = [];
                    foreach ($context as $key => $value) {
                        $normalizedContext[(string) $key] = $value;
                    }

                    $this->recorder->record(
                        channel: $this->channel,
                        level: is_scalar($level) ? (string) $level : get_debug_type($level),
                        message: (string) $message,
                        context: $normalizedContext,
                    );
                }
            };
        }

        return $this->channels[$channel];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function record(string $channel, string $level, string $message, array $context): void
    {
        $this->records[$channel][] = [
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
    }

    /**
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    public function recordsFor(string $channel): array
    {
        return $this->records[$channel] ?? [];
    }
}
