<?php

declare(strict_types=1);

namespace Saito\Test\App;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Log\Engine\ArrayLog;
use Cake\Log\Log;
use Cake\TestSuite\TestCase;
use Cake\Utility\Security;
use Saito\App\SaltCheck;

class SaltCheckTest extends TestCase
{
    private string $salt;

    private mixed $cookieSalt;

    public function setUp(): void
    {
        parent::setUp();
        $this->salt = Security::getSalt();
        $this->cookieSalt = Configure::read('Security.cookieSalt');
        Cache::delete('saito-salt-placeholder-logged');
        Log::setConfig('salt-check-test', ['className' => 'Array', 'levels' => ['error']]);
    }

    public function tearDown(): void
    {
        Security::setSalt($this->salt);
        Configure::write('Security.cookieSalt', $this->cookieSalt);
        Cache::delete('saito-salt-placeholder-logged');
        Log::drop('salt-check-test');
        parent::tearDown();
    }

    /**
     * @return list<string> error lines written since setUp
     */
    private function logged(): array
    {
        $engine = Log::engine('salt-check-test');
        $this->assertInstanceOf(ArrayLog::class, $engine);

        return array_values(array_filter(
            $engine->read(),
            static fn(string $line): bool => str_contains($line, '__SALT__'),
        ));
    }

    public function testSaltsOfTheInstallationAreFine(): void
    {
        Security::setSalt(str_repeat('a', 40));
        Configure::write('Security.cookieSalt', str_repeat('b', 40));

        $this->assertSame([], SaltCheck::placeholders());
        SaltCheck::logOncePerDay();
        $this->assertSame([], $this->logged());
    }

    public function testEachPlaceholderIsNamed(): void
    {
        Security::setSalt('__SALT__');
        Configure::write('Security.cookieSalt', str_repeat('b', 40));
        $this->assertSame(['Security.salt'], SaltCheck::placeholders());

        Configure::write('Security.cookieSalt', '__SALT__');
        $this->assertSame(['Security.salt', 'Security.cookieSalt'], SaltCheck::placeholders());
    }

    /**
     * Every request runs the check; the log gets one line a day.
     */
    public function testTheLogGetsOneLineADay(): void
    {
        Security::setSalt('__SALT__');

        SaltCheck::logOncePerDay();
        SaltCheck::logOncePerDay();
        SaltCheck::logOncePerDay();

        $lines = $this->logged();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Security.salt', $lines[0]);
    }
}
