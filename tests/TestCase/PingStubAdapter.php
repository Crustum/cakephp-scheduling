<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase;

use Cake\Http\Client\AdapterInterface;
use Cake\Http\Client\Response;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * HTTP adapter stub that records ping requests instead of sending them.
 */
class PingStubAdapter implements AdapterInterface
{
    /**
     * Last request received by the adapter.
     *
     * @var \Psr\Http\Message\RequestInterface|null
     */
    public ?RequestInterface $request = null;

    /**
     * Options of the last request received by the adapter.
     *
     * @var array<string, mixed>
     */
    public array $options = [];

    /**
     * Create a new ping stub adapter.
     *
     * @param int $status Response status code to return
     * @param bool $fail Whether sending should throw instead of responding
     */
    public function __construct(
        private int $status = 200,
        private bool $fail = false,
    ) {
    }

    /**
     * Record the request and return a canned response.
     *
     * @param \Psr\Http\Message\RequestInterface $request The request to send
     * @param array<string, mixed> $options Array of options for the stream
     * @return array<int, \Cake\Http\Client\Response>
     * @throws \RuntimeException When failures are enabled
     */
    public function send(RequestInterface $request, array $options): array
    {
        $this->request = $request;
        $this->options = $options;

        if ($this->fail) {
            throw new RuntimeException('Transfer failed.');
        }

        return [new Response(['HTTP/1.1 ' . $this->status . ' Stub'])];
    }
}
