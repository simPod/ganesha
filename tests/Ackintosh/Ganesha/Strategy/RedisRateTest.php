<?php

namespace Ackintosh\Ganesha\Strategy;

use Ackintosh\Ganesha\RequestPermit;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\ClientException;
use Predis\ClientInterface;
use Predis\Response\Error;

final class RedisRateTest extends TestCase
{
    private Client $redis;
    private string $service;

    protected function setUp(): void
    {
        $this->redis = new Client('tcp://' . (getenv('GANESHA_EXAMPLE_REDIS') ?: 'localhost'));
        $this->service = 'test-redis-rate-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        $prefix = $this->keyPrefix();
        $this->redis->del([$prefix . ':state', $prefix . ':completed', $prefix . ':failures', $prefix . ':probe']);
    }

    public function testTripsOnTheSuccessThatMeetsBothThresholdsAndIgnoresOldResults(): void
    {
        $breaker = new RedisRate($this->redis, 50, 4, 60, 1, 60);
        $oldRead = $this->acquire($breaker);
        $this->acquire($breaker)->fail();
        $this->acquire($breaker)->fail();
        $this->acquire($breaker)->succeed();
        $this->acquire($breaker)->succeed();
        self::assertNull($breaker->tryAcquire($this->service));

        usleep(1_100_000);

        $this->acquire($breaker)->succeed();
        $oldRead->fail();
        $this->acquire($breaker)->fail();
        $this->acquire($breaker)->succeed();
        $this->acquire($breaker)->succeed();
        $this->acquire($breaker)->succeed();
        // The new window contains only one failure out of four completions.
        self::assertInstanceOf(RequestPermit::class, $breaker->tryAcquire($this->service));
    }

    public function testOnlyTheCurrentProbeCanRecoverTheCircuit(): void
    {
        $breaker = new RedisRate($this->redis, 100, 1, 1, 1, 1);
        $anotherWorker = new RedisRate(
            new Client('tcp://' . (getenv('GANESHA_EXAMPLE_REDIS') ?: 'localhost')),
            100,
            1,
            1,
            1,
            1
        );
        $this->acquire($breaker)->fail();
        self::assertNull($anotherWorker->tryAcquire($this->service));
        self::assertNull($anotherWorker->tryAcquireRecovery($this->service));

        usleep(1_100_000);

        $expiredProbe = $this->acquire($breaker);
        self::assertNull($anotherWorker->tryAcquireRecovery($this->service));
        self::assertNull($anotherWorker->tryAcquire($this->service));

        usleep(1_100_000);

        $replacement = $anotherWorker->tryAcquireRecovery($this->service);
        self::assertInstanceOf(RequestPermit::class, $replacement);
        $expiredProbe->succeed();
        self::assertNull($breaker->tryAcquire($this->service));

        $replacement->fail();
        self::assertNull($breaker->tryAcquire($this->service));

        usleep(1_100_000);

        $probe = $breaker->tryAcquireRecovery($this->service);
        self::assertInstanceOf(RequestPermit::class, $probe);
        $probe->succeed();
        $this->acquire($anotherWorker)->fail();
        // A failure here opens immediately only if the previous success was a probe.
        self::assertNull($breaker->tryAcquire($this->service));
    }

    public function testRecoveryAcquisitionSkipsHealthyServicesWithoutInitializingState(): void
    {
        $breaker = new RedisRate($this->redis, 100, 1, 60, 60, 60);

        self::assertNull($breaker->tryAcquireRecovery($this->service));
        self::assertSame(0, $this->redis->exists($this->keyPrefix() . ':state'));

        $this->acquire($breaker)->succeed();

        self::assertNull($breaker->tryAcquireRecovery($this->service));
    }

    public function testRedisFailureSkipsRecoveryButAllowsARealRequest(): void
    {
        $redis = $this->createStub(ClientInterface::class);
        $redis->method('createCommand')->willReturnCallback($this->redis->createCommand(...));
        $redis->method('executeCommand')->willThrowException(new ClientException());
        $breaker = new RedisRate($redis, 100, 1, 60, 60, 60);

        self::assertNull($breaker->tryAcquireRecovery($this->service));
        $this->acquire($breaker)->succeed();
    }

    public function testARedisErrorReplySkipsRecoveryButAllowsARealRequest(): void
    {
        // A client that does not throw server errors returns them as replies.
        $redis = $this->createStub(ClientInterface::class);
        $redis->method('createCommand')->willReturnCallback($this->redis->createCommand(...));
        $redis->method('executeCommand')->willReturn(new Error('ERR Error running script'));
        $breaker = new RedisRate($redis, 100, 1, 60, 60, 60);

        self::assertNull($breaker->tryAcquireRecovery($this->service));
        $this->acquire($breaker)->succeed();
    }

    public function testAFailedProbeRestartsTheCooldown(): void
    {
        $breaker = new RedisRate($this->redis, 100, 1, 60, 2, 1);
        $this->acquire($breaker)->fail();

        usleep(2_100_000);

        $probe = $breaker->tryAcquireRecovery($this->service);
        self::assertInstanceOf(RequestPermit::class, $probe);
        $probe->fail();

        usleep(1_200_000);

        // The probe's lease would have expired by now. Only a restarted cooldown still rejects.
        self::assertNull($breaker->tryAcquireRecovery($this->service));
        self::assertNull($breaker->tryAcquire($this->service));

        usleep(1_000_000);

        self::assertInstanceOf(RequestPermit::class, $breaker->tryAcquireRecovery($this->service));
    }

    public function testAnOldRequestCannotChangeRecreatedState(): void
    {
        $breaker = new RedisRate($this->redis, 100, 1, 60, 60, 60);
        $oldRead = $this->acquire($breaker);
        self::assertSame(1, $this->redis->del([$this->keyPrefix() . ':state']));

        $newRead = $this->acquire($breaker);
        $oldRead->fail();
        self::assertInstanceOf(RequestPermit::class, $breaker->tryAcquire($this->service));

        $newRead->fail();
        self::assertNull($breaker->tryAcquire($this->service));
    }

    private function keyPrefix(): string
    {
        return 'ganesha:redis-rate:{' . hash('sha256', $this->service) . '}';
    }

    private function acquire(RedisRate $breaker): RequestPermit
    {
        $permit = $breaker->tryAcquire($this->service);
        self::assertInstanceOf(RequestPermit::class, $permit);

        return $permit;
    }
}
