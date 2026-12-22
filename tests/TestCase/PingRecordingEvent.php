<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase;

use Crustum\Scheduling\CacheEventMutex;
use Crustum\Scheduling\Event;
use RuntimeException;

/**
 * Event double that records ping attempts instead of sending HTTP requests.
 */
class PingRecordingEvent extends Event
{
    /**
     * URLs pinged so far.
     *
     * @var array<int, string>
     */
    public array $pinged = [];

    /**
     * Whether pings should throw after recording the attempt.
     *
     * @var bool
     */
    public bool $failPings = false;

    /**
     * Create a new ping recording event.
     */
    public function __construct()
    {
        parent::__construct(new CacheEventMutex(), 'ping-recording');
    }

    /**
     * Record a ping attempt instead of sending an HTTP request.
     *
     * @param string $url The URL to ping
     * @return void
     * @throws \RuntimeException When ping failures are enabled
     */
    protected function pingUrl(string $url): void
    {
        $this->pinged[] = $url;

        if ($this->failPings) {
            throw new RuntimeException('Ping failed.');
        }
    }
}
