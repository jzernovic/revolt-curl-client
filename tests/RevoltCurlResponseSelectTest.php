<?php

declare(strict_types=1);

namespace Efabrica\RevoltCurlClient\Tests;

use Efabrica\RevoltCurlClient\RevoltCurlClientState;
use Efabrica\RevoltCurlClient\RevoltCurlResponse;
use PHPUnit\Framework\TestCase;
use function Amp\async;
use function Amp\delay;

/**
 * Covers the waiting contract of RevoltCurlResponse::select: it must never wait past the
 * budget it was given, and it must never return early without having waited.
 *
 * Every wall-clock bound below is quoted with what the two versions actually measured on the
 * machine the change was developed on, so a later reader can tell a real regression from drift.
 */
final class RevoltCurlResponseSelectTest extends TestCase
{
    private RevoltCurlClientState $multi;

    /** @var list<\CurlHandle> */
    private array $easyHandles = [];

    protected function setUp(): void
    {
        $this->multi = new RevoltCurlClientState(6, 0);
        // The first suspension of a process boots the event loop driver; keep that out of the timings
        delay(0.0);
    }

    protected function tearDown(): void
    {
        foreach ($this->easyHandles as $easy) {
            curl_multi_remove_handle($this->multi->handle, $easy);
            curl_close($easy);
        }
        $this->easyHandles = [];
    }

    /** Measured: 0.00 ms after the change, 2.2 to 3.1 ms before it, against a 2 ms bound. */
    public function testZeroBudgetDoesNotWait(): void
    {
        [$selected, $elapsed] = $this->select(0.0);

        self::assertSame(0, $selected);
        self::assertLessThan(
            RevoltCurlResponse::DELAY,
            $elapsed,
            'A caller that asked for no waiting must not be given a tick of it'
        );
    }

    /** Measured: 50 ms after the change, 60 to 66 ms before it, against a 75 ms bound. */
    public function testDoesNotWaitPastItsBudget(): void
    {
        [$selected, $elapsed] = $this->select(0.05);

        self::assertSame(0, $selected);
        self::assertLessThan(0.05 * 1.5, $elapsed, 'The loop must spend its budget, not a multiple of it');
    }

    /** Measured: 50 ms after the change, 113 ms before it, against an 80 ms bound between the two. */
    public function testDoesNotWaitPastItsBudgetWhileASiblingFiberHogsTheLoop(): void
    {
        $hog = async(static function (): void {
            for ($i = 0; $i < 12; $i++) {
                usleep(5000);
                delay(0.0);
            }
        });

        [, $elapsed] = $this->select(0.05);
        $hog->await();

        self::assertLessThan(
            0.05 * 1.6,
            $elapsed,
            'Charging the budget by the nominal tick lets a busy sibling stretch the wait without bound'
        );
    }

    /** Measured: 20 ms on both versions, against a 10 ms floor; a busy loop would return in under 1 ms. */
    public function testIdleHandleSleepsInsteadOfSpinning(): void
    {
        [, $elapsed] = $this->select(0.02);

        self::assertGreaterThan(
            0.01,
            $elapsed,
            'curl does not always block for the tick it was given, so the remainder must still be slept'
        );
    }

    public function testReturnsAsSoonAsAHandleHasActivity(): void
    {
        $this->addHandleTo($this->closedPortUrl());

        [$selected, $elapsed] = $this->select(1.0);

        self::assertNotSame(0, $selected);
        self::assertLessThan(0.05, $elapsed, 'Activity must end the wait, not the budget running out');
    }

    public function testAPendingPauseCapsTheBudget(): void
    {
        $this->multi->pauseExpiries[123] = hrtime(true) / 1E9 + 0.01;

        [$selected, $elapsed] = $this->select(1.0);

        self::assertSame(0, $selected);
        self::assertLessThan(0.5, $elapsed, 'A pause expiring in 10 ms must cap a one second budget');
    }

    public function testASiblingFiberMayRegisterAPauseWhileSelectIsWaiting(): void
    {
        $multi = $this->multi;
        $registered = false;
        $sibling = async(static function () use ($multi, &$registered): void {
            delay(0.005);
            $multi->pauseExpiries[456] = hrtime(true) / 1E9 + 10.0;
            $registered = true;
        });

        $raised = [];
        set_error_handler(static function (int $errno, string $message) use (&$raised): bool {
            $raised[] = $message;

            return true;
        });

        try {
            $this->select(0.02);
        } finally {
            restore_error_handler();
        }

        $sibling->await();

        self::assertTrue($registered, 'the sibling must have registered its pause while select was still waiting');
        self::assertSame([], $raised, 'reading $now before it was assigned raises "Undefined variable $now"');
    }

    private function closedPortUrl(): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($probe, 'could not bind a local port to borrow');
        $name = stream_socket_get_name($probe, false);
        fclose($probe);

        return 'http://' . $name . '/';
    }

    private function addHandleTo(string $url): void
    {
        $easy = curl_init($url);
        curl_setopt($easy, \CURLOPT_CONNECTTIMEOUT_MS, 500);
        curl_multi_add_handle($this->multi->handle, $easy);
        $this->easyHandles[] = $easy;

        $active = 0;
        curl_multi_exec($this->multi->handle, $active);
    }

    /**
     * @return array{int, float} what select() returned, and how many seconds it took
     */
    private function select(float $timeout): array
    {
        $method = new \ReflectionMethod(RevoltCurlResponse::class, 'select');

        $startedAt = hrtime(true);
        $selected = $method->invoke(null, $this->multi, $timeout);

        return [$selected, (hrtime(true) - $startedAt) / 1E9];
    }
}
