<?php

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Tells a monitoring service (healthchecks.io or one that works like it) whether every email could be sent. The mail worker
 * runs it each time it starts, hourly; the service raises the alarm on "/fail", and also when the reports stop.
 */
#[AsCommand(name: 'app:check-mail', description: 'Reports to MAIL_PING_URL whether every email could be sent.')]
final class CheckMailCommand
{
    public function __construct(
        #[Autowire(service: 'messenger.transport.failed')] private MessageCountAwareInterface $failed,
        private HttpClientInterface $http,
        #[Autowire(env: 'MAIL_PING_URL')] private string $pingUrl,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        // they stay counted until someone retries or removes them
        $count = $this->failed->getMessageCount();
        $summary = sprintf('%d email(s) could not be sent.', $count);
        $io->writeln($summary);

        if ($this->pingUrl !== '') {
            try {
                $status = $this->http->request('POST', rtrim($this->pingUrl, '/') . ($count ? '/fail' : ''), ['body' => $summary, 'timeout' => 10])->getStatusCode();
            } catch (ExceptionInterface) {
                $status = 0;
            }
            if ($status < 200 || $status >= 300) {
                $io->warning('The monitoring service could not be reached.');

                return Command::FAILURE;
            }
        }

        return Command::SUCCESS;
    }
}
