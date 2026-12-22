<?php

declare(strict_types=1);

namespace MautomicCrmTests\Helper;

use Codeception\Module;

class ConsoleHelper extends Module
{
    /**
     * Run a Mautic console command, as cron does on a real site. Codeception runs in Mautic's web container.
     *
     * @param string[] $arguments
     */
    public function runMauticCommand(string $command, array $arguments = []): string
    {
        $console = realpath(__DIR__.'/../../../../../../bin/console');
        $this->assertNotFalse($console, 'bin/console not found: the plugin must sit in <mautic>/plugins.');

        $parts = array_map('escapeshellarg', ['php', (string) $console, $command, '--no-interaction', ...$arguments]);
        exec(implode(' ', $parts).' 2>&1', $output, $exitCode);
        $text = implode("\n", $output);

        $this->debugSection($command, $text);
        $this->assertSame(0, $exitCode, "{$command} failed:\n{$text}");

        return $text;
    }
}
