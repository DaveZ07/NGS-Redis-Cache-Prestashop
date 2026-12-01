<?php

declare(strict_types=1);

define('_PS_VERSION_', '8.2.1');
define('_PS_MODULE_DIR_', dirname(__DIR__) . DIRECTORY_SEPARATOR);
define('_DB_PREFIX_', 'ps_');
define('_COOKIE_KEY_', 'test-cookie-key');

abstract class CacheCore
{
    protected $keys = [];
    protected $blacklist = [
        'cart',
        'cart_cart_rule',
        'cart_product',
        'connections',
        'connections_source',
        'connections_page',
        'customer',
        'customer_group',
        'customized_data',
        'guest',
        'pagenotfound',
        'page_viewed',
        'employee',
        'log',
    ];

    public function get($key)
    {
        if (!isset($this->keys[$key])) {
            return false;
        }

        return $this->_get($key);
    }

    public function set($key, $value, $ttl = 0)
    {
        if ($this->_set($key, $value, $ttl)) {
            $this->keys[$key] = ($ttl == 0) ? 0 : time() + $ttl;
            $this->_writeKeys();

            return true;
        }

        return false;
    }

    public function exists($key)
    {
        if (!isset($this->keys[$key])) {
            return false;
        }

        return $this->_exists($key);
    }

    public function deleteQuery($query)
    {
        // The real core implementation uses its own table map, which CacheRedis does not populate.
    }

    abstract protected function _get($key);

    abstract protected function _set($key, $value, $ttl = 0);

    abstract protected function _exists($key);

    abstract protected function _writeKeys();
}

class Context
{
    public static function getContext()
    {
        return null;
    }
}

require_once dirname(__DIR__) . '/classes/cache/CacheRedis.php';

use Ngs\Redis\Classes\Cache\CacheRedis;

final class FakeRedisClient
{
    private $values = [];
    private $sets = [];

    public function set($key, $value)
    {
        $this->values[$key] = $value;

        return true;
    }

    public function setex($key, $ttl, $value)
    {
        return $this->set($key, $value);
    }

    public function get($key)
    {
        return $this->values[$key] ?? null;
    }

    public function exists($key)
    {
        return (array_key_exists($key, $this->values) || array_key_exists($key, $this->sets)) ? 1 : 0;
    }

    public function sadd($key, array $values)
    {
        if (!isset($this->sets[$key])) {
            $this->sets[$key] = [];
        }

        foreach ($values as $value) {
            $this->sets[$key][$value] = true;
        }

        return count($values);
    }

    public function smembers($key)
    {
        return array_keys($this->sets[$key] ?? []);
    }

    public function expire($key, $ttl)
    {
        return true;
    }

    public function del($keys)
    {
        $keys = is_array($keys) ? $keys : [$keys];
        $deleted = 0;

        foreach ($keys as $key) {
            if (array_key_exists($key, $this->values)) {
                unset($this->values[$key]);
                ++$deleted;
            }
            if (array_key_exists($key, $this->sets)) {
                unset($this->sets[$key]);
                ++$deleted;
            }
        }

        return $deleted;
    }
}


/**
 * A Redis that fails: server down, timeout, «OOM command not allowed».
 * Every command listed in $failing throws; the others behave like FakeRedisClient.
 */
final class FailingRedisClient
{
    public $calls = [];
    private $inner;
    private $failing;

    public function __construct(array $failing)
    {
        $this->inner = new FakeRedisClient();
        $this->failing = $failing;
    }

    public function __call($name, $arguments)
    {
        $this->calls[] = $name;
        if (in_array($name, $this->failing, true) || in_array('*', $this->failing, true)) {
            throw new RuntimeException('OOM command not allowed when used memory > maxmemory');
        }

        return $this->inner->$name(...$arguments);
    }
}

function createCache($client): CacheRedis
{
    $reflection = new ReflectionClass(CacheRedis::class);
    /** @var CacheRedis $cache */
    $cache = $reflection->newInstanceWithoutConstructor();

    $clientProperty = $reflection->getProperty('client');
    $clientProperty->setAccessible(true);
    $clientProperty->setValue($cache, $client);

    $connectedProperty = $reflection->getProperty('is_connected');
    $connectedProperty->setAccessible(true);
    $connectedProperty->setValue($cache, true);

    return $cache;
}

function isConnected(CacheRedis $cache): bool
{
    $property = (new ReflectionClass(CacheRedis::class))->getProperty('is_connected');
    $property->setAccessible(true);

    return (bool) $property->getValue($cache);
}

function tablesOf(CacheRedis $cache, string $query): array
{
    $extract = function ($query) {
        return $this->extractTables($query);
    };
    $tables = $extract->call($cache, $query);
    sort($tables);

    return $tables;
}

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . PHP_EOL
            . 'Expected: ' . var_export($expected, true) . PHP_EOL
            . 'Actual:   ' . var_export($actual, true)
        );
    }
}

function testRedisFailureNeverBreaksThePage(): void
{
    $cache = createCache(new FailingRedisClient(['*']));
    $query = 'SELECT * FROM `ps_product` WHERE id_product = 1';

    // None of these may throw: a cache must fail open.
    $cache->setQuery($query, [['id_product' => '1']]);
    assertSameValue(false, $cache->get($cache->getQueryHash($query)), 'get() on a failing Redis must be a miss.');
    assertSameValue(false, $cache->exists('any'), 'exists() on a failing Redis must be false.');
    assertSameValue(false, $cache->set('any', 'value'), 'set() on a failing Redis must report failure.');
    $cache->deleteQuery('UPDATE `ps_product` SET price = 2');
    $cache->invalidateTags(['ps_product']);
    assertSameValue(false, $cache->flush(), 'flush() on a failing Redis must report failure.');
}

