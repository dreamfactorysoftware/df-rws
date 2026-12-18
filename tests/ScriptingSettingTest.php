<?php

namespace DreamFactory\Core\Rws\Tests;

use DreamFactory\Core\Exceptions\ServiceUnavailableException;
use DreamFactory\Core\Rws\Models\RwsConfig;
use DreamFactory\Core\Rws\Services\RemoteWeb;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Remote web service URLs and cURL options while DF_SCRIPTING_DISABLE turns off all scripting.
 */
class ScriptingSettingTest extends TestCase
{
    /** @var Container|null */
    protected $previous;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previous = Container::getInstance();
        $app = new Container();
        Container::setInstance($app);
        $app->instance('config', new Repository(['df' => ['scripting' => ['disable' => null]]]));
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);

        parent::tearDown();
    }

    public static function refused(): array
    {
        return [
            'file URL'            => [['base_url' => 'file:///var/tmp/marker.txt'], 'A base URL without an http or'],
            'URL without scheme'  => [['base_url' => 'api.example.com/v1'], 'A base URL without an http or'],
            'token URL'           => [
                ['base_url' => 'https://api.example.com', 'oauth_token_url' => 'gopher://example.com/x'],
                'An OAuth2 token URL without an http or',
            ],
            'cookie jar by name'  => [['options' => ['CURLOPT_COOKIEJAR' => '/var/tmp/marker']], 'The cURL option CURLOPT_COOKIEJAR'],
            'cookie jar by number' => [['options' => [(string)CURLOPT_COOKIEJAR => '/var/tmp/marker']], 'The cURL option CURLOPT_COOKIEJAR'],
            'engine'              => [['options' => ['CURLOPT_SSLENGINE' => 'marker']], 'The cURL option CURLOPT_SSLENGINE'],
            'callback'            => [['options' => ['CURLOPT_HEADERFUNCTION' => 'strlen']], 'The cURL option CURLOPT_HEADERFUNCTION'],
            'protocols'           => [['options' => ['CURLOPT_PROTOCOLS' => 'CURLPROTO_ALL']], 'The cURL option CURLOPT_PROTOCOLS'],
            'URL option'          => [['options' => ['CURLOPT_URL' => 'https://example.com']], 'The cURL option CURLOPT_URL'],
            'unix socket'         => [['options' => ['CURLOPT_UNIX_SOCKET_PATH' => '/var/tmp/marker.sock']], 'The cURL option CURLOPT_UNIX_SOCKET_PATH'],
        ];
    }

    #[DataProvider('refused')]
    public function testUnchangedUnlessAllScriptingIsDisabled(array $config)
    {
        foreach ([null, 'php', 'false'] as $setting) {
            config(['df.scripting.disable' => $setting]);
            RemoteWeb::checkConfigAvailable($config);
            $model = new RwsConfig($config);
            $this->assertTrue($model->validate($model->getAttributes()));
        }
    }

    #[DataProvider('refused')]
    public function testRefusedWhenAllScriptingIsDisabled(array $config, string $message)
    {
        config(['df.scripting.disable' => 'all']);

        foreach (['run' => fn() => RemoteWeb::checkConfigAvailable($config), 'save' => function () use ($config) {
            $model = new RwsConfig($config);
            $model->validate($model->getAttributes());
        }] as $when => $call) {
            try {
                $call();
                $this->fail("refused on $when");
            } catch (ServiceUnavailableException $ex) {
                $this->assertSame(503, $ex->getStatusCode());
                $this->assertStringStartsWith($message, $ex->getMessage());
                $this->assertStringContainsString('not available while all scripting is disabled', $ex->getMessage());
            }
        }
    }

    public function testCommonConfigurationsWhenAllScriptingIsDisabled()
    {
        config(['df.scripting.disable' => 'all']);

        foreach ([
            ['base_url' => 'https://api.example.com/v1', 'oauth_token_url' => 'https://login.example.com/token'],
            ['base_url' => 'HTTP://api.example.com'],
            ['base_url' => '', 'options' => []],
            ['options' => [
                'CURLOPT_TIMEOUT'        => 30,
                'CURLOPT_PROXY'          => 'http://proxy.example.com:3128',
                'CURLOPT_SSL_VERIFYPEER' => false,
                'CURLOPT_HTTPAUTH'       => 'CURLAUTH_BASIC',
                (string)CURLOPT_FOLLOWLOCATION => true,
            ]],
        ] as $config) {
            RemoteWeb::checkConfigAvailable($config);
            $model = new RwsConfig($config);
            $this->assertTrue($model->validate($model->getAttributes()));
        }

        // lookups are checked with their values when the service runs
        $model = new RwsConfig(['base_url' => '{api_base}/v1']);
        $this->assertTrue($model->validate($model->getAttributes()));
    }
}
