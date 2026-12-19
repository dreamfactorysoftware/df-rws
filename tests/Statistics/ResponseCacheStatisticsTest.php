<?php

namespace DreamFactory\Core\Rws\Tests\Statistics;

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Rws\Services\RemoteWeb;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\ResponseFactory;
use DreamFactory\Core\Utility\ServiceRequest;
use Orchestra\Testbench\TestCase;

/**
 * Request statistics note a cache hit when a remote web service answers a GET from its response cache, and not
 * when the request goes to the remote host.
 *
 * Runs in its own process: the older RwsTest in this package leaves database service objects behind that cannot be
 * torn down once its application is gone.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
class ResponseCacheStatisticsTest extends TestCase
{
    private string|false|null $errorLog = null;

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(StatContext::class)) {
            $this->markTestSkipped('df-core without request statistics');
        }
        // RestException writes every failed outbound call to the PHP error log
        $this->errorLog = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        if (class_exists(StatContext::class)) {
            StatContext::reset();
        }
        if ($this->errorLog !== null && $this->errorLog !== false) {
            ini_set('error_log', $this->errorLog);
        }
        parent::tearDown();
    }

    private function makeService(bool $cacheEnabled): RemoteProbe
    {
        return new RemoteProbe([
            'id'     => 4,
            'name'   => 'remote',
            'type'   => 'rws',
            'config' => [
                // nothing listens here: a request that is not answered from the cache fails at once
                'base_url'      => 'http://127.0.0.1:1/api',
                'cache_enabled' => $cacheEnabled,
                'cache_ttl'     => 60,
            ],
        ]);
    }

    /** Runs one call as the request's entry call; returns whether it was noted as a cache hit. */
    private function entryCall(RemoteProbe $svc, string $verb): bool
    {
        StatContext::reset();
        StatContext::setMode(StatContext::MODE_WEB);
        StatContext::expectEntry('remote');
        $token = StatContext::enter($svc, $verb);
        try {
            $status = $svc->call($verb)->getStatusCode();
        } catch (RestException $e) {
            $status = $e->getStatusCode();
        }
        StatContext::leave($token, $status, false);

        return StatContext::snapshot()['entry_cache'];
    }

    public function testCachedGetIsNotedAsCacheHit(): void
    {
        $svc = $this->makeService(true);
        $this->assertFalse($this->entryCall($svc, Verbs::GET), 'nothing cached yet');
        $this->assertNotEmpty($svc->lookups);

        $svc->cached[end($svc->lookups)] = ResponseFactory::create(['ok' => true]);
        $this->assertTrue($this->entryCall($svc, Verbs::GET));
    }

    public function testCachedGetIsAnsweredWhateverTheNoteDoes(): void
    {
        foreach ([NotesThatThrow::class, NotesWithoutCacheHit::class, 'DreamFactory\\Core\\Statistics\\NoSuchClass']
                 as $notes) {
            RemoteProbe::useNotes($notes);
            try {
                $svc = $this->makeService(true);
                try {
                    $svc->call(Verbs::GET);
                } catch (RestException $e) {
                }
                $svc->cached[end($svc->lookups)] = ResponseFactory::create(['ok' => true]);
                $this->assertSame(['ok' => true], $svc->call(Verbs::GET)->getContent(), $notes);
            } finally {
                RemoteProbe::useNotes(StatContext::class);
            }
        }
        $this->assertSame(1, NotesThatThrow::$calls);
    }

    public function testOtherVerbsAreNotLookedUpInTheCache(): void
    {
        $svc = $this->makeService(true);
        $this->assertFalse($this->entryCall($svc, Verbs::POST));
        $this->assertSame([], $svc->lookups);
    }

    public function testNoCacheHitWhenTheServiceCacheIsOff(): void
    {
        $svc = $this->makeService(false);
        $this->assertFalse($this->entryCall($svc, Verbs::GET));
        $this->assertSame([], $svc->lookups);
    }
}

/** Remote web service with an inspectable response cache. */
class RemoteProbe extends RemoteWeb
{
    public array $lookups = [];
    public array $cached = [];

    public function getFromCache($key, $default = null)
    {
        $this->lookups[] = $key;

        return $this->cached[$key] ?? $default;
    }

    public function addToCache($key, $value, $forever = false)
    {
    }

    public static function useNotes(string $class): void
    {
        self::$statisticsNotes = $class;
    }

    public function call(string $verb)
    {
        $this->request = new ServiceRequest();
        $this->request->setMethod($verb);
        $this->action = $verb;
        $this->resourcePath = '';
        $this->resourceArray = [];

        return $this->processRequest();
    }
}

class NotesThatThrow
{
    public static int $calls = 0;

    public static function cacheHit(): void
    {
        self::$calls++;
        throw new \Error('note failed');
    }
}

class NotesWithoutCacheHit
{
}