function testFirstFailureSwitchesTheCacheOffForTheRequest(): void
{
    $client = new FailingRedisClient(['*']);
    $cache = createCache($client);

    $cache->get('first');
    assertSameValue(false, isConnected($cache), 'After a Redis error the cache must stop for this request.');

    $before = count($client->calls);
    $cache->get('second');
    $cache->setQuery('SELECT * FROM `ps_product`', []);
    assertSameValue($before, count($client->calls), 'No further Redis call (and no further timeout) after the first error.');
}

function testResultIsNotCachedWhenItsTableIndexCannotBeWritten(): void
{
    // sadd fails, set would work: caching the result anyway would leave an
    // entry that no write to ps_product could ever invalidate.
    $client = new FailingRedisClient(['sadd']);
    $cache = createCache($client);
    $query = 'SELECT * FROM `ps_product` WHERE id_product = 7';

    $cache->setQuery($query, [['id_product' => '7']]);

    assertSameValue(false, in_array('set', $client->calls, true) || in_array('setex', $client->calls, true), 'The result must not be written without its table index.');
}

function testIndexIsWrittenBeforeTheResult(): void
{
    $client = new FailingRedisClient([]);
    $cache = createCache($client);

    $cache->setQuery('SELECT * FROM `ps_product`', [['id_product' => '1']]);

    $sadd = array_search('sadd', $client->calls, true);
    $write = array_search('setex', $client->calls, true);
    if ($write === false) {
        $write = array_search('set', $client->calls, true);
    }
    assertSameValue(true, $sadd !== false && $write !== false && $sadd < $write, 'Table index first, result second.');
}

function testCommaSeparatedTablesAreAllExtracted(): void
{
    $cache = createCache(new FakeRedisClient());

    assertSameValue(['ps_a', 'ps_b'], tablesOf($cache, 'SELECT * FROM ps_a a, ps_b b WHERE a.id = b.id'), 'FROM a, b');
    assertSameValue(['ps_a', 'ps_b'], tablesOf($cache, 'SELECT * FROM `ps_a` AS a , `ps_b` AS b WHERE 1'), 'FROM `a` AS a , `b` AS b');
    assertSameValue(['ps_a', 'ps_b', 'ps_c'], tablesOf($cache, 'SELECT * FROM ps_a, ps_b LEFT JOIN ps_c c ON c.id = ps_b.id'), 'comma list followed by a JOIN');
    assertSameValue(['ps_a', 'ps_b'], tablesOf($cache, 'UPDATE ps_a a, ps_b b SET a.x = b.x'), 'multi-table UPDATE');
    assertSameValue(['ps_a'], tablesOf($cache, 'SELECT * FROM ps_a a WHERE a.id IN (1, 2)'), 'commas after WHERE are not tables');
    assertSameValue(['ps_a', 'ps_c'], tablesOf($cache, 'SELECT * FROM ps_a WHERE id IN (SELECT id FROM ps_c)'), 'subquery');
    assertSameValue(['ps_a'], tablesOf($cache, 'INSERT INTO `ps_a` (x, y) VALUES (1, 2)'), 'INSERT INTO');
    assertSameValue(['ps_a'], tablesOf($cache, 'DELETE FROM ps_a WHERE id = 3'), 'DELETE FROM');
    assertSameValue([], tablesOf($cache, 'SELECT NOW()'), 'no shop table');
}

function testWriteToTheSecondTableOfACommaJoinInvalidates(): void
{
    $client = new FakeRedisClient();
    $cache = createCache($client);
    $query = 'SELECT p.id_product FROM ps_product p, ps_stock_available s WHERE s.id_product = p.id_product';

    $cache->setQuery($query, [['id_product' => '1']]);
    $key = $cache->getQueryHash($query);
    assertSameValue(1, $client->exists($key), 'The comma join must be cached.');

    $cache->deleteQuery('UPDATE ps_stock_available SET quantity = 0 WHERE id_product = 1');
    assertSameValue(0, $client->exists($key), 'A write to the second table must invalidate the cached join.');
}

function testQueriesWithoutShopTablesAreNotCached(): void
{
    $client = new FakeRedisClient();
    $cache = createCache($client);

    foreach (['SELECT NOW()', 'SELECT FOUND_ROWS()', 'SELECT 1'] as $query) {
        $cache->setQuery($query, [['x' => '1']]);
        assertSameValue(0, $client->exists($cache->getQueryHash($query)), $query . ' must not be cached: nothing could invalidate it.');
    }
}

$tests = [
    'testRedisFailureNeverBreaksThePage',
    'testFirstFailureSwitchesTheCacheOffForTheRequest',
    'testResultIsNotCachedWhenItsTableIndexCannotBeWritten',
    'testIndexIsWrittenBeforeTheResult',
    'testCommaSeparatedTablesAreAllExtracted',
    'testWriteToTheSecondTableOfACommaJoinInvalidates',
    'testQueriesWithoutShopTablesAreNotCached',
];

foreach ($tests as $test) {
    $test();
}

echo count($tests) . " tests passed.\n";
