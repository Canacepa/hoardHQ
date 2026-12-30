<?php

namespace App\Tests\Command;

use App\Command\CheckMailCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

final class CheckMailCommandTest extends TestCase
{
    public function testItReportsFailureWhenEmailsCouldNotBeSent(): void
    {
        $urls = [];
        $check = function (int $failed, string $url, int $answer = 200) use (&$urls): int {
            $queue = $this->createStub(MessageCountAwareInterface::class);
            $queue->method('getMessageCount')->willReturn($failed);
            $http = new MockHttpClient(function (string $method, string $url) use (&$urls, $answer) {
                $urls[] = $url;

                return new MockResponse('', ['http_code' => $answer]);
            });

            return (new CheckMailCommand($queue, $http, $url))(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()));
        };

        $this->assertSame(0, $check(0, 'https://ping.test/abc'));
        $this->assertSame(0, $check(2, 'https://ping.test/abc/'));
        $this->assertSame(0, $check(2, '')); // not set up: nothing is sent
        $this->assertSame(['https://ping.test/abc', 'https://ping.test/abc/fail'], $urls);
        $this->assertSame(1, $check(0, 'https://ping.test/abc', 500));
    }
}
