<?php

/**
 * This file is part of milpa/form-sessions.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/form-sessions
 */

declare(strict_types=1);

namespace Milpa\FormSessions\Tests;

use Milpa\FormSessions\FormSessionHandler;
use Milpa\FormSessions\SqliteFormSessionStore;
use Milpa\WebSecurity\CsrfMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;

/** Coordinate two independent PHP interpreters using the same local SQLite file. */
final class RaceTest extends StorageCase
{
    /** Prepare the same open revision on both sides of a pipe barrier. */
    public static function worker(string $path): void
    {
        $body = json_decode((string) fgets(STDIN), true, 8, JSON_THROW_ON_ERROR);
        $store = new SqliteFormSessionStore($path, new ManualClock());
        $draft = $store->read('join', 'owner-a', $body['_draft']);
        $factory = new Psr17Factory();
        $callback = static function (array $answers, string $id) use ($path, $factory): ResponseInterface {
            $record = json_encode([$id, $answers['who']['name']], JSON_THROW_ON_ERROR);
            file_put_contents($path . '.effects', $record . "\n", FILE_APPEND | LOCK_EX);
            return $factory->createResponse(201);
        };
        $handler = new FormSessionHandler(self::flow(), $store, $factory, $callback);
        $post = (new ServerRequest('POST', '/join'))->withParsedBody($body)
            ->withAttribute('milpa.session_id', 'owner-a')
            ->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, $body['_csrf']);
        fwrite(STDOUT, $draft->token . "\n");
        if (fgets(STDIN) !== "go\n") {
            throw new \RuntimeException('Barrier was not released.');
        }
        fwrite(STDOUT, $handler->handle($post)->getStatusCode() . "\n");
    }

    /**
     * Start a clean interpreter without using a shell or passing controls on the command line.
     *
     * @return array{resource,resource,resource}
     */
    private function spawn(): array
    {
        $program = 'require "vendor/autoload.php"; ' . self::class . '::worker($argv[1]);';
        $process = proc_open(
            [PHP_BINARY, '-r', $program, $this->path],
            [['pipe', 'r'], ['pipe', 'w'], ['file', $this->path . '.log', 'a']],
            $pipes,
            dirname(__DIR__),
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not launch the claim worker.');
        }
        stream_set_timeout($pipes[1], 15);
        return [$process, $pipes[0], $pipes[1]];
    }

    /** Check actual callback records separately from the two status codes. */
    public function testOneEffectUnderConcurrentFinalPosts(): void
    {
        $this->store = $this->adapter(true);
        $this->handler = $this->endpoint();
        $review = $this->ready();
        $workers = [];
        $exits = [];
        $codes = [];
        try {
            for ($i = 0; $i < 2; $i++) {
                $workers[] = $this->spawn();
                fwrite($workers[$i][1], json_encode($review, JSON_THROW_ON_ERROR) . "\n");
            }
            foreach ($workers as [, , $out]) {
                self::assertSame($review['_token'] . "\n", fgets($out));
            }
            foreach ($workers as [, $in]) {
                fwrite($in, "go\n");
            }
            foreach ($workers as [, , $out]) {
                $codes[] = fgets($out);
            }
        } finally {
            foreach ($workers as [$process, $in, $out]) {
                fclose($in);
                fclose($out);
                $exits[] = proc_close($process);
            }
        }
        self::assertSame('', file_get_contents($this->path . '.log'));
        self::assertSame([0, 0], $exits);
        sort($codes);
        self::assertSame(["201\n", "409\n"], $codes);
        self::assertSame(json_encode([$review['_draft'], 'Ada'], JSON_THROW_ON_ERROR) . "\n", file_get_contents($this->path . '.effects'));
    }
}
