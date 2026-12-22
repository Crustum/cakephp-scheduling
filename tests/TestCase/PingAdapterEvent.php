<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase;

use Cake\Http\Client;
use Crustum\Scheduling\CacheEventMutex;
use Crustum\Scheduling\Event;

/**
 * Event double that sends pings through a stub HTTP adapter.
 */
class PingAdapterEvent extends Event
{
    /**
     * Create a new ping adapter event.
     *
     * @param \Crustum\Scheduling\Test\TestCase\PingStubAdapter $adapter Stub HTTP adapter
     */
    public function __construct(
        private PingStubAdapter $adapter,
    ) {
        parent::__construct(new CacheEventMutex(), 'ping-adapter');
    }

    /**
     * Get the HTTP client that sends pings through the stub adapter.
     *
     * @return \Cake\Http\Client The HTTP client
     */
    protected function pingHttpClient(): Client
    {
        return new Client(['adapter' => $this->adapter]);
    }
}
