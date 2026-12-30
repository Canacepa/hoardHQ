<?php

namespace App\Tests;

use App\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class HttpsTest extends TestCase
{
    public function testProductionSendsPlainHttpToHttps(): void
    {
        // the rule exists only in prod, which the usual test client cannot run
        $kernel = new Kernel('prod', true);
        try {
            $response = $kernel->handle(Request::create('http://example.com/login'), catch: false);

            self::assertSame(301, $response->getStatusCode());
            self::assertSame('https://example.com/login', $response->headers->get('Location'));
        } finally {
            $kernel->shutdown();
            restore_exception_handler();
        }
    }
}
