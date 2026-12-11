<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\System\WriteGate;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use RuntimeException;

final class WriteGateFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        try {
            if (WriteGate::enter()) {
                return null;
            }
        } catch (RuntimeException) {
            log_message('error', 'CRM write gate unavailable.');
        }
        return service('response')->setStatusCode(503)->setHeader('Retry-After', '60')
            ->setHeader('Cache-Control', 'no-store')->setContentType('text/plain', 'UTF-8')
            ->setBody('CRM временно недоступна. При резервном копировании дождитесь завершения и повторите действие.');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Keep the guard until PHP terminates the request and its shutdown handlers.
    }
}
